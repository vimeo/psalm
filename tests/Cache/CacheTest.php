<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Fiber;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Stmt\Class_;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Progress\VoidProgress;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use ReflectionProperty;
use RuntimeException;
use UnexpectedValueException;

use function array_diff;
use function array_filter;
use function array_keys;
use function array_values;
use function chmod;
use function clearstatcache;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function filesize;
use function fopen;
use function ftruncate;
use function function_exists;
use function glob;
use function hash;
use function ini_set;
use function is_writable;
use function memory_get_usage;
use function microtime;
use function mkdir;
use function pack;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function posix_getrlimit;
use function posix_getuid;
use function posix_setrlimit;
use function preg_match;
use function restore_error_handler;
use function scandir;
use function set_error_handler;
use function sort;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function touch;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const GLOB_ONLYDIR;
use const POSIX_RLIMIT_FSIZE;
use const POSIX_RLIMIT_INFINITY;
use const SIGXFSZ;
use const SIG_DFL;
use const SIG_IGN;
use const WNOHANG;

final class CacheTest extends TestCase
{
    private const KEY = 'src/A.php';

    private const USES_FUNCTION = <<<'PHP'
        <?php
        final class A {
            public function g(): int
            {
                return b();
            }
        }
        PHP;

    private const B_RETURNS_STRING = [
        'src/A.php' => [
            'InvalidReturnStatement: The inferred type \'string\' does not match the declared return type \'int\''
                . ' for A::g',
            'InvalidReturnType: The declared return type \'int\' for A::g is incorrect, got \'string\'',
        ],
    ];

    private const B_IS_UNDEFINED = [
        'src/A.php' => [
            'UndefinedFunction: Function b does not exist, consider enabling the allFunctionsGlobal config option if'
                . ' scanning legacy codebases',
            'MixedReturnStatement: Could not infer a return type',
        ],
    ];

    private const G_RETURNS_A_STRING = [
        'src/A.php' => [
            'InvalidReturnStatement: The inferred type \'\'a\'\' does not match the declared return type \'int\''
                . ' for A::g',
            'InvalidReturnType: The declared return type \'int\' for A::g is incorrect, got \'\'a\'\'',
        ],
    ];

    private const H_GETS_A_NUMERIC_STRING = [
        'src/A.php' => [
            'InvalidArgument: Argument 1 of A::h expects callable[impure]():int, but \'123\' provided',
        ],
    ];

    /** One directory for the class, a cache directory under it for each test */
    private static string $cache_root;

