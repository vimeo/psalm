<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\Diff\FileStatementsDiffer;
use Psalm\Storage\FileStorage;
use UnexpectedValueException;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_first;
use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;
use function str_contains;
use function strtolower;

use const ARRAY_FILTER_USE_KEY;

/**
 * Used to determine which files reference other files, necessary for using the --diff
 * option from the command line.
 *
 * @psalm-import-type FileMapType from Analyzer
 * @internal
 */
final class FileReferenceProvider
{
    private bool $loaded_from_cache = false;

    /**
     * @var array<string, array<string, true>>
     */
    private static array $files_inheriting_classes = [];

    /**
     * A list of all files deleted since the last successful run
     *
     * @var array<int, string>|null
     */
    private static ?array $deleted_files = null;

    /**
     * A lookup table used for getting all the files referenced by a file, the hash of the contents it was scanned with,
     * and the functions and global constants it declared
     *
     * @var array<string, array{
     *     a:array<int, string>,
     *     i:array<int, string>,
     *     h?:string,
     *     f?:list<lowercase-string>,
     *     c?:list<string>
     * }>
     */
    private static array $file_references = [];

    /**
     * @var array<string, array<string, bool>>
     */
    private static array $method_dependencies = [];

    /**
     * @var array<string, array<string, bool>>
     */
    private static array $references_to_mixed_member_names = [];

    /**
     * @var array<string, string>
     */
    private static array $classlike_files = [];

    /**
     * @var array<string, array<string, int>>
     */
    private static array $analyzed_methods = [];

    /**
     * @var array<string, array<int, IssueData>>
     */
    private static array $issues = [];

    /**
     * @var array<string, FileMapType>
     */
    private static array $file_maps = [];

    /**
     * @var array<string, array{int, int}>
     */
    private static array $mixed_counts = [];

    /**
     * The methods using each parameter of a method, with the file of each of them
     *
     * @var array<string, array<int, array<string, string>>>
     */
    private static array $method_param_uses = [];

