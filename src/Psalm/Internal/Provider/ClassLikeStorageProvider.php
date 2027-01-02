<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use InvalidArgumentException;
use LogicException;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Incremental\ReadRecorder;
use Psalm\Issue\DuplicateClass;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;

use function array_diff_key;
use function strcmp;
use function strtolower;

/**
 * @internal
 */
final class ClassLikeStorageProvider
{
    /**
     * The PHP version of the classes that replaced a resource: they have no method the callmaps would date, and no stub
     * of PhpVersionedClasses.phpstub
     */
    private const VERSIONS_OF_CLASSES_WITHOUT_METHODS = [
        'addressinfo' => 8_00_00,
        'deflatecontext' => 8_00_00,
        'enchantbroker' => 8_00_00,
        'enchantdictionary' => 8_00_00,
        'gdfont' => 8_01_00,
        'gdimage' => 8_00_00,
        'inflatecontext' => 8_00_00,
        'opensslasymmetrickey' => 8_00_00,
        'opensslcertificate' => 8_00_00,
        'opensslcertificatesigningrequest' => 8_00_00,
        'shmop' => 8_00_00,
        'soap\sdl' => 8_04_00,
        'soap\url' => 8_04_00,
        'sysvmessagequeue' => 8_00_00,
        'sysvsemaphore' => 8_00_00,
        'sysvsharedmemory' => 8_00_00,
        'xmlparser' => 8_00_00,
    ];

    /**
     * Storing this statically is much faster (at least in PHP 7.2.1)
     *
     * Only this class may write it: the lookups done for each call read it without calling get().
     * They must record the read in ReadRecorder::$classlikes, or `--diff` reuses results that the class changed.
     *
     * @var array<string, ClassLikeStorage>
     */
    public static array $storage = [];

    /**
     * @var array<string, ClassLikeStorage>
     */
    private static array $new_storage = [];

    /**
     * The storages held before this scanning process started. It doesn't send them back, but a class-like one of them
     * declares is declared again, as in a single process.
     *
     * @var array<string, ClassLikeStorage>
     */
    private static array $inherited_storage = [];

    /**
     * The name and location of the declarations dropped for another one, by lowercase name then hash of the location
     *
     * @var array<string, array<string, array{string, CodeLocation}>>
     */
    private array $duplicates = [];

    /**
     * The class-likes having a declaration reported as a duplicate
     *
     * @var array<string, true>
     */
    private array $redeclared = [];