    private string $cache_directory;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];

        self::$cache_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-cache-test-' . uniqid('', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        Config::removeCacheDirectory(self::$cache_root);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        RuntimeCaches::clearAll();

        $this->cache_directory = self::$cache_root . DIRECTORY_SEPARATOR . uniqid('', true);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|write-globals
     */
    #[Override]
    public function tearDown(): void
    {
        RuntimeCaches::clearAll();

        parent::tearDown();
    }

    private function newConfig(): TestConfig
    {
        $config = new TestConfig();
        $config->cache_directory = $this->cache_directory;

        return $config;
    }

    /** @return Cache<string> */
    private function newCache(bool $array_cache = true): Cache
    {
        $config = $this->newConfig();
        $config->array_cache = $array_cache;

        return new Cache($config, 'test');
    }

    private function newParserCacheProvider(): ParserCacheProvider
    {
        return new ParserCacheProvider($this->newConfig());
    }

    /** The directory of the cache: <cache directory>/<subdir>/<config hash> */
    private function entryDirectory(): string
    {
        $paths = glob($this->cache_directory . '/*/*', GLOB_ONLYDIR);

        self::assertNotFalse($paths);
        self::assertCount(1, $paths);

        return $paths[0];
    }

    /** The file of self::KEY */
    private function entryPath(): string
    {
        $path = $this->entryDirectory() . '/' . hash('xxh128', self::KEY);
        self::assertFileExists($path);

        return $path;
    }

    /** @return list<string> sorted */
    private static function namesIn(string $directory): array
    {
        $names = scandir($directory);
        self::assertNotFalse($names);
        $names = array_values(array_diff($names, ['.', '..']));
        sort($names);

        return $names;
    }

    /**
     * The errors an operation raises, as seen by an error handler that does not honor the `@` operator.
     *
     * @return list<string>
     */
    private static function errorsRaisedBy(callable $operation): array
    {
        $errors = [];
        set_error_handler(static function (int $code, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            $operation();
        } finally {
            restore_error_handler();
        }

        return $errors;
    }

    /**
     * @param array<string, list<IssueData>> $issue_data
     * @return array<string, list<string>>
     * @psalm-mutation-free
     */
    private static function normalizeIssueData(array $issue_data): array
    {
        $return = [];
        foreach ($issue_data as $issue_data_per_file) {
            foreach ($issue_data_per_file as $one_issue_data) {
                $file_name = str_replace(DIRECTORY_SEPARATOR, '/', $one_issue_data->file_name);
                $return[$file_name][] = $one_issue_data->type . ': ' . $one_issue_data->message;
            }
        }

        return $return;
    }

    /**
     * @param list<array{
     *     files: array<string, string|null>,
     *     issues?: array<string, list<string>>,
     *     type_coverage?: array{int, int},
     *     cached_issue_files?: list<string>,
     *     analyzed_files?: list<string>,
     *     is_diff?: bool,
     *     new_parser_cache?: bool,
     *     new_storage_caches?: bool,
     * }> $interactions
     * @param bool $is_diff the diff mode, which the command line does not use, unless the interaction says otherwise
     * @param bool $all_global the functions and constants of every file are known in every other file
     */
    #[DataProvider('provideCacheInteractions')]
    #[DataProvider('provideFunctionCacheInteractions')]
    #[DataProvider('provideMoreFunctionCacheInteractions')]
    #[DataProvider('provideGlobalConstantCacheInteractions')]
    public function testCacheInteractions(
        array $interactions,
        bool $is_diff = true,
        bool $all_global = false,
    ): void {
        $all_global_attribute = $all_global ? 'true' : 'false';
        $config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            <<<XML
                <?xml version="1.0"?>
                <psalm allFunctionsGlobal="$all_global_attribute" allConstantsGlobal="$all_global_attribute">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <extraFiles>
                        <directory name="ext" />
                    </extraFiles>
                </psalm>
                XML,
        );
        $config->setIncludeCollector(new IncludeCollector());

        $file_provider = new FakeFileProvider();
        $parser_cache = new ParserCacheProvider($config, CacheMode::Memory);
        $file_storage_cache = new FileStorageCacheProvider($config, '', CacheMode::Memory);
        $classlike_storage_cache = new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory);
        $reference_cache = new FileReferenceCacheProvider($config, '', CacheMode::Memory);
        $project_cache = new ProjectCacheProvider();
        $providers = null;

        foreach ($interactions as $interaction) {
            foreach ($interaction['files'] as $file_path => $file_contents) {
                $file_path = $config->base_dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file_path);
                if ($file_contents === null) {
                    $file_provider->deleteFile($file_path);
                } else {
                    $file_provider->registerFile($file_path, $file_contents);
                }
            }

            // like `--no-file-cache`: the other caches still hold what the previous runs wrote
            if ($interaction['new_parser_cache'] ?? false) {
                $parser_cache = new ParserCacheProvider($config, CacheMode::Memory);
                $providers = null;
            }

            // like `--no-reflection-cache`: the storages are scanned again, not reused as the previous runs populated them
            if ($interaction['new_storage_caches'] ?? false) {
                $file_storage_cache = new FileStorageCacheProvider($config, '', CacheMode::Memory);
                $classlike_storage_cache = new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory);
                $providers = null;
            }

            $providers ??= new Providers(
                $file_provider,
                $parser_cache,
                $file_storage_cache,
                $classlike_storage_cache,
                $reference_cache,
                $project_cache,
            );

            RuntimeCaches::clearAll();

            $start_time = microtime(true);
            $project_analyzer = new ProjectAnalyzer($config, $providers);
            // what the command line does
            $project_analyzer->getCodebase()->all_functions_global = $config->all_functions_global;
            $project_analyzer->getCodebase()->all_constants_global = $config->all_constants_global;
            $project_analyzer->check($config->base_dir, $interaction['is_diff'] ?? $is_diff);
            $project_analyzer->finish($start_time, PSALM_VERSION);

            $issues = self::normalizeIssueData(IssueBuffer::getIssuesData());
            self::assertSame($interaction['issues'] ?? [], $issues);

            if (isset($interaction['type_coverage'])) {
                $codebase = $project_analyzer->getCodebase();
                self::assertSame($interaction['type_coverage'], $codebase->analyzer->getTotalTypeCoverage($codebase));
            }

            if (isset($interaction['cached_issue_files'])) {
                $cached_issue_files = [];
                foreach ($reference_cache->getCachedIssues() ?? [] as $file_path => $_) {
                    $cached_issue_files[] = str_replace(
                        [$config->base_dir . DIRECTORY_SEPARATOR, DIRECTORY_SEPARATOR],
                        ['', '/'],
                        (string) $file_path,
                    );
                }
                sort($cached_issue_files);
                self::assertSame($interaction['cached_issue_files'], $cached_issue_files);
            }

            if (isset($interaction['analyzed_files'])) {
                $analyzed_files = [];
                $base_dir = $config->base_dir . DIRECTORY_SEPARATOR;
                // the stubs are deep scanned too
                foreach ($project_analyzer->getCodebase()->scanner->getScannedFiles() as $file_path => $deep) {
                    if ($deep && str_starts_with($file_path, $base_dir)) {
                        $analyzed_files[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file_path, strlen($base_dir)));
                    }
                }
                sort($analyzed_files);
                self::assertSame($interaction['analyzed_files'], $analyzed_files);
            }
        }
    }

    #[DataProvider('provideSaveItemRetention')]
    public function testSaveItemRetention(CacheMode $mode, bool $array_cache, bool $retained): void
    {
        $config = $this->newConfig();
        $config->array_cache = $array_cache;

        /** @var Cache<string> $cache */
        $cache = new Cache($config, 'test', [], $mode);
        $cache->saveItem('key', 'item', 'hash');

        $in_memory = new ReflectionProperty(Cache::class, 'cache');
        self::assertSame($retained, $in_memory->getValue($cache) !== []);
        self::assertSame('item', $cache->getItem('key', 'hash'));
    }

    /**
     * @return iterable<string, array{CacheMode, bool, bool}>
     * @psalm-pure
     */
    public static function provideSaveItemRetention(): iterable
    {
        yield 'persistent with array cache' => [CacheMode::Persistent, true, true];
        yield 'persistent without array cache' => [CacheMode::Persistent, false, false];
        yield 'not persistent without array cache' => [CacheMode::Memory, false, true];
    }

    #[DataProvider('providePackItem')]
    public function testPackItem(CacheMode $mode, bool $packed): void
    {
        $config = $this->newConfig();
        $config->array_cache = true;

        /** @var Cache<array<string, float>> $cache */
        $cache = new Cache($config, 'test', [], $mode);
        $cache->saveItem(self::KEY, ['item' => 0.1], 'hash');
        $cache->packItem(self::KEY);

        $in_memory = new ReflectionProperty(Cache::class, 'cache');
        $packed_items = new ReflectionProperty(Cache::class, 'packed');
        self::assertSame([], $in_memory->getValue($cache));
        self::assertSame($packed, $packed_items->getValue($cache) !== []);
        self::assertSame('hash', $cache->getHash(self::KEY));
        self::assertTrue($cache->hasItem(self::KEY));
        self::assertNull($cache->getItem(self::KEY, 'other hash'));
        self::assertSame($packed, $packed_items->getValue($cache) !== []);

        self::assertSame(['item' => 0.1], $cache->getItem(self::KEY, 'hash'));
        self::assertSame(['item' => 0.1], $cache->getItem(self::KEY, null));
        // each read got a copy of its own
        self::assertSame($packed, $packed_items->getValue($cache) !== []);

        $cache->unpackItem(self::KEY);
        self::assertSame([], $packed_items->getValue($cache));
        self::assertSame([self::KEY => ['hash', ['item' => 0.1]]], $in_memory->getValue($cache));

        // packed again, then the file changes
        $cache->packItem(self::KEY);
        $cache->saveItem(self::KEY, ['item' => 0.2], 'new hash');
        self::assertSame([], $packed_items->getValue($cache));
        self::assertSame(['item' => 0.2], $cache->getItem(self::KEY, 'new hash'));
        self::assertNull($cache->getItem(self::KEY, 'hash'));
    }

    /**
     * @return iterable<string, array{CacheMode, bool}>
     * @psalm-pure
     */
    public static function providePackItem(): iterable
    {
        yield 'persistent: read again from disk' => [CacheMode::Persistent, false];
        yield 'not persistent: kept serialized' => [CacheMode::Memory, true];
        yield 'read-only: kept serialized' => [CacheMode::ReadOnly, true];
    }

    public function testEvictItemDropsAPackedItem(): void
    {
        /** @var Cache<string> $cache */
        $cache = new Cache($this->newConfig(), 'test', [], CacheMode::Memory);
        $cache->saveItem(self::KEY, 'item', 'hash');
        $cache->packItem(self::KEY);
        $cache->evictItem(self::KEY);

        self::assertNull($cache->getItem(self::KEY, 'hash'));
        self::assertFalse($cache->hasItem(self::KEY));
    }

    /**
     * FileReferenceProvider::loadReferenceCache() reads each item once and keeps its own copy: the cache keeps it only
     * where the disk doesn't, serialized
     */
    #[DataProvider('provideReferenceCacheReadsPackTheirItems')]
    public function testReferenceCacheReadsPackTheirItems(CacheMode $mode, bool $packed): void
    {
        self::saveReferenceCache(new FileReferenceCacheProvider($this->newConfig(), ''));
        $reader = new FileReferenceCacheProvider($this->newConfig(), '', $mode);
        self::saveReferenceCache($reader);

        $read = static fn(): array => [
            $reader->getCachedFileReferences(),
            $reader->getCachedClassLikeFiles(),
            $reader->getCachedMethodDependencies(),
            $reader->getCachedMixedMemberNameReferences(),
            $reader->getCachedMethodParamUses(),
            $reader->getCachedIssues(),
            $reader->getCachedCodeUseGraph(),
            $reader->getAnalyzedMethodCache(),
            $reader->getFileMapCache(),
            $reader->getTypeCoverage(),
        ];
        $expected = [
            ['a.php' => ['i' => ['b.php']]],
            ['a' => 'a.php'],
            ['a::foo' => ['b::bar' => true]],
            ['foo' => ['a.php' => true]],
            ['a::foo' => [0 => ['b::bar' => '$x']]],
            ['a.php' => []],
            ['edges' => [], 'node_files' => ['a::foo' => 'a.php'], 'mutation_info' => []],
            ['a.php' => ['a::foo' => 1]],
            ['a.php' => [[], [], []]],
            ['a.php' => [1, 2]],
        ];
        self::assertSame($expected, $read());

        $cache = (new ReflectionProperty(FileReferenceCacheProvider::class, 'cache'))->getValue($reader);
        self::assertInstanceOf(Cache::class, $cache);
        self::assertSame([], (new ReflectionProperty(Cache::class, 'cache'))->getValue($cache));
        self::assertCount($packed ? 10 : 0, (array) (new ReflectionProperty(Cache::class, 'packed'))->getValue($cache));

        self::assertSame($expected, $read());
    }

    /**
     * @return iterable<string, array{CacheMode, bool}>
     * @psalm-pure
     */
    public static function provideReferenceCacheReadsPackTheirItems(): iterable
    {
        yield 'persistent: the disk holds them' => [CacheMode::Persistent, false];
        yield 'read-only' => [CacheMode::ReadOnly, true];
        yield 'memory' => [CacheMode::Memory, true];
    }

    /** The language server, and each check() of a process, loads the reference cache again */
    #[DataProvider('provideCacheModes')]
    public function testReferenceCacheLoadsAgainAfterItsItemsArePacked(CacheMode $mode): void
    {
        $cache = new FileReferenceCacheProvider($this->newConfig(), '', $mode);
        self::saveReferenceCache($cache);
        $file_provider = new FakeFileProvider();
        $file_provider->registerFile('a.php', '<?php');
        $provider = new FileReferenceProvider($file_provider, $cache);

        for ($i = 0; $i < 2; $i++) {
            self::assertTrue($provider->loadReferenceCache());
            self::assertSame(['a::foo' => ['b::bar' => true]], $provider->getAllMethodDependencies());
            self::assertSame(['foo' => ['a.php' => true]], $provider->getAllReferencesToMixedMemberNames());
            self::assertSame(['a::foo' => [0 => ['b::bar' => '$x']]], $provider->getAllMethodParamUses());
            self::assertSame(['a.php' => [1, 2]], $provider->getTypeCoverage());
        }
    }

    /**
     * @return iterable<string, array{CacheMode}>
     * @psalm-pure
     */
    public static function provideCacheModes(): iterable
    {
        yield 'persistent' => [CacheMode::Persistent];
        yield 'read-only' => [CacheMode::ReadOnly];
        yield 'memory' => [CacheMode::Memory];
    }

    /** The items have no hash: the loose record a run writes after --consolidate-cache replaces the consolidated one */
    public function testReferenceCacheReadsTheItemWrittenAfterConsolidation(): void
    {
        $writer = new FileReferenceCacheProvider($this->newConfig(), '');
        $writer->setCachedMethodDependencies(['a::foo' => ['b::old' => true]]);
        $writer->consolidate();
        $writer->setCachedMethodDependencies(['a::foo' => ['b::new' => true]]);

        self::assertSame(['a::foo' => ['b::new' => true]], $writer->getCachedMethodDependencies());
        self::assertSame(['a::foo' => ['b::new' => true]], $writer->getCachedMethodDependencies());

        $next_run = new FileReferenceCacheProvider($this->newConfig(), '');
        self::assertSame(['a::foo' => ['b::new' => true]], $next_run->getCachedMethodDependencies());
    }

    private static function saveReferenceCache(FileReferenceCacheProvider $cache): void
    {
        $cache->setCachedFileReferences(['a.php' => ['i' => ['b.php']]]);
        $cache->setCachedClassLikeFiles(['a' => 'a.php']);
        $cache->setCachedMethodDependencies(['a::foo' => ['b::bar' => true]]);
        $cache->setCachedMixedMemberNameReferences(['foo' => ['a.php' => true]]);
        $cache->setCachedMethodParamUses(['a::foo' => [0 => ['b::bar' => '$x']]]);
        $cache->setCachedIssues(['a.php' => []]);
        $cache->setCachedCodeUseGraph(['edges' => [], 'node_files' => ['a::foo' => 'a.php'], 'mutation_info' => []]);
        $cache->setAnalyzedMethodCache(['a.php' => ['a::foo' => 1]]);
        $cache->setFileMapCache(['a.php' => [[], [], []]]);
        $cache->setTypeCoverage(['a.php' => [1, 2]]);
    }

    /**
     * The statements of a scanned file wait for its analysis serialized, except where the next run diffs them or
     * a server reads them again
     */
    #[DataProvider('provideStatementsAfterTheScan')]
    public function testStatementsAfterTheScan(
        bool $diff_methods,
        bool $language_server,
        bool $server_mode,
        bool $packed,
    ): void {
        $config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            <<<'XML'
                <?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>
                XML,
        );
        $config->setIncludeCollector(new IncludeCollector());
        $file_path = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php';
        $file_provider = new FakeFileProvider();
        $file_provider->registerFile($file_path, '<?php function f(): float { return 0.1; }');
        $parser_cache_provider = new class ($config, CacheMode::Memory) extends ParserCacheProvider {
            /** @var list<string> */
            public array $unpacked = [];

            #[Override]
            public function unpackStatements(string $file_path): void
            {
                $this->unpacked[] = $file_path;
                parent::unpackStatements($file_path);
            }
        };

        RuntimeCaches::clearAll();
        $codebase = (new ProjectAnalyzer($config, new Providers(
            $file_provider,
            $parser_cache_provider,
            new FileStorageCacheProvider($config, '', CacheMode::Memory),
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        )))->getCodebase();
        $codebase->diff_methods = $diff_methods;
        $codebase->language_server = $language_server;
        $codebase->server_mode = $server_mode;
        $codebase->scanner->addFilesToDeepScan([$file_path => $file_path]);
        $codebase->scanFiles();

        /** @var Cache<array> $stmt_cache */
        $stmt_cache = (new ReflectionProperty(ParserCacheProvider::class, 'stmtCache'))->getValue($parser_cache_provider);
        self::assertSame(
            $packed,
            isset((new ReflectionProperty(Cache::class, 'packed'))->getValue($stmt_cache)[$file_path]),
        );
        self::assertSame(
            !$packed,
            isset((new ReflectionProperty(Cache::class, 'cache'))->getValue($stmt_cache)[$file_path]),
        );
        self::assertCount(1, $codebase->getStatementsForFile($file_path));

        // the analysis of the file reads them unpacked
        Analyzer::analysisWorker($config, new VoidProgress(), $file_path);
        self::assertSame([$file_path], $parser_cache_provider->unpacked);
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool}>
     * @psalm-pure
     */
    public static function provideStatementsAfterTheScan(): iterable
    {
        yield 'packed' => [false, false, false, true];
        yield 'kept for the diff' => [true, false, false, false];
        yield 'kept for the language server' => [false, true, false, false];
        yield 'kept for the server mode' => [false, false, true, false];
    }

    /** Callers such as ParserCacheProvider keep the previous file contents as the hash to compare them */
    public function testGetHashReturnsTheStoredHashAndNotThePayload(): void
    {
        $this->newCache()->saveItem(self::KEY, 'the payload', 'the hash');

        // A fresh instance, so the in-memory cache cannot mask a bad disk read
        self::assertSame('the hash', $this->newCache()->getHash(self::KEY));
    }

    /** getHash() is called for every file of a run, so it must not read the payload */
    public function testGetHashReadsOnlyTheHeader(): void
    {
        $this->newCache()->saveItem(self::KEY, str_repeat('payload', 100), 'the hash');

        $path = $this->entryPath();
        $entry = file_get_contents($path);
        self::assertNotFalse($entry);
        file_put_contents($path, substr($entry, 0, 28 + strlen('the hash') + strlen(self::KEY) + 5));

        $cache = $this->newCache();
        self::assertSame('the hash', $cache->getHash(self::KEY));
        self::assertNull($cache->getItem(self::KEY, 'the hash'));
    }

    /** A warm run takes what each library stub declares from the index of the run before, if the stubs are the same */
    public function testLibraryStubIndexIsReadForTheSameStubs(): void
    {
        $index = ['/stubs/vendor/package.phpstub' => [['Vendor\Client'], ['vendor\get']]];
        $this->newParserCacheProvider()->saveLibraryStubIndex('/stubs', 'hash of the stubs', $index);

        // A fresh instance, so the in-memory cache cannot mask a bad disk read
        $provider = $this->newParserCacheProvider();
        self::assertSame($index, $provider->loadLibraryStubIndex('/stubs', 'hash of the stubs'));
        self::assertNull($provider->loadLibraryStubIndex('/stubs', 'hash of other stubs'));
        self::assertNull($provider->loadLibraryStubIndex('/other/stubs', 'hash of the stubs'));
        self::assertNull(
            (new ParserCacheProvider($this->newConfig(), CacheMode::Memory))
                ->loadLibraryStubIndex('/stubs', 'hash of the stubs'),
        );
    }

    /** The parser cache is not keyed by composer.lock, which also changes when the PHP version of the project does */
    public function testStatementsAreKeyedByTheAnalysedPhpVersion(): void
    {
        $config = $this->newConfig();
        $config->analysis_php_version = '8.4';
        (new ParserCacheProvider($config))->saveStatementsToCache(self::KEY, 'hash', [], []);

        self::assertNotNull((new ParserCacheProvider($config))->loadStatementsFromCache(self::KEY, 'hash'));

        $config->analysis_php_version = '7.4';
        self::assertNull((new ParserCacheProvider($config))->loadStatementsFromCache(self::KEY, 'hash'));
    }

    /** A storage can hold what a file of another package declares */
    public function testStoragesAreNotReadAfterTheLockFileChanges(): void
    {
        $this->writeToEachCache();

        self::assertNull(
            (new FileStorageCacheProvider($this->newConfig(), 'another lock'))
                ->getLatestFromCache(self::KEY, 'contents'),
        );
    }

    /** A new checkout or copy of the same Psalm has other mtimes */
    #[DataProvider('providerFilesOfPsalmThatKeyACache')]
    public function testCacheIsReadAfterAFileOfPsalmIsTouched(string $file, string $cache): void
    {
        $this->writeToEachCache();
        self::assertContains($cache, $this->readableCaches());

        $path = dirname(__DIR__, 2) . '/src/Psalm/' . $file;
        $mtime = filemtime($path);
        self::assertNotFalse($mtime);
        try {
            self::assertTrue(touch($path, $mtime - 10));
            clearstatcache();

            self::assertContains($cache, $this->readableCaches());
        } finally {
            touch($path, $mtime);
            clearstatcache();
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerFilesOfPsalmThatKeyACache(): iterable
    {
        yield 'statements' => ['Internal/Provider/StatementsProvider.php', 'statements'];
        yield 'libraryStubs' => ['Config.php', 'library stubs'];
        yield 'fileStorage' => ['Storage/FileStorage.php', 'file storage'];
        yield 'classLikeStorage' => ['Storage/ClassLikeStorage.php', 'class-like storage'];
    }

    private function writeToEachCache(): void
    {
        $config = $this->newConfig();
        $this->newParserCacheProvider()->saveStatementsToCache(self::KEY, 'hash', [], []);
        $this->newParserCacheProvider()->saveLibraryStubIndex('/stubs', 'hash', []);
        (new FileStorageCacheProvider($config, ''))->writeToCache(new FileStorage(self::KEY), 'contents');
        (new ClassLikeStorageCacheProvider($config, ''))
            ->writeToCache(new ClassLikeStorage('A'), self::KEY, 'contents');
    }

    /** @return list<string> the caches that new providers read what writeToEachCache() wrote from */
    private function readableCaches(): array
    {
        $config = $this->newConfig();

        return array_keys(array_filter([
            'statements' => $this->newParserCacheProvider()->loadStatementsFromCache(self::KEY, 'hash') !== null,
            'library stubs' => $this->newParserCacheProvider()->loadLibraryStubIndex('/stubs', 'hash') !== null,
            'file storage' => (new FileStorageCacheProvider($config, ''))
                ->getLatestFromCache(self::KEY, 'contents') !== null,
            'class-like storage' => (new ClassLikeStorageCacheProvider($config, ''))
                ->getLatestFromCache('a', self::KEY, 'contents') !== null,
        ]));
    }

    public function testHashFilesSeesAChangeThatKeepsTheMtime(): void
    {
        mkdir($this->cache_directory, 0777, true);
        $path = $this->cache_directory . '/Source.php';
        file_put_contents($path, '<?php // 1');
        touch($path, 1_000_000_000);
        $before = Cache::hashFiles([$path]);

        file_put_contents($path, '<?php // 2');
        touch($path, 1_000_000_000);
        clearstatcache();

        self::assertNotSame($before, Cache::hashFiles([$path]));
    }

    public function testHashFilesRejectsAFileItCannotRead(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Missing.php must be readable');

        Cache::hashFiles([$this->cache_directory . '/Missing.php']);
    }

    public function testMissesRaiseNoWarning(): void
    {
        $cache = $this->newCache();

        self::assertSame([], self::errorsRaisedBy(static function () use ($cache): void {
            self::assertNull($cache->getHash(self::KEY));
            self::assertNull($cache->getItem(self::KEY));
            self::assertNull($cache->getItem(self::KEY, null));
            self::assertFalse($cache->hasItem(self::KEY));
        }));
    }

    /** A write that fails must leave the previous entry as it was, and no temporary file behind */
    public function testFailedWriteKeepsThePreviousEntry(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            // chmod() only toggles the read-only attribute there, which does not stop files being created in it
            self::markTestSkipped('A directory cannot be made unwritable on Windows');
        }

        $cache = $this->newCache();
        $cache->saveItem(self::KEY, 'old payload', 'old hash');

        $directory = $this->entryDirectory();
        $names = self::namesIn($directory);
        chmod($directory, 0555);
        if (is_writable($directory)) {
            chmod($directory, 0755);
            self::markTestSkipped('The directory stays writable (running as root?)');
        }

        try {
            @$cache->saveItem(self::KEY, 'new payload', 'new hash');
            self::fail('The write must be reported');
        } catch (RuntimeException) {
            // the entry could not be written
        } finally {
            chmod($directory, 0755);
        }

        self::assertSame($names, self::namesIn($directory));
        self::assertNull($this->newCache()->getItem(self::KEY, 'new hash'));
        self::assertSame('old hash', $this->newCache()->getHash(self::KEY));
        self::assertSame('old payload', $this->newCache()->getItem(self::KEY, 'old hash'));
    }

    /**
     * A full disk or a file size limit: the writer must report it and not leave the half-written file,
     * whether the header or the payload is the part that does not fit.
     */
    #[DataProvider('provideFileSizeLimits')]
    public function testShortWriteIsReportedAndLeavesNoTemporaryFile(int $limit): void
    {
        if (!function_exists('posix_setrlimit') || !function_exists('pcntl_signal')) {
            self::markTestSkipped('pcntl and posix are required to limit the size of a file');
        }

        $cache = $this->newCache();
        $cache->saveItem(self::KEY, 'old payload', 'old hash');
        $names = self::namesIn($this->entryDirectory());

        $limits = posix_getrlimit();
        self::assertNotFalse($limits);
        $soft = $limits['soft filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $limits['soft filesize'];
        $hard = $limits['hard filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $limits['hard filesize'];

        try {
            // writing beyond the limit fails with an error instead of killing the process
            pcntl_signal(SIGXFSZ, SIG_IGN);
            self::assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, $limit, $hard));

            // PHP also reports the failed write as a notice
            set_error_handler(static fn(): bool => true);
            try {
                $cache->saveItem(self::KEY, str_repeat('x', 100_000), 'new hash');
                self::fail('The write must be reported');
            } catch (RuntimeException) {
                // the record could not be written
            } finally {
                restore_error_handler();
            }
        } finally {
            self::assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $hard));
            pcntl_signal(SIGXFSZ, SIG_DFL);
        }

        self::assertSame($names, self::namesIn($this->entryDirectory()));
        self::assertSame('old payload', $this->newCache()->getItem(self::KEY, 'old hash'));
    }

    /**
     * @return iterable<string, list{int}>
     * @psalm-pure
     */
    public static function provideFileSizeLimits(): iterable
    {
        yield 'the header fits, the payload does not' => [1024];
        yield 'the header does not fit' => [10];
    }

    /**
     * Where an open file cannot be replaced (Windows) the rename fails. Here the entry is a directory.
     * The write is skipped without a warning or an exception, and without a temporary file.
     */
    public function testWriteIsSkippedWhenTheEntryCannotBeReplaced(): void
    {
        $cache = $this->newCache();
        $directory = $this->entryDirectory();
        mkdir($directory . '/' . hash('xxh128', self::KEY));

        self::assertSame([], self::errorsRaisedBy(static function () use ($cache): void {
            $cache->saveItem(self::KEY, 'payload', 'hash');
        }));

        $expected = [hash('xxh128', self::KEY), 'lock'];
        sort($expected);
        self::assertSame($expected, self::namesIn($directory));
        // the next lookup in this process does not have to read the disk for it
        self::assertSame('payload', $cache->getItem(self::KEY, 'hash'));
    }

    /** A writer that died before renaming leaves its file behind: it is not the entry, whatever it holds */
    public function testTemporaryFileIsNeverReadAsTheEntry(): void
    {
        $this->newCache()->saveItem(self::KEY, 'the payload', 'the hash');
        $path = $this->entryPath();
        $record = file_get_contents($path);
        self::assertNotFalse($record);
        unlink($path);
        file_put_contents($path . '.0123456789abcdef.tmp', $record);

        $cache = $this->newCache();
        self::assertNull($cache->getHash(self::KEY));
        self::assertNull($cache->getItem(self::KEY, 'the hash'));
        self::assertNull($cache->getItem(self::KEY, null));
        self::assertFalse($cache->hasItem(self::KEY));
    }

    /**
     * A writer that died mid-write leaves a file that is empty or shorter than it declares. Reading,
     * consolidating and checking for changes must treat it as a miss and not throw.
     */
    #[DataProvider('provideUnusableEntries')]
    public function testUnusableEntryIsAMiss(string $entry): void
    {
        $this->newParserCacheProvider()->saveStatementsToCache(self::KEY, 'the hash', [], []);
        file_put_contents($this->entryPath(), $entry);

        $provider = $this->newParserCacheProvider();

        self::assertNull($provider->getHash(self::KEY));
        self::assertNull($provider->loadStatementsFromCache(self::KEY, null));
        self::assertNull($provider->loadStatementsFromCache(self::KEY, 'the hash'));
        self::assertTrue($provider->hasChanged(self::KEY, 'the hash'));

        $provider->consolidate();

        self::assertNull($this->newParserCacheProvider()->getHash(self::KEY));
    }

    /**
     * Run in a fiber, as the workers do, whose stack is smaller than the one of the main thread
     */
    #[DataProvider('provideExpressionsNestingTooDeepToSerialize')]
    public function testStatementsNestingTooDeepToSerializeAreParsedAgain(string $expression): void
    {
        $file_path = self::$src_dir_path . 'Acme.php';
        $contents = "<?php \$a = $expression; class Acme { public function f(): void {} }";
        $changed_contents = "<?php \$a = $expression; class Acme { public function f(): int { return 1; } }";
        $files = new FakeFileProvider();
        $files->registerFile($file_path, $contents);

        $fiber = new Fiber(function () use ($files, $file_path, $contents, $changed_contents): void {
            (new StatementsProvider($files, $this->newParserCacheProvider()))
                ->getStatementsForFile($file_path, 8_02_00, true);

            $cache = $this->newParserCacheProvider();
            $provider = new StatementsProvider($files, $cache);
            $stmts = $provider->getStatementsForFile($file_path, 8_02_00, true);

            self::assertCount(2, $stmts);
            self::assertInstanceOf(Class_::class, $stmts[1]);
            self::assertSame([$file_path => []], $provider->getDiffMap());
            self::assertFalse($cache->hasChanged($file_path, $contents));
            self::assertTrue($cache->hasChanged($file_path, $changed_contents));

            $files->setContents($file_path, $changed_contents);
            $provider->getStatementsForFile($file_path, 8_02_00, true);

            self::assertArrayHasKey('acme::f', $provider->getChangedMembers()[$file_path] ?? []);
        });
        $fiber->start();

        self::assertTrue($fiber->isTerminated());
    }

    /**
     * @return iterable<string, list{string}>
     * @psalm-pure
     */
    public static function provideExpressionsNestingTooDeepToSerialize(): iterable
    {
        yield 'arrays' => [str_repeat('array(', 1_500) . '1' . str_repeat(')', 1_500)];
        yield 'concatenations' => ['"a"' . str_repeat(' . "a"', 3_000)];
    }

    /**
     * The storages hold the type, or the expression to resolve later, of constants and default values
     */
    #[DataProvider('provideCodeWhoseValuesNestTooDeepToSerialize')]
    public function testStoragesOfValuesNestingTooDeepToSerializeAreCached(string $code): void
    {
        $file_path = self::$src_dir_path . 'D.php';
        $this->project_analyzer->setPhpVersion('8.2', 'tests');
        $this->addFile($file_path, $code);

        $fiber = new Fiber(function () use ($file_path, $code): void {
            $codebase = $this->project_analyzer->getCodebase();
            $codebase->scanFiles();
            $config = $this->newConfig();

            (new FileStorageCacheProvider($config, ''))
                ->writeToCache($codebase->file_storage_provider->get($file_path), $code);
            (new ClassLikeStorageCacheProvider($config, ''))
                ->writeToCache($codebase->classlike_storage_provider->get('D'), $file_path, $code);

            self::assertNotNull((new FileStorageCacheProvider($config, ''))->getLatestFromCache($file_path, $code));
            self::assertNotNull(
                (new ClassLikeStorageCacheProvider($config, ''))->getLatestFromCache('d', $file_path, $code),
            );
        });
        $fiber->start();

        self::assertTrue($fiber->isTerminated());
    }

    /**
     * @return iterable<string, list{string}>
     * @psalm-pure
     */
    public static function provideCodeWhoseValuesNestTooDeepToSerialize(): iterable
    {
        $arrays = str_repeat('array(', 1_500) . '1' . str_repeat(')', 1_500);
        $concatenations = 'E::A' . str_repeat(' . "a"', 3_000);

        yield 'class constant' => ["<?php class D { const X = $arrays; }"];
        yield 'class constant with an enum case' => [
            "<?php enum E { case Y; } class D { const X = array(E::Y, $arrays); }",
        ];
        yield 'class constant concatenating another one' => [
            "<?php class D { const X = $concatenations; } class E { const A = 'a'; }",
        ];
        yield 'default value' => ["<?php class D { function f(array \$x = $arrays): void {} }"];
        yield 'global constant' => ["<?php const X = $arrays; class D {}"];
    }

    /**
     * @return iterable<string, list{string}>
     * @psalm-pure
     */
    public static function provideUnusableEntries(): iterable
    {
        $checksum = str_repeat("\0", 16);

        yield 'empty' => [''];
        yield 'shorter than the prefix' => ["\x01\x02"];
        yield 'prefix only' => [pack('VVV', 8, strlen(self::KEY), 0) . $checksum];
        yield 'declared hash length overruns the file' => [
            pack('VVV', 4096, strlen(self::KEY), 0) . $checksum . 'the hash' . self::KEY,
        ];
        yield 'declared hash length of 4 GiB' => [
            pack('VVV', 0xFFFFFFFF, strlen(self::KEY), 0) . $checksum . 'the hash' . self::KEY,
        ];
        yield 'key one byte short' => [
            pack('VVV', 8, strlen(self::KEY), 0) . $checksum . 'the hash' . substr(self::KEY, 1),
        ];
        yield 'key of another length' => [
            pack('VVV', 8, strlen(self::KEY) - 1, 0) . $checksum . 'the hash' . substr(self::KEY, 1),
        ];
        yield 'other key' => [
            pack('VVV', 8, strlen(self::KEY), 0) . $checksum . 'the hash' . 'src/B.php',
        ];
    }

    /**
     * A header that declares a few gigabytes must not make the reader allocate them: that is a fatal
     * error, not a miss. The memory limit is lowered in a child process, where a fatal error is no
     * more than the status it exits with.
     */
    public function testDeclaredLengthIsNotAllocatedBeforeItIsKnownToBeInTheFile(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl_fork() is unavailable');
        }

        $this->newCache()->saveItem(self::KEY, 'the payload', 'the hash');
        file_put_contents(
            $this->entryPath(),
            pack('VVV', 0xFFFFFFFF, strlen(self::KEY), 0) . str_repeat("\0", 16) . 'the hash' . self::KEY,
        );
        $cache = $this->newCache();

        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            // the child must never fall through to PHPUnit
            $status = 1;
            try {
                ini_set('memory_limit', (string) (memory_get_usage() + 32 * 1024 * 1024));
                self::assertNull($cache->getHash(self::KEY));
                self::assertNull($cache->getItem(self::KEY, null));
                $status = 0;
            } finally {
                exit($status);
            }
        }

        pcntl_waitpid($pid, $wait_status);
        self::assertTrue(pcntl_wifexited($wait_status));
        self::assertSame(0, pcntl_wexitstatus($wait_status));
    }

    /** A consolidated data file cut short keeps its index, which gives each record the length it had */
    public function testConsolidatedDeclaredLengthIsNotAllocatedBeyondTheFile(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl_fork() is unavailable');
        }

        $hash_length = 40 * 1024 * 1024;
        $cache = $this->newCache();
        $cache->saveItem(self::KEY, 'the payload', str_repeat('h', $hash_length));
        $cache->consolidate();
        unset($cache);

        $data_files = glob($this->entryDirectory() . '/consolidated-*.data');
        self::assertNotFalse($data_files);
        self::assertCount(1, $data_files);
        // cut inside the hash: the prefix that declares it stays
        $size = filesize($data_files[0]);
        self::assertNotFalse($size);
        $handle = fopen($data_files[0], 'r+');
        self::assertNotFalse($handle);
        ftruncate($handle, $size - $hash_length);
        fclose($handle);
        $cache = $this->newCache();

        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            // the child must never fall through to PHPUnit
            $status = 1;
            try {
                ini_set('memory_limit', (string) (memory_get_usage() + 32 * 1024 * 1024));
                self::assertNull($cache->getHash(self::KEY));
                $status = 0;
            } finally {
                exit($status);
            }
        }

        pcntl_waitpid($pid, $wait_status);
        self::assertTrue(pcntl_wifexited($wait_status));
        self::assertSame(0, pcntl_wexitstatus($wait_status));
    }

    /** A crashed writer, or a full disk, can leave any prefix of an entry behind. */
    public function testEveryPrefixOfAnEntryIsAMiss(): void
    {
        $this->newCache()->saveItem(self::KEY, 'the payload', 'the hash');

        $path = $this->entryPath();
        $entry = file_get_contents($path);
        self::assertNotFalse($entry);

        // getHash() reads the header only, so it cannot tell that the payload after it is cut short
        $header_length = 28 + strlen('the hash') + strlen(self::KEY);
        for ($length = 0; $length < strlen($entry); ++$length) {
            file_put_contents($path, substr($entry, 0, $length));

            $cache = $this->newCache();
            self::assertNull($cache->getItem(self::KEY, 'the hash'), "prefix of $length bytes");
            self::assertNull($cache->getItem(self::KEY, null), "prefix of $length bytes");
            self::assertSame(
                $length < $header_length ? null : 'the hash',
                $cache->getHash(self::KEY),
                "prefix of $length bytes",
            );
        }

        file_put_contents($path, $entry);
        self::assertSame('the payload', $this->newCache()->getItem(self::KEY, 'the hash'));
    }

    /** Two writers that interleave, or a reader that overlaps a writer, can see bytes of different entries */
    public function testEntryWithAChangedPayloadByteIsAMiss(): void
    {
        $this->newCache()->saveItem(self::KEY, 'the payload', 'the hash');

        $path = $this->entryPath();
        $entry = file_get_contents($path);
        self::assertNotFalse($entry);

        $last = strlen($entry) - 1;
        $entry[$last] = $entry[$last] === 'x' ? 'y' : 'x';
        file_put_contents($path, $entry);

        self::assertNull($this->newCache()->getItem(self::KEY, 'the hash'));
        self::assertNull($this->newCache()->getItem(self::KEY, null));
    }

    /**
     * Another process rewrites an entry over and over while this one reads it. Every read must either
     * miss or return the item that belongs to the hash it came with: never an exception or a warning, and
     * never the hash of one write with the payload of another.
     */
    public function testReadingWhileAnotherProcessRewritesTheEntry(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl_fork() is unavailable');
        }

        // built before forking so that the child does not set anything up; the reader keeps
        // nothing in memory, so that every read goes to the disk
        $writer = $this->newCache();
        $reader = $this->newCache(false);
        $writer->saveItem(self::KEY, self::item(0), 'hash 0');

        $writes = 3_000;
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            // the child must never fall through to PHPUnit
            $status = 1;
            try {
                for ($i = 1; $i <= $writes; ++$i) {
                    $writer->saveItem(self::KEY, self::item($i), 'hash ' . $i);
                }
                $status = 0;
            } finally {
                exit($status);
            }
        }

        $hits = 0;
        $wait_status = 0;
        $errors = self::errorsRaisedBy(static function () use ($reader, $pid, &$hits, &$wait_status): void {
            do {
                $done = pcntl_waitpid($pid, $wait_status, WNOHANG) === $pid;

                for ($i = 0; $i < 50; ++$i) {
                    $hash = $reader->getHash(self::KEY);
                    self::assertTrue($hash === null || preg_match('/^hash \d+$/', $hash) === 1);

                    $item = $reader->getItem(self::KEY, $hash);
                    if ($item === null) {
                        continue;
                    }

                    ++$hits;
                    $written = (int) explode(':', $item, 2)[0];
                    self::assertSame(self::item($written), $item);
                    if ($hash !== null) {
                        self::assertSame('hash ' . $written, $hash);
                    }
                }
            } while (!$done);
        });

        self::assertSame([], $errors);
        self::assertTrue(pcntl_wifexited($wait_status) && pcntl_wexitstatus($wait_status) === 0);
        self::assertGreaterThan(0, $hits);
        self::assertSame(self::item($writes), $this->newCache()->getItem(self::KEY, 'hash ' . $writes));
    }

    /**
     * Processes that write the same entry at the same time: what is left is one of the items that were
     * written, whole, and no file but the entry (and the lock) remains.
     */
    public function testConcurrentWritersLeaveAValidEntry(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl_fork() is unavailable');
        }

        $writers = 4;
        $writes = 1_500;
        $caches = [];
        for ($w = 0; $w < $writers; ++$w) {
            $caches[$w] = $this->newCache();
        }

        $pids = [];
        foreach ($caches as $w => $cache) {
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid);
            if ($pid === 0) {
                // the child must never fall through to PHPUnit
                $status = 1;
                try {
                    for ($i = 1; $i <= $writes; ++$i) {
                        $written = $i * $writers + $w;
                        $cache->saveItem(self::KEY, self::item($written), 'hash ' . $written);
                    }
                    $status = 0;
                } finally {
                    exit($status);
                }
            }
            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $wait_status);
            self::assertTrue(pcntl_wifexited($wait_status) && pcntl_wexitstatus($wait_status) === 0);
        }

        $reader = $this->newCache();
        $hash = $reader->getHash(self::KEY);
        self::assertNotNull($hash);
        $item = $reader->getItem(self::KEY, $hash);
        self::assertNotNull($item, 'the entry is torn');
        $written = (int) explode(':', $item, 2)[0];
        self::assertSame(self::item($written), $item);
        self::assertSame('hash ' . $written, $hash);

        $expected = [hash('xxh128', self::KEY), 'lock'];
        sort($expected);
        self::assertSame($expected, self::namesIn($this->entryDirectory()));
    }

    /**
     * Items of different sizes, so that a rewrite changes the length of the entry
     *
     * @psalm-pure
     */
    private static function item(int $i): string
    {
        return $i . ':' . str_repeat('x', ($i * 7) % 20_000);
    }

    public function testExistingCacheDirectoryDoesNotRaiseAWarning(): void
    {
        $this->newCache();

        $errors = [];
        set_error_handler(static function (int $code, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            // the second instance finds the directory created by the first one
            $this->newCache();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $errors);
    }

    public function testReadOnlyCacheCreatesNothing(): void
    {
        $config = $this->newConfig();

        self::assertSame($this->cache_directory, CacheMode::ReadOnly->getDirectory($config));

        /** @var Cache<string> $cache */
        $cache = new Cache($config, 'test', [], CacheMode::ReadOnly);
        $cache->saveItem(self::KEY, 'contents', 'hash');
        $cache->consolidate();

        self::assertSame('contents', $cache->getItem(self::KEY, 'hash'));
        self::assertDirectoryDoesNotExist($this->cache_directory);
    }

    public function testReadOnlyCacheReadsEntriesAndWritesNone(): void
    {
        $this->newCache()->saveItem(self::KEY, 'written', 'hash');
        $files_before = scandir($this->entryDirectory());

        $cache = $this->newReadOnlyCache();

        self::assertSame('written', $cache->getItem(self::KEY, 'hash'));

        $cache->saveItem(self::KEY, 'kept in memory', 'other hash');
        $cache->saveItem('src/B.php', 'kept in memory');
        $cache->consolidate();

        self::assertSame($files_before, scandir($this->entryDirectory()));
        self::assertSame('written', $this->newCache()->getItem(self::KEY, 'hash'));
        self::assertSame('kept in memory', $cache->getItem('src/B.php'));
    }

    public function testReadOnlyCacheWithoutArrayCacheKeepsWhatItIsGivenInMemory(): void
    {
        $cache = $this->newReadOnlyCache(false);
        $cache->saveItem(self::KEY, 'kept in memory', 'hash');

        self::assertSame('kept in memory', $cache->getItem(self::KEY, 'hash'));
        self::assertDirectoryDoesNotExist($this->cache_directory);
    }

    public function testReadOnlyCacheReadsAConsolidatedCache(): void
    {
        $cache = $this->newCache();
        $cache->saveItem(self::KEY, 'consolidated', 'hash');
        $cache->consolidate();

        self::assertSame('consolidated', $this->newReadOnlyCache()->getItem(self::KEY, 'hash'));
    }

    public function testReadOnlyCacheKeepsTheItemItWasGivenWhenItReadsAnOlderOne(): void
    {
        $this->newCache()->saveItem(self::KEY, 'written', 'old hash');

        $cache = $this->newReadOnlyCache();
        $cache->saveItem(self::KEY, 'kept in memory', 'new hash');

        self::assertSame('written', $cache->getItem(self::KEY, 'old hash'));
        self::assertSame('kept in memory', $cache->getItem(self::KEY, 'new hash'));
    }

    public function testReadOnlyCacheTellsWhetherItIsCold(): void
    {
        self::assertTrue($this->newReadOnlyCache()->isCold());

        $this->newCache();

        self::assertFalse($this->newReadOnlyCache()->isCold());
    }

    public function testReadOnlyCacheWithALockItCannotOpenRaisesNothing(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_getuid') && posix_getuid() === 0)) {
            self::markTestSkipped('needs a file its owner cannot read');
        }

        $this->newCache()->saveItem(self::KEY, 'written', 'hash');
        // what --clear-cache deleting the lock between is_file() and fopen() looks like to the reader
        chmod($this->entryDirectory() . '/lock', 0o000);

        $cache = null;
        self::assertSame([], self::errorsRaisedBy(function () use (&$cache): void {
            $cache = $this->newReadOnlyCache();
        }));
        self::assertInstanceOf(Cache::class, $cache);
        self::assertSame('written', $cache->getItem(self::KEY, 'hash'));
    }

    /** @return Cache<string> */
    private function newReadOnlyCache(bool $array_cache = true): Cache
    {
        $config = $this->newConfig();
        $config->array_cache = $array_cache;

        return new Cache($config, 'test', [], CacheMode::ReadOnly);
    }

    /**
     * @return iterable<string, array{
     *     0: list<array{
     *         files: array<string, string|null>,
     *         issues?: array<string, list<string>>,
     *         type_coverage?: array{int, int},
     *         cached_issue_files?: list<string>,
     *         analyzed_files?: list<string>,
     *         is_diff?: bool,
     *         new_parser_cache?: bool,
     *         new_storage_caches?: bool,
     *     }>,
     *     1?: bool,
     * }>
     * @psalm-pure
     */
    public static function provideCacheInteractions(): iterable
    {
        yield 'deletedFileInvalidatesReferencingMethod' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                public function do(B $b): void
                                {
                                    $b->do();
                                }
                            }
                            PHP,
                        'src/B.php' => <<<'PHP'
                            <?php
                            final class B {
                                public function do(): void
                                {
                                    echo 'B';
                                }
                            }
                            PHP,
                    ],
                ],
                [
                    'files' => [
                        'src/B.php' => null,
                    ],
                    'issues' => [
                        'src/A.php' => [
                            'UndefinedClass: Class, interface or enum named B does not exist',
                        ],
                    ],
                ],
            ],
        ];

        yield 'classAliasWinsOverACachedDeclarationThatNeverRuns' => [
            [
                [
                    'files' => [
                        'src/NewName.php' => <<<'PHP'
                            <?php
                            final class NewName {
                                public function get(): string
                                {
                                    return 'new!';
                                }
                            }
                            class_alias(NewName::class, 'OldName');
                            PHP,
                        'src/OldName.php' => <<<'PHP'
                            <?php
                            if (false) {
                                final class OldName {}
                            }
                            PHP,
                        'src/use.php' => <<<'PHP'
                            <?php
                            echo (new OldName())->get();
                            PHP,
                    ],
                    'issues' => [
                        'src/OldName.php' => [
                            'TypeDoesNotContainType: Operand of type false is always falsy',
                        ],
                    ],
                ],
                [
                    'files' => [
                        'src/use.php' => <<<'PHP'
                            <?php
                            echo (new OldName())->get() . 'changed';
                            PHP,
                    ],
                    'issues' => [
                        'src/OldName.php' => [
                            'TypeDoesNotContainType: Operand of type false is always falsy',
                        ],
                    ],
                ],
            ],
            false,
        ];

        yield 'classPropertyTypeChangeInvalidatesReferencingMethod' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                public function foo(B $b): int
                                {
                                    return $b->value;
                                }
                            }
                            PHP,
                        'src/B.php' => <<<'PHP'
                            <?php
                            final class B {
                                public ?int $value = 0;
                            }
                            PHP,
                    ],
                    'issues' => [
                        'src/A.php' => [
                            "NullableReturnStatement: The declared return type 'int' for A::foo is not nullable, but the function returns 'int|null'",
                            "InvalidNullableReturnType: The declared return type 'int' for A::foo is not nullable, but 'int|null' contains null",
                        ],
                    ],
                ],
                [
                    'files' => [
                        'src/B.php' => <<<'PHP'
                            <?php
                            final class B {
                                public int $value = 0;
                            }
                            PHP,
                    ],
                    'issues' => [],
                ],
            ],
        ];

        yield 'classDocblockChange' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php

                            /**
                             * @template T
                             */
                            final class A {
                                /**
                                 * @param T $baz
                                 */
                                public function foo($baz): void
                                {
                                }
                            }
                        PHP,
                        'src/B.php' => <<<'PHP'
                            <?php

                            final class B {
                                public function foo(): void
                                {
                                    (new A)->foo(1);
                                }
                            }
                        PHP,
                    ],
                    'issues' => [],
                ],
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php

                            /**
                             * @template K
                             */
                            final class A {
                                /**
                                 * @param T $baz
                                 */
                                public function foo($baz): void
                                {
                                }
                            }
                        PHP,
                    ],
                    'issues' => [
                        'src/A.php' => [
                            "UndefinedDocblockClass: Docblock-defined class, interface or enum named T does not exist",
                        ],
                        'src/B.php' => [
                            "InvalidArgument: Argument 1 of A::foo expects T, but 1 provided",
                        ],
                    ],
                ],
            ],
        ];

        yield 'constructorPropertyPromotionChange' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                public function __construct(private string $foo)
                                {
                                }
                                public function bar(): string
                                {
                                    return $this->foo;
                                }
                            }
                            PHP,
                    ],
                    'issues' => [],
                ],
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A
                            {
                                public function __construct()
                                {
                                }
                                public function bar(): string
                                {
                                    return $this->foo;
                                }
                            }
                            PHP,
                    ],
                    'issues' => [
                        'src/A.php' => [
                            "UndefinedThisPropertyFetch: Instance property A::\$foo is not defined",
                            "MixedReturnStatement: Could not infer a return type",
                        ],
                    ],
                ],
            ],
        ];

        // the issue of a type declared outside the project is reported at the earliest call, and at the next one
        // from the cache once that call is gone
        yield 'externalReturnTypeIssueMovesToTheNextCallFromTheCache' => [
            [
                [
                    'files' => [
                        'vendor/Library.php' => <<<'PHP'
                            <?php
                            final class Library {
                                /** @return Unknown */
                                public static function make() { throw new RuntimeException(); }
                            }
                            PHP,
                        'src/A.php' => <<<'PHP'
                            <?php
                            require_once __DIR__ . '/../vendor/Library.php';
                            function a(): void {
                                Library::make();
                            }
                            PHP,
                        'src/B.php' => <<<'PHP'
                            <?php
                            require_once __DIR__ . '/../vendor/Library.php';
                            function b(): void {
                                Library::make();
                            }
                            PHP,
                    ],
                    'issues' => [
                        'vendor/Library.php' => [
                            'UndefinedDocblockClass: Docblock-defined class, interface or enum named Unknown does not exist',
                        ],
                        'src/A.php' => [
                            'UndefinedDocblockClass: Docblock-defined class, interface or enum named Unknown does not exist',
                        ],
                    ],
                ],
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            function a(): void {
                            }
                            PHP,
                    ],
                    'issues' => [
                        'vendor/Library.php' => [
                            'UndefinedDocblockClass: Docblock-defined class, interface or enum named Unknown does not exist',
                        ],
                        'src/B.php' => [
                            'UndefinedDocblockClass: Docblock-defined class, interface or enum named Unknown does not exist',
                        ],
                    ],
                ],
            ],
        ];

        $typed = <<<'PHP'
            <?php
            function typed(int $i): int {
                return $i + 1;
            }
            PHP;
        $untyped = <<<'PHP'
            <?php
            /** @param mixed $m */
            function untyped($m): void {
                echo $m;
            }
            PHP;
        $mixed_argument = ['MixedArgument: Argument 1 of echo cannot be mixed, expecting string'];

        $deleted_file_interactions = [
            [
                'files' => ['src/A.php' => $typed, 'src/Untyped.php' => $untyped],
                'issues' => ['src/Untyped.php' => $mixed_argument],
                'type_coverage' => [1, 2],
            ],
            [
                'files' => ['src/Untyped.php' => null],
                'type_coverage' => [0, 2],
            ],
            [
                'files' => [],
                'type_coverage' => [0, 2],
            ],
        ];

        $renamed_file_interactions = [
            [
                'files' => ['src/A.php' => $typed, 'src/Untyped.php' => $untyped],
                'issues' => ['src/Untyped.php' => $mixed_argument],
                'type_coverage' => [1, 2],
            ],
            [
                'files' => ['src/Untyped.php' => null, 'src/Renamed.php' => $untyped],
                'issues' => ['src/Renamed.php' => $mixed_argument],
                'type_coverage' => [1, 2],
            ],
            [
                'files' => [],
                'issues' => ['src/Renamed.php' => $mixed_argument],
                'type_coverage' => [1, 2],
            ],
        ];

        yield 'deletedFileIsNotCountedInTheTypeCoverage' => [$deleted_file_interactions, false];

        yield 'deletedFileIsNotCountedInTheTypeCoverageOfADiffRun' => [$deleted_file_interactions];

        yield 'addedFileIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['src/A.php' => $typed],
                    'type_coverage' => [0, 2],
                ],
                [
                    'files' => ['src/Untyped.php' => $untyped],
                    'issues' => ['src/Untyped.php' => $mixed_argument],
                    'type_coverage' => [1, 2],
                    'analyzed_files' => ['src/Untyped.php'],
                ],
                [
                    'files' => [],
                    'issues' => ['src/Untyped.php' => $mixed_argument],
                    'type_coverage' => [1, 2],
                    'analyzed_files' => [],
                ],
            ],
        ];

        $uses_b = <<<'PHP'
            <?php
            final class A {
                public function do(): void {
                    new B();
                }
            }
            PHP;
        $b_is_missing = ['src/A.php' => ['UndefinedClass: Class, interface or enum named B does not exist']];

        yield 'codeUsingAMissingClassIsAnalysedWhenAnAddedFileDeclaresIt' => [
            [
                [
                    'files' => ['src/A.php' => $uses_b],
                    'issues' => $b_is_missing,
                ],
                [
                    'files' => ['src/B.php' => "<?php\nfinal class B {}\n"],
                    'analyzed_files' => ['src/A.php', 'src/B.php'],
                ],
            ],
        ];

        yield 'codeUsingAMissingClassIsAnalysedWhenAChangedFileDeclaresIt' => [
            [
                [
                    'files' => ['src/A.php' => $uses_b, 'src/C.php' => "<?php\nfinal class C {}\n"],
                    'issues' => $b_is_missing,
                ],
                [
                    'files' => ['src/C.php' => "<?php\nfinal class C {}\nfinal class B {}\n"],
                    'analyzed_files' => ['src/A.php', 'src/C.php'],
                ],
            ],
        ];

        yield 'codeUsingAMissingClassIsAnalysedWhenAChangedFileAliasesAClassToIt' => [
            [
                [
                    'files' => ['src/A.php' => $uses_b, 'src/C.php' => "<?php\nfinal class C {}\n"],
                    'issues' => $b_is_missing,
                ],
                [
                    'files' => ['src/C.php' => "<?php\nfinal class C {}\nclass_alias(C::class, 'B');\n"],
                    'analyzed_files' => ['src/A.php', 'src/C.php'],
                ],
            ],
        ];

        // the code using a class that extends the missing class changes too
        yield 'codeUsingAClassWithAMissingParentIsAnalysedWhenAnAddedFileDeclaresTheParent' => [
            [
                [
                    'files' => [
                        'src/A.php' => "<?php\nfinal class A extends B {}\n",
                        'src/Z.php' => <<<'PHP'
                            <?php
                            final class Z {
                                public function z(A $a): void {
                                    $a->foo();
                                }
                            }
                            PHP,
                    ],
                    'issues' => [
                        'src/A.php' => ['UndefinedClass: Class, interface or enum named B does not exist'],
                        'src/Z.php' => ['MissingDependency: A depends on class or interface b that does not exist'],
                    ],
                ],
                [
                    'files' => ['src/B.php' => "<?php\nclass B {\n    public function foo(): void {}\n}\n"],
                    'analyzed_files' => ['src/A.php', 'src/B.php', 'src/Z.php'],
                    'new_storage_caches' => true,
                ],
            ],
        ];

        yield 'codeUsingAClassIsAnalysedWhenAChangedFileNoLongerDeclaresIt' => [
            [
                [
                    'files' => ['src/A.php' => $uses_b, 'src/C.php' => "<?php\nfinal class C {}\nfinal class B {}\n"],
                ],
                [
                    'files' => ['src/C.php' => "<?php\nfinal class C {}\n"],
                    'issues' => $b_is_missing,
                    'analyzed_files' => ['src/A.php', 'src/C.php'],
                ],
            ],
        ];

        yield 'codeUsingAClassIsAnalysedWhenAChangedFileNoLongerDeclaresItsParent' => [
            [
                [
                    'files' => [
                        'src/A.php' => "<?php\nfinal class A extends B {}\n",
                        'src/C.php' => "<?php\nfinal class C {}\nclass B {\n    public function foo(): void {}\n}\n",
                        'src/Z.php' => <<<'PHP'
                            <?php
                            final class Z {
                                public function z(A $a): void {
                                    echo get_class($a);
                                }
                            }
                            PHP,
                    ],
                ],
                [
                    'files' => ['src/C.php' => "<?php\nfinal class C {}\n"],
                    'issues' => [
                        'src/A.php' => ['UndefinedClass: Class, interface or enum named B does not exist'],
                        'src/Z.php' => ['MissingDependency: A depends on class or interface b that does not exist'],
                    ],
                    'analyzed_files' => ['src/A.php', 'src/C.php', 'src/Z.php'],
                    'new_storage_caches' => true,
                ],
            ],
        ];

        yield 'codeUsingAClassIsAnalysedWhenTheClassIsRenamed' => [
            [
                [
                    'files' => ['src/A.php' => $uses_b, 'src/B.php' => "<?php\nfinal class B {}\n"],
                ],
                [
                    'files' => ['src/B.php' => "<?php\nfinal class Renamed {}\n"],
                    'issues' => $b_is_missing,
                    'analyzed_files' => ['src/A.php', 'src/B.php'],
                ],
            ],
        ];

        // the class moves to an added file, and the method the code calls is gone. A later change to the file it left
        // does not analyse the code using the class again, which, without an autoloader, would not find the class
        yield 'codeUsingAClassIsAnalysedWhenTheClassMovesToAnotherFile' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                public function do(B $b): void {
                                    $b->foo();
                                }
                            }
                            PHP,
                        'src/C.php' => "<?php\nfinal class C {}\nfinal class B {\n    public function foo(): void {}\n}\n",
                    ],
                ],
                [
                    'files' => [
                        'src/C.php' => "<?php\nfinal class C {}\n",
                        'src/B.php' => "<?php\nfinal class B {}\n",
                    ],
                    'issues' => ['src/A.php' => ['UndefinedMethod: Method B::foo does not exist']],
                    'analyzed_files' => ['src/A.php', 'src/B.php', 'src/C.php'],
                ],
                [
                    'files' => ['src/C.php' => "<?php\nfinal class C {\n}\n"],
                    'issues' => ['src/A.php' => ['UndefinedMethod: Method B::foo does not exist']],
                ],
            ],
        ];

        // the parser cache still holds the statements of the deleted file, parsed from the same contents
        yield 'fileAddedAgainAfterItsDeletionIsAnalysedInADiffRun' => [
            [
                ...$deleted_file_interactions,
                [
                    'files' => ['src/Untyped.php' => $untyped],
                    'issues' => ['src/Untyped.php' => $mixed_argument],
                    'type_coverage' => [1, 2],
                    'analyzed_files' => ['src/Untyped.php'],
                ],
            ],
        ];

        yield 'changedFileIsAnalysedInADiffRunWithoutTheParserCacheOfThePreviousRun' => [
            [
                [
                    'files' => ['src/A.php' => $typed, 'src/Untyped.php' => $untyped],
                    'issues' => ['src/Untyped.php' => $mixed_argument],
                ],
                [
                    'files' => ['src/A.php' => str_replace('function untyped', 'function alsoUntyped', $untyped)],
                    'issues' => ['src/A.php' => $mixed_argument, 'src/Untyped.php' => $mixed_argument],
                    // no file can be compared with the previous run
                    'analyzed_files' => ['src/A.php', 'src/Untyped.php'],
                    'new_parser_cache' => true,
                ],
            ],
        ];

        $extra_class = <<<'PHP'
            <?php
            final class E {
                public static function f(): int
                {
                    return 1;
                }
            }
            PHP;
        $extra_class_returning_string = str_replace(['int', 'return 1'], ['string', "return 'a'"], $extra_class);
        $uses_extra_class = <<<'PHP'
            <?php
            final class A {
                public function g(): int
                {
                    return E::f();
                }
            }
            PHP;
        $string_returned_issues = [
            'src/A.php' => [
                'InvalidReturnStatement: The inferred type \'string\' does not match the declared return type \'int\''
                    . ' for A::g',
                'InvalidReturnType: The declared return type \'int\' for A::g is incorrect, got \'string\'',
            ],
        ];

        // an extra file is scanned, not analysed
        yield 'projectFileUsingAChangedExtraFileIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['ext/E.php' => $extra_class, 'src/A.php' => $uses_extra_class],
                ],
                [
                    'files' => ['ext/E.php' => $extra_class_returning_string],
                    'issues' => $string_returned_issues,
                    'analyzed_files' => ['src/A.php'],
                ],
                [
                    'files' => [],
                    'issues' => $string_returned_issues,
                    'analyzed_files' => [],
                ],
            ],
        ];

        // the parser cache keeps no statements of a file in a vendor directory, which tell what changed in the file
        yield 'projectFileUsingAChangedExtraFileInAVendorDirectoryIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['ext/vendor/E.php' => $extra_class, 'src/A.php' => $uses_extra_class],
                ],
                [
                    'files' => ['ext/vendor/E.php' => $extra_class_returning_string],
                    'issues' => $string_returned_issues,
                    'analyzed_files' => ['src/A.php'],
                ],
                [
                    'files' => [],
                    'issues' => $string_returned_issues,
                    'analyzed_files' => [],
                ],
            ],
        ];

        yield 'subclassOfAChangedExtraClassIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'ext/P.php' => <<<'PHP'
                            <?php
                            abstract class P {
                                abstract public function f(): int;
                            }
                            PHP,
                        'src/C.php' => <<<'PHP'
                            <?php
                            final class C extends P {
                                #[Override]
                                public function f(): int
                                {
                                    return 1;
                                }
                            }
                            PHP,
                    ],
                ],
                [
                    'files' => [
                        'ext/P.php' => <<<'PHP'
                            <?php
                            abstract class P {
                                abstract public function f(): string;
                            }
                            PHP,
                    ],
                    'issues' => [
                        'src/C.php' => [
                            'MethodSignatureMismatch: Method C::f with return type \'int\' is different to return type'
                                . ' \'string\' of inherited method P::f',
                        ],
                    ],
                ],
            ],
        ];

        yield 'projectFileUsingADeletedExtraFileIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['ext/E.php' => $extra_class, 'src/A.php' => $uses_extra_class],
                ],
                [
                    'files' => ['ext/E.php' => null],
                    'issues' => ['src/A.php' => ['UndefinedClass: Class, interface or enum named E does not exist']],
                    'analyzed_files' => ['src/A.php'],
                ],
            ],
        ];

        // the class is not autoloaded
        yield 'changedProjectFileUsingAnUnchangedExtraFileIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['ext/E.php' => $extra_class, 'src/A.php' => $uses_extra_class],
                ],
                [
                    'files' => ['src/A.php' => str_replace('return E::f();', 'return E::f() + 1;', $uses_extra_class)],
                    'analyzed_files' => ['src/A.php'],
                ],
            ],
        ];

        yield 'dependentOfAFileChangedWithoutTheParserCacheOfThePreviousRunIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['src/E.php' => $extra_class, 'src/A.php' => $uses_extra_class],
                ],
                [
                    'files' => ['src/E.php' => $extra_class_returning_string],
                    'issues' => $string_returned_issues,
                    'analyzed_files' => ['src/A.php', 'src/E.php'],
                    'new_parser_cache' => true,
                ],
            ],
        ];

        yield 'methodOfAFileChangedWithoutTheParserCacheOfThePreviousRunIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['src/E.php' => $extra_class],
                ],
                [
                    'files' => ['src/E.php' => str_replace('return 1', "return 'a'", $extra_class)],
                    'issues' => [
                        'src/E.php' => [
                            'InvalidReturnStatement: The inferred type \'\'a\'\' does not match the declared return'
                                . ' type \'int\' for E::f',
                            'InvalidReturnType: The declared return type \'int\' for E::f is incorrect, got \'\'a\'\'',
                        ],
                    ],
                    'new_parser_cache' => true,
                ],
            ],
        ];

        yield 'renamedFileIsCountedOnceInTheTypeCoverageOfADiffRun' => [$renamed_file_interactions];

        yield 'deletedFileIssuesAreNotCachedAgainWithoutDiff' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace('function untyped', 'function alsoUntyped', $untyped),
                        'src/Untyped.php' => $untyped,
                    ],
                    'issues' => ['src/A.php' => $mixed_argument, 'src/Untyped.php' => $mixed_argument],
                    'cached_issue_files' => ['src/A.php', 'src/Untyped.php'],
                ],
                [
                    'files' => ['src/Untyped.php' => null],
                    'issues' => ['src/A.php' => $mixed_argument],
                    'cached_issue_files' => ['src/A.php'],
                ],
            ],
            false,
        ];

        yield 'diffRunReusesTheIssuesOfARunWithoutDiff' => [
            [
                [
                    'files' => ['src/A.php' => $typed, 'src/Untyped.php' => $untyped],
                    'issues' => ['src/Untyped.php' => $mixed_argument],
                    'is_diff' => false,
                ],
                [
                    'files' => [],
                    'issues' => ['src/Untyped.php' => $mixed_argument],
                    'type_coverage' => [1, 2],
                ],
            ],
        ];

        yield 'renamedFileIsCountedOnceInTheTypeCoverage' => [$renamed_file_interactions, false];
    }

    /**
     * Changes of functions
     *
     * @return iterable<string, array{
     *     0: list<array{
     *         files: array<string, string|null>,
     *         issues?: array<string, list<string>>,
     *         analyzed_files?: list<string>,
     *         new_parser_cache?: bool,
     *     }>,
     *     1?: bool,
     *     2?: bool,
     * }>
     * @psalm-pure
     */
    public static function provideFunctionCacheInteractions(): iterable
    {
        yield 'methodCallingAFunctionWhoseReturnTypeChangesIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => self::B_RETURNS_STRING,
                    'analyzed_files' => ['src/A.php', 'src/b.php'],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionWhoseParameterTypeChangesIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace('b()', 'b(1)', self::USES_FUNCTION),
                        'src/b.php' => "<?php\nfunction b(int \$i): int { return \$i; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(string \$s): int { return (int) \$s; }\n"],
                    'issues' => [
                        'src/A.php' => [
                            'InvalidScalarArgument: Argument 1 of b expects string, but 1 provided',
                        ],
                    ],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionDeprecatedInItsDocblockIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\n/** @deprecated */\nfunction b(): int { return 1; }\n"],
                    'issues' => ['src/A.php' => ['DeprecatedFunction: The function b has been marked as deprecated']],
                ],
            ],
            true,
            true,
        ];

        yield 'pureMethodCallingAFunctionThatIsNoLongerPureIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace(
                            'public function g',
                            '/** @psalm-pure */ public static function g',
                            self::USES_FUNCTION,
                        ),
                        'src/b.php' => "<?php\n/** @psalm-pure */\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\n/** @psalm-impure */\nfunction b(): int { return 1; }\n"],
                    'issues' => [
                        'src/A.php' => ['ImpureFunctionCall: The context is pure but function call on b requires impure'],
                    ],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionWhoseParameterBecomesByReferenceIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace('b()', 'b(1)', self::USES_FUNCTION),
                        'src/b.php' => "<?php\nfunction b(int \$i): int { return \$i; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(int &\$i): int { return \$i; }\n"],
                    'issues' => [
                        'src/A.php' => ['InvalidPassByReference: Parameter 1 of b expects a variable'],
                    ],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAMissingFunctionIsAnalysedWhenAnAddedFileDeclaresIt' => [
            [
                [
                    'files' => ['src/A.php' => self::USES_FUNCTION],
                    'issues' => self::B_IS_UNDEFINED,
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => self::B_RETURNS_STRING,
                    'analyzed_files' => ['src/A.php', 'src/b.php'],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAMissingFunctionIsAnalysedWhenAChangedFileDeclaresIt' => [
            [
                [
                    'files' => ['src/A.php' => self::USES_FUNCTION, 'src/c.php' => "<?php\nfunction c(): void {}\n"],
                    'issues' => self::B_IS_UNDEFINED,
                ],
                [
                    'files' => ['src/c.php' => "<?php\nfunction c(): void {}\nfunction b(): string { return 'a'; }\n"],
                    'issues' => self::B_RETURNS_STRING,
                    'analyzed_files' => ['src/A.php', 'src/c.php'],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionIsAnalysedWhenAChangedFileNoLongerDeclaresIt' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'src/c.php' => "<?php\nfunction c(): void {}\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/c.php' => "<?php\nfunction c(): void {}\n"],
                    'issues' => self::B_IS_UNDEFINED,
                    'analyzed_files' => ['src/A.php', 'src/c.php'],
                ],
            ],
            true,
            true,
        ];

        // only the body of the method changes
        yield 'methodCallingAFunctionIsAnalysedWhenTheMethodDeclaringItNoLongerDoes' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'src/C.php' => <<<'PHP'
                            <?php
                            final class C {
                                public function init(): void
                                {
                                    function b(): int { return 1; }
                                }
                            }
                            PHP,
                    ],
                ],
                [
                    'files' => [
                        'src/C.php' => <<<'PHP'
                            <?php
                            final class C {
                                public function init(): void
                                {
                                }
                            }
                            PHP,
                    ],
                    'issues' => self::B_IS_UNDEFINED,
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionIsAnalysedWhenTheFunctionMovesToAnAddedFile' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'src/c.php' => "<?php\nfunction c(): void {}\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => [
                        'src/c.php' => "<?php\nfunction c(): void {}\n",
                        'src/b.php' => "<?php\nfunction b(): string { return 'a'; }\n",
                    ],
                    'issues' => self::B_RETURNS_STRING,
                    'analyzed_files' => ['src/A.php', 'src/b.php', 'src/c.php'],
                ],
                [
                    'files' => [],
                    'issues' => self::B_RETURNS_STRING,
                    'analyzed_files' => [],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionOfADeletedFileIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => null],
                    'issues' => self::B_IS_UNDEFINED,
                    'analyzed_files' => ['src/A.php'],
                ],
            ],
            true,
            true,
        ];
    }

    /**
     * Changes of functions that namespaces, callables and other kinds of files see
     *
     * @return iterable<string, array{
     *     0: list<array{
     *         files: array<string, string|null>,
     *         issues?: array<string, list<string>>,
     *         analyzed_files?: list<string>,
     *         new_parser_cache?: bool,
     *     }>,
     *     1?: bool,
     *     2?: bool,
     * }>
     * @psalm-pure
     */
    public static function provideMoreFunctionCacheInteractions(): iterable
    {
        $uses_namespaced_function = <<<'PHP'
            <?php
            namespace N;
            final class A {
                public function g(): int
                {
                    return b();
                }
            }
            PHP;
        $namespaced_b_returns_string = [
            'src/A.php' => [
                'InvalidReturnStatement: The inferred type \'string\' does not match the declared return type \'int\''
                    . ' for N\A::g',
                'InvalidReturnType: The declared return type \'int\' for N\A::g is incorrect, got \'string\'',
            ],
        ];

        yield 'methodCallingANamespacedFunctionWhoseReturnTypeChangesIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => $uses_namespaced_function,
                        'src/b.php' => "<?php\nnamespace N;\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nnamespace N;\nfunction b(): string { return 'a'; }\n"],
                    'issues' => $namespaced_b_returns_string,
                ],
            ],
            true,
            true,
        ];

        // an unqualified name calls the global function while the namespace has none
        yield 'methodCallingAGlobalFunctionFromANamespaceIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => $uses_namespaced_function,
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => $namespaced_b_returns_string,
                ],
            ],
            true,
            true,
        ];

        // an unqualified name calls the function of the namespace, once there is one, instead of the global one
        yield 'methodCallingAGlobalFunctionIsAnalysedWhenAnAddedFileDeclaresTheFunctionOfItsNamespace' => [
            [
                [
                    'files' => [
                        'src/A.php' => $uses_namespaced_function,
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/Nb.php' => "<?php\nnamespace N;\nfunction b(): string { return 'a'; }\n"],
                    'issues' => $namespaced_b_returns_string,
                    'analyzed_files' => ['src/A.php', 'src/Nb.php'],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionThroughAFirstClassCallableIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace(
                            'return b();',
                            "\$f = b(...);\n        return \$f();",
                            self::USES_FUNCTION,
                        ),
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => self::B_RETURNS_STRING,
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionThroughACallableStringIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                /** @return list<int> */
                                public function g(): array
                                {
                                    return array_map('b', [1]);
                                }
                            }
                            PHP,
                        'src/b.php' => "<?php\nfunction b(int \$i): int { return \$i; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(int \$i): string { return (string) \$i; }\n"],
                    'issues' => [
                        'src/A.php' => [
                            'InvalidReturnStatement: The inferred type \'list{string}\' does not match the declared'
                                . " return type 'list<int>' for A::g\n  offset 0 expects int, string provided",
                            'InvalidReturnType: The declared return type \'list<int>\' for A::g is incorrect, got'
                                . " 'list{string}'\n  offset 0 expects int, string provided",
                        ],
                    ],
                ],
            ],
            true,
            true,
        ];

        yield 'methodPassingAFunctionAsACallableStringIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                /** @param callable(): int $c */
                                public static function h(callable $c): int
                                {
                                    return $c();
                                }

                                public function g(): int
                                {
                                    return self::h('b');
                                }
                            }
                            PHP,
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => [
                        'src/A.php' => [
                            'InvalidArgument: Argument 1 of A::h expects callable[impure]():int, but'
                                . ' callable[impure]():string provided',
                        ],
                    ],
                ],
            ],
            true,
            true,
        ];

        // a string that cannot name a function is no function the code references
        yield 'methodPassingANumericStringAsACallableIsAnalysedWhenAClassUsesATraitInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            trait T {}

                            final class A {
                                /** @param callable(): int $c */
                                public static function h(callable $c): int
                                {
                                    return $c();
                                }

                                public function g(): int
                                {
                                    return self::h('123');
                                }
                            }
                            PHP,
                    ],
                    'issues' => self::H_GETS_A_NUMERIC_STRING,
                ],
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            trait T {}

                            final class A {
                                use T;

                                /** @param callable(): int $c */
                                public static function h(callable $c): int
                                {
                                    return $c();
                                }

                                public function g(): int
                                {
                                    return self::h('123');
                                }
                            }
                            PHP,
                    ],
                    'issues' => self::H_GETS_A_NUMERIC_STRING,
                ],
            ],
            true,
            true,
        ];

        // the functions of the file match each other, so the class is no longer the longest common subsequence
        yield 'classChangedWhileTheFunctionsAboveItMoveIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                public function g(): int
                                {
                                    return 1;
                                }
                            }
                            function x(): int { return 1; }
                            function y(): int { return 2; }
                            PHP,
                    ],
                ],
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            function x(): int { return 1; }
                            function y(): int { return 2; }
                            final class A {
                                public function g(): int
                                {
                                    return 'a';
                                }
                            }
                            PHP,
                    ],
                    'issues' => self::G_RETURNS_A_STRING,
                ],
            ],
            true,
            true,
        ];

        yield 'methodSortingWithAFunctionIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                /** @param list<int> $a */
                                public function g(array $a): void
                                {
                                    usort($a, 'b');
                                }
                            }
                            PHP,
                        'src/b.php' => "<?php\nfunction b(int \$x, int \$y): int { return \$x <=> \$y; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(string \$x, string \$y): int { return \$x <=> \$y; }\n"],
                    'issues' => [
                        'src/A.php' => [
                            'InvalidScalarArgument: Type int should be a subtype of string',
                        ],
                    ],
                ],
            ],
            true,
            true,
        ];

        yield 'methodMakingAClosureOfAFunctionIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace(
                            'return b();',
                            "return (Closure::fromCallable('b'))();",
                            self::USES_FUNCTION,
                        ),
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => self::B_RETURNS_STRING,
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionDeclaredUnlessItExistsIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'src/b.php' => "<?php\nif (!function_exists('b')) {\n    function b(): int { return 1; }\n}\n",
                    ],
                ],
                [
                    'files' => [
                        'src/b.php' => "<?php\nif (!function_exists('b')) {\n    function b(): string { return 'a'; }\n}\n",
                    ],
                    'issues' => self::B_RETURNS_STRING,
                ],
            ],
            true,
            true,
        ];

        // the function is known through the require only
        yield 'methodCallingAFunctionOfARequiredFileIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace(
                            "<?php\n",
                            "<?php\nrequire_once __DIR__ . '/b.php';\n",
                            self::USES_FUNCTION,
                        ),
                        'src/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => self::B_RETURNS_STRING,
                ],
            ],
        ];

        yield 'methodCallingAFunctionOfAChangedExtraFileIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'ext/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['ext/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => self::B_RETURNS_STRING,
                    'analyzed_files' => ['src/A.php'],
                ],
            ],
            true,
            true,
        ];

        // the parser cache keeps no statements of a file in a vendor directory, which tell what changed in the file
        yield 'methodCallingAFunctionOfAChangedExtraFileInAVendorDirectoryIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'ext/vendor/b.php' => "<?php\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['ext/vendor/b.php' => "<?php\nfunction b(): string { return 'a'; }\n"],
                    'issues' => self::B_RETURNS_STRING,
                    'analyzed_files' => ['src/A.php'],
                ],
            ],
            true,
            true,
        ];

        yield 'methodCallingAFunctionOfAFileChangedWithoutTheParserCacheOfThePreviousRunIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => self::USES_FUNCTION,
                        'src/c.php' => "<?php\nfunction c(): void {}\nfunction b(): int { return 1; }\n",
                    ],
                ],
                [
                    'files' => ['src/c.php' => "<?php\nfunction c(): void {}\n"],
                    'issues' => self::B_IS_UNDEFINED,
                    'new_parser_cache' => true,
                ],
            ],
            true,
            true,
        ];
    }

    /**
     * Changes of global constants
     *
     * @return iterable<string, array{
     *     0: list<array{
     *         files: array<string, string|null>,
     *         issues?: array<string, list<string>>,
     *         analyzed_files?: list<string>,
     *     }>,
     *     1?: bool,
     *     2?: bool,
     * }>
     * @psalm-pure
     */
    public static function provideGlobalConstantCacheInteractions(): iterable
    {
        $uses_constant = <<<'PHP'
            <?php
            final class A {
                public function g(): int
                {
                    return X;
                }
            }
            PHP;
        $x_is_a_string = [
            'src/A.php' => [
                'InvalidReturnStatement: The inferred type \'\'a\'\' does not match the declared return type \'int\''
                    . ' for A::g',
                'InvalidReturnType: The declared return type \'int\' for A::g is incorrect, got \'\'a\'\'',
            ],
        ];
        $x_is_undefined = [
            'src/A.php' => [
                'UndefinedConstant: Const X is not defined, consider enabling the allConstantsGlobal config option if'
                    . ' scanning legacy codebases',
                'MixedReturnStatement: Could not infer a return type',
            ],
        ];

        yield 'methodUsingAConstantWhoseValueChangesIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['src/A.php' => $uses_constant, 'src/x.php' => "<?php\nconst X = 1;\n"],
                ],
                [
                    'files' => ['src/x.php' => "<?php\nconst X = 'a';\n"],
                    'issues' => $x_is_a_string,
                    'analyzed_files' => ['src/A.php', 'src/x.php'],
                ],
            ],
            true,
            true,
        ];

        yield 'methodUsingADefinedConstantWhoseValueChangesIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['src/A.php' => $uses_constant, 'src/x.php' => "<?php\ndefine('X', 1);\n"],
                ],
                [
                    'files' => ['src/x.php' => "<?php\ndefine('X', 'a');\n"],
                    'issues' => $x_is_a_string,
                ],
            ],
            true,
            true,
        ];

        // the name of a constant that no code can write is still a name
        yield 'changedFileDefiningAConstantWithANumericNameIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['src/A.php' => $uses_constant, 'src/x.php' => "<?php\ndefine('X', 1);\ndefine('123', 1);\n"],
                ],
                [
                    'files' => ['src/x.php' => "<?php\ndefine('X', 'a');\ndefine('123', 2);\n"],
                    'issues' => $x_is_a_string,
                ],
            ],
            true,
            true,
        ];

        // the constants of the file match each other, so the class is no longer the longest common subsequence
        yield 'classChangedWhileTheConstantsAboveItMoveIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            final class A {
                                public function g(): int
                                {
                                    return 1;
                                }
                            }
                            const X = 1;
                            const Y = 2;
                            PHP,
                    ],
                ],
                [
                    'files' => [
                        'src/A.php' => <<<'PHP'
                            <?php
                            const X = 1;
                            const Y = 2;
                            final class A {
                                public function g(): int
                                {
                                    return 'a';
                                }
                            }
                            PHP,
                    ],
                    'issues' => self::G_RETURNS_A_STRING,
                ],
            ],
            true,
            true,
        ];

        // the statement differ cannot tell which constant the define() declares
        yield 'methodUsingAConstantDefinedWithAComputedNameIsAnalysedInADiffRun' => [
            [
                [
                    'files' => ['src/A.php' => $uses_constant, 'src/x.php' => "<?php\ndefine('X' . '', 1);\n"],
                ],
                [
                    'files' => ['src/x.php' => "<?php\ndefine('X' . '', 'a');\n"],
                    'issues' => $x_is_a_string,
                ],
            ],
            true,
            true,
        ];

        // the constant is defined once the function is called
        yield 'methodCallingAFunctionWhoseBodyDefinesAChangedConstantIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace('return X;', "b();\n        return X;", $uses_constant),
                        'src/b.php' => "<?php\nfunction b(): void {\n    define('X', 1);\n}\n",
                    ],
                ],
                [
                    'files' => ['src/b.php' => "<?php\nfunction b(): void {\n    define('X', 'a');\n}\n"],
                    'issues' => $x_is_a_string,
                ],
            ],
            true,
            true,
        ];

        yield 'methodUsingAMissingConstantIsAnalysedWhenAnAddedFileDeclaresIt' => [
            [
                [
                    'files' => ['src/A.php' => $uses_constant],
                    'issues' => $x_is_undefined,
                ],
                [
                    'files' => ['src/x.php' => "<?php\nconst X = 'a';\n"],
                    'issues' => $x_is_a_string,
                    'analyzed_files' => ['src/A.php', 'src/x.php'],
                ],
            ],
            true,
            true,
        ];

        yield 'methodUsingAConstantIsAnalysedWhenAChangedFileNoLongerDeclaresIt' => [
            [
                [
                    'files' => ['src/A.php' => $uses_constant, 'src/x.php' => "<?php\nconst Y = 2;\nconst X = 1;\n"],
                ],
                [
                    'files' => ['src/x.php' => "<?php\nconst Y = 2;\n"],
                    'issues' => $x_is_undefined,
                    'analyzed_files' => ['src/A.php', 'src/x.php'],
                ],
            ],
            true,
            true,
        ];

        // the constants of a namespace are known in every file
        yield 'methodUsingANamespacedConstantWhoseValueChangesIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace('return X;', 'return \N\X;', $uses_constant),
                        'src/x.php' => "<?php\nnamespace N;\nconst X = 1;\n",
                    ],
                ],
                [
                    'files' => ['src/x.php' => "<?php\nnamespace N;\nconst X = 'a';\n"],
                    'issues' => $x_is_a_string,
                ],
            ],
        ];

        // an unqualified name reads the global constant while the namespace has none
        yield 'methodUsingAGlobalConstantFromANamespaceIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => "<?php\nnamespace N;\n" . substr($uses_constant, 6),
                        'src/x.php' => "<?php\nconst X = 1;\n",
                    ],
                ],
                [
                    'files' => ['src/x.php' => "<?php\nconst X = 'a';\n"],
                    'issues' => [
                        'src/A.php' => [
                            'InvalidReturnStatement: The inferred type \'\'a\'\' does not match the declared return type'
                                . ' \'int\' for N\A::g',
                            'InvalidReturnType: The declared return type \'int\' for N\A::g is incorrect, got \'\'a\'\'',
                        ],
                    ],
                ],
            ],
            true,
            true,
        ];

        // an unqualified name reads the constant of the namespace, once there is one, instead of the global one
        yield 'methodUsingAGlobalConstantIsAnalysedWhenAnAddedFileDeclaresTheConstantOfItsNamespace' => [
            [
                [
                    'files' => [
                        'src/A.php' => "<?php\nnamespace N;\n" . substr($uses_constant, 6),
                        'src/x.php' => "<?php\nconst X = 1;\n",
                    ],
                ],
                [
                    'files' => ['src/Nx.php' => "<?php\nnamespace N;\nconst X = 'a';\n"],
                    'issues' => [
                        'src/A.php' => [
                            'InvalidReturnStatement: The inferred type \'\'a\'\' does not match the declared return type'
                                . ' \'int\' for N\A::g',
                            'InvalidReturnType: The declared return type \'int\' for N\A::g is incorrect, got \'\'a\'\'',
                        ],
                    ],
                    'analyzed_files' => ['src/A.php', 'src/Nx.php'],
                ],
            ],
            true,
            true,
        ];

        // the class constant has the value of the global one
        yield 'methodUsingAClassConstantOfAGlobalConstantWhoseValueChangesIsAnalysedInADiffRun' => [
            [
                [
                    'files' => [
                        'src/A.php' => str_replace('return X;', 'return C::X;', $uses_constant),
                        'src/C.php' => "<?php\nfinal class C {\n    const X = X;\n}\n",
                        'src/x.php' => "<?php\nconst X = 1;\n",
                    ],
                ],
                [
                    'files' => ['src/x.php' => "<?php\nconst X = 'a';\n"],
                    'issues' => $x_is_a_string,
                ],
            ],
            true,
            true,
        ];
    }
}
