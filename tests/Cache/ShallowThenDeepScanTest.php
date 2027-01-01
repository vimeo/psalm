<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Composer\Autoload\ClassLoader;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\CodeLocation\Raw;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;

use function basename;
use function file_get_contents;
use function file_put_contents;
use function gc_collect_cycles;
use function microtime;
use function mkdir;
use function realpath;
use function rmdir;
use function sort;
use function strtolower;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * The autoload files are scanned before the files of the project, and so are the class-likes they name, but shallowly
 * (see the project in tests/fixtures/ShallowThenDeepScan). The project then needs the files of those class-likes deep.
 */
final class ShallowThenDeepScanTest extends TestCase
{
    private const BASE_DIR = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'fixtures'
        . DIRECTORY_SEPARATOR . 'ShallowThenDeepScan';

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        RuntimeCaches::clearAll();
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

    public function testCacheHoldsTheStoragesOfTheDeepScan(): void
    {
        [$config, $providers] = $this->createProject(CacheMode::Memory);
        $this->analyze($config, $providers);

        [$model, $contents] = self::model();
        $file_storage = $providers->file_storage_provider->get($model);

        self::assertTrue($file_storage->deep_scan);
        self::assertSame($file_storage, $providers->file_storage_provider->cache?->getLatestFromCache($model, $contents));
        self::assertSame(
            $providers->classlike_storage_provider->get('shallowthendeep\model'),
            $providers->classlike_storage_provider->cache?->getLatestFromCache(
                'shallowthendeep\model',
                $model,
                $contents,
            ),
        );
    }

    /**
     * The next run finds the file deep in the cache, and doesn't scan it again
     */
    public function testDiskCacheHoldsTheDeepScan(): void
    {
        $cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-shallow-then-deep-', true);
        [$config, $providers] = $this->createProject(CacheMode::Persistent, $cache_directory);
        [$model, $contents] = self::model();
        $cache = null;

        try {
            $this->analyze($config, $providers);
            // the providers of the project analyzer hold the lock of the cache
            unset($providers);
            new ProjectAnalyzer(...$this->createProject(CacheMode::Memory));
            gc_collect_cycles();

            $cache = new FileStorageCacheProvider($config, '', CacheMode::Persistent);
            self::assertTrue($cache->getLatestFromCache($model, $contents)?->deep_scan);
        } finally {
            unset($cache);
            Config::removeCacheDirectory($cache_directory);
        }
    }

    public function testConstantIsDeclaredOnce(): void
    {
        [$config, $providers] = $this->createProject(CacheMode::Memory);
        $this->analyze($config, $providers);

        self::assertSame(
            ['shallowthendeep\FLAGS' => 1],
            $providers->file_storage_provider->get(self::model()[0])->declared_constants,
        );
    }

    /**
     * The taint analysis knows the value of a constant that one statement declares: ENT_QUOTES escapes the quotes
     */
    public function testFlagsOfAConstantDeclaredInAFileTheAutoloadFilesReach(): void
    {
        [$config, $providers] = $this->createProject(CacheMode::Memory);
        $config->run_taint_analysis = true;

        self::assertSame(['use.php:TaintedUrlScheme'], $this->analyze($config, $providers, true));
    }

    /**
     * The autoload files make the functions they reach global: the global function is the one of the deep scan
     */
    public function testGlobalFunctionHasTheStorageOfTheDeepScan(): void
    {
        [$config, $providers] = $this->createProject(CacheMode::Memory);
        $this->analyze($config, $providers);

        $model = self::model()[0];

        self::assertSame(
            $providers->file_storage_provider->get($model)->functions['shallowthendeep\helper'],
            ProjectAnalyzer::getInstance()->getCodebase()->functions->getStorage(
                null,
                'shallowthendeep\helper',
                $model,
                $model,
            ),
        );
    }

