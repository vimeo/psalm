<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Provider;

use Override;
use PHPUnit\Framework\Attributes\TestWith;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Return_;
use Psalm\Config;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Tests\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function dirname;
use function extension_loaded;
use function ini_get;
use function ini_set;
use function realpath;
use function str_repeat;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

/**
 * A vendor file, which the parser cache doesn't keep, is requested several times, as the analysis of the classes
 * extending it does: each request must get what parsing the file at that moment gives.
 */
final class StatementsProviderTest extends TestCase
{
    private const PHP_VERSION_ID = 8_02_00;

    private FakeFileProvider $files;

    private StatementsProvider $provider;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->files = new FakeFileProvider();
        $this->files->registerFile(self::vendorFilePath(), '<?php class Acme { public function f(): void {} }');
        $this->provider = new StatementsProvider($this->files, new FakeParserCacheProvider());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testEveryRequestGetsTheStatementsOfTheFile(bool $use_igbinary): void
    {
        self::useIgbinary($use_igbinary);

        for ($i = 0; $i < 4; $i++) {
            $this->assertEquals($this->parse(), $this->getStatements());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testEveryRequestGetsStatementsOfItsOwn(bool $use_igbinary): void
    {
        self::useIgbinary($use_igbinary);
        $this->getStatements();
        $this->getStatements();

        $third = $this->getStatements();
        $this->assertInstanceOf(Class_::class, $third[0]);
        $third[0]->stmts = [];
        $fourth = $this->getStatements();

        $this->assertNotSame($third[0], $fourth[0]);
        $this->assertEquals($this->parse(), $fourth);
    }

    public function testRequestAfterAChangeGetsTheNewStatements(): void
    {
        $this->getStatements();
        $this->getStatements();

        $this->files->setContents(self::vendorFilePath(), '<?php class Acme { public function g(): void {} }');

        $this->assertEquals($this->parse(), $this->getStatements());
    }

    public function testRequestForAnotherPhpVersionGetsTheStatementsOfThatVersion(): void
    {
        $this->files->setContents(self::vendorFilePath(), '<?php enum Suit {}');
        $this->provider->getStatementsForFile(self::vendorFilePath(), 8_01_00, false);
        $enum = $this->provider->getStatementsForFile(self::vendorFilePath(), 8_01_00, false);

        // as ProjectAnalyzer::setPhpVersion() does
        StatementsProvider::clearParser();
        $stmts = $this->provider->getStatementsForFile(self::vendorFilePath(), 8_00_00, false);

        // enums don't exist before PHP 8.1
        $this->assertNotEquals($enum, $stmts);
        $this->assertEquals($this->parse(8_00_00), $stmts);
    }

    public function testFloatsComeBackExactWhateverTheSerializePrecision(): void
    {
        self::useIgbinary(false);
        $this->files->setContents(self::vendorFilePath(), '<?php return 1.000000000000001;');
        $precision = ini_set('serialize_precision', '14');

        try {
            $this->getStatements();
            $this->getStatements();
            $third = $this->getStatements();

            $this->assertSame('14', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }

        $this->assertInstanceOf(Return_::class, $third[0]);
        $this->assertInstanceOf(Float_::class, $third[0]->expr);
        $this->assertSame(1.000_000_000_000_001, $third[0]->expr->value);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDeeplyNestedStatementsComeBackWhateverTheUnserializeDepthLimit(bool $use_igbinary): void
    {
        self::useIgbinary($use_igbinary);
        $this->files->setContents(self::vendorFilePath(), '<?php $a = "a"' . str_repeat(' . "a"', 120) . ';');
        $max_depth = ini_set('unserialize_max_depth', '16');

        try {
            $this->getStatements();
            $this->getStatements();
            $third = $this->getStatements();
        } finally {
            ini_set('unserialize_max_depth', (string) $max_depth);
        }

        $this->assertEquals($this->parse(), $third);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStatementsTooDeepToSerializeComeBackToo(bool $use_igbinary): void
    {
        self::useIgbinary($use_igbinary);
        // serializing 10 000 nested concatenations runs out of stack
        $this->files->setContents(self::vendorFilePath(), '<?php $a = "a"' . str_repeat(' . "a"', 10_000) . ';');

        $this->getStatements();
        $this->getStatements();

        // assertEquals() takes minutes to compare trees this deep
        /** @psalm-suppress LooseEqualityComparison compares the trees */
        $this->assertTrue($this->parse() == $this->getStatements());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStatementsTooDeepToSerializeComeBackOncePackedInMemory(bool $use_igbinary): void
    {
        self::useIgbinary($use_igbinary);
        $file_path = self::$src_dir_path . 'Acme.php';
        $this->files->registerFile(
            $file_path,
            '<?php $a = ' . str_repeat('array(', 1_500) . '1' . str_repeat(')', 1_500) . ';',
        );
        $cache = new ParserCacheProvider($this->testConfig, CacheMode::Memory);
        $provider = new StatementsProvider($this->files, $cache);
        $stmts = $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false);
        $provider->packStatements($file_path);
        $provider->unpackStatements($file_path);

        /** @psalm-suppress LooseEqualityComparison compares the trees */
        $this->assertTrue($stmts == $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false));
    }

    /**
     * Each code nests exactly $nesting nodes
     */
    #[TestWith(['<?php 1;', 2])]
    #[TestWith(['<?php - - - - - - - - 1;', 10])]
    #[TestWith(['<?php [[[[[[[[1]]]]]]]];', 18])]
    #[TestWith(['<?php f(f(f(f(f(f(f(f(1))))))));', 18])]
    #[TestWith(['<?php A;[[[[[[[[1]]]]]]]];', 18])]
    #[TestWith(['<?php f(A);', 5])]
    public function testNestingIsComparedWithTheMaximum(string $code, int $nesting): void
    {
        $stmts = StatementsProvider::parseStatements($code, self::PHP_VERSION_ID);

        $this->assertFalse(StatementsProvider::isNestedDeeperThan($stmts, $nesting));
        $this->assertTrue(StatementsProvider::isNestedDeeperThan($stmts, $nesting - 1));
    }

    #[TestWith(['plain-app', 'lib/Acme.php', true])]
    #[TestWith(['vendor-app', 'lib/Acme.php', true])]
    #[TestWith(['stub-app', 'lib/Acme.php', true])]
    #[TestWith(['vendor/app', 'lib/Acme.php', true])]
    #[TestWith(['plain-app', 'lib/vendor-tools/Acme.php', true])]
    #[TestWith(['plain-app', 'lib/Acme-vendor.php', true])]
    #[TestWith(['plain-app', 'vendor/Acme.php', false])]
    #[TestWith(['vendor-app', 'vendor/Acme.php', false])]
    #[TestWith(['plain-app', 'lib/vendor/Acme.php', false])]
    public function testOnlyVendorDirectoriesBypassTheParserCache(
        string $project_directory,
        string $relative_path,
        bool $should_cache,
    ): void {
        $this->testConfig->base_dir = str_replace('/', DIRECTORY_SEPARATOR, '/tmp/' . $project_directory);
        $file_path = $this->testConfig->base_dir . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative_path);
        $contents = '<?php class Acme {}';
        $this->files->registerFile($file_path, $contents);
        $cache = new ParserCacheProvider($this->testConfig, CacheMode::Memory);
        $provider = new StatementsProvider($this->files, $cache);

        $this->assertFalse($this->testConfig->isInProjectDirs($file_path));
        $stmts = $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false);

        $this->assertSame($should_cache, $cache->loadStatementsFromCache($file_path, $contents) !== null);
        $this->assertEquals($stmts, $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false));
        $this->assertSame($should_cache ? [$file_path => []] : [], $provider->getDiffMap());
    }

    #[TestWith(['plain-app', 'lib/Acme.php', true])]
    #[TestWith(['vendor-app', 'lib/Acme.php', true])]
    #[TestWith(['vendor/pkg/app', 'lib/Acme.php', true])]
    #[TestWith(['plain-app', 'lib/vendor-tools/Acme.php', true])]
    #[TestWith(['plain-app', 'lib/Acme-vendor.php', true])]
    #[TestWith(['plain-app', 'vendor/Acme.php', false])]
    #[TestWith(['vendor-app', 'vendor/Acme.php', false])]
    #[TestWith(['plain-app', 'lib/vendor/Acme.php', false])]
    #[TestWith(['vendor/pkg/app', '../lib/Acme.php', true])]
    #[TestWith(['plain-app', '../vendor/Acme.php', false])]
    #[TestWith(['vendor/pkg/app', '../vendor/Acme.php', false])]
    public function testOnlyRealVendorDirectoriesBypassTheParserCache(
        string $project_directory,
        string $relative_path,
        bool $should_cache,
    ): void {
        $temporary_directory = realpath(sys_get_temp_dir());
        $this->assertIsString($temporary_directory);
        $directory = $temporary_directory . DIRECTORY_SEPARATOR . uniqid('psalm-statements-');
        $filesystem = new Filesystem();

        try {
            $this->testConfig->base_dir = $directory . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $project_directory);
            $file_path = $this->testConfig->base_dir . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $relative_path);
            $filesystem->mkdir([$this->testConfig->base_dir, dirname($file_path)]);
            $contents = '<?php class Acme {}';
            $filesystem->dumpFile($file_path, $contents);
            $file_path = realpath($file_path);
            $this->assertIsString($file_path);
            $this->assertFileExists($file_path);
            $this->assertSame($relative_path, $this->testConfig->shortenFileName($file_path));
            $this->assertFalse($this->testConfig->isInProjectDirs($file_path));

            $cache = new ParserCacheProvider($this->testConfig, CacheMode::Memory);
            $provider = new StatementsProvider(new FileProvider(), $cache);
            $stmts = $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false);

