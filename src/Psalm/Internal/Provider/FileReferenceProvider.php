<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Generator;
use InvalidArgumentException;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\TypeVisitor\ContainsClassLikeVisitor;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_diff;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_merge;
use function array_values;
use function explode;
use function ltrim;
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
     * A lookup table used for getting all the files referenced by a file, the hash of the contents it was scanned
     * with, and whether it was scanned as a stub
     *
     * @var array<string, array{a:array<int, string>, i:array<int, string>, h?:string, s?:true}>
     */
    private static array $file_references = [];

    /**
     * @var array<string, array<string, bool>>
     */
    private static array $method_dependencies = [];

    /**
     * @var array<string, string>
     */
    private static array $classlike_files = [];

    /**
     * The class_alias() names each file gives => the class-like it gives each of them to
     *
     * @var array<string, array<lowercase-string, lowercase-string>>
     */
    private static array $classlike_aliases = [];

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
     * The files that the runs recording the references scanned, which are no longer files: a directory took the place
     * of one, as the scanner does not scan a directory either
     *
     * @return array<int, string>
     */
    public function getDeletedReferencedFiles(): array
    {
        self::$deleted_files ??= array_filter(
            array_keys(self::$file_references),
            fn(string $file_name): bool => !$this->isFile($file_name),
        );

        return self::$deleted_files;
    }

    private function isFile(string $file_path): bool
    {
        return $this->file_provider->fileExists($file_path) && !$this->file_provider->isDirectory($file_path);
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
     * The file that declared the class-like when the run that wrote the references scanned it
     *
     * @psalm-capabilities read-globals
     */
    public function getClassLikeFile(string $fq_class_name_lc): ?string
    {
        return self::$classlike_files[$fq_class_name_lc] ?? null;
    }

    /**
     * @param array<string, array<lowercase-string, lowercase-string>> $map the class_alias() names each scanned file
     *     gives => the class-like it gives each of them to
     * @psalm-capabilities read-globals|write-globals
     */
    public function addClassLikeAliases(array $map): void
    {
        foreach ($map as $file => $aliases) {
            if ($aliases) {
                self::$classlike_aliases[$file] = $aliases;
            } else {
                unset(self::$classlike_aliases[$file]);
            }
        }
    }

    /**
     * The class-likes each of the files declared when the run that wrote the references scanned it, and the
     * class_alias() names it gave, with the class-like it gave each of them to
     *
     * @param array<string> $files
     * @return array<string, array<lowercase-string, true|lowercase-string>>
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

        foreach ($files as $file) {
            $classlikes[$file] += self::$classlike_aliases[$file] ?? [];
        }

        return $classlikes;
    }

    /**
     * The code that references a class-like a file declares now but did not before, or declared before but does not
     * now: its analysis is out of date. Code at the level of a class-like, like an `extends`, changes the class-like
     * too, so the code referencing that class-like is out of date as well.
     *
     * @param array<string, array<lowercase-string, true|lowercase-string>> $previous_classlikes the class-likes each
     *     changed or deleted file declared before, see getClassLikesOfFiles()
     * @return array<string, true> node ids of the code use graph
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|write-refs|io|time
     */
    public function getNodesReferencingRedeclaredClassLikes(Codebase $codebase, array $previous_classlikes): array
    {
        $nodes = [];
        $changed_classlikes = [];

        foreach ($previous_classlikes as $file => $file_previous_classlikes) {
            // a deleted file gives no class_alias() name now
            $alias_targets = [];

            if ($codebase->file_storage_provider->has($file)) {
                $file_storage = $codebase->file_storage_provider->get($file);
                $classlikes = $file_storage->classlikes_in_file;

                foreach ($file_storage->classlike_aliases as $alias => $target) {
                    $classlikes[strtolower($alias)] = $alias;
                    $alias_targets[strtolower($alias)] = strtolower($target);
                }

                foreach ($classlikes as $fq_class_name_lc => $_) {
                    $nodes += $this->code_use_graph->getReferencingNodes(
                        CodeUseGraph::missingClassNode($fq_class_name_lc),
                    );
                }

                $changed_classlikes += array_fill_keys(
                    array_keys(array_diff_key($classlikes, $file_previous_classlikes)),
                    true,
                );

                foreach (array_diff_key($file_previous_classlikes, $classlikes) as $fq_class_name_lc => $_) {
                    $changed_classlikes[$fq_class_name_lc] = true;

                    // the next change of the file starts from what it declares now
                    if ((self::$classlike_files[$fq_class_name_lc] ?? null) === $file) {
                        unset(self::$classlike_files[$fq_class_name_lc]);
                    }
                }
            } elseif ($this->file_provider->fileExists($file)) {
                // a file the run does not scan, like a file of another directory than the project's, is not known now
                continue;
            }

            // the code using a class_alias() name references the class-like the name was given to
            foreach ($file_previous_classlikes as $fq_class_name_lc => $previous_target) {
                if ($previous_target !== true && ($alias_targets[$fq_class_name_lc] ?? null) !== $previous_target) {
                    $changed_classlikes[$previous_target] = true;
                }
            }
        }

        foreach ($nodes as $node_id => $_) {
            $owner_class = CodeUseGraph::getClassLevelNodeClass($node_id);

            if ($owner_class !== null) {
                $changed_classlikes[$owner_class] = true;
            }
        }

        return $nodes + $this->getNodesReferencingChangedClassLikes($codebase, $changed_classlikes);
    }

    /**
     * The code that references any of the class-likes, or a class-like that inherits from one of them or whose
     * class-level code or docblock references one of them, and the methods of all these class-likes
     *
     * @param array<lowercase-string, true> $changed_classlikes
     * @return array<string, true> node ids of the code use graph
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|write-refs|io|time
     */
    public function getNodesReferencingChangedClassLikes(Codebase $codebase, array $changed_classlikes): array
    {
        $nodes = [];
        $done = [];

        while ($changed_classlikes) {
            $fq_class_name_lc = array_key_first($changed_classlikes);
            unset($changed_classlikes[$fq_class_name_lc]);
            $done[$fq_class_name_lc] = true;

            if ($codebase->classlike_storage_provider->has($fq_class_name_lc)) {
                $storage = $codebase->classlike_storage_provider->get($fq_class_name_lc);

                // those of the traits it uses are analysed as its own, those of its parents are not
                foreach ($storage->appearing_method_ids as $appearing_method_id) {
                    if (strtolower($appearing_method_id->fq_class_name) === $fq_class_name_lc) {
                        $nodes[CodeUseGraph::functionLikeNode(strtolower((string) $appearing_method_id))] = true;
                    }
                }
            }

            // the graph has no class-level code of a file that was not analysed
            foreach (self::$files_inheriting_classes[$fq_class_name_lc] ?? [] as $file => $_) {
                if ($codebase->file_storage_provider->has($file)) {
                    $inheriting_classlikes = $codebase->file_storage_provider->get($file)->classlikes_in_file;
                    $changed_classlikes += array_fill_keys(
                        array_keys(array_diff_key($inheriting_classlikes, $done)),
                        true,
                    );
                }
            }

            foreach ($this->code_use_graph->getNodesReferencingClass($fq_class_name_lc) as $node_id => $_) {
                $nodes[$node_id] = true;

                $owner_class = CodeUseGraph::getClassLevelNodeClass($node_id);

                if ($owner_class !== null && !isset($done[$owner_class])) {
                    $changed_classlikes[$owner_class] = true;
                }
            }

            if ($changed_classlikes === []) {
                $changed_classlikes = array_diff_key(self::getClassLikesMentioning($codebase, $done), $done);
            }
        }

        if ($done !== []) {
            $nodes += $this->getNodesReferencingMembersWithClassLikeTypes($codebase, $done);
        }

        return $nodes;
    }

    /**
     * The class-likes whose docblock mentions one of the given class-likes in the type arguments of what they extend,
     * implement or use, a `@mixin`, the default of a template or a `@psalm-yield`: the types their users see change
     * with these class-likes
     *
     * @param array<lowercase-string, true> $changed_classlikes
     * @return array<lowercase-string, true>
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals
     */
    private static function getClassLikesMentioning(Codebase $codebase, array $changed_classlikes): array
    {
        $classlikes = [];
        $finder = new ContainsClassLikeVisitor($changed_classlikes);

        foreach ($codebase->classlike_storage_provider::getAll() as $fq_class_name => $storage) {
            foreach ([
                $storage->namedMixins,
                $storage->template_defaults,
                $storage->yield !== null ? [$storage->yield] : [],
                ...array_values($storage->template_extended_params ?? []),
            ] as $types) {
                if ($finder->isInAny($types)) {
                    $classlikes[strtolower($fq_class_name)] = true;
                    break;
                }
            }
        }

        return $classlikes;
    }

    /**
     * The code that references a member (method, property, constant or function) whose declared type mentions one of
     * the given class-likes.
     *
     * @param array<lowercase-string, true> $changed_classlikes
     * @return array<string, true> node ids of the code use graph
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function getNodesReferencingMembersWithClassLikeTypes(
        Codebase $codebase,
        array $changed_classlikes,
    ): array {
        $nodes = [];
        $finder = new ContainsClassLikeVisitor($changed_classlikes);

        foreach ($this->getMembers($codebase) as $member_nodes => $declarations) {
            $referencing = [];

            foreach ($member_nodes as $member_node) {
                $referencing += $this->code_use_graph->getReferencingNodes($member_node);
            }

            if ($referencing === []) {
                continue;
            }

            foreach ($declarations as $declaration) {
                if ($finder->isInAny(self::getDeclaredTypes($declaration))) {
                    $nodes += $referencing;
                    break;
                }
            }
        }

        return $nodes;
    }

    /**
     * @return Generator<
     *     non-empty-list<string>,
     *     array<FunctionLikeStorage|PropertyStorage|ClassConstantStorage|Union>,
     *     mixed,
     *     void
     * > the nodes of the code use graph a use of the member references => the declarations of the member
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function getMembers(Codebase $codebase): Generator
    {
        foreach ($codebase->classlike_storage_provider::getAll() as $fq_class_name => $storage) {
            $fq_class_name_lc = strtolower($fq_class_name);

            if ($this->code_use_graph->getNodesReferencingClass($fq_class_name_lc) === []) {
                continue;
            }

            foreach ($storage->methods as $method_name_lc => $method_storage) {
                $method_id = $fq_class_name_lc . '::' . $method_name_lc;

                yield [
                    CodeUseGraph::functionLikeNode($method_id),
                    CodeUseGraph::functionLikeReturnNode($method_id),
                ] => [$method_storage];
            }

            foreach ([
                [$storage->pseudo_methods, $storage->pseudo_method_overloads],
                [$storage->pseudo_static_methods, $storage->pseudo_static_method_overloads],
            ] as [$pseudo_methods, $pseudo_method_overloads]) {
                foreach ($pseudo_methods as $method_name_lc => $method_storage) {
                    $method_id = $fq_class_name_lc . '::' . $method_name_lc;

                    yield [
                        CodeUseGraph::functionLikeNode($method_id),
                        CodeUseGraph::functionLikeReturnNode($method_id),
                        CodeUseGraph::missingMethodNode($method_id),
                    ] => $pseudo_method_overloads[$method_name_lc] ?? [$method_storage];
                }
            }

            foreach ($storage->properties as $property_name => $property_storage) {
                yield [CodeUseGraph::propertyNode($fq_class_name_lc, $property_name)] => [$property_storage];
            }

            foreach ([$storage->pseudo_property_get_types, $storage->pseudo_property_set_types] as $pseudo_properties) {
                foreach ($pseudo_properties as $property_name => $type) {
                    $property_name = ltrim($property_name, '$');

                    yield [
                        CodeUseGraph::propertyNode($fq_class_name_lc, $property_name),
                        CodeUseGraph::missingPropertyNode($fq_class_name_lc, $property_name),
                    ] => [$type];
                }
            }

            foreach ($storage->constants as $const_name => $const_storage) {
                yield [CodeUseGraph::classConstantNode($fq_class_name_lc, $const_name)] => [$const_storage];
            }
        }

        foreach ($codebase->file_storage_provider::getAll() as $file_storage) {
            foreach ($file_storage->functions as $function_id => $function_storage) {
                $function_id_lc = strtolower($function_id);

                yield [
                    CodeUseGraph::functionLikeNode($function_id_lc),
                    CodeUseGraph::functionLikeReturnNode($function_id_lc),
                ] => [$function_storage];
            }
        }
    }

    /**
     * Every type of the declaration that the code using the member sees
     *
     * @return array<TypeNode>
     * @psalm-capabilities read-props
     */
    private static function getDeclaredTypes(
        FunctionLikeStorage|PropertyStorage|ClassConstantStorage|Union $declaration,
    ): array {
        if ($declaration instanceof Union) {
            return [$declaration];
        }

        if ($declaration instanceof PropertyStorage) {
            return array_filter([$declaration->type, $declaration->signature_type]);
        }

        if ($declaration instanceof ClassConstantStorage) {
            return array_filter([$declaration->type, $declaration->signature_type, $declaration->inferred_type]);
        }

        $types = [
            $declaration->return_type,
            $declaration->signature_return_type,
            $declaration instanceof MethodStorage ? $declaration->self_out_type : null,
            ...$declaration->params,
            ...array_values($declaration->template_defaults),
        ];

        foreach ($declaration->template_types ?? [] as $template_types) {
            $types = [...$types, ...array_values($template_types)];
        }

        foreach ([
            ...$declaration->assertions,
            ...$declaration->if_true_assertions,
            ...$declaration->if_false_assertions,
        ] as $possibilities) {
            foreach ($possibilities->rule as $assertion) {
                $types[] = $assertion->getAtomicType();
            }
        }

        foreach ($declaration->overloads as $overload) {
            $types = [...$types, ...self::getDeclaredTypes($overload)];
        }

        return array_filter($types);
    }

    /**
     * The files of the code of the nodes
     *
     * @param array<string, mixed> $nodes node id => anything
     * @return array<string, string>
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-refs
     */
    public function getFilesOfNodes(Codebase $codebase, array $nodes): array
    {
        $files = [];

        foreach ($nodes as $node_id => $_) {
            $files += $this->getNodeFiles($codebase, $node_id);
        }

        return $files;
    }

    /**
     * The file the code of a node is in and the file of its class-like: the code of a trait method is in the file of
     * the trait, but runs when the class using the trait is analyzed
     *
     * @return array<string, string>
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-refs
     */
    private function getNodeFiles(Codebase $codebase, string $node_id): array
    {
        $files = [];
        $node_file = $this->code_use_graph->getNodeFile($node_id);

        if ($node_file !== null) {
            $files[$node_file] = $node_file;
        }

        $owner_class = CodeUseGraph::getOwnerClass($node_id);

        if ($owner_class === null) {
            return $files;
        }

        try {
            $class_file = $codebase->scanner->getClassLikeFilePath($owner_class);
        } catch (UnexpectedValueException) {
            $class_file = self::$classlike_files[$owner_class] ?? null;
        }

        if ($class_file !== null) {
            $files[$class_file] = $class_file;
        }

        return $files;
    }

    /**
     * @psalm-capabilities read-globals|write-globals
     */
    public function addFileInheritanceToClass(string $source_file, string $fq_class_name_lc): void
    {
        self::$files_inheriting_classes[$fq_class_name_lc][$source_file] = true;
    }

    /**
     * @psalm-capabilities read-globals|write-globals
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
     * @param array<string, array<string, string>> $node_files the files of the nodes met so far: a node references
     *     the class-likes of many files
     * @return array<string, string>
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-refs
     */
    private function calculateFilesReferencingFile(Codebase $codebase, string $file, array &$node_files): array
    {
        $referencing_files = [];

        foreach (ClassLikeAnalyzer::getClassesForFile($codebase, $file) as $fq_class_name_lc => $_) {
            foreach ($this->code_use_graph->getNodesReferencingClass(strtolower($fq_class_name_lc)) as $node_id => $_) {
                $referencing_files += $node_files[$node_id] ??= $this->getNodeFiles($codebase, $node_id);
            }
        }

        unset($referencing_files[$file]);

        return $referencing_files;
    }

    /**
     * @return array<string, list<string>> code use graph node of a class member => the files referencing it
     * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-refs
     */
    public function getFilesReferencingMembers(Codebase $codebase): array
    {
        $members = [];

        foreach ($this->code_use_graph->getReferencesToMembers() as $member_node => $sources) {
            $members[$member_node] = array_values($this->getFilesOfNodes($codebase, $sources));
        }

        return $members;
    }

    /**
     * @return array<string, true>
     * @psalm-capabilities read-props|write-props|read-globals
     */
    private static function calculateFilesInheritingFile(Codebase $codebase, string $file): array
    {
        try {
            $file_storage = $codebase->file_storage_provider->get($file);
        } catch (InvalidArgumentException) {
            return [];
        }

        $file_classes = $file_storage->classlikes_in_file;

        // a class extending or using the name a class_alias() of the file gives inherits from the file too, whether
        // it is known by that name or by the name of the aliased class
        foreach ($file_storage->classlike_aliases as $alias_name => $fq_classlike_name) {
            $file_classes[strtolower($alias_name)] = $alias_name;
            $file_classes[strtolower($fq_classlike_name)] = $fq_classlike_name;
        }

        $inheriting_files = [];

        foreach ($file_classes as $file_class_lc => $_) {
            $inheriting_files += self::$files_inheriting_classes[$file_class_lc] ?? [];
        }

        return $inheriting_files;
    }

    public function removeDeletedFilesFromReferences(): void
    {
        $deleted_files = $this->getDeletedReferencedFiles();

        if ($deleted_files !== []) {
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
     * The files that the runs recording the references scanned, deleted files too
     *
     * @return list<string>
     * @psalm-capabilities read-globals
     */
    public function getFiles(): array
    {
        return array_keys(self::$file_references);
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
     * Records that a run took the contents of a file with this hash into account without scanning the file: a diff
     * run analyses again the files that depend on a changed file, and scans it only if one of them still uses it
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public function setScannedFileHash(string $file, string $hash): void
    {
        if (isset(self::$file_references[$file])) {
            self::$file_references[$file]['h'] = $hash;
        }
    }

    /**
     * Forgets the references made by a file deleted, or created again, while a server runs.
     */
    public function forgetReferencesFromFile(string $file): void
    {
        $this->code_use_graph->removeReferencesFromFile($file);

        if (self::$deleted_files !== null) {
            self::$deleted_files = array_diff(self::$deleted_files, [$file]);
        }
    }

    /**
     * Whether the run recording the references scanned the file as a stub
     *
     * @psalm-capabilities read-globals
     */
    public function isStubFile(string $file): bool
    {
        return isset(self::$file_references[$file]['s']);
    }

    /**
     * Forgets every analysed method, and looks for the deleted files again. The references stay: they tell which code
     * a later change affects.
     *
     * @psalm-capabilities write-globals
     */
    public function forgetAnalysis(): void
    {
        self::$analyzed_methods = [];
        self::$deleted_files = null;
    }

    /**
     * Forgets the analysed methods of files whose classes inherit other members than when they were analysed.
     *
     * @param array<string> $files
     */
    public function forgetAnalysisOfFiles(array $files): void
    {
        foreach ($files as $file) {
            unset(self::$analyzed_methods[$file]);
        }
    }

    /**
     * Forgets the analysis of the methods and functions among the nodes of the code use graph.
     *
     * @param array<string, true> $nodes
     */
    public function forgetAnalysisOfNodes(array $nodes): void
    {
        if ($nodes === []) {
            return;
        }

        foreach (self::$analyzed_methods as $file => $methods) {
            foreach ($methods as $trait_safe_method_id => $_) {
                $method_id = strtolower(explode('&', $trait_safe_method_id)[0]);

                if (isset($nodes[CodeUseGraph::functionLikeNode($method_id)])) {
                    unset(self::$analyzed_methods[$file][$trait_safe_method_id]);
                }
            }
        }
    }

    /**
     * @return array<int, string>
     * @psalm-capabilities read-globals
     */
    public function getFilesReferencingFile(string $file): array
    {
        return self::$file_references[$file]['a'] ?? [];
    }

    /**
     * @return array<int, string>
     * @psalm-capabilities read-globals
     */
    public function getFilesInheritingFromFile(string $file): array
    {
        return self::$file_references[$file]['i'] ?? [];
    }

    /**
     * @return array<string, array<string, bool>>
     * @psalm-capabilities read-globals
     */
    public function getAllMethodDependencies(): array
    {
        return self::$method_dependencies;
    }

    /**
     * @return array<string, array<int, array<string, string>>>
     * @psalm-capabilities read-globals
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

            // nothing is kept unless every item is there, so that a missing one doesn't leave the others half loaded
            $file_references = $this->cache->getCachedFileReferences();
            $method_dependencies = $this->cache->getCachedMethodDependencies();
            $analyzed_methods = $this->cache->getAnalyzedMethodCache();
            $issues = $this->cache->getCachedIssues();
            $method_param_uses = $this->cache->getCachedMethodParamUses();
            $mixed_counts = $this->cache->getTypeCoverage();
            $classlike_files = $this->cache->getCachedClassLikeFiles();
            $classlike_aliases = $this->cache->getCachedClassLikeAliases();

            if ($file_references === null
                || $method_dependencies === null
                || $analyzed_methods === false
                || $issues === null
                || $method_param_uses === null
                || $mixed_counts === false
                || $classlike_files === null
                || $classlike_aliases === null
            ) {
                return false;
            }

            self::$file_references = $file_references;
            self::$method_dependencies = $method_dependencies;
            self::$analyzed_methods = $analyzed_methods;
            self::$issues = $issues;
            self::$method_param_uses = $method_param_uses;

            // the counts of a file deleted or renamed since the cache was written are never replaced
            self::$mixed_counts = array_filter(
                $mixed_counts,
                $this->isFile(...),
                ARRAY_FILTER_USE_KEY,
            );

            self::$classlike_files = $classlike_files;
            /** @var array<string, array<lowercase-string, lowercase-string>> $classlike_aliases */
            self::$classlike_aliases = $classlike_aliases;

            $this->code_use_graph->loadCacheData($code_use_graph_data);

            self::$file_maps = $this->cache->getFileMapCache() ?: [];

            return true;
        }

        return false;
    }

    /**
     * Forgets what loadReferenceCache() loaded, for a run that reuses nothing of the previous one
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-globals|write-refs
     */
    public function unloadReferenceCache(): void
    {
        self::clearCache();
        $this->code_use_graph->clear();
    }

    /**
     * Records the files inheriting from each of the files, which updateReferenceCache() does for the files it visits
     * after an analysis: a language server needs them to scan the files inheriting from a file again before its
     * first analysis
     *
     * @param array<string, mixed> $files
     */
    public function updateInheritingFiles(Codebase $codebase, array $files): void
    {
        foreach ($files as $file => $_) {
            self::$file_references[$file]['a'] ??= [];
            self::$file_references[$file]['i'] = array_keys(
                array_fill_keys(self::$file_references[$file]['i'] ?? [], true)
                    + self::calculateFilesInheritingFile($codebase, $file),
            );
        }
    }

    /**
     * @param  array<string, string|bool>  $visited_files
     */
    public function updateReferenceCache(Codebase $codebase, array $visited_files): void
    {
        // the references of a file are derived from the edges
        if ($this->code_use_graph->record_edges) {
            $node_files = [];

            foreach ($visited_files as $file => $_) {
                self::$file_references[$file] = [
                    'a' => array_keys(
                        array_fill_keys(self::$file_references[$file]['a'] ?? [], true)
                            + $this->calculateFilesReferencingFile($codebase, $file, $node_files),
                    ),
                    'i' => array_keys(
                        array_fill_keys(self::$file_references[$file]['i'] ?? [], true)
                            + self::calculateFilesInheritingFile($codebase, $file),
                    ),
                ];

                $hash = $codebase->scanner->getScannedFileHash($file);

                if ($hash !== null) {
                    self::$file_references[$file]['h'] = $hash;
                }

                if ($codebase->scanner->isStubFile($file)) {
                    self::$file_references[$file]['s'] = true;
                }
            }
        }

        // The language server reads these from memory, and its cache directory is removed when the next one starts
        if ($this->cache && !$codebase->server_mode) {
            $this->cache->setCachedFileReferences(self::$file_references);
            $this->cache->setCachedMethodDependencies(self::$method_dependencies);
            $this->cache->setCachedMethodParamUses(self::$method_param_uses);
            $this->cache->setCachedIssues(self::$issues);
            $this->cache->setCachedClassLikeFiles(self::$classlike_files);
            $this->cache->setCachedClassLikeAliases(self::$classlike_aliases);
            $this->cache->setCachedCodeUseGraph($this->code_use_graph->getCacheData());
            $this->cache->setFileMapCache(self::$file_maps);
            $this->cache->setTypeCoverage(self::$mixed_counts);
            $this->cache->setAnalyzedMethodCache(self::$analyzed_methods);
        }
    }

    /**
     * @psalm-capabilities read-globals|write-globals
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
     * @psalm-capabilities read-globals
     */
    public function isMethodParamUsed(string $method_id, int $offset): bool
    {
        return (self::$method_param_uses[$method_id][$offset] ?? []) !== [];
    }

    /**
     * @param array<string, array<string,bool>> $references
     * @psalm-capabilities read-globals|write-globals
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
     * @psalm-capabilities read-globals|write-globals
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
     * @psalm-capabilities write-globals
     */
    public function setMethodDependencies(array $references): void
    {
        self::$method_dependencies = $references;
    }

    /**
     * @param array<string, array<int, array<string, string>>> $references
     * @psalm-capabilities write-globals
     */
    public function setMethodParamUses(array $references): void
    {
        self::$method_param_uses = $references;
    }

    /**
     * @return array<string, array<int, IssueData>>
     * @psalm-capabilities read-globals
     */
    public function getExistingIssues(): array
    {
        return self::$issues;
    }

    /**
     * @param array<string, array<int, IssueData>> $issues
     * @psalm-capabilities write-globals
     */
    public function setExistingIssues(array $issues): void
    {
        self::$issues = $issues;
    }

    /**
     * @psalm-capabilities read-globals|write-globals
     */
    public function clearExistingIssuesForFile(string $file_path): void
    {
        unset(self::$issues[$file_path]);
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
     * @psalm-capabilities write-globals
     */
    public function setAnalyzedMethods(array $analyzed_methods): void
    {
        self::$analyzed_methods = $analyzed_methods;
    }

    /**
     * @param array<string, FileMapType> $file_maps
     * @psalm-capabilities write-globals
     */
    public function setFileMaps(array $file_maps): void
    {
        self::$file_maps = $file_maps;
    }

    /**
     * @return array<string, array{int, int}>
     * @psalm-capabilities read-globals
     */
    public function getTypeCoverage(): array
    {
        return self::$mixed_counts;
    }

    /**
     * @param array<string, array{int, int}> $mixed_counts
     * @psalm-capabilities read-globals|write-globals
     */
    public function setTypeCoverage(array $mixed_counts): void
    {
        self::$mixed_counts = [...self::$mixed_counts, ...$mixed_counts];
    }

    /**
     * @psalm-capabilities read-globals|write-globals
     */
    public function clearTypeCoverageForFile(string $file_path): void
    {
        unset(self::$mixed_counts[$file_path]);
    }

    /**
     * @return array<string, array<string, int>>
     * @psalm-capabilities read-globals
     */
    public function getAnalyzedMethods(): array
    {
        return self::$analyzed_methods;
    }

    /**
     * @return array<string, FileMapType>
     * @psalm-capabilities read-globals
     */
    public function getFileMaps(): array
    {
        return self::$file_maps;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$files_inheriting_classes = [];
        self::$deleted_files = null;
        self::$file_references = [];
        self::$method_dependencies = [];
        self::$analyzed_methods = [];
        self::$issues = [];
        self::$file_maps = [];
        self::$method_param_uses = [];
        self::$classlike_files = [];
        self::$classlike_aliases = [];
        self::$mixed_counts = [];
    }
}
