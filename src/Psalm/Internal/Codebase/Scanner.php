<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Crash\CrashContext;
use Psalm\Internal\Deadline;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\Fork\InitScannerTask;
use Psalm\Internal\Fork\Pool;
use Psalm\Internal\Fork\ScannerTask;
use Psalm\Internal\Fork\ShutdownScannerTask;
use Psalm\Internal\Perf;
use Psalm\Internal\Preloader;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\IssueBuffer;
use Psalm\Progress\Phase;
use Psalm\Progress\Progress;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Type;
use Psalm\Type\Union;
use ReflectionClass;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

use function Amp\Future\await;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_push;
use function ceil;
use function class_exists;
use function count;
use function defined;
use function enum_exists;
use function error_reporting;
use function explode;
use function file_exists;
use function get_included_files;
use function hash;
use function in_array;
use function interface_exists;
use function is_numeric;
use function ksort;
use function ltrim;
use function min;
use function realpath;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trait_exists;

use const DIRECTORY_SEPARATOR;
use const PHP_EOL;
use const SORT_STRING;

/**
 * @psalm-type  ThreadData = array{
 *     array<string, string>,
 *     array<string, string>,
 *     array<string, string>,
 *     array<string, bool>,
 *     array<string, bool>,
 *     array<string, string>,
 *     array<string, bool>,
 *     array<string, bool>,
 *     array<string, bool>,
 *     array<string, string>,
 *     array<string, true>
 * }
 *
 * @psalm-type  PoolData = array{
 *     classlikes_data: ClassLikesThreadData,
 *     scanner_data: ThreadData,
 *     issues:array<string, list<IssueData>>,
 *     issue_handlers: array{type: string, index: int, count: int}[],
 *     accepted_issue_files: array<string, true>,
 *     changed_members:array<string, array<string, bool>>,
 *     unchanged_signature_members:array<string, array<string, bool>>,
 *     diff_map:array<string, array<int, array{int, int, int, int}>>,
 *     deletion_ranges:array<string, array<int, array{int, int}>>,
 *     errors:array<string, bool>,
 *     classlike_storage:array<string, ClassLikeStorage>,
 *     duplicate_classlikes: array<string, array<string, array{string, CodeLocation}>>,
 *     file_storage:array<lowercase-string, FileStorage>,
 *     taint_data: ?TaintFlowGraph,
 *     global_constants: array<string, Union>,
 *     unresolved_global_constants: array<string, UnresolvedConstantComponent>,
 *     deprecated_global_constants: array<string, true>,
 *     global_functions: array<lowercase-string, FunctionStorage>,
 *     perf?: WorkerPerf,
 * }
 */

/**
 * @internal
 *
 * Contains methods that aid in the scanning of Psalm's codebase
 * @psalm-import-type ClassLikesThreadData from ClassLikes
 * @psalm-import-type WorkerPerf from Perf\Collector
 */
final class Scanner
{
    /** A round of at most this many files is scanned in this process */
    private const MAX_FILES_WITHOUT_FORKING = 512;

    /**
     * @var array<string, string>
     */
    private array $classlike_files = [];

    /**
     * @var array<string, bool>
     */
    private array $deep_scanned_classlike_files = [];

    /**
     * The stub files => whether the stub comes with Psalm
     *
     * @var array<string, bool>
     */
    private array $stub_files = [];

    /**
     * The files asked for so far => whether they are files of a library
     *
     * @var array<string, bool>
     */
    private array $library_files = [];

    /**
     * @var array<string, string>
     */
    private array $files_to_scan = [];

    /**
     * Each casing of a class-like name is looked up: Composer's class map and PSR-4 paths are case-sensitive
     *
     * @var array<string, string>
     */
    private array $classes_to_scan = [];

    /**
     * The casings of class-like names no file was found for
     *
     * @var array<string, true>
     */
    private array $class_names_not_found = [];

    /**
     * @var array<string, bool>
     */
    private array $classes_to_deep_scan = [];

    /**
     * @var array<string, string>
     */
    private array $files_to_deep_scan = [];

    /**
     * @var array<string, bool>
     */
    private array $scanned_files = [];

    /**
     * The xxh128 hash of the contents of each scanned file, as scanned
     *
     * @var array<string, string>
     */
    private array $scanned_file_hashes = [];

    /**
     * The files that were queued for the scan and gone when their turn came
     *
     * @var array<string, true>
     */
    private array $vanished_files = [];

    /**
     * The files that are scanned again whatever the cache has for their contents
     *
     * @var array<string, true>
     */
    private array $files_to_scan_afresh = [];

    /** Whether the contents of the current file alone tell what its storage has so far */
    private bool $is_current_file_cacheable = true;

    /**
     * The global constants the current file defined so far, with the types they were registered with
     *
     * @var array<string, Union>
     */
    private array $own_constants = [];

    /** The file whose class-like the plugins get now */
    private ?FileStorage $file_visited_by_plugins = null;

    /**
     * The deep-scanned files whose classes queueFilesOfInheritedMethods() went through => true
     *
     * @var array<string, true>
     */
    private array $inherited_method_files_checked = [];

    /**
     * @var array<string, bool>
     */
    private array $store_scan_failure = [];

    /**
     * @var array<string, bool>
     */
    private array $reflected_classlikes_lc = [];