            $this->assertSame($should_cache, $cache->loadStatementsFromCache($file_path, $contents) !== null);
            $this->assertEquals($stmts, $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false));
            $this->assertSame($should_cache ? [$file_path => []] : [], $provider->getDiffMap());
        } finally {
            $filesystem->remove($directory);
        }
    }

    public function testVendorDirectoryInsideProjectDirsUsesTheParserCache(): void
    {
        $file_path = self::$src_dir_path . 'vendor' . DIRECTORY_SEPARATOR . 'Acme.php';
        $contents = '<?php class Acme {}';
        $this->files->registerFile($file_path, $contents);
        $cache = new ParserCacheProvider($this->testConfig, CacheMode::Memory);
        $provider = new StatementsProvider($this->files, $cache);

        $this->assertTrue($this->testConfig->isInProjectDirs($file_path));
        $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false);

        $this->assertNotNull($cache->loadStatementsFromCache($file_path, $contents));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testStubInAVendorDirectoryUsesTheParserCache(bool $is_stub_file): void
    {
        $file_path = self::vendorFilePath();
        $contents = $this->files->getContents($file_path);
        $cache = new ParserCacheProvider($this->testConfig, CacheMode::Memory);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->statements_provider = new StatementsProvider($this->files, $cache);
        if ($is_stub_file) {
            $codebase->scanner->addStubFileToDeepScan($file_path);
        }

        $this->assertFalse($this->testConfig->isInProjectDirs($file_path));
        $stmts = $codebase->getStatementsForFile($file_path);

        $cache_key = StatementsProvider::getCacheKey($file_path, $is_stub_file);
        $this->assertSame($is_stub_file, $cache->loadStatementsFromCache($cache_key, $contents) !== null);
        $this->assertEquals($stmts, $codebase->getStatementsForFile($file_path));
    }

    /**
     * In memory, eviction drops the only copy; on disk it would stay
     */
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    public function testScannedStubStatementsAreEvictedUnlessTheyAreNeededAgain(
        bool $language_server,
        bool $kept,
    ): void {
        $file_path = self::vendorFilePath();
        $contents = '<?php class Acme { public function f(): void {} }';
        $this->file_provider->registerFile($file_path, $contents);
        $cache = new ParserCacheProvider($this->testConfig, CacheMode::Memory);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->statements_provider = new StatementsProvider($this->file_provider, $cache);
        $codebase->language_server = $language_server;

        $codebase->scanner->addStubFileToDeepScan($file_path);
        $codebase->register_stub_files = true;
        $codebase->scanFiles();
        $codebase->register_stub_files = false;

        $this->assertTrue($codebase->classlike_storage_provider->has('acme'));
        $cache_key = StatementsProvider::getCacheKey($file_path, true);
        $this->assertSame($kept, $cache->loadStatementsFromCache($cache_key, $contents) !== null);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAStubIsParsedAgainAsOtherCode(bool $do_diff): void
    {
        $file_path = self::$src_dir_path . 'a.php';
        $this->file_provider->registerFile($file_path, '<?php function stub(): int { return 1; }');
        $cache = new ParserCacheProvider($this->testConfig, CacheMode::Memory);
        $provider = new StatementsProvider($this->file_provider, $cache);
        $provider->getStatementsForFile($file_path, 7_04_00, $do_diff, null, true);
        $this->file_provider->registerFile($file_path, $contents = '<?php function other(): int { return 1; }');

        $this->assertTrue($provider->hasChanged($file_path, $contents, true));
        $this->assertFalse($provider->hasChanged($file_path, $contents, false));
        $stmts = $provider->getStatementsForFile($file_path, 7_04_00, $do_diff);

        $this->assertCount(1, $stmts);
        $this->assertSame([], $provider->getChangedMembers());

        $provider->evictStatements($file_path);
        foreach ([true, false] as $is_stub_file) {
            $this->assertNull($cache->getHash(StatementsProvider::getCacheKey($file_path, $is_stub_file)));
        }
    }

    public function testWithoutAParserCacheProviderGetsTheCurrentStatements(): void
    {
        $file_path = self::$src_dir_path . 'Acme.php';
        $this->files->registerFile($file_path, '<?php class Acme {}');
        $provider = new StatementsProvider($this->files);
        $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false);
        $this->files->setContents($file_path, '<?php class Changed {}');

        $stmts = $provider->getStatementsForFile($file_path, self::PHP_VERSION_ID, false);

        $this->assertInstanceOf(Class_::class, $stmts[0]);
        $this->assertSame('Changed', $stmts[0]->name?->name);
    }

    /**
     * @return list<Stmt>
     */
    private function getStatements(): array
    {
        return $this->provider->getStatementsForFile(self::vendorFilePath(), self::PHP_VERSION_ID, false);
    }

    /**
     * @return list<Stmt>
     */
    private function parse(int $php_version_id = self::PHP_VERSION_ID): array
    {
        $parse_errors = [];
        StatementsProvider::clearParser();

        return StatementsProvider::parseStatements(
            $this->files->getContents(self::vendorFilePath()),
            $php_version_id,
            $parse_errors,
        );
    }

    private static function useIgbinary(bool $use_igbinary): void
    {
        if ($use_igbinary && !extension_loaded('igbinary')) {
            self::markTestSkipped('igbinary is not loaded');
        }

        Config::getInstance()->use_igbinary = $use_igbinary;
    }

    /**
     * Outside the project directories and below a vendor directory: the parser cache doesn't keep this file
     *
     * @psalm-pure
     */
    private static function vendorFilePath(): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'Acme.php';
    }
}