    /**
     * The class-likes having each method, declared or inherited, or null until getAllWithMethod() needs them
     *
     * @var array<lowercase-string, list<ClassLikeStorage>>|null
     */
    private static ?array $storages_by_method = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(public ?ClassLikeStorageCacheProvider $cache = null)
    {
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress ImpureStaticProperty Used only for caching, and to record the read (see ReadRecorder::note())
     * @throws InvalidArgumentException when class does not exist
     */
    public function get(string $fq_classlike_name): ClassLikeStorage
    {
        $fq_classlike_name_lc = strtolower($fq_classlike_name);

        if (ReadRecorder::$enabled) {
            ReadRecorder::$classlikes[$fq_classlike_name_lc] = true;
        }

        return self::$storage[$fq_classlike_name_lc]
            ?? throw new InvalidArgumentException('Could not get class storage for ' . $fq_classlike_name);
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress ImpureStaticProperty Used only for caching, and to record the read (see ReadRecorder::note())
     */
    public function has(string $fq_classlike_name): bool
    {
        $fq_classlike_name_lc = strtolower($fq_classlike_name);

        if (ReadRecorder::$enabled) {
            ReadRecorder::$classlikes[$fq_classlike_name_lc] = true;
        }

        return isset(self::$storage[$fq_classlike_name_lc]);
    }

    /**
     * The storage that has the name, scanned by this process or before it started
     *
     * @psalm-capabilities read-globals
     */
    public function getDeclared(string $fq_classlike_name_lc): ?ClassLikeStorage
    {
        return self::$storage[$fq_classlike_name_lc] ?? self::$inherited_storage[$fq_classlike_name_lc] ?? null;
    }

    /**
     * @return ClassLikeStorage|null null if the cache has no storage for the class-like in the file, or the name is
     *                               already taken by a declaration in another file (or by the native class)
     */
    public function exhume(string $fq_classlike_name, string $file_path, string $file_contents): ?ClassLikeStorage
    {
        $fq_classlike_name_lc = strtolower($fq_classlike_name);

        if (isset(self::$storage[$fq_classlike_name_lc])) {
            $in_memory = self::$storage[$fq_classlike_name_lc];

            return $in_memory->stmt_location?->file_path === $file_path ? $in_memory : null;
        }

        if (isset(self::$inherited_storage[$fq_classlike_name_lc])
            && self::$inherited_storage[$fq_classlike_name_lc]->stmt_location?->file_path !== $file_path
        ) {
            return null;
        }

        if (!$this->cache) {
            throw new LogicException('Cannot exhume when there’s no cache');
        }

        $cached_value = $this->cache->getLatestFromCache($fq_classlike_name_lc, $file_path, $file_contents);

        if ($cached_value === null) {
            return null;
        }

        self::$storage[$fq_classlike_name_lc] = $cached_value;
        self::$new_storage[$fq_classlike_name_lc] = $cached_value;

        return $cached_value;
    }

    /**
     * @return array<string, ClassLikeStorage>
     * @psalm-external-mutation-free
     */
    public static function getAll(): array
    {
        ReadRecorder::allClassLikes();

        return self::$storage;
    }

    /**
     * The class-likes having the method, declared or inherited, once the codebase is populated
     *
     * @param lowercase-string $method_name_lc
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public static function getAllWithMethod(string $method_name_lc): array
    {
        ReadRecorder::allClassLikes();

        if (self::$storages_by_method === null) {
            self::$storages_by_method = [];

            foreach (self::$storage as $storage) {
                foreach ($storage->declaring_method_ids as $name_lc => $_) {
                    self::$storages_by_method[$name_lc][] = $storage;
                }
            }
        }

        return self::$storages_by_method[$method_name_lc] ?? [];
    }

    /**
     * @return array<string, ClassLikeStorage>
     * @psalm-capabilities read-globals
     */
    public function getNew(): array
    {
        return self::$new_storage;
    }

    /**
     * @param array<string, ClassLikeStorage> $more
     */
    public function addMore(array $more, int $analysis_php_version_id): void
    {
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $analyzer = $codebase->analyzer;

        foreach ($more as $k => $storage) {
            if (isset(self::$storage[$k])) {
                $duplicate_storage = self::$storage[$k];
                $duplicate_location = $duplicate_storage->location ?? $duplicate_storage->stmt_location;
                $location = $storage->location ?? $storage->stmt_location;
                // as in ClassLikeNodeScanner
                $is_polyfill = $storage->user_defined
                    && self::isNativeOfLaterPhpVersion($duplicate_storage, $analysis_php_version_id);

                if (!$is_polyfill
                    && $duplicate_location === null
                    && $location !== null
                    && $storage->user_defined
                ) {
                    // the native class, which reflection gives without a location, is kept as in ClassLikeNodeScanner
                    if ($analyzer->isOwnCodeFile($location->file_path)) {
                        $this->addDuplicate($storage->name, $location);
                    }

                    $codebase->file_storage_provider->setHasVisitorIssues($location->file_path);

                    continue;
                }

                if (!$is_polyfill
                    && $duplicate_location !== null
                    && $location !== null
                    && $duplicate_location->getHash() !== $location->getHash()
                ) {
                    // a stub is no dependency alternative: a duplicate of it stays a duplicate
                    $has_stub = $duplicate_storage->stubbed || $storage->stubbed;
                    $is_own_code = $has_stub || $analyzer->isOwnCodeFile($location->file_path);
                    $duplicate_is_own_code = $has_stub || $analyzer->isOwnCodeFile($duplicate_location->file_path);

                    if ($is_own_code !== $duplicate_is_own_code) {
                        // the project's declaration replaces a dependency's, see ClassLikeNodeScanner
                        $new_is_kept = $is_own_code;
                    } else {
                        // a single process keeps the declaration in the smaller path: it takes its files in path
                        // order. A process sends no duplicate of what was scanned before it started.
                        $new_is_kept = strcmp($location->file_path, $duplicate_location->file_path) < 0;
                    }
                    [$dropped, $dropped_location] = $new_is_kept
                        ? [$duplicate_storage, $duplicate_location]
                        : [$storage, $location];

                    if ($is_own_code && $duplicate_is_own_code) {
                        $this->addDuplicate($dropped->name, $dropped_location);
                    }

                    $codebase->file_storage_provider->setHasVisitorIssues($dropped_location->file_path);

                    if (!$new_is_kept) {
                        continue;
                    }
                }

                if ($duplicate_storage->populated) {
                    $this->repopulateDescendants($duplicate_storage);
                }
            }
            if ($storage->stmt_location) {
                $this->cache?->replace($storage, $storage->stmt_location->file_path);
            }

            self::$new_storage[$k] = $storage;
            self::$storage[$k] = $storage;
        }
    }

    /**
     * Records a declaration dropped for another one, which a later merge can still replace: reportDuplicates() names
     * the one kept in the end.
     *
     * @psalm-external-mutation-free
     */
    public function addDuplicate(string $fq_classlike_name, CodeLocation $location): void
    {
        $this->duplicates[strtolower($fq_classlike_name)][$location->getHash()] = [$fq_classlike_name, $location];
    }

    /**
     * @param array<string, array<string, array{string, CodeLocation}>> $duplicates
     * @psalm-external-mutation-free
     */
    public function addDuplicates(array $duplicates): void
    {
        foreach ($duplicates as $fq_classlike_name_lc => $declarations) {
            $this->duplicates[$fq_classlike_name_lc] = ($this->duplicates[$fq_classlike_name_lc] ?? []) + $declarations;
        }
    }

    /**
     * @return array<string, array<string, array{string, CodeLocation}>>
     * @psalm-mutation-free
     */
    public function getDuplicates(): array
    {
        return $this->duplicates;
    }

    /**
     * Reports the declarations dropped since the last call, once every scanning process is merged
     */
    public function reportDuplicates(): void
    {
        $duplicates = $this->duplicates;
        $this->duplicates = [];

        foreach ($duplicates as $fq_classlike_name_lc => $declarations) {
            $kept_location = (self::$storage[$fq_classlike_name_lc] ?? null)?->location;

            foreach ($declarations as $hash => [$fq_classlike_name, $location]) {
                // a scan that failed dropped it, and the other declaration is gone since
                if ($hash === $kept_location?->getHash()) {
                    continue;
                }

                $this->redeclared[$fq_classlike_name_lc] = true;
                IssueBuffer::maybeAdd(
                    new DuplicateClass(
                        'Class ' . $fq_classlike_name . ' has already been defined'
                        . ($kept_location ? ' in ' . $kept_location->file_path : ''),
                        $location,
                    ),
                );
            }
        }
    }

    /**
     * Whether the project declares the class-like again: the declaration that runs may not be the one of the storage
     *
     * @psalm-mutation-free
     */
    public function isRedeclared(string $fq_classlike_name): bool
    {
        return isset($this->redeclared[strtolower($fq_classlike_name)]);
    }

    /**
     * Whether the storage is the one of a class-like of PHP that the analysed version doesn't have yet. A stub dates it
     * with `@since`, and the callmaps date the methods of one known by reflection only.
     */
    public static function isNativeOfLaterPhpVersion(ClassLikeStorage $storage, int $analysis_php_version_id): bool
    {
        if ($storage->user_defined) {
            return false;
        }

        if ($storage->stubbed) {
            return $storage->since_php_version_id !== null
                && $analysis_php_version_id < $storage->since_php_version_id;
        }

        $is_later = $analysis_php_version_id
            < (self::VERSIONS_OF_CLASSES_WITHOUT_METHODS[strtolower($storage->name)] ?? 0);

        foreach ($storage->declaring_method_ids as $method_name_lc => $_) {
            $method_id = $storage->name . '::' . $method_name_lc;

            // a class-like the analysed version has can have got other methods since
            if (InternalCallMapHandler::inCallMap($method_id)) {
                return false;
            }

            // DOMNameSpaceNode is older than these methods, its only ones
            $is_later = $is_later
                || ($method_name_lc !== '__sleep'
                    && $method_name_lc !== '__wakeup'
                    && InternalCallMapHandler::getIntroducingPhpVersionId($method_id) !== null);
        }

        return $is_later;
    }

    /**
     * Makes the descendants of the class-like populated again, from the storage of the class-like as scanned now
     */
    public function repopulateDescendants(ClassLikeStorage $storage): void
    {
        // without the taint analysis, dependent_classlikes only lists the direct ones
        $descendants = $storage->dependent_classlikes;
        $level = $descendants;

        while ($level !== []) {
            $next_level = [];

            foreach ($level as $descendant_name_lc => $_) {
                try {
                    $descendant_storage = $this->get($descendant_name_lc);
                } catch (InvalidArgumentException) {
                    continue;
                }
                $descendant_storage->populated = false;
                $this->makeNew($descendant_name_lc);
                $next_level += $descendant_storage->dependent_classlikes;
            }

            $level = array_diff_key($next_level, $descendants);
            $descendants += $level;
        }
    }

    /**
     * @psalm-capabilities read-globals|write-globals
     */
    public function makeNew(string $fq_classlike_name_lc): void
    {
        self::$new_storage[$fq_classlike_name_lc] = self::$storage[$fq_classlike_name_lc];
    }

    /**
     * @psalm-external-mutation-free
     */
    public function create(string $fq_classlike_name): ClassLikeStorage
    {
        $fq_classlike_name_lc = strtolower($fq_classlike_name);

        $storage = new ClassLikeStorage($fq_classlike_name);
        self::$storage[$fq_classlike_name_lc] = $storage;
        self::$new_storage[$fq_classlike_name_lc] = $storage;

        return $storage;
    }

    /**
     * @param string $file_path the file that declared the class-like, which keys its cache entry. Not the file of
     *                          the storage's stmt_location, which a stub moves.
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals|write-globals
     */
    public function remove(string $fq_classlike_name, string $file_path): void
    {
        $fq_classlike_name_lc = strtolower($fq_classlike_name);

        $this->cache?->evict($fq_classlike_name_lc, $file_path);

        unset(
            self::$storage[$fq_classlike_name_lc],
            self::$new_storage[$fq_classlike_name_lc],
            $this->redeclared[$fq_classlike_name_lc],
        );
        self::$storages_by_method = null;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function deleteAll(): void
    {
        self::$storage = [];
        self::$new_storage = [];
        self::$inherited_storage = [];
        self::$storages_by_method = null;
    }

    /**
     * Sets aside the storages of the process that forked this one
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function startScanningProcess(): void
    {
        $inherited_storage = self::$storage;
        self::deleteAll();
        self::$inherited_storage = $inherited_storage;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function populated(): void
    {
        self::$new_storage = [];
        self::$storages_by_method = null;
    }
}
