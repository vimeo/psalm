<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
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

use function basename;
use function microtime;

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

        parent::tearDown();
    }

    public function testAnalysisEvictsTheStatementsOfEachFile(): void
    {
        [$parser_cache, $issues] = $this->analyze(false);

        self::assertNull($parser_cache->loadStatementsFromCache($this->src_dir . 'b.php', self::CHILD_CALLING_SET_UP));
        self::assertNull($parser_cache->loadStatementsFromCache($this->src_dir . 'c.php', self::CHILD_NOT_CALLING_SET_UP));
        // B::__construct() initializes A::$x through A::setUp(), analysed from the statements of a.php parsed again,
        // which are kept from then on
        self::assertNotNull($parser_cache->loadStatementsFromCache($this->src_dir . 'a.php', self::PARENT_CLASS));
        self::assertSame(self::ISSUES, $issues);
    }

    public function testAnEditorKeepsTheStatements(): void
    {
        [$parser_cache, $issues] = $this->analyze(true);

        foreach (self::FILES as $name => $contents) {
            self::assertNotNull($parser_cache->loadStatementsFromCache($this->src_dir . $name, $contents), $name);
        }
        self::assertSame(self::ISSUES, $issues);
    }

    /**
     * @return array{ParserCacheProvider, list<string>} the parser cache, and `file:type` of the issues
     */
    private function analyze(bool $language_server): array
    {
        $config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            '<?xml version="1.0"?>'
            . '<psalm><projectFiles><directory name="src" /></projectFiles></psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        $file_provider = new FakeFileProvider();
        foreach (self::FILES as $name => $contents) {
            $file_provider->registerFile($this->src_dir . $name, $contents);
        }

        $parser_cache = new ParserCacheProvider($config, '', CacheMode::Memory);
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