    /**
     * With several scanning processes, the storages of a worker's deep scan replace the shallow ones of the parent:
     * in its cache too, and as its global functions
     */
    public function testStoragesOfAWorkerReplaceThoseOfTheParent(): void
    {
        [$config, $providers] = $this->createProject(CacheMode::Memory);
        $codebase = (new ProjectAnalyzer($config, $providers))->getCodebase();
        [$model, $contents] = self::model();
        $model_lc = strtolower($model);

        $shallow = $providers->file_storage_provider->create($model);
        $shallow->functions['shallowthendeep\helper'] = new FunctionStorage();
        $codebase->functions->addGlobalFunction('shallowthendeep\helper', $shallow->functions['shallowthendeep\helper']);
        $providers->file_storage_provider->cache?->writeToCache($shallow, $contents);
        $shallow_class = $providers->classlike_storage_provider->create('ShallowThenDeep\Model');
        $shallow_class->stmt_location = new Raw($contents, $model, 'Model.php', 0, 1);
        $providers->classlike_storage_provider->cache?->writeToCache($shallow_class, $model, $contents);

        $deep = new FileStorage($model);
        $deep->functions['shallowthendeep\helper'] = new FunctionStorage();
        $deep_class = new ClassLikeStorage('ShallowThenDeep\Model');
        $deep_class->stmt_location = $shallow_class->stmt_location;

        $providers->file_storage_provider->addMore([$model_lc => $deep], $codebase->functions);
        $providers->classlike_storage_provider->addMore(
            ['shallowthendeep\model' => $deep_class],
            [],
            $codebase->analysis_php_version_id,
        );

        self::assertSame($deep, $providers->file_storage_provider->cache?->getLatestFromCache($model, $contents));
        self::assertSame(
            $deep_class,
            $providers->classlike_storage_provider->cache?->getLatestFromCache(
                'shallowthendeep\model',
                $model,
                $contents,
            ),
        );
        self::assertSame(
            $deep->functions['shallowthendeep\helper'],
            $codebase->functions->getStorage(null, 'shallowthendeep\helper', $model, $model),
        );
    }

    /**
     * The next run reads the file shallowly, for the autoload files, then deep: both from the cache
     */
    public function testUnchangedFileIsNotScannedAgain(): void
    {
        [$config, $providers] = $this->createProject(CacheMode::Memory);
        $this->analyze($config, $providers);
        $model = self::model()[0];
        $file_storage = $providers->file_storage_provider->get($model);

        $this->analyze($config, $providers);

        self::assertSame($file_storage, $providers->file_storage_provider->get($model));
    }

    /**
     * The cache has the storage of a file the autoload files don't reach, but lost that of its class-like: the file is
     * scanned again, and the cache holds its new storage
     */
    public function testCacheHoldsTheStorageOfAFileScannedAgain(): void
    {
        [$config, $providers] = $this->createProject(CacheMode::Memory);
        $this->analyze($config, $providers);

        $without_classlikes = new Providers(
            new FileProvider(),
            new ParserCacheProvider($config, CacheMode::Memory),
            $providers->file_storage_provider->cache,
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );
        $this->analyze($config, $without_classlikes);

        $other = (string) realpath(self::BASE_DIR) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Other.php';

        self::assertSame(
            $without_classlikes->file_storage_provider->get($other),
            $without_classlikes->file_storage_provider->cache?->getLatestFromCache(
                $other,
                (string) file_get_contents($other),
            ),
        );
    }