    private bool $is_forked = false;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly Config $config,
        private readonly FileStorageProvider $file_storage_provider,
        private readonly FileProvider $file_provider,
        private readonly Reflection $reflection,
        private readonly FileReferenceProvider $file_reference_provider,
        private readonly Progress $progress,
    ) {
    }

    public function registerReflectedClassLikeStorage(string $fq_classlike_name): void
    {
        $fq_classlike_name = ltrim($fq_classlike_name, '\\');
        $fq_classlike_name_lc = strtolower($fq_classlike_name);

        if ($this->codebase->classlike_storage_provider->has($fq_classlike_name)
            || !$this->codebase->classlikes->doesClassLikeExist($fq_classlike_name_lc)
        ) {
            return;
        }

        // trait_exists() without autoloading asserts an equality, which a negation can't express: the narrowing must
        // come from the positive condition
        if (class_exists($fq_classlike_name, false)
            || interface_exists($fq_classlike_name, false)
            || enum_exists($fq_classlike_name, false)
            || trait_exists($fq_classlike_name, false)
        ) {
            $reflected_class = new ReflectionClass($fq_classlike_name);

            // Only built-in classlikes; a user-defined one loaded in Psalm's own process may differ from the analyzed
            // code
            if ($reflected_class->isInternal()) {
                $this->reflection->registerClass($reflected_class);
                $this->reflected_classlikes_lc[$fq_classlike_name_lc] = true;
            }
        }
    }

    /**
     * @param array<string, string> $files_to_scan
     * @psalm-external-mutation-free
     */
    public function addFilesToShallowScan(array $files_to_scan): void
    {
        $this->files_to_scan += $files_to_scan;
    }

    /**
     * @param array<string, string> $files_to_scan
     * @psalm-external-mutation-free
     */
    public function addFilesToDeepScan(array $files_to_scan): void
    {
        $this->files_to_scan += $files_to_scan;
        $this->files_to_deep_scan += $files_to_scan;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addFileToShallowScan(string $file_path): void
    {
        $this->files_to_scan[$file_path] = $file_path;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addFileToDeepScan(string $file_path): void
    {
        $this->files_to_scan[$file_path] = $file_path;
        $this->files_to_deep_scan[$file_path] = $file_path;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addStubFileToDeepScan(string $file_path, bool $is_bundled = false): void
    {
        $this->stub_files[strtolower($file_path)] = $is_bundled;
        $this->addFileToDeepScan($file_path);
    }

    /**
     * @psalm-mutation-free
     */
    public function isStubFile(string $file_path): bool
    {
        return isset($this->stub_files[strtolower($file_path)]);
    }

    public function isLibraryFile(string $file_path): bool
    {
        return $this->library_files[$file_path] ??= $this->config->isLibraryFile($file_path);
    }

    /**
     * Whether the file is a stub that comes with Psalm, rather than one of the config or of a plugin
     *
     * @psalm-mutation-free
     */
    public function isBundledStubFile(string $file_path): bool
    {
        return $this->stub_files[strtolower($file_path)] ?? false;
    }

    /**
     * @param bool $scan_afresh ignore the cached storage on the next scan: an `extends` in it may have resolved a
     *                          class_alias() that is gone
     * @psalm-external-mutation-free
     */
    public function removeFile(string $file_path, bool $scan_afresh = false): void
    {
        unset($this->scanned_files[$file_path], $this->scanned_file_hashes[$file_path]);

        if ($scan_afresh) {
            $this->files_to_scan_afresh[$file_path] = true;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function removeClassLike(string $fq_classlike_name_lc): void
    {
        unset(
            $this->classlike_files[$fq_classlike_name_lc],
            $this->deep_scanned_classlike_files[$fq_classlike_name_lc],
        );
    }

    /**
     * @psalm-external-mutation-free
     */
    public function setClassLikeFilePath(string $fq_classlike_name_lc, string $file_path): void
    {
        $this->classlike_files[$fq_classlike_name_lc] = $file_path;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasClassLikeFilePath(string $fq_classlike_name_lc): bool
    {
        return isset($this->classlike_files[$fq_classlike_name_lc]);
    }

    /**
     * @psalm-mutation-free
     */
    public function getClassLikeFilePath(string $fq_classlike_name_lc): string
    {
        if (!isset($this->classlike_files[$fq_classlike_name_lc])) {
            throw new UnexpectedValueException('Could not find file for ' . $fq_classlike_name_lc);
        }

        return $this->classlike_files[$fq_classlike_name_lc];
    }

    /**
     * The classes a plugin queues for the file are kept in its storage, as the plugin is not called for a file that
     * comes from the cache
     *
     * @psalm-external-mutation-free
     */
    public function setFileVisitedByPlugins(?FileStorage $file_storage): void
    {
        $this->file_visited_by_plugins = $file_storage;
    }

    /**
     * @param  array<string, mixed> $phantom_classes
     */
    public function queueClassLikeForScanning(
        string $fq_classlike_name,
        bool $analyze_too = false,
        bool $store_failure = true,
        array $phantom_classes = [],
    ): void {
        if (str_starts_with($fq_classlike_name, '\\')) {
            $fq_classlike_name = substr($fq_classlike_name, 1);
        }

        // the code may give an empty name, or one no class can have and an array key turns into an int:
        // is_a($value, '123')
        if ($fq_classlike_name === '' || is_numeric($fq_classlike_name)) {
            return;
        }

        $fq_classlike_name_lc = strtolower($fq_classlike_name);

        if ($fq_classlike_name_lc === 'static') {
            return;
        }

        // avoid checking classes that we know will just end in failure
        if ($fq_classlike_name_lc === 'null' || str_ends_with($fq_classlike_name_lc, '\null')) {
            return;
        }

        if ($this->file_visited_by_plugins !== null) {
            $this->file_visited_by_plugins->classlikes_queued_by_plugins[$fq_classlike_name] = [
                'analyze_too' => $analyze_too,
                'store_failure' => $store_failure,
            ];
        }

        if (!isset($this->classlike_files[$fq_classlike_name_lc])
            || ($analyze_too && !isset($this->deep_scanned_classlike_files[$fq_classlike_name_lc]))
        ) {
            $is_queued = isset($this->classes_to_scan[$fq_classlike_name]);
            $this->classes_to_scan[$fq_classlike_name] = $fq_classlike_name;

            if ($analyze_too) {
                $this->classes_to_deep_scan[$fq_classlike_name_lc] = true;
            }

            $this->store_scan_failure[$fq_classlike_name] = $store_failure;

            if (!$is_queued && PropertyMap::inPropertyMap($fq_classlike_name_lc)) {
                $public_mapped_properties = PropertyMap::getPropertyMap()[$fq_classlike_name_lc];

                foreach ($public_mapped_properties as $public_mapped_property) {
                    $property_type = Type::parseString($public_mapped_property);
                    /** @psalm-suppress UnusedMethodCall */
                    $property_type->queueClassLikesForScanning(
                        $this->codebase,
                        null,
                        $phantom_classes + [$fq_classlike_name_lc => true],
                    );
                }
            }
        }
    }

    /**
     * Takes the files and classes queued for scanning out of the queue, to put them back with restoreQueue()
     *
     * @return array{array<string, string>, array<string, string>, array<string, bool>}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function takeQueue(): array
    {
        $queue = [$this->files_to_scan, $this->classes_to_scan, $this->classes_to_deep_scan];

        $this->files_to_scan = [];
        $this->classes_to_scan = [];
        $this->classes_to_deep_scan = [];

        return $queue;
    }

    /**
     * @param array{array<string, string>, array<string, string>, array<string, bool>} $queue
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function restoreQueue(array $queue): void
    {
        [$files_to_scan, $classes_to_scan, $classes_to_deep_scan] = $queue;

        $this->files_to_scan += $files_to_scan;
        $this->classes_to_scan += $classes_to_scan;
        $this->classes_to_deep_scan += $classes_to_deep_scan;
    }

    public function scanFiles(ClassLikes $classlikes, int $pool_size = 1): bool
    {
        $has_changes = false;
        while (($this->files_to_scan || $this->classes_to_scan) && !Deadline::hasStopped()) {
            if ($this->files_to_scan) {
                if ($this->scanFilePaths($pool_size)) {
                    $has_changes = true;
                }
            } else {
                $this->convertClassesToFilePaths($classlikes);
            }
        }

        return $has_changes;
    }

    /**
     * Queues for a deep scan the files declaring the methods the classes named by deep-scanned files inherit,
     * and returns whether it queued any. A taint analysis analyzes the body of an inherited method again for
     * the class of the object (see InheritedMethodTaints), which needs the classes that body names: a full run
     * deep-scans every project file anyway, but a partial run only those it analyzes (and their dependencies).
     *
     * Only a project file declaring a method some such class inherits (not static, not abstract, not
     * overridden on the way) is queued, and only once.
     */
    public function queueFilesOfInheritedMethods(): bool
    {
        $classlike_storage_provider = $this->codebase->classlike_storage_provider;
        $queued = false;
        // walking a class again can only find files already queued
        $walked_classes = [];

        foreach ($this->scanned_files as $file_path => $deep) {
            if (!$deep || isset($this->inherited_method_files_checked[$file_path])) {
                continue;
            }

            $this->inherited_method_files_checked[$file_path] = true;

            if (!$this->file_storage_provider->has($file_path)) {
                continue;
            }

            $file_storage = $this->file_storage_provider->get($file_path);

            foreach ($file_storage->referenced_classlikes + $file_storage->classlikes_in_file as $class_lc => $_) {
                if (isset($walked_classes[$class_lc]) || !$classlike_storage_provider->has($class_lc)) {
                    continue;
                }

                $walked_classes[$class_lc] = true;

                $class_storage = $classlike_storage_provider->get($class_lc);

                if ($class_storage->is_trait || $class_storage->is_interface) {
                    continue;
                }

                // the methods declared on the way from the class up, which it doesn't inherit from further up
                $declared = $class_storage->methods + $class_storage->trait_alias_map;
                $visited = [$class_lc => true];

                while ($class_storage->parent_class !== null) {
                    $parent_lc = strtolower($class_storage->parent_class);

                    if (isset($visited[$parent_lc]) || !$classlike_storage_provider->has($parent_lc)) {
                        break;
                    }

                    $visited[$parent_lc] = true;
                    $class_storage = $classlike_storage_provider->get($parent_lc);
                    $parent_file = $class_storage->location?->file_path;

                    foreach ($class_storage->methods as $method_name_lc => $method_storage) {
                        if (!isset($declared[$method_name_lc])
                            && !$method_storage->is_static
                            && !$method_storage->abstract
                        ) {
                            $queued = $this->queueInheritedMethodFile($parent_file, $class_storage->user_defined)
                                || $queued;

                            break;
                        }
                    }

                    $trait_declared = [];
                    $visited_traits = [];
                    $trait_stack = array_keys($class_storage->used_traits);
                    // the methods inherited under an alias, whatever overrides the name they have in their trait
                    $inherited_as_alias = array_flip(array_diff_key($class_storage->trait_alias_map, $declared));

                    while ($trait_stack !== []) {
                        $trait_lc = array_pop($trait_stack);

                        if (isset($visited_traits[$trait_lc]) || !$classlike_storage_provider->has($trait_lc)) {
                            continue;
                        }

                        $visited_traits[$trait_lc] = true;
                        $trait_storage = $classlike_storage_provider->get($trait_lc);

                        $inherited_as_alias += array_flip(array_diff_key($trait_storage->trait_alias_map, $declared));

                        foreach ($trait_storage->methods as $method_name_lc => $method_storage) {
                            if ($method_storage->is_static || $method_storage->abstract) {
                                continue;
                            }

                            if (!isset($declared[$method_name_lc]) || isset($inherited_as_alias[$method_name_lc])) {
                                $queued = $this->queueInheritedMethodFile($parent_file, $class_storage->user_defined)
                                    || $queued;
                                $queued = $this->queueInheritedMethodFile(
                                    $trait_storage->location?->file_path,
                                    $trait_storage->user_defined,
                                ) || $queued;

                                break;
                            }
                        }

                        $trait_declared += $trait_storage->methods + $trait_storage->trait_alias_map;

                        array_push($trait_stack, ...array_keys($trait_storage->used_traits));
                    }

                    $declared += $class_storage->methods + $class_storage->trait_alias_map + $trait_declared;
                }
            }
        }

        return $queued;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function queueInheritedMethodFile(?string $file, bool $user_defined): bool
    {
        if ($file !== null
            && $user_defined
            && !($this->scanned_files[$file] ?? false)
            && !isset($this->files_to_deep_scan[$file])
            && $this->config->isInProjectDirs($file)
        ) {
            $this->addFileToDeepScan($file);

            return true;
        }

        return false;
    }

    private function shouldScan(string $file_path): bool
    {
        return (!isset($this->scanned_files[$file_path])
                || (isset($this->files_to_deep_scan[$file_path]) && !$this->scanned_files[$file_path]))
            && $this->file_provider->fileExists($file_path)
            && !$this->file_provider->isDirectory($file_path);
    }

    /**
     * Scanning a file with a cached storage takes about a tenth of the time of one without, and less than sending
     * its storage back to the process that forked, so only the files without one are worth forking for.
     *
     * @param positive-int $max_pool_size
     * @param int<0, max> $file_count
     * @param int<0, max> $uncached_count the files among them without a cached storage
     * @psalm-pure
     */
    public static function getScanPoolSize(int $max_pool_size, int $file_count, int $uncached_count): int
    {
        if ($file_count <= self::MAX_FILES_WITHOUT_FORKING || $uncached_count * 8 <= $file_count - $uncached_count) {
            return 1;
        }

        return (int) ceil(min($max_pool_size, $uncached_count / 256));
    }

    /**
     * @param array<string, string> $file_paths
     * @param positive-int $max_pool_size
     * @return int<0, max> the files without a cached storage, counted until they are enough for a pool of
     *                     $max_pool_size: the pool size never shrinks as the count grows
     */
    private function countUncachedFiles(array $file_paths, int $max_pool_size): int
    {
        $file_count = count($file_paths);
        $uncached = 0;

        foreach ($file_paths as $file_path) {
            if (!$this->file_storage_provider->isCached($file_path, $this->file_provider)) {
                ++$uncached;

                if (self::getScanPoolSize($max_pool_size, $file_count, $uncached) === $max_pool_size) {
                    break;
                }
            }
        }

        return $uncached;
    }

    private function scanFilePaths(int $pool_size): bool
    {
        $files_to_scan = array_filter(
            $this->files_to_scan,
            $this->shouldScan(...),
        );

        $this->files_to_scan = [];

        if ($files_to_scan === []) {
            return false;
        }

        // Each scanning process takes its files in path order, so the declaration of a class it keeps is the
        // one in the smallest path; the pool's merge then picks the smallest path among the processes, unless
        // the class was already held before the pool.
        // Stub files keep the order they are registered in: a later stub refines an earlier one.
        if (!$this->codebase->register_stub_files) {
            ksort($files_to_scan, SORT_STRING);
        }

        $file_count = count($files_to_scan);
        $pool_size = !$this->is_forked && $pool_size > 1 && $file_count > self::MAX_FILES_WITHOUT_FORKING
            ? self::getScanPoolSize($pool_size, $file_count, $this->countUncachedFiles($files_to_scan, $pool_size))
            : 1;

        $this->progress->expand($file_count);
        if ($pool_size > 1) {
            $this->scanInPool($files_to_scan, $pool_size);
        } else {
            foreach ($files_to_scan as $file_path => $_) {
                // a worker scans what its file needs, and stops with the parent
                if (!$this->is_forked && Deadline::passed()) {
                    Deadline::stop(Phase::SCAN);

                    break;
                }

                $this->scanAPath($file_path);
                $this->progress->taskDone(0);
            }
        }

        $this->codebase->classlike_storage_provider->reportDuplicates();

        $this->file_reference_provider->addClassLikeFiles($this->classlike_files);

        $classlike_aliases = [];

        foreach ($files_to_scan as $file_path) {
            if ($this->file_storage_provider->has($file_path)) {
                $classlike_aliases[$file_path] = [];

                foreach ($this->file_storage_provider->get($file_path)->classlike_aliases as $alias => $target) {
                    $classlike_aliases[$file_path][strtolower($alias)] = strtolower($target);
                }
            }
        }

        $this->file_reference_provider->addClassLikeAliases($classlike_aliases);

        return true;
    }

    /**
     * @param non-empty-array<string, string> $files_to_scan
     * @param int<2, max> $pool_size
     */
    private function scanInPool(array $files_to_scan, int $pool_size): void
    {
        $this->progress->debug('Forking process for scanning' . PHP_EOL);

        // the workers forget these (InitScannerTask), so the merge has to keep them over a later declaration
        $earlier_classlike_storages = ClassLikeStorageProvider::getAll();
        $earlier_file_storages = FileStorageProvider::getAll();
        $earlier_new_file_storages = $this->file_storage_provider->getNew();

        // Run scanning one file at a time, splitting the set of
        // files up among a given number of child processes.
        $pool = new Pool(
            $pool_size,
            $this->config->long_scan_warning,
            $this->progress,
        );

        Perf\Collector::poolStart('scan', count($files_to_scan));
        Preloader::preload($this->progress);
        await($pool->runAll(new InitScannerTask));
        Perf\Collector::poolStep('init_us');
        $remaining = count($files_to_scan);
        $scanned = $pool->run(
            $files_to_scan,
            ScannerTask::class,
            function () use (&$remaining): void {
                $this->progress->taskDone(0);

                if (--$remaining === 0) {
                    Perf\Collector::poolStep('run_us');
                }
            },
            // Register custom taints a worker discovers in this (parent) process's single registry, so
            // every worker resolves a given taint name to the same bit.
            fn(string $taint_type): array => $this->codebase->registerTaintFromWorker($taint_type),
            new ShutdownScannerTask,
            // the results of a worker that has no files left, while the others still scan theirs
            function (array $pool_data) use ($earlier_classlike_storages): void {
                $this->mergeWorkerData($pool_data, $earlier_classlike_storages);
                Perf\Collector::mergeDone();
            },
        );

        if ($scanned < count($files_to_scan)) {
            Deadline::stop(Phase::SCAN);
        }

        $this->file_storage_provider->orderScanned(
            $earlier_file_storages,
            $earlier_new_file_storages,
            $files_to_scan,
        );
        Perf\Collector::mergeDone();

        unset($pool, $earlier_file_storages, $earlier_new_file_storages);
        Perf\Collector::poolEnd();
    }

    /**
     * @param PoolData $pool_data
     * @param array<string, ClassLikeStorage> $earlier_classlike_storages the storages held before the pool
     */
    private function mergeWorkerData(array $pool_data, array $earlier_classlike_storages): void
    {
        Perf\Collector::addWorkerData($pool_data['perf'] ?? null);

        IssueBuffer::addIssues($pool_data['issues']);
        IssueBuffer::addAcceptedIssueFiles($pool_data['accepted_issue_files']);

        if ($this->config->find_unused_issue_handler_suppression) {
            $this->config->combineIssueHandlerSuppressions($pool_data['issue_handlers']);
        }

        $this->codebase->statements_provider->addChangedMembers(
            $pool_data['changed_members'],
        );
        $this->codebase->statements_provider->addUnchangedSignatureMembers(
            $pool_data['unchanged_signature_members'],
        );
        $this->codebase->statements_provider->addDiffMap(
            $pool_data['diff_map'],
        );
        $this->codebase->statements_provider->addDeletionRanges(
            $pool_data['deletion_ranges'],
        );
        $this->codebase->statements_provider->addErrors($pool_data['errors']);

        if ($this->codebase->taint_flow_graph && $pool_data['taint_data']) {
            $this->codebase->taint_flow_graph->addGraph($pool_data['taint_data']);
        }

        $this->codebase->file_storage_provider->addMore(
            $pool_data['file_storage'],
            $this->codebase->functions,
        );
        $this->codebase->classlike_storage_provider->addMore(
            $pool_data['classlike_storage'],
            $earlier_classlike_storages,
            $this->codebase->analysis_php_version_id,
        );

        $this->codebase->classlike_storage_provider->addDuplicates($pool_data['duplicate_classlikes']);

        $this->codebase->classlikes->addThreadData($pool_data['classlikes_data']);

        $this->addThreadData($pool_data['scanner_data']);

        $this->codebase->addGlobalConstantTypes($pool_data['global_constants']);
        $this->codebase->addUnresolvedGlobalConstants($pool_data['unresolved_global_constants']);
        $this->codebase->addDeprecatedGlobalConstants($pool_data['deprecated_global_constants']);
        $this->codebase->functions->addGlobalFunctions($pool_data['global_functions']);
    }

    private function convertClassesToFilePaths(ClassLikes $classlikes): void
    {
        $classes_to_scan = $this->classes_to_scan;

        $this->classes_to_scan = [];

        foreach ($classes_to_scan as $fq_classlike_name) {
            $fq_classlike_name_lc = strtolower($fq_classlike_name);

            if (isset($this->reflected_classlikes_lc[$fq_classlike_name_lc])) {
                continue;
            }

            // a class-like missing under another casing may be found under this one
            if ($classlikes->isMissingClassLike($fq_classlike_name_lc)
                && isset($this->class_names_not_found[$fq_classlike_name])
            ) {
                continue;
            }

            if (!isset($this->classlike_files[$fq_classlike_name_lc])) {
                if ($classlikes->doesClassLikeExist($fq_classlike_name_lc)) {
                    if ($fq_classlike_name_lc === 'self') {
                        continue;
                    }

                    $this->progress->debug('Using reflection to get metadata for ' . $fq_classlike_name . "\n");

                    /** @psalm-suppress ArgumentTypeCoercion */
                    $reflected_class = new ReflectionClass($fq_classlike_name);
                    $this->reflection->registerClass($reflected_class);
                    $this->reflected_classlikes_lc[$fq_classlike_name_lc] = true;
                } elseif (($found_name_lc = $this->findFileOfClassLike($classlikes, $fq_classlike_name)) !== null) {
                    $this->queueFileOfClassLike($found_name_lc, $fq_classlike_name_lc);
                } elseif (($file_path = $this->getUnscannedProjectFileOfPreviousRun($fq_classlike_name_lc)) !== null) {
                    // a run scanning part of the project finds a class-like no autoloader finds in the file of the
                    // previous run, and looks for it again once that file is scanned
                    $this->files_to_scan[$file_path] = $file_path;
                    $this->classes_to_scan[$fq_classlike_name] = $fq_classlike_name;
                } elseif ($this->store_scan_failure[$fq_classlike_name]) {
                    $classlikes->registerMissingClassLike($fq_classlike_name_lc);
                    $this->class_names_not_found[$fq_classlike_name] = true;
                }
            } elseif (isset($this->classes_to_deep_scan[$fq_classlike_name_lc])
                && !isset($this->deep_scanned_classlike_files[$fq_classlike_name_lc])
            ) {
                $this->queueFileOfClassLike($fq_classlike_name_lc, $fq_classlike_name_lc);
            }
        }
    }

    /**
     * @param string $requested_name_lc the name the class-like was queued under, which may be an alias of it
     * @psalm-external-mutation-free
     */
    private function queueFileOfClassLike(string $fq_classlike_name_lc, string $requested_name_lc): void
    {
        $file_path = $this->classlike_files[$fq_classlike_name_lc];

        if (isset($this->classes_to_deep_scan[$requested_name_lc])) {
            unset($this->classes_to_deep_scan[$requested_name_lc]);
            $this->addFileToDeepScan($file_path);
            $this->deep_scanned_classlike_files[$fq_classlike_name_lc] = true;
        } else {
            $this->addFileToShallowScan($file_path);
        }
    }

    private function getUnscannedProjectFileOfPreviousRun(string $fq_classlike_name_lc): ?string
    {
        $file_path = $this->file_reference_provider->getClassLikeFile($fq_classlike_name_lc);

        if ($file_path === null
            || isset($this->scanned_files[$file_path])
            || !$this->config->isInProjectDirs($file_path)
            || !$this->file_provider->fileExists($file_path)
        ) {
            return null;
        }

        return $file_path;
    }

    private function scanFile(string $file_path, bool $will_analyze): void
    {
        $file_scanner = $this->getScannerForPath($file_path, $will_analyze);

        if (isset($this->scanned_files[$file_path])
            && (!$will_analyze || $this->scanned_files[$file_path])
        ) {
            throw new UnexpectedValueException('Should not be rescanning ' . $file_path);
        }

        if (!$this->file_provider->fileExists($file_path)) {
            // deleted since it was queued, as shouldScan() skips a file that doesn't exist; if it is back by the
            // analysis, Analyzer::analyzeFiles() reports it
            $this->vanished_files[$file_path] = true;

            return;
        }

        $file_contents = $this->file_provider->getContents($file_path);

        $from_cache = !isset($this->files_to_scan_afresh[$file_path])
            && $this->file_storage_provider->has($file_path, $file_contents);
        unset($this->files_to_scan_afresh[$file_path]);
        $this->is_current_file_cacheable = true;
        $this->own_constants = [];

        if (Perf\Collector::$enabled) {
            Perf\Collector::setScan($from_cache ? 'reused' : 'cold', strlen($file_contents));
        }

        if (!$from_cache) {
            $this->file_storage_provider->create($file_path);
        }

        $this->scanned_files[$file_path] = $will_analyze;
        $this->scanned_file_hashes[$file_path] = hash('xxh128', $file_contents);

        $file_storage = $this->file_storage_provider->get($file_path);
        $shallow_storage = null;

        if ($from_cache
            && $will_analyze
            && !$file_storage->deep_scan
            && !$this->codebase->register_stub_files
        ) {
            // the file was scanned shallowly, as the class-likes the autoload files name are: scan it into new
            // storages, which also replace the shallow ones in the cache (else it skips them, for the same contents)
            $shallow_storage = $file_storage;
            $from_cache = false;

            if (Perf\Collector::$enabled) {
                Perf\Collector::setScan('rescanned_deep', strlen($file_contents));
            }

            $this->file_storage_provider->cache?->forget($file_path);

            foreach ($shallow_storage->classlikes_in_file as $fq_classlike_name_lc => $_) {
                $this->codebase->classlike_storage_provider->cache?->forget($fq_classlike_name_lc, $file_path);
            }

            $file_storage = $this->file_storage_provider->create($file_path);
        } elseif ($from_cache && !$will_analyze && $file_storage->has_declarations_in_bodies) {
            // the storage has what the functions and methods of the file declare, which a shallow scan doesn't
            // visit: scan it shallowly, for every reader of the storage to see what a fresh scan gives, and keep the
            // storages of the deep scan in the cache
            $from_cache = false;
            $this->doNotCacheCurrentFile();

            if (Perf\Collector::$enabled) {
                Perf\Collector::setScan('rescanned_shallow', strlen($file_contents));
            }

            $file_storage = $this->file_storage_provider->create($file_path);
        }

        $file_scanner->scan(
            $this->codebase,
            $file_storage,
            $from_cache,
            $this->progress,
        );

        if ($shallow_storage !== null) {
            $this->codebase->functions->replaceGlobalFunctions($shallow_storage, $file_storage);
        }

        if ($from_cache && !$this->exhumeClassLikes($file_storage)) {
            // the cache has the storage of the file, but not that of a class-like it declares: scan again
            $from_cache = false;

            if (Perf\Collector::$enabled) {
                Perf\Collector::setScan('reused_then_rescanned', strlen($file_contents));
            }

            $this->file_storage_provider->cache?->forget($file_path);
            $file_storage = $this->file_storage_provider->create($file_path);

            $file_scanner->scan(
                $this->codebase,
                $file_storage,
                false,
                $this->progress,
            );
        }

        if ($from_cache) {
            $this->codebase->statements_provider->setUnchangedFile($file_path);
            $this->replayCachedScan($file_storage, $will_analyze);
        } elseif (!$file_storage->has_visitor_issues
            && $this->file_storage_provider->cache
            && $this->isCurrentFileCacheable()
        ) {
            $this->file_storage_provider->cache->writeToCache($file_storage, $file_contents);
        }
    }

    /**
     * Takes the storages of the class-likes a cached file declares from the cache too
     *
     * @return bool false if one is missing: those that were taken are removed
     */
    private function exhumeClassLikes(FileStorage $file_storage): bool
    {
        $file_path = $file_storage->file_path;
        $exhumed_classlike_names = [];

        foreach ($file_storage->classlikes_in_file as $fq_classlike_name) {
            $already_in_memory = $this->codebase->classlike_storage_provider->has($fq_classlike_name);

            if (!$this->codebase->tryExhumeClassLikeStorage($fq_classlike_name, $file_path)) {
                foreach ($exhumed_classlike_names as $exhumed_classlike_name) {
                    $this->codebase->classlike_storage_provider->remove($exhumed_classlike_name, $file_path);
                }

                return false;
            }

            if (!$already_in_memory) {
                $exhumed_classlike_names[] = $fq_classlike_name;
            }
        }

        return true;
    }

    /**
     * Does for a file taken from the cache what a fresh scan does beside filling the storages: queues what the file
     * needs, and registers what every file knows of it
     */
    private function replayCachedScan(FileStorage $file_storage, bool $will_analyze): void
    {
        // a shallow scan does not visit the functions
        $skipped = $will_analyze ? [] : $file_storage->references_of_bodies;

        foreach (array_diff_key($file_storage->required_file_paths, $skipped) as $required_file_path) {
            if ($will_analyze) {
                $this->addFileToDeepScan($required_file_path);
            } else {
                $this->addFileToShallowScan($required_file_path);
            }
        }

        foreach (array_diff_key($file_storage->required_classes, $skipped) as $fq_classlike_name) {
            $this->queueClassLikeForScanning($fq_classlike_name, $will_analyze, false);
        }

        foreach (array_diff_key($file_storage->required_interfaces, $skipped) as $fq_classlike_name) {
            $this->queueClassLikeForScanning($fq_classlike_name, false, false);
        }

        foreach (array_diff_key($file_storage->referenced_classlikes, $skipped) as $fq_classlike_name) {
            $this->queueClassLikeForScanning($fq_classlike_name, false, false);
        }

        foreach ($file_storage->classlikes_queued_by_plugins as $fq_classlike_name => $options) {
            $this->queueClassLikeForScanning(
                $fq_classlike_name,
                $options['analyze_too'],
                $options['store_failure'],
            );
        }

        if ($this->codebase->register_autoload_files
            || $this->codebase->all_functions_global
        ) {
            foreach ($file_storage->functions as $function_id => $function_storage) {
                // a closure has no name
                if ($function_storage->cased_name !== null) {
                    $this->codebase->functions->addGlobalFunctionOfCode(
                        $function_id,
                        $function_storage,
                        $file_storage->file_path,
                        $this->codebase,
                    );
                }
            }
        }

        $all_constants_global = $this->codebase->register_autoload_files
            || $this->codebase->all_constants_global;

        // a shallow scan does not visit the functions
        $constants = $all_constants_global && $will_analyze
            ? $file_storage->registered_constants
            : $file_storage->constants;
        foreach ($constants as $name => $type) {
            // like on a fresh scan (see ReflectorVisitor, ExpressionScanner): the constants of a namespace are
            // known in every file, and a declaration that doesn't tell its type doesn't replace the constant
            // defined in this process (native, or by the autoloader)
            if ((!$all_constants_global && !str_contains($name, '\\'))
                || ($type->isMixed() && defined($name))
            ) {
                continue;
            }

            $this->codebase->addGlobalConstantType($name, $type);

            if (isset($file_storage->deprecated_constants[$name])) {
                $this->codebase->addDeprecatedGlobalConstant($name);
            }

            if (isset($file_storage->unresolved_constants[$name])) {
                $this->codebase->addUnresolvedGlobalConstant($name, $file_storage->unresolved_constants[$name]);
            }
        }

        foreach ($file_storage->classlike_aliases as $aliased_name => $unaliased_name) {
            $this->codebase->classlikes->addClassAlias($unaliased_name, $aliased_name);
        }

        foreach ($file_storage->never_declared_classlikes as $fq_classlike_name_lc => $_) {
            $this->codebase->classlikes->addNeverDeclaredClassLike($fq_classlike_name_lc);
            $this->addRuntimeAliasOfNeverDeclaredClassLike(
                $file_storage->file_path,
                $this->codebase->classlike_storage_provider->has($fq_classlike_name_lc)
                    ? $this->codebase->classlike_storage_provider->get($fq_classlike_name_lc)->name
                    : $fq_classlike_name_lc,
            );
        }
    }

    /**
     * The storage of the current file has something that another file or this process tells: it is not cached, as the
     * key of the cache is the contents of the file
     *
     * @psalm-external-mutation-free
     */
    public function doNotCacheCurrentFile(): void
    {
        $this->is_current_file_cacheable = false;
    }

    /**
     * @psalm-mutation-free
     */
    public function isCurrentFileCacheable(): bool
    {
        return $this->is_current_file_cacheable;
    }

    /**
     * The type of a global constant the current file defined before
     *
     * @psalm-mutation-free
     */
    public function getOwnConstantType(string $name): ?Union
    {
        return $this->own_constants[$name] ?? null;
    }

    /**
     * The current file reads a global constant, which another file can define unless this one did before
     *
     * @param ?Union $type what it reads, null if that is only known after the scan
     * @psalm-external-mutation-free
     */
    public function addConstantRead(string $name, ?Union $type): void
    {
        $own_type = $this->getOwnConstantType($name);

        // this process may have the value of a constant whose type the scan can't tell
        if ($own_type === null || ($type !== null && ($type !== $own_type || $type->isMixed()))) {
            $this->is_current_file_cacheable = false;
        }
    }

    /**
     * Keeps the type of a constant for the scans that take the file from the cache
     *
     * @param Union $type of the definition
     * @param Union $registered_type also of the earlier definitions in the same scope
     */
    public function registerConstant(
        FileStorage $file_storage,
        string $name,
        Union $type,
        Union $registered_type,
    ): void {
        $earlier_type = $this->own_constants[$name] ?? null;

        // a definition whose type the scan can't tell counts only if this process does not have the constant
        if ($earlier_type !== null && $earlier_type->isMixed() !== $type->isMixed()) {
            $this->is_current_file_cacheable = false;
        }

        $this->own_constants[$name] = $registered_type;
        $file_storage->registered_constants[$name] = $registered_type;
    }

    private function getScannerForPath(string $file_path, bool $will_analyze): FileScanner
    {
        $path_parts = explode(DIRECTORY_SEPARATOR, $file_path);
        $file_name_parts = explode('.', array_pop($path_parts));
        $extension = count($file_name_parts) > 1 ? array_pop($file_name_parts) : '';

        $file_name = $this->config->shortenFileName($file_path);

        $filetype_scanners = $this->config->getFiletypeScanners();

        if (isset($filetype_scanners[$extension])) {
            return new $filetype_scanners[$extension]($file_path, $file_name, $will_analyze);
        }

        return new FileScanner($file_path, $file_name, $will_analyze);
    }

    /**
     * @return array<string, bool>
     */
    public function getScannedFiles(): array
    {
        return $this->scanned_files;
    }

    /**
     * @psalm-mutation-free
     */
    public function getScannedFileHash(string $file_path): ?string
    {
        return $this->scanned_file_hashes[$file_path] ?? null;
    }

    /**
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public function getMissingClassNames(): array
    {
        return array_keys($this->class_names_not_found);
    }

    /**
     * The files that were queued for the scan and gone when their turn came
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getVanishedFiles(): array
    {
        return $this->vanished_files;
    }

    /**
     * Whether a file differs from the one that was scanned: it was not scanned, or its contents are not the ones
     * that were, or can't be read now. Never throws, as it runs while a crash is being reported.
     */
    public function changedSinceScan(string $file_path): bool
    {
        $hash = $this->scanned_file_hashes[$file_path] ?? null;

        if ($hash === null) {
            return true;
        }

        try {
            return $hash !== $this->file_provider->getContentsHash($file_path);
        } catch (RuntimeException) {
            // a file that is gone, or a directory, makes getContentsHash() throw, and a warning raised by an
            // unreadable one is turned into an exception by ErrorHandler
            return true;
        }
    }

    /**
     * The class-like that the name is an alias of in this process, if the file that gave it the name has run
     */
    private static function getClassAliasedBy(string $file_path, string $name): ?string
    {
        if (!(class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false))
            || !in_array(self::getRealPath($file_path), get_included_files(), true)
        ) {
            return null;
        }

        $aliased_name = (new ReflectionClass($name))->getName();

        return strtolower($aliased_name) === strtolower($name) ? null : $aliased_name;
    }

    /**
     * A declaration under `if (false)` documents a name that the file may give with class_alias() in a way that a scan
     * can't follow: if the autoloader of the project has run the file, the class-like it gave the name to is that name
     */
    public function addRuntimeAliasOfNeverDeclaredClassLike(string $file_path, string $name): void
    {
        $this->addRuntimeAlias($file_path, $name, false);
    }

    /**
     * A file the autoloader of the project has run may give the name with class_alias() in a way that a scan can't
     * follow: the class-like it gave the name to in this process is that name. An alias that the scan read wins, as it
     * follows the analysed PHP version rather than the running one.
     */
    private function addRuntimeAlias(string $file_path, string $name, bool $deep_scan): void
    {
        if ($this->codebase->classlikes->isClassAlias($name)) {
            return;
        }

        $aliased_name = self::getClassAliasedBy($file_path, $name);

        if ($aliased_name !== null) {
            $this->codebase->classlikes->addClassAlias($aliased_name, $name);
            $this->queueClassLikeForScanning($aliased_name, $deep_scan);
        }
    }

    /**
     * Records the file of a class-like. The class-like exists only once the scan of the file declares it: the file
     * may not parse in the analysed PHP version.
     *
     * @return lowercase-string|null the name the file is recorded under: the real one for an alias the autoloader
     *     loaded. Null without a file.
     */
    private function findFileOfClassLike(ClassLikes $classlikes, string $fq_class_name): ?string
    {
        if ($fq_class_name === 'self') {
            return null;
        }

        $fq_class_name_lc = strtolower($fq_class_name);

        $composer_file_path = $this->config->getComposerFilePathForClassLike($fq_class_name);

        if ($composer_file_path && file_exists($composer_file_path)) {
            $this->progress->debug('Using composer to locate file for ' . $fq_class_name . "\n");

            $composer_file_path = self::getRealPath($composer_file_path);

            // the file is still scanned when the process gives the name to another class-like, for what it declares of
            // the name under `if (false)`, such as `@deprecated`, unless a `return` before ends the scan
            $this->addRuntimeAlias(
                $composer_file_path,
                $fq_class_name,
                isset($this->classes_to_deep_scan[$fq_class_name_lc]),
            );

            $this->setClassLikeFilePath($fq_class_name_lc, $composer_file_path);

            return $fq_class_name_lc;
        }

        $provided_file_path = $this->config->eventDispatcher->dispatchClassFilePath($fq_class_name);

        if ($provided_file_path !== null) {
            $this->progress->debug('Using custom file path provider to locate file for ' . $fq_class_name . "\n");

            $this->setClassLikeFilePath($fq_class_name_lc, self::getRealPath($provided_file_path));

            return $fq_class_name_lc;
        }

        $reflected_class = ErrorHandler::runWithExceptionsSuppressed(
            function () use ($fq_class_name): ?ReflectionClass {
                $old_level = error_reporting();
                $this->progress->setErrorReporting();

                try {
                    $this->progress->debug('Using reflection to locate file for ' . $fq_class_name . "\n");

                    return ErrorHandler::runProjectCode(
                        'loading the class ' . $fq_class_name . ' with the autoloader of the project',
                        /** @psalm-suppress ArgumentTypeCoercion */
                        static fn(): ReflectionClass => new ReflectionClass($fq_class_name),
                    );
                } catch (Throwable) {
                    // do not cache any results here (as case-sensitive filenames can screw things up)

                    return null;
                } finally {
                    error_reporting($old_level);
                }
            },
        );

        if (null === $reflected_class) {
            return null;
        }

        $file_path = (string)$reflected_class->getFileName();

        // if the file was autoloaded but exists in evaled code only, there is no file to scan
        if (!file_exists($file_path)) {
            return null;
        }

        $new_fq_class_name = $reflected_class->getName();
        $new_fq_class_name_lc = strtolower($new_fq_class_name);

        if ($new_fq_class_name_lc !== $fq_class_name_lc) {
            $classlikes->addClassAlias($new_fq_class_name, $fq_class_name);
        }

        $this->setClassLikeFilePath($new_fq_class_name_lc, $file_path);

        return $new_fq_class_name_lc;
    }

    /** realpath() gives false for a file in a phar */
    private static function getRealPath(string $file_path): string
    {
        $real_path = realpath($file_path);

        return $real_path === false ? $file_path : $real_path;
    }

    /**
     * @return ThreadData
     * @psalm-mutation-free
     */
    public function getThreadData(): array
    {
        return [
            $this->files_to_scan,
            $this->files_to_deep_scan,
            $this->classes_to_scan,
            $this->classes_to_deep_scan,
            $this->store_scan_failure,
            $this->classlike_files,
            $this->deep_scanned_classlike_files,
            $this->scanned_files,
            $this->reflected_classlikes_lc,
            $this->scanned_file_hashes,
            $this->vanished_files,
        ];
    }

    /**
     * @param ThreadData $thread_data
     * @psalm-external-mutation-free
     */
    public function addThreadData(array $thread_data): void
    {
        [
            $files_to_scan,
            $files_to_deep_scan,
            $classes_to_scan,
            $classes_to_deep_scan,
            $store_scan_failure,
            $classlike_files,
            $deep_scanned_classlike_files,
            $scanned_files,
            $reflected_classlikes_lc,
            $scanned_file_hashes,
            $vanished_files,
        ] = $thread_data;

        $this->files_to_scan = array_merge($files_to_scan, $this->files_to_scan);
        $this->files_to_deep_scan = array_merge($files_to_deep_scan, $this->files_to_deep_scan);
        $this->classes_to_scan = array_merge($classes_to_scan, $this->classes_to_scan);
        $this->classes_to_deep_scan = array_merge($classes_to_deep_scan, $this->classes_to_deep_scan);
        $this->store_scan_failure = array_merge($store_scan_failure, $this->store_scan_failure);
        // a class declared in several files belongs to the file whose declaration won, and one that reflection gave
        // (without a location) to none
        foreach ($classlike_files as $fq_classlike_name_lc => $file_path) {
            $storage = ClassLikeStorageProvider::getAll()[$fq_classlike_name_lc] ?? null;

            if ($storage !== null && !$storage->location && !$storage->stmt_location) {
                unset($classlike_files[$fq_classlike_name_lc]);
            } elseif (isset($this->classlike_files[$fq_classlike_name_lc])
                && $this->classlike_files[$fq_classlike_name_lc] !== $file_path
            ) {
                $winner = $storage->location->file_path ?? null;

                if ($winner === $file_path) {
                    $this->classlike_files[$fq_classlike_name_lc] = $file_path;
                }

                unset($classlike_files[$fq_classlike_name_lc]);
            }
        }

        $this->classlike_files = array_merge($classlike_files, $this->classlike_files);
        $this->deep_scanned_classlike_files = array_merge(
            $deep_scanned_classlike_files,
            $this->deep_scanned_classlike_files,
        );
        // a file scanned shallowly here and deep in a worker (or the other way round) was deep-scanned
        foreach ($scanned_files as $file_path => $deep) {
            $this->scanned_files[$file_path] = $deep || ($this->scanned_files[$file_path] ?? false);
        }
        $this->reflected_classlikes_lc = array_merge($reflected_classlikes_lc, $this->reflected_classlikes_lc);
        $this->scanned_file_hashes = array_merge($scanned_file_hashes, $this->scanned_file_hashes);
        $this->vanished_files = array_merge($vanished_files, $this->vanished_files);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function isForked(): void
    {
        $this->is_forked = true;
    }

    public function scanAPath(string $file_path): void
    {
        try {
            $deep = isset($this->files_to_deep_scan[$file_path]);
            $perf_start = Perf\Collector::$enabled
                ? Perf\Collector::fileStart($file_path, $this->config->shortenFileName($file_path))
                : null;

            $this->scanFile($file_path, $deep);

            if ($perf_start !== null) {
                Perf\Collector::scanEnd($perf_start, $deep);
            }
        } catch (Throwable $e) {
            CrashContext::recordFile($e, 'scanning', $file_path);
            throw $e;
        }
    }
}
