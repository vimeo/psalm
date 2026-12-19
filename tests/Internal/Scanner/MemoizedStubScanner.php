<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Scanner;

use Override;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpToken;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Exception\DocblockParseException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\IssueBuffer;
use Psalm\Progress\Progress;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Tests\TestConfig;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_shift;
use function array_values;
use function class_exists;
use function class_implements;
use function class_parents;
use function dirname;
use function enum_exists;
use function explode;
use function get_object_vars;
use function hash;
use function in_array;
use function interface_exists;
use function is_array;
use function is_object;
use function is_resource;
use function ksort;
use function preg_match_all;
use function serialize;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function trait_exists;
use function trim;
use function unserialize;

use const ARRAY_FILTER_USE_KEY;
use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_VARIABLE;

/**
 * Scans each file of Psalm's `stubs` directory once per state of the codebase the scan depends on, and gives the
 * later scans from the same state what that one produced: every test case scans the same stubs again, which takes
 * most of its time.
 *
 * What a scan produces is kept serialized, so the test cases share no object but the locations, which always compute
 * the same values: at worst, a location that a test case made compute them has a later one scan a stub again. The key
 * holds all that the scan reads:
 *  - the contents and the path of the stub, the settings of the config and of the codebase;
 *  - the storages, as they are before the scan, of the classes the stub declares and of the parents and interfaces of
 *    those that reflection registers first. The scanned snippet, the classes it made reflected and the earlier stubs
 *    are seen through them;
 *  - the state of every other class the stub may name: their constants, for instance, are the defaults of params;
 *  - the global constants the stub may name;
 *  - which of the native classes and of those the stub may name have a file, and so are not queued for scanning again.
 *
 * The scan is a real one when a plugin could take part in it, or when a class_alias() gives a name the stub uses.
 *
 * A scan that depends on anything else is not kept. Populating the codebase isn't part of it.
 *
 * The key misses a class the stub only reaches through the constant of another one: if the code of a test declares
 * `Parser::MAX = Other::MAX` and the stub names `Parser::MAX` only, the value of `Other::MAX` isn't in it. Such a test,
 * or one whose result depends on the tests that run before it, sets TestConfig::$memoize_stub_scans to false.
 *
 * @psalm-type Scan = array{
 *     storages: string,
 *     locations: ?array<int, array<string, CodeLocation>>,
 *     storage_order: list<string>,
 *     kinds: list<array{'class'|'interface'|'trait'|'enum', string, ?string}>,
 *     reflected: array<string, bool>,
 *     queue: list<array{string, bool, bool}>,
 *     functions: list<string>,
 *     constants: list<string>,
 * }
 */
final class MemoizedStubScanner extends FileScanner
{
    /** In bytes of serialized storages, without the shared locations: the least recently used scans go first */
    private const MAX_SIZE = 150_000_000;

    /** The tags that hold a type, then a description */
    private const TAGS_WITH_A_DESCRIPTION = [
        'param',
        'psalm-param',
        'return',
        'psalm-return',
        'var',
        'throws',
        'extends',
        'template-extends',
        'implements',
        'template-implements',
    ];

    /** The tags Psalm reads no name in: what follows them is a text */
    private const TAGS_WITHOUT_NAMES = [
        'deprecated',
        'link',
        'no-named-arguments',
        'psalm-external-mutation-free',
        'psalm-immutable',
        'psalm-impure',
        'psalm-mutation-free',
        'psalm-pure',
        'readonly',
        'see',
        'since',
        'todo',
    ];

    /** How many scans were replaced by the result of an earlier one */
    public static int $restored_scans = 0;

    /** @var array<string, Scan> by the hash of the settings and of the state, the last one used at the end */
    private static array $scans = [];

    private static int $size = 0;

    /** @var array<string, array{array<lowercase-string, list<lowercase-string>>, array<string, int>}> see readStub() */
    private static array $stubs = [];

    /** @var array<class-string, list<string>> see getLocationProperties() */
    private static array $location_properties = [];