    /**
     * The cache has the deep scan of the class the autoload file names: what only its methods mention is not scanned
     * with the autoload files, as without a cache
     */
    #[DataProvider('provideMethodsOfTheClassAnAutoloadFileNames')]
    public function testShallowScanOfADeepStorageLeavesOutTheBodies(
        string $method,
        string $declaration,
        string $usage,
        bool $added_after_first_run = false,
    ): void {
        $directory = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . uniqid('psalm-deep-then-shallow-', true);
        $files = [
            'autoloader.php' => '<?php require_once __DIR__ . "/functions.php";',
            'functions.php' => '<?php static fn(): PsalmTestApp => new PsalmTestApp();',
            'src/App.php' => '<?php final class PsalmTestApp { ' . $method . ' }',
            // scanned before App.php
            'src/ADeclaration.php' => $declaration,
            'src/usage.php' => $usage,
        ];
        mkdir($directory . '/src', 0777, true);

        try {
            foreach ($files as $name => $contents) {
                $is_added = $name === 'src/ADeclaration.php' || $name === 'src/usage.php';
                file_put_contents(
                    $directory . '/' . $name,
                    $added_after_first_run && $is_added ? '<?php' : $contents,
                );
            }

            $class_map = ['PsalmTestApp' => $directory . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'App.php'];
            [$config, $providers] = $this->createProject(CacheMode::Memory, null, $directory, $class_map);
            $expected_issues = $this->analyze($config, $providers);

            foreach ($files as $name => $contents) {
                file_put_contents($directory . '/' . $name, $contents);
            }

            $issues = $this->analyze($config, $providers);

            if ($added_after_first_run) {
                $without_cache = $this->createProject(CacheMode::Memory, null, $directory, $class_map);
                $expected_issues = $this->analyze(...$without_cache);
            }

            self::assertSame($expected_issues, $issues);
        } finally {
            foreach ($files as $name => $_) {
                unlink($directory . '/' . $name);
            }

            rmdir($directory . '/src');
            rmdir($directory);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: bool}>
     * @psalm-pure
     */
    public static function provideMethodsOfTheClassAnAutoloadFileNames(): iterable
    {
        yield 'included file' => [
            'public function boot(): void { require_once __DIR__ . "/ADeclaration.php"; }',
            '<?php define("PSALM_TEST_ARCH", php_uname("m"));',
            '<?php function psalm_test_arch(): string { return PSALM_TEST_ARCH; }',
        ];
        yield 'class' => [
            'public function get(mixed $value): bool { return $value instanceof ArrayObject; }',
            '<?php class ArrayObject { public function own(): int { return 1; } }',
            '<?php function psalm_test_own(ArrayObject $a): int { return $a->own(); }',
        ];
        yield 'class a signature names too' => [
            'public function get(ArrayObject $value): bool { return $value instanceof ArrayObject; }',
            '<?php class ArrayObject { public function own(): int { return 1; } }',
            '<?php function psalm_test_own(ArrayObject $a): int { return $a->own(); }',
        ];
        yield 'function' => [
            'public function boot(): void { function psalm_test_nested(): int { return 1; } }',
            '<?php',
            '<?php function psalm_test_usage(): int { return psalm_test_nested(); }',
        ];
        yield 'alias of a class another file declares after the first run' => [
            'public function boot(): void { class_alias(PsalmTestApp::class, "PsalmTestLegacy"); }',
            '<?php final class PsalmTestChild extends PsalmTestLegacy { public function c(): int { return $this->own(); } }',
            '<?php class PsalmTestLegacy { public function own(): int { return 1; } }',
            true,
        ];
        yield 'class another file declares after the first run' => [
            'public function boot(): void { class PsalmTestExtra { public function other(): int { return 2; } } }',
            '<?php class PsalmTestExtra { public function own(): int { return 1; } }',
            '<?php function psalm_test_own(PsalmTestExtra $a): int { return $a->own(); }',
            true,
        ];
        yield 'parent of an anonymous class' => [
            'public function get(): object { return new class extends ArrayObject {}; }',
            '<?php class ArrayObject { public function own(): int { return 1; } }',
            '<?php function psalm_test_own(ArrayObject $a): int { return $a->own(); }',
        ];
        yield 'interface of an anonymous class' => [
            'public function get(): object { return new class implements SplObserver {}; }',
            '<?php interface SplObserver { public function own(): int; }',
            '<?php function psalm_test_own(SplObserver $a): int { return $a->own(); }',
        ];
    }

    /**
     * @param array<string, string> $class_map
     * @return array{Config, Providers}
     */
    private function createProject(
        CacheMode $mode,
        ?string $cache_directory = null,
        string $base_dir = self::BASE_DIR,
        array $class_map = [],
    ): array {
        $config = Config::loadFromXML(
            (string) realpath($base_dir),
            '<?xml version="1.0"?>'
            . '<psalm autoloader="autoloader.php">'
            . '<projectFiles><directory name="src" /></projectFiles>'
            . '</psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());
        if ($cache_directory !== null) {
            $config->cache_directory = $cache_directory;
        }

        $loader = new ClassLoader();
        $loader->addClassMap($class_map ?: ['ShallowThenDeep\\Model' => self::model()[0]]);
        $config->setComposerClassLoader([$loader]);

        return [
            $config,
            new Providers(
                new FileProvider(),
                new ParserCacheProvider($config, $mode),
                new FileStorageCacheProvider($config, '', $mode),
                new ClassLikeStorageCacheProvider($config, '', $mode),
                new FileReferenceCacheProvider($config, '', $mode),
                new ProjectCacheProvider(),
            ),
        ];
    }

    /**
     * @return array{string, string} the path of the file of the class-like the autoload file names, and its contents
     */
    private static function model(): array
    {
        $path = (string) realpath(self::BASE_DIR) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Model.php';

        return [$path, (string) file_get_contents($path)];
    }

    /**
     * @return list<string> `file:type` of the issues
     */
    private function analyze(Config $config, Providers $providers, bool $taint = false): array
    {
        RuntimeCaches::clearAll();
        IssueBuffer::clear();

        $project_analyzer = new ProjectAnalyzer($config, $providers);

        if ($taint) {
            $project_analyzer->trackTaintedInputs();
        }

        $project_analyzer->check($config->base_dir);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        $issues = [];

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = basename($issue->file_path) . ':' . $issue->type;
            }
        }

        sort($issues);

        return $issues;
    }
}
