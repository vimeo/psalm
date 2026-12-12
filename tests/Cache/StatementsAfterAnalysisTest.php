<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use FilesystemIterator;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_keys;
use function basename;
use function gc_collect_cycles;
use function microtime;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * The statements of a file are not kept in memory once the file is analysed, except by an editor.
 */
final class StatementsAfterAnalysisTest extends TestCase
{
    /** Analysed first: its statements are evicted before the files of its child classes look into them */
    private const PARENT_CLASS = <<<'PHP'
        <?php
        abstract class A {
            protected int $x;

            protected function setUp(): void {
                $this->x = 1;
            }
        }
        PHP;

    private const CHILD_CALLING_SET_UP = <<<'PHP'
        <?php
        final class B extends A {
            public function __construct() {
                $this->setUp();
            }
        }
        PHP;

    private const CHILD_NOT_CALLING_SET_UP = <<<'PHP'
        <?php
        final class C extends A {
            public function __construct() {}
        }
        PHP;

    private const FILES = [
        'a.php' => self::PARENT_CLASS,
        'b.php' => self::CHILD_CALLING_SET_UP,
        'c.php' => self::CHILD_NOT_CALLING_SET_UP,
    ];

    private const ISSUES = ['c.php:PropertyNotSetInConstructor'];

    private string $src_dir;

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
        $this->src_dir = __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir' . DIRECTORY_SEPARATOR . 'src'
            . DIRECTORY_SEPARATOR;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function tearDown(): void
    {
        RuntimeCaches::clearAll();
        StatementsReader::$file_path = '';
        StatementsReader::$reads = [];

        parent::tearDown();
    }

    public function testAnalysisEvictsTheStatementsOfEachFile(): void
    {
        [$parser_cache, $issues] = $this->analyze();

        // B::__construct() initializes A::$x through A::setUp(), analysed from the statements of a.php parsed again
        // after the analysis of a.php, which are dropped too once the analysis of the files is over
        foreach (self::FILES as $name => $contents) {
            self::assertNull($parser_cache->loadStatementsFromCache($this->src_dir . $name, $contents), $name);
        }
        self::assertSame(self::ISSUES, $issues);
    }

    public function testStatementsReadAfterTheirAnalysisAreLeftOnDisk(): void
    {
        $cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-statements-test-' . uniqid('', true);
        $parser_cache = null;
        try {
            [$parser_cache, $issues] = $this->analyze(cache_directory: $cache_directory);

            $records = 0;
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $cache_directory,
                FilesystemIterator::SKIP_DOTS,
            ));
            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->getFilename() !== 'lock') {
                    unlink($file->getPathname());
                    $records++;
                }
            }
            self::assertGreaterThan(0, $records);

            // without its record, a file can only be read from memory
            foreach (self::FILES as $name => $contents) {
                self::assertNull($parser_cache->loadStatementsFromCache($this->src_dir . $name, $contents), $name);
            }
            self::assertSame(self::ISSUES, $issues);
        } finally {
            // the cache holds a lock on its directory until the project analyzer that holds it is gone
            unset($parser_cache);
            $this->setUpProjectAnalyzer();
            gc_collect_cycles();
            Config::removeCacheDirectory($cache_directory);
        }
    }

    #[TestWith([false], 'memory cache')]
    #[TestWith([true], 'disk cache')]
    public function testStatementsReadByTheAnalysisOfAFileAreNotKeptForTheNextOne(bool $disk_cache): void
    {
        $cache_directory = $disk_cache
            ? sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-statements-test-' . uniqid('', true)
            : null;
        StatementsReader::$file_path = $this->src_dir . 'a.php';
        $parser_cache = null;
        try {
            [$parser_cache, $issues] = $this->analyze(cache_directory: $cache_directory);

            self::assertSame(['b.php', 'c.php'], array_keys(StatementsReader::$reads));
            self::assertNotSame(StatementsReader::$reads['b.php'], StatementsReader::$reads['c.php']);
            self::assertSame(self::ISSUES, $issues);
        } finally {
            if ($cache_directory !== null) {
                unset($parser_cache);
                $this->setUpProjectAnalyzer();
                gc_collect_cycles();
                Config::removeCacheDirectory($cache_directory);
            }
        }
    }

    public function testAnEditorKeepsTheStatementsReadByTheAnalysisOfAFile(): void
    {
        StatementsReader::$file_path = $this->src_dir . 'a.php';

        [, $issues] = $this->analyze(language_server: true);

        self::assertSame(['b.php', 'c.php'], array_keys(StatementsReader::$reads));
        self::assertSame(StatementsReader::$reads['b.php'], StatementsReader::$reads['c.php']);
        self::assertSame(self::ISSUES, $issues);
    }

    public function testAnEditorKeepsTheStatements(): void
    {
        [$parser_cache, $issues] = $this->analyze(language_server: true);

        foreach (self::FILES as $name => $contents) {
            self::assertNotNull($parser_cache->loadStatementsFromCache($this->src_dir . $name, $contents), $name);
        }
        self::assertSame(self::ISSUES, $issues);
    }

    #[TestWith([true, false], 'language server')]
    #[TestWith([false, true], 'server mode')]
    public function testStatementsReadAfterTheirAnalysisAreKeptForAnEditor(bool $language_server, bool $server_mode): void
    {
        [$parser_cache, $issues] = $this->analyze($language_server, $server_mode);

        $first = $parser_cache->loadStatementsFromCache($this->src_dir . 'a.php', self::PARENT_CLASS);
        $second = $parser_cache->loadStatementsFromCache($this->src_dir . 'a.php', self::PARENT_CLASS);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame($first[0][0], $second[0][0]);
        self::assertSame(self::ISSUES, $issues);
    }

    /**
     * @param ?string $cache_directory the directory of a persistent parser cache, a memory one without it
     * @return array{ParserCacheProvider, list<string>} the parser cache, and `file:type` of the issues
     */
    private function analyze(
        bool $language_server = false,
        bool $server_mode = false,
        ?string $cache_directory = null,
    ): array {
        $config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            '<?xml version="1.0"?>'
            . '<psalm><projectFiles><directory name="src" /></projectFiles></psalm>',
        );
        if ($cache_directory !== null) {
            $config->cache_directory = $cache_directory;
        }
        $config->setIncludeCollector(new IncludeCollector());
        $config->eventDispatcher->registerClass(StatementsReader::class);

        $file_provider = new FakeFileProvider();
        foreach (self::FILES as $name => $contents) {
            $file_provider->registerFile($this->src_dir . $name, $contents);
        }

        $parser_cache = new ParserCacheProvider(
            $config,
            '',
            $cache_directory !== null ? CacheMode::Persistent : CacheMode::Memory,
        );
        $providers = new Providers(
            $file_provider,
            $parser_cache,
            new FileStorageCacheProvider($config, '', CacheMode::Memory),
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );

        IssueBuffer::clear();

        $project_analyzer = new ProjectAnalyzer($config, $providers);
        $project_analyzer->getCodebase()->language_server = $language_server;
        $project_analyzer->getCodebase()->server_mode = $server_mode;
        $project_analyzer->check($config->base_dir);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = basename($issue->file_path) . ':' . $issue->type;
            }
        }

        return [$parser_cache, $issues];
    }
}