    /**
     * The graph of references between code elements, shared with the Codebase.
     */
    public CodeUseGraph $code_use_graph;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly FileProvider $file_provider,
        public ?FileReferenceCacheProvider $cache = null,
    ) {
        $this->code_use_graph = new CodeUseGraph();
    }

    /**
     * @return array<int, string>
     */
    public function getDeletedReferencedFiles(): array
    {
        if (self::$deleted_files === null) {
            self::$deleted_files = array_filter(
                array_keys(self::$file_references),
                fn(string $file_name): bool => !$this->file_provider->fileExists($file_name),
            );
        }

        return self::$deleted_files;
    }

    /**
     * @param array<string, string> $map
     * @psalm-capabilities read-globals|write-globals
     */
    public function addClassLikeFiles(array $map): void
    {
        // a class-like moved to another file is declared there now
        self::$classlike_files = $map + self::$classlike_files;
    }

    /**
     * The class-likes each of the files declared when the run that wrote the references scanned it
     *
     * @param array<string> $files
     * @return array<string, array<lowercase-string, true>>
     * @psalm-capabilities read-globals
     */
    public function getClassLikesOfFiles(array $files): array
    {
        $classlikes = array_fill_keys($files, []);

        foreach (self::$classlike_files as $fq_class_name_lc => $file) {
            if (isset($classlikes[$file])) {
                /** @var lowercase-string $fq_class_name_lc */
                $classlikes[$file][$fq_class_name_lc] = true;
            }
        }

        return $classlikes;
    }

    /**
     * The code that references a class-like a file declares now but did not before, or declared before but does not
     * now: its analysis is out of date. Code at the level of a class-like, like an `extends`, changes the class-like
     * too, so the code referencing that class-like is out of date as well.
     *
     * @param array<string, array<lowercase-string, true>> $previous_classlikes the class-likes each changed file
     *     declared before, see getClassLikesOfFiles()
     * @return array<string, true> node ids of the code use graph
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|write-refs|io|time
     */
    public function getNodesReferencingRedeclaredClassLikes(Codebase $codebase, array $previous_classlikes): array
    {
        $nodes = [];
        $changed_classlikes = [];

        foreach ($previous_classlikes as $file => $file_previous_classlikes) {
            // a file the run does not scan, like a file of another directory than the project's, is not known now
            if (!$codebase->file_storage_provider->has($file)) {
                continue;
            }

            $file_storage = $codebase->file_storage_provider->get($file);
            $classlikes = $file_storage->classlikes_in_file;

            foreach ($file_storage->classlike_aliases as $alias => $_) {
                $classlikes[strtolower($alias)] = $alias;
            }

            foreach ($classlikes as $fq_class_name_lc => $_) {
                $nodes += $this->code_use_graph->getReferencingNodes(
                    CodeUseGraph::missingClassNode($fq_class_name_lc),
                );
            }

            foreach (array_diff_key($file_previous_classlikes, $classlikes) as $fq_class_name_lc => $_) {
                $changed_classlikes[$fq_class_name_lc] = true;
            }
        }

        return $this->addNodesReferencingChangedClassLikes($nodes, $changed_classlikes);
    }

    /**
     * The functions and global constants each of the files declared when the run that wrote the references scanned it
     *
     * @param array<string> $files
     * @return array<string, array{functions: array<lowercase-string, true>, constants: array<string, true>}>
     * @psalm-capabilities read-globals
     */
    public function getFunctionsAndConstantsOfFiles(array $files): array
    {
        $declarations = [];

        foreach ($files as $file) {
            $declarations[$file] = [
                'functions' => array_fill_keys(self::$file_references[$file]['f'] ?? [], true),
                'constants' => array_fill_keys(self::$file_references[$file]['c'] ?? [], true),
            ];
        }

        return $declarations;
    }

    /**
     * The code that references a function or a global constant a file declares now but did not before, declared before
     * but does not now, or whose declaration changed: its analysis is out of date. A function or a constant is
     * referenced by its name, whether it is declared or not.
     *
     * @param array<string, array{functions: array<lowercase-string, true>, constants: array<string, true>}> $previous
     *     the functions and constants each changed file declared before, see getFunctionsAndConstantsOfFiles()
     * @return array<string, true> node ids of the code use graph
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|write-refs|io|time
     */
    public function getNodesReferencingRedeclaredFunctionsAndConstants(Codebase $codebase, array $previous): array
    {
        $changed_members = $codebase->statements_provider->getChangedMembers();
        $diff_map = $codebase->statements_provider->getDiffMap();

        $nodes = [];

        foreach ($previous as $file => ['functions' => $previous_functions, 'constants' => $previous_constants]) {
            // a file the run does not scan, like a file of another directory than the project's, is not known now
            if (!$codebase->file_storage_provider->has($file)) {
                continue;
            }

            $file_storage = $codebase->file_storage_provider->get($file);
            $functions = array_fill_keys(self::getFunctionIds($file_storage), true);
            $constants = array_fill_keys(array_keys($file_storage->constants), true);

            if (isset($diff_map[$file])) {
                // the statement differ tells which declarations kept in the file changed
                $file_changed_members = $changed_members[$file] ?? [];

                $changed_functions = array_diff_key($functions, $previous_functions)
                    + array_diff_key($previous_functions, $functions)
                    + array_intersect_key($functions, $file_changed_members);

                if (isset($file_changed_members[FileStatementsDiffer::ANY_CHANGED_CONSTANT])) {
                    $changed_constants = $constants + $previous_constants;
                } else {
                    $changed_constants = array_diff_key($constants, $previous_constants)
                        + array_diff_key($previous_constants, $constants);

                    foreach ($constants as $const_name => $_) {
                        if (isset($file_changed_members[FileStatementsDiffer::CHANGED_CONSTANT_PREFIX . $const_name])) {
                            $changed_constants[$const_name] = true;
                        }
                    }
                }
            } else {
                $changed_functions = $functions + $previous_functions;
                $changed_constants = $constants + $previous_constants;
            }

            foreach ($changed_functions as $function_id => $_) {
                $nodes += $this->code_use_graph->getReferencingNodes(CodeUseGraph::functionLikeNode($function_id));
                $nodes += $this->code_use_graph->getReferencingNodes(
                    CodeUseGraph::functionLikeReturnNode($function_id),
                );
            }

            foreach ($changed_constants as $const_name => $_) {
                $nodes += $this->code_use_graph->getReferencingNodes(CodeUseGraph::globalConstantNode($const_name));
            }
        }

        return $this->addNodesReferencingChangedClassLikes($nodes, []);
    }

    /**
     * The ids of the named functions a file declares: its storage has those of its closures too
     *
     * @return list<lowercase-string>
     * @psalm-mutation-free
     */
    private static function getFunctionIds(FileStorage $file_storage): array
    {
        $function_ids = [];

        foreach ($file_storage->functions as $function_id => $_) {
            if (!str_contains($function_id, ':')) {
                $function_ids[] = strtolower($function_id);
            }
        }

        return $function_ids;
    }

    /**
     * Adds the code that references a changed class-like to the nodes: the code at the level of a class-like among
     * them, like the default of a property, changes its class-like too
     *
     * @param array<string, true> $nodes
     * @param array<lowercase-string, true> $changed_classlikes
     * @return array<string, true>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function addNodesReferencingChangedClassLikes(array $nodes, array $changed_classlikes): array
    {
        foreach ($nodes as $node_id => $_) {
            $owner_class = CodeUseGraph::getClassLevelNodeClass($node_id);

            if ($owner_class !== null) {
                $changed_classlikes[$owner_class] = true;
            }
        }

        $done = [];

        while ($changed_classlikes) {
            $fq_class_name_lc = array_key_first($changed_classlikes);
            unset($changed_classlikes[$fq_class_name_lc]);
            $done[$fq_class_name_lc] = true;

            foreach ($this->code_use_graph->getNodesReferencingClass($fq_class_name_lc) as $node_id => $_) {
                $nodes[$node_id] = true;

                $owner_class = CodeUseGraph::getClassLevelNodeClass($node_id);

                if ($owner_class !== null && !isset($done[$owner_class])) {
                    $changed_classlikes[$owner_class] = true;
                }
            }
        }

        return $nodes;
    }

    /**
     * The files of the code of the nodes
     *
     * @param array<string, true> $nodes
     * @return array<string, string>
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-refs
     */
    public function getFilesOfNodes(Codebase $codebase, array $nodes): array
    {
        $files = [];

        foreach ($nodes as $node_id => $_) {
            $node_file = $this->getNodeFile($codebase, $node_id);

            if ($node_file !== null) {
                $files[$node_file] = $node_file;
            }
        }

        return $files;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-refs
     */
    private function getNodeFile(Codebase $codebase, string $node_id): ?string
    {
        $node_file = $this->code_use_graph->getNodeFile($node_id);

        if ($node_file !== null) {
            return $node_file;
        }

        $owner_class = CodeUseGraph::getOwnerClass($node_id);

        if ($owner_class === null) {
            return null;
        }

        try {
            return $codebase->scanner->getClassLikeFilePath($owner_class);
        } catch (UnexpectedValueException) {
            return self::$classlike_files[$owner_class] ?? null;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addFileInheritanceToClass(string $source_file, string $fq_class_name_lc): void
    {
        self::$files_inheriting_classes[$fq_class_name_lc][$source_file] = true;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addMethodParamUse(
        string $method_id,
        int $offset,
        string $referencing_method_id,
        string $referencing_file_path,
    ): void {
        self::$method_param_uses[$method_id][$offset][$referencing_method_id] = $referencing_file_path;
    }

    /**
     * @return array<int, string>
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|write-refs|io|time
     */
    private function calculateFilesReferencingFile(Codebase $codebase, string $file): array
    {
        $referencing_nodes = [];

        foreach (ClassLikeAnalyzer::getClassesForFile($codebase, $file) as $fq_class_name_lc => $_) {
            $referencing_nodes += $this->code_use_graph->getNodesReferencingClass(strtolower($fq_class_name_lc));
        }

        if ($codebase->file_storage_provider->has($file)) {
            $file_storage = $codebase->file_storage_provider->get($file);

            foreach (self::getFunctionIds($file_storage) as $function_id) {
                $referencing_nodes += $this->code_use_graph->getReferencingNodes(
                    CodeUseGraph::functionLikeNode($function_id),
                );
                $referencing_nodes += $this->code_use_graph->getReferencingNodes(
                    CodeUseGraph::functionLikeReturnNode($function_id),
                );
            }

            foreach ($file_storage->constants as $const_name => $_) {
                $referencing_nodes += $this->code_use_graph->getReferencingNodes(
                    CodeUseGraph::globalConstantNode($const_name),
                );
            }
        }

        $referenced_files = [];

        foreach ($referencing_nodes as $node_id => $_) {
            $node_file = $this->getNodeFile($codebase, $node_id);

            if ($node_file !== null && $node_file !== $file) {
                $referenced_files[$node_file] = true;
            }
        }

        return array_keys($referenced_files);
    }

    /**
     * @return array<int, string>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function calculateFilesInheritingFile(Codebase $codebase, string $file): array
    {
        $referenced_files = [];

        $file_classes = ClassLikeAnalyzer::getClassesForFile($codebase, $file);

        foreach ($file_classes as $file_class_lc => $_) {
            if (isset(self::$files_inheriting_classes[$file_class_lc])) {
                $referenced_files = [
                    ...$referenced_files,
                    ...array_keys(self::$files_inheriting_classes[$file_class_lc]),
                ];
            }
        }

        return array_unique($referenced_files);
    }

    public function removeDeletedFilesFromReferences(): void
    {
        $deleted_files = $this->getDeletedReferencedFiles();

        if ($deleted_files) {
            foreach ($deleted_files as $file) {
                unset(self::$file_references[$file]);
            }

            if ($this->cache) {
                $this->cache->setCachedFileReferences(self::$file_references);
            }
        }
    }

    /**
     * Whether a run that recorded the references scanned the file, and it was not deleted since
     *
     * @psalm-capabilities read-globals
     */
    public function hasFile(string $file): bool
    {
        return isset(self::$file_references[$file]);
    }

    /**
     * The xxh128 hash of the contents of the file that the run recording the references scanned
     *
     * @psalm-capabilities read-globals
     */
    public function getScannedFileHash(string $file): ?string
    {
        return self::$file_references[$file]['h'] ?? null;
    }

    /**
     * @return array<int, string>
     * @psalm-external-mutation-free
     */
    public function getFilesReferencingFile(string $file): array
    {
        return self::$file_references[$file]['a'] ?? [];
    }

    /**
     * @return array<int, string>
     * @psalm-external-mutation-free
     */
    public function getFilesInheritingFromFile(string $file): array
    {
        return self::$file_references[$file]['i'] ?? [];
    }

    /**
     * @return array<string, array<string, bool>>
     * @psalm-external-mutation-free
     */
    public function getAllMethodDependencies(): array
    {
        return self::$method_dependencies;
    }

    /**
     * @return array<string, array<string,bool>>
     * @psalm-external-mutation-free
     */
    public function getAllReferencesToMixedMemberNames(): array
    {
        return self::$references_to_mixed_member_names;
    }

    /**
     * @return array<string, array<int, array<string, string>>>
     * @psalm-external-mutation-free
     */
    public function getAllMethodParamUses(): array
    {
        return self::$method_param_uses;
    }

    /**
     * @psalm-suppress MixedPropertyTypeCoercion
     */
    public function loadReferenceCache(bool $force_reload = true): bool
    {
        if ($this->cache && (!$this->loaded_from_cache || $force_reload)) {
            $this->loaded_from_cache = true;

            $code_use_graph_data = $this->cache->getCachedCodeUseGraph();

            // a graph saved without edges cannot tell which files reference a file
            if ($code_use_graph_data === null
                || ($this->code_use_graph->record_edges && !($code_use_graph_data['edges_recorded'] ?? true))
            ) {
                return false;
            }

            $file_references = $this->cache->getCachedFileReferences();

            if ($file_references === null) {
                return false;
            }

            self::$file_references = $file_references;

            $method_dependencies = $this->cache->getCachedMethodDependencies();

            if ($method_dependencies === null) {
                return false;
            }

            self::$method_dependencies = $method_dependencies;

            $references_to_mixed_member_names = $this->cache->getCachedMixedMemberNameReferences();

            if ($references_to_mixed_member_names === null) {
                return false;
            }

            self::$references_to_mixed_member_names = $references_to_mixed_member_names;

            $analyzed_methods = $this->cache->getAnalyzedMethodCache();

            if ($analyzed_methods === false) {
                return false;
            }

            self::$analyzed_methods = $analyzed_methods;

            $issues = $this->cache->getCachedIssues();

            if ($issues === null) {
                return false;
            }

            self::$issues = $issues;

            $method_param_uses = $this->cache->getCachedMethodParamUses();

            if ($method_param_uses === null) {
                return false;
            }

            self::$method_param_uses = $method_param_uses;

            $mixed_counts = $this->cache->getTypeCoverage();

            if ($mixed_counts === false) {
                return false;
            }

            // the counts of a file deleted or renamed since the cache was written are never replaced
            self::$mixed_counts = array_filter(
                $mixed_counts,
                $this->file_provider->fileExists(...),
                ARRAY_FILTER_USE_KEY,
            );

            $classlike_files = $this->cache->getCachedClassLikeFiles();

            if ($classlike_files === null) {
                return false;
            }

            self::$classlike_files = $classlike_files;

            $this->code_use_graph->loadCacheData($code_use_graph_data);

            self::$file_maps = $this->cache->getFileMapCache() ?: [];

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, string|bool>  $visited_files
     */
    public function updateReferenceCache(Codebase $codebase, array $visited_files): void
    {
        // the references of a file are derived from the edges
        if ($this->code_use_graph->record_edges) {
            foreach ($visited_files as $file => $_) {
                $all_file_references = array_values(array_unique(
                    array_merge(
                        self::$file_references[$file]['a'] ?? [],
                        $this->calculateFilesReferencingFile($codebase, $file),
                    ),
                ));

                $inheritance_references = array_values(array_unique(
                    array_merge(
                        self::$file_references[$file]['i'] ?? [],
                        $this->calculateFilesInheritingFile($codebase, $file),
                    ),
                ));

                self::$file_references[$file] = [
                    'a' => $all_file_references,
                    'i' => $inheritance_references,
                ];

                $hash = $codebase->scanner->getScannedFileHash($file);

                if ($hash !== null) {
                    self::$file_references[$file]['h'] = $hash;
                }

                // a diff run compares them with those of the file it scans
                if ($codebase->file_storage_provider->has($file)) {
                    $file_storage = $codebase->file_storage_provider->get($file);

                    $function_ids = self::getFunctionIds($file_storage);

                    if ($function_ids) {
                        self::$file_references[$file]['f'] = $function_ids;
                    }

                    if ($file_storage->constants) {
                        self::$file_references[$file]['c'] = array_keys($file_storage->constants);
                    }
                }
            }
        }

        // The language server reads these from memory, and its cache directory is removed when the next one starts
        if ($this->cache && !$codebase->server_mode) {
            $this->cache->setCachedFileReferences(self::$file_references);
            $this->cache->setCachedMethodDependencies(self::$method_dependencies);
            $this->cache->setCachedMixedMemberNameReferences(self::$references_to_mixed_member_names);
            $this->cache->setCachedMethodParamUses(self::$method_param_uses);
            $this->cache->setCachedIssues(self::$issues);
            $this->cache->setCachedClassLikeFiles(self::$classlike_files);
            $this->cache->setCachedCodeUseGraph($this->code_use_graph->getCacheData());
            $this->cache->setFileMapCache(self::$file_maps);
            $this->cache->setTypeCoverage(self::$mixed_counts);
            $this->cache->setAnalyzedMethodCache(self::$analyzed_methods);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addMethodDependencyToClassMember(
        string $calling_function_id,
        string $referenced_member_id,
    ): void {
        if (!isset(self::$method_dependencies[$referenced_member_id])) {
            self::$method_dependencies[$referenced_member_id] = [$calling_function_id => true];
        } else {
            self::$method_dependencies[$referenced_member_id][$calling_function_id] = true;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function isMethodParamUsed(string $method_id, int $offset): bool
    {
        return !empty(self::$method_param_uses[$method_id][$offset]);
    }

    /**
     * @param array<string, array<string,bool>> $references
     * @psalm-external-mutation-free
     */
    public function addMethodDependencies(array $references): void
    {
        foreach ($references as $key => $reference) {
            if (isset(self::$method_dependencies[$key])) {
                self::$method_dependencies[$key] = array_merge(
                    $reference,
                    self::$method_dependencies[$key],
                );
            } else {
                self::$method_dependencies[$key] = $reference;
            }
        }
    }

    /**
     * @param array<string, array<int, array<string, string>>> $references
     * @psalm-external-mutation-free
     */
    public function addMethodParamUses(array $references): void
    {
        foreach ($references as $method_id => $method_param_uses) {
            if (isset(self::$method_param_uses[$method_id])) {
                foreach ($method_param_uses as $offset => $reference_map) {
                    if (isset(self::$method_param_uses[$method_id][$offset])) {
                        self::$method_param_uses[$method_id][$offset] = array_merge(
                            self::$method_param_uses[$method_id][$offset],
                            $reference_map,
                        );
                    } else {
                        self::$method_param_uses[$method_id][$offset] = $reference_map;
                    }
                }
            } else {
                self::$method_param_uses[$method_id] = $method_param_uses;
            }
        }
    }

    /**
     * @param array<string, array<string,bool>> $references
     * @psalm-external-mutation-free
     */
    public function setMethodDependencies(array $references): void
    {
        self::$method_dependencies = $references;
    }

    /**
     * @param array<string, array<string,bool>> $references
     * @psalm-external-mutation-free
     */
    public function setReferencesToMixedMemberNames(array $references): void
    {
        self::$references_to_mixed_member_names = $references;
    }

    /**
     * @param array<string, array<int, array<string, string>>> $references
     * @psalm-external-mutation-free
     */
    public function setMethodParamUses(array $references): void
    {
        self::$method_param_uses = $references;
    }

    /**
     * @return array<string, array<int, IssueData>>
     * @psalm-external-mutation-free
     */
    public function getExistingIssues(): array
    {
        return self::$issues;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function clearExistingIssuesForFile(string $file_path): void
    {
        unset(self::$issues[$file_path]);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function clearExistingFileMapsForFile(string $file_path): void
    {
        unset(self::$file_maps[$file_path]);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addIssue(string $file_path, IssueData $issue): void
    {
        // don’t save parse errors ever, as they're not responsive to AST diffing
        if ($issue->type === 'ParseError') {
            return;
        }

        if (!isset(self::$issues[$file_path])) {
            self::$issues[$file_path] = [$issue];
        } else {
            self::$issues[$file_path][] = $issue;
        }
    }

    /**
     * @param array<string, array<string, int>> $analyzed_methods
     * @psalm-external-mutation-free
     */
    public function setAnalyzedMethods(array $analyzed_methods): void
    {
        self::$analyzed_methods = $analyzed_methods;
    }

    /**
     * @param array<string, FileMapType> $file_maps
     * @psalm-external-mutation-free
     */
    public function setFileMaps(array $file_maps): void
    {
        self::$file_maps = $file_maps;
    }

    /**
     * @return array<string, array{int, int}>
     * @psalm-external-mutation-free
     */
    public function getTypeCoverage(): array
    {
        return self::$mixed_counts;
    }

    /**
     * @param array<string, array{int, int}> $mixed_counts
     * @psalm-external-mutation-free
     */
    public function setTypeCoverage(array $mixed_counts): void
    {
        self::$mixed_counts = [...self::$mixed_counts, ...$mixed_counts];
    }

    /**
     * @return array<string, array<string, int>>
     * @psalm-external-mutation-free
     */
    public function getAnalyzedMethods(): array
    {
        return self::$analyzed_methods;
    }

    /**
     * @return array<string, FileMapType>
     * @psalm-external-mutation-free
     */
    public function getFileMaps(): array
    {
        return self::$file_maps;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function clearCache(): void
    {
        self::$files_inheriting_classes = [];
        self::$deleted_files = null;
        self::$file_references = [];
        self::$method_dependencies = [];
        self::$references_to_mixed_member_names = [];
        self::$analyzed_methods = [];
        self::$issues = [];
        self::$file_maps = [];
        self::$method_param_uses = [];
        self::$classlike_files = [];
        self::$mixed_counts = [];
    }
}