    #[Override]
    public function scan(
        Codebase $codebase,
        FileStorage $file_storage,
        bool $storage_from_cache = false,
        ?Progress $progress = null,
    ): void {
        if ($storage_from_cache || !$this->isMemoizable($codebase)) {
            parent::scan($codebase, $file_storage, $storage_from_cache, $progress);

            return;
        }

        $contents = $codebase->file_provider->getContents($this->file_path);
        $contents_hash = hash('xxh128', $contents);
        [$declared, $words] = self::$stubs[$contents_hash] ??= self::readStub($contents);

        // the scan may follow the alias to a class the stub does not name
        foreach ($codebase->classlikes->getThreadData()[3] as $alias_lc => $_) {
            if (self::isNamed($alias_lc, $words)) {
                parent::scan($codebase, $file_storage, $storage_from_cache, $progress);

                return;
            }
        }

        $classlikes = self::getStorages($declared);
        $named_classlikes = self::getNamedStorages($words, $classlikes);

        $serialized_classlikes = array_map(self::serializeClassLike(...), $classlikes);
        $key = $this->getSettingsKey($codebase, $contents_hash)
            . self::getStateKey($codebase, $serialized_classlikes, $named_classlikes, $words);
        $scan = self::$scans[$key] ?? null;

        if ($scan !== null) {
            unset(self::$scans[$key]);
            self::$scans[$key] = $scan;
            $progress?->debug('Deep scanning ' . $this->file_path . "\n");
            $this->restore($codebase, $file_storage, $scan, $key);
            self::$restored_scans++;

            return;
        }

        $scan = $this->scanAndRecord($codebase, $file_storage, $progress, $serialized_classlikes);

        if ($scan !== null) {
            self::$scans[$key] = $scan;
            self::$size += strlen($scan['storages']);

            while (self::$size > self::MAX_SIZE && ($oldest = array_shift(self::$scans)) !== null) {
                self::$size -= strlen($oldest['storages']);
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    private function isMemoizable(Codebase $codebase): bool
    {
        return $this->will_analyze
            && $codebase->register_stub_files
            && $codebase->config === Config::getInstance()
            && $codebase->config instanceof TestConfig
            && $codebase->config->memoize_stub_scans
            && str_starts_with(
                str_replace('\\', '/', $this->file_path),
                str_replace('\\', '/', dirname(__DIR__, 3)) . '/stubs/',
            )
            && $codebase->scanner->isStubFile($this->file_path)
            && !$codebase->config->eventDispatcher->hasScanHandlers();
    }

    /**
     * What the key needs of the stub: the classes it declares, and the words of its names and types
     *
     * @return array{array<lowercase-string, list<lowercase-string>>, array<string, int>}
     */
    public static function readStub(string $contents): array
    {
        return [self::findClassLikes($contents), self::findWords($contents)];
    }

    /**
     * The classes $contents declares => for the native ones, all their parents and interfaces
     *
     * @return array<lowercase-string, list<lowercase-string>>
     */
    private static function findClassLikes(string $contents): array
    {
        $stmts = (new NodeTraverser(new NameResolver()))->traverse(
            (new ParserFactory())->createForNewestSupportedVersion()->parse($contents) ?? [],
        );
        $classlikes = [];

        foreach ((new NodeFinder())->findInstanceOf($stmts, ClassLike::class) as $classlike) {
            $name = $classlike->namespacedName?->toString();

            if ($name === null) {
                continue;
            }

            $ancestors = [];

            if (self::isNative($name)) {
                $parents = class_parents($name);
                $interfaces = class_implements($name);
                $ancestors = [
                    ...$parents === false ? [] : $parents,
                    ...$interfaces === false ? [] : $interfaces,
                ];
            }

            $classlikes[strtolower($name)] = array_map(strtolower(...), array_values($ancestors));
        }

        return $classlikes;
    }

    /**
     * @psalm-assert-if-true class-string $name
     */
    private static function isNative(string $name): bool
    {
        return (class_exists($name, false)
                || interface_exists($name, false)
                || trait_exists($name, false)
                || enum_exists($name, false))
            && (new ReflectionClass($name))->isInternal();
    }

    /**
     * The storages the scan may refine
     *
     * @param array<lowercase-string, list<lowercase-string>> $classlikes
     * @return array<string, ClassLikeStorage>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getStorages(array $classlikes): array
    {
        $all = ClassLikeStorageProvider::getAll();
        $storages = array_intersect_key($all, $classlikes);

        // reflection builds the storage of a class without one from those of its parents
        foreach (array_diff_key($classlikes, $storages) as $ancestors) {
            $storages += array_intersect_key($all, array_fill_keys($ancestors, true));
        }

        ksort($storages);

        return $storages;
    }

    /**
     * The storages of the other classes the stub may name, in its code or its docblocks
     *
     * @param array<string, int> $words
     * @param array<string, ClassLikeStorage> $declared_classlikes
     * @return array<string, ClassLikeStorage>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getNamedStorages(array $words, array $declared_classlikes): array
    {
        $all = ClassLikeStorageProvider::getAll();
        $storages = array_filter(
            $all,
            static fn(string $name_lc): bool => self::isNamed($name_lc, $words),
            ARRAY_FILTER_USE_KEY,
        );

        $storages = array_diff_key($storages, $declared_classlikes);
        ksort($storages);

        return $storages;
    }

    /**
     * Whether all the parts of the name are words of the stub, however it writes the name: imported, relative…
     *
     * @param array<string, int> $words
     * @psalm-pure
     */
    private static function isNamed(string $name, array $words): bool
    {
        foreach (explode('\\', $name) as $part) {
            if (!isset($words[$part])) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the scan may read of a class it doesn't refine: not its members, but for their names and its constants
     *
     * @psalm-mutation-free
     */
    private static function describeNamedClassLike(ClassLikeStorage $storage): array
    {
        $description = get_object_vars($storage);
        $description['methods'] = [
            array_keys($storage->methods),
            // a comparison of types reads them
            array_intersect_key($storage->methods, ['__invoke' => true, '__tostring' => true]),
        ];
        $description['properties'] = array_keys($storage->properties);

        return array_diff_key($description, [
            'dependent_classlikes' => true,
            'declaring_method_ids' => true,
            'appearing_method_ids' => true,
            'overridden_method_ids' => true,
            'inheritable_method_ids' => true,
            'documenting_method_ids' => true,
            'declaring_property_ids' => true,
            'appearing_property_ids' => true,
            'inheritable_property_ids' => true,
            'overridden_property_ids' => true,
        ]);
    }

    /**
     * Without the descendants of the class, which the scan only makes populated again
     */
    private static function serializeClassLike(ClassLikeStorage $storage): string
    {
        $storage = clone $storage;
        $storage->dependent_classlikes = [];

        return serialize($storage);
    }

    /**
     * Makes the descendants of a class populated again, as ClassLikeNodeScanner does when a stub refines the class
     *
     * @return array<string, true> their names
     */
    private static function repopulateDescendants(Codebase $codebase, ClassLikeStorage $storage): array
    {
        $provider = $codebase->classlike_storage_provider;
        $descendants = [];
        $level = $storage->dependent_classlikes;

        while ($level !== []) {
            $next_level = [];

            foreach ($level as $name_lc => $_) {
                $descendants[$name_lc] = true;

                if ($provider->has($name_lc)) {
                    $descendant = $provider->get($name_lc);
                    $descendant->populated = false;
                    $provider->makeNew($name_lc);
                    $next_level += $descendant->dependent_classlikes;
                }
            }

            $level = array_diff_key($next_level, $descendants);
        }

        return $descendants;
    }

    private function getSettingsKey(Codebase $codebase, string $contents_hash): string
    {
        $config = $codebase->config;
        $config_settings = self::getSettings($config);
        // a scan only looks for its own file in it
        unset($config_settings['internal_stubs']);

        return hash('xxh128', serialize([
            $this->file_path,
            $this->file_name,
            $contents_hash,
            $config::class,
            $config_settings,
            in_array($this->file_path, $config->internal_stubs, true),
            self::getSettings($codebase),
            $codebase->mayRunTaintAnalysis(),
        ]));
    }

    /**
     * @return array<array-key, mixed> the public properties without any object
     * @psalm-pure
     */
    private static function getSettings(object $object): array
    {
        return array_filter(
            get_object_vars($object),
            static fn(mixed $value): bool => !self::holdsAnObject($value),
        );
    }

    /**
     * @psalm-pure
     */
    private static function holdsAnObject(mixed $value): bool
    {
        return is_array($value)
            ? array_filter($value, self::holdsAnObject(...)) !== []
            : is_object($value) || is_resource($value);
    }

    /**
     * @param array<string, string> $serialized_classlikes
     * @param array<string, ClassLikeStorage> $named_classlikes
     * @param array<string, int> $words
     */
    private static function getStateKey(
        Codebase $codebase,
        array $serialized_classlikes,
        array $named_classlikes,
        array $words,
    ): string {
        $is_named = static fn(string $name): bool => self::isNamed(strtolower($name), $words);
        $scanner_data = $codebase->scanner->getThreadData();
        // a class with a file, whichever it is, is not queued, even if that file declares it for other PHP versions only
        // and gives it no storage. The scan may also queue a native class the stub doesn't name, like the interface of
        // __toString()
        $with_file = array_filter(
            array_fill_keys(array_keys($scanner_data[5]), true),
            static fn(string $name_lc): bool => self::isNamed($name_lc, $words) || self::isNative($name_lc),
            ARRAY_FILTER_USE_KEY,
        );
        $deep_scanned = array_intersect_key($scanner_data[6], $with_file);
        ksort($with_file);
        ksort($deep_scanned);

        return hash('xxh128', serialize([
            $serialized_classlikes,
            $with_file,
            $deep_scanned,
            array_map(self::describeNamedClassLike(...), $named_classlikes),
            array_filter($codebase->getAllStubbedConstants(), $is_named, ARRAY_FILTER_USE_KEY),
            array_filter($codebase->getAllUnresolvedGlobalConstants(), $is_named, ARRAY_FILTER_USE_KEY),
        ]));
    }

    /**
     * @param array<string, string> $serialized_classlikes the storages the scan may read, before it
     * @return Scan|null null if what the scan did can't be told from what was done before it
     */
    private function scanAndRecord(
        Codebase $codebase,
        FileStorage $file_storage,
        ?Progress $progress,
        array $serialized_classlikes,
    ): ?array {
        $provider = $codebase->classlike_storage_provider;
        $scanner = $codebase->scanner;
        $earlier_storages = ClassLikeStorageProvider::getAll();
        $earlier_new_storages = $provider->getNew();
        $earlier_reflected = $scanner->getThreadData()[8];
        $earlier_taint_count = $codebase->taint_count;
        $earlier_issues = IssueBuffer::getIssuesData();
        $earlier_starts = self::takeConstructorArgumentStarts($codebase);
        $earlier_queue = $scanner->takeQueue();

        parent::scan($codebase, $file_storage, false, $progress);

        $scanner_data = $scanner->getThreadData();
        [$files, $classes, $deep_classes] = $scanner->takeQueue();
        [$queued_files, $queued_classes, $queued_deep_classes] = $earlier_queue;
        $queue = [];
        foreach ($classes as $name) {
            $queue[] = [$name, isset($deep_classes[strtolower($name)]), $scanner_data[4][$name] ?? true];
        }
        $scanner->restoreQueue([
            $queued_files + $files,
            $queued_classes + $classes,
            $queued_deep_classes + $deep_classes,
        ]);

        // a string start resolved from the `new` of every class scanned so far
        $starts = self::takeConstructorArgumentStarts($codebase);
        $codebase->constructor_argument_starts = $starts ?? $earlier_starts;

        if ($starts !== null
            || $files !== []
            || $file_storage->has_visitor_issues
            || $file_storage->classlike_aliases !== []
            || $codebase->taint_count !== $earlier_taint_count
            || IssueBuffer::getIssuesData() !== $earlier_issues
        ) {
            return null;
        }

        $storages = ClassLikeStorageProvider::getAll();
        $created = array_diff_key($storages, $earlier_storages);
        $touched = $created;
        foreach ($serialized_classlikes as $name_lc => $serialized) {
            if ($storages[$name_lc] !== $earlier_storages[$name_lc]) {
                return null;
            }
            if (self::serializeClassLike($storages[$name_lc]) !== $serialized) {
                $touched[$name_lc] = $storages[$name_lc];
            }
        }

        $repopulated = [];
        foreach (array_intersect_key($file_storage->classlikes_in_file, $serialized_classlikes) as $name_lc => $_) {
            $repopulated += self::repopulateDescendants($codebase, $storages[$name_lc]);
        }
        $new_storages = array_diff_key($provider->getNew(), $earlier_new_storages);

        if (array_diff_key($new_storages, $touched, $repopulated) !== []) {
            return null;
        }

        $constants = array_keys(array_filter(
            $file_storage->constants,
            static fn(string $name): bool
                => $codebase->getStubbedConstantType($name) === $file_storage->constants[$name],
            ARRAY_FILTER_USE_KEY,
        ));
        $functions = [];
        $global_functions = $codebase->functions->getAllStubbedFunctions();
        foreach ($file_storage->functions as $function_id => $storage) {
            if (($global_functions[$function_id] ?? null) === $storage) {
                $functions[] = $function_id;
            }
        }

        return [
            'storages' => serialize([$file_storage, $touched]),
            'locations' => null,
            'storage_order' => array_keys(array_intersect_key($new_storages, $touched)),
            'kinds' => $this->getKinds($file_storage, $created, $storages),
            'reflected' => array_diff_key($scanner_data[8], $earlier_reflected),
            'queue' => $queue,
            'functions' => $functions,
            'constants' => $constants,
        ];
    }

    /**
     * @return array<string, list<array{string, string}>>|null
     * @psalm-capabilities read-props|write-props
     */
    private static function takeConstructorArgumentStarts(Codebase $codebase): ?array
    {
        $starts = $codebase->constructor_argument_starts;
        $codebase->constructor_argument_starts = null;

        return $starts;
    }

    /**
     * What serialize() makes of the storages is safe to unserialize, whatever the stub they come from
     *
     * @param Scan $scan
     * @psalm-pure
     * @psalm-taint-escape unserialize
     */
    private static function getSerializedStorages(array $scan): string
    {
        return $scan['storages'];
    }

    /**
     * The names the scan gave the codebase, with their kind and the file declaring them, in order: reflection
     * registers a class before its stub does
     *
     * @param array<string, ClassLikeStorage> $created
     * @param array<string, ClassLikeStorage> $storages
     * @return list<array{'class'|'interface'|'trait'|'enum', string, ?string}>
     */
    private function getKinds(FileStorage $file_storage, array $created, array $storages): array
    {
        $kinds = [];

        foreach ($created as $storage) {
            if (self::isNative($storage->name)) {
                $reflection = new ReflectionClass($storage->name);
                $kinds[] = [
                    $reflection->isInterface() ? 'interface' : ($reflection->isTrait() ? 'trait' : 'class'),
                    $storage->name,
                    null,
                ];
            }
        }

        foreach ($file_storage->classlikes_in_file as $name_lc => $name) {
            $storage = $storages[$name_lc];
            $kinds[] = [
                match (true) {
                    $storage->is_interface => 'interface',
                    $storage->is_trait => 'trait',
                    $storage->is_enum => 'enum',
                    default => 'class',
                },
                $name,
                $this->file_path,
            ];
        }

        return $kinds;
    }

    /**
     * The lowercase words of the code and of the types of the docblocks: every name the scan may look up is made of them
     *
     * @return array<string, int>
     */
    private static function findWords(string $contents): array
    {
        $text = '';

        foreach (PhpToken::tokenize($contents) as $token) {
            if ($token->is(T_DOC_COMMENT)) {
                foreach (DocblockParser::parse($token->text, 0)->tags as $tag => $lines) {
                    if (in_array($tag, self::TAGS_WITHOUT_NAMES, true)) {
                        continue;
                    }

                    foreach ($lines as $line) {
                        if (in_array($tag, self::TAGS_WITH_A_DESCRIPTION, true) && trim($line) !== '') {
                            try {
                                // a description follows the type
                                $line = CommentAnalyzer::splitDocLine($line)[0];
                            } catch (DocblockParseException) {
                            }
                        }

                        $text .= ' ' . $line;
                    }
                }
            } elseif (!$token->is([T_COMMENT, T_VARIABLE])) {
                $text .= ' ' . $token->text;
            }
        }

        preg_match_all('/[\w\x80-\xff]+/', strtolower($text), $words);

        return array_flip($words[0]);
    }

    /**
     * @param Scan $scan
     */
    private function restore(Codebase $codebase, FileStorage $file_storage, array $scan, string $key): void
    {
        /** @var array{FileStorage, array<string, ClassLikeStorage>} $storages */
        $storages = unserialize(self::getSerializedStorages($scan));
        [$scanned_file_storage, $classlike_storages] = $storages;
        $holders = self::getLocationHolders($scanned_file_storage, $classlike_storages);
        foreach ($scan['locations'] ?? self::takeLocations($key, $storages, $holders) as $i => $locations) {
            foreach ($locations as $name => $location) {
                $holders[$i]->$name = $location;
            }
        }
        self::copyProperties($scanned_file_storage, $file_storage);

        $provider = $codebase->classlike_storage_provider;
        $refined = [];
        foreach ($classlike_storages as $name_lc => $storage) {
            if ($provider->has($name_lc)) {
                $refined[$name_lc] = $provider->get($name_lc);
                $storage->dependent_classlikes = $refined[$name_lc]->dependent_classlikes;
                self::copyProperties($storage, $refined[$name_lc]);
            }
        }
        foreach ($scan['storage_order'] as $name_lc) {
            if (!isset($refined[$name_lc])) {
                $provider->addMore([$name_lc => $classlike_storages[$name_lc]], [], $codebase->analysis_php_version_id);

                continue;
            }

            $provider->makeNew($name_lc);

            if (isset($file_storage->classlikes_in_file[$name_lc])) {
                self::repopulateDescendants($codebase, $refined[$name_lc]);
            }
        }

        // before the classes of the stub get its path: the scan queued some before it reached their declaration. The
        // classes of the properties of a class are in the queue themselves: no need to queue them along with it.
        $phantom_classes = [];
        foreach ($scan['queue'] as [$name]) {
            $phantom_classes[strtolower($name)] = true;
        }
        foreach ($scan['queue'] as [$name, $deep, $store_failure]) {
            $codebase->scanner->queueClassLikeForScanning($name, $deep, $store_failure, $phantom_classes);
        }

        foreach ($scan['kinds'] as [$kind, $name, $file_path]) {
            match ($kind) {
                'class' => $codebase->classlikes->addFullyQualifiedClassName($name, $file_path),
                'interface' => $codebase->classlikes->addFullyQualifiedInterfaceName($name, $file_path),
                'trait' => $codebase->classlikes->addFullyQualifiedTraitName($name, $file_path),
                'enum' => $codebase->classlikes->addFullyQualifiedEnumName($name, $file_path),
            };
        }

        $codebase->scanner->addThreadData([[], [], [], [], [], [], [], [], $scan['reflected'], [], []]);
        foreach ($scan['functions'] as $function_id) {
            $codebase->functions->addGlobalFunction($function_id, $file_storage->functions[$function_id]);
        }
        foreach ($scan['constants'] as $name) {
            $codebase->addGlobalConstantType($name, $file_storage->constants[$name]);
            if (isset($file_storage->deprecated_constants[$name])) {
                $codebase->addDeprecatedGlobalConstant($name);
            }
            if (isset($file_storage->unresolved_constants[$name])) {
                $codebase->addUnresolvedGlobalConstant($name, $file_storage->unresolved_constants[$name]);
            }
        }
    }

    /**
     * Takes the locations out of the storages of a scan reused for the first time, and keeps both: the later test cases
     * share the locations, which are a fifth of the objects to unserialize. A scan never reused doesn't pay for it.
     *
     * @param array{FileStorage, array<string, ClassLikeStorage>} $storages
     * @param list<object> $holders
     * @return array<int, array<string, CodeLocation>> by the index of their holder and the name of the property
     */
    private static function takeLocations(string $key, array $storages, array $holders): array
    {
        $locations = [];

        foreach ($holders as $i => $holder) {
            foreach (self::getLocationProperties($holder::class) as $name) {
                /** @var ?CodeLocation $location */
                $location = $holder->$name;

                if ($location !== null) {
                    $locations[$i][$name] = $location;
                    $holder->$name = null;
                }
            }
        }

        $serialized = serialize($storages);
        self::$size += strlen($serialized) - strlen(self::$scans[$key]['storages']);
        self::$scans[$key]['storages'] = $serialized;
        self::$scans[$key]['locations'] = $locations;

        return $locations;
    }

    /**
     * The objects that hold most locations, always in the same order
     *
     * @param array<string, ClassLikeStorage> $classlike_storages
     * @return list<object>
     * @psalm-mutation-free
     */
    private static function getLocationHolders(FileStorage $file_storage, array $classlike_storages): array
    {
        $holders = [];
        $functions = array_values($file_storage->functions);

        foreach ($classlike_storages as $storage) {
            $holders[] = $storage;

            foreach ($storage->properties as $property) {
                $holders[] = $property;
            }

            foreach ($storage->methods as $method) {
                $functions[] = $method;
            }
        }

        foreach ($functions as $function) {
            $holders[] = $function;

            foreach ($function->params as $param) {
                $holders[] = $param;
            }
        }

        return $holders;
    }

    /**
     * @param class-string $class
     * @return list<string>
     */
    private static function getLocationProperties(string $class): array
    {
        return self::$location_properties[$class] ??= array_values(array_map(
            static fn(ReflectionProperty $property): string => $property->name,
            array_filter(
                (new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC),
                static fn(ReflectionProperty $property): bool => !$property->isReadOnly()
                    && $property->getType() instanceof ReflectionNamedType
                    && $property->getType()->getName() === CodeLocation::class,
            ),
        ));
    }

    /**
     * Other storages and the populator refer to the object that exists
     */
    private static function copyProperties(object $from, object $to): void
    {
        /** @var mixed $value */
        foreach (get_object_vars($from) as $name => $value) {
            $to->$name = $value;
        }
    }
}
