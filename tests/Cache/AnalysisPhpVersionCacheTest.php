<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;

use function array_diff;
use function array_diff_assoc;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function basename;
use function gc_collect_cycles;
use function hash;
use function ksort;
use function microtime;
use function scandir;
use function sort;
use function str_starts_with;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

/**
 * What the caches hold for a file depends on the PHP version the code is analysed for, so a run for another version
 * must not use it.
 */
final class AnalysisPhpVersionCacheTest extends TestCase
{
    private const FILES = [
        'T.php' => "<?php\ntrait T { public const int C = 1; }\n",
        'M.php' => "<?php\nfunction m(int \$i): int { return match (\$i) { default => 2 }; }\n",
    ];

    private const ISSUES_FOR_7_4 = [
        'ConstantDeclarationInTrait T.php:2:11',
        'ParseError M.php:2:47',
    ];

    private const DIFF_FILES = [
        'S.php' => "<?php\nfunction s(string \$s): bool { return str_contains(\$s, 'a'); }\n",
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

        self::$cache_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-version-cache-', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        // the analyzer of the last run and the runtime caches keep its caches, which hold the locks
        // removeCacheDirectory() waits for
        RuntimeCaches::clearAll();
        new ProjectAnalyzer(new TestConfig(), new Providers(new FakeFileProvider()));
        gc_collect_cycles();
        Config::removeCacheDirectory(self::$cache_root);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->cache_directory = self::$cache_root . DIRECTORY_SEPARATOR . uniqid('', true);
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

    /** Each run is a new process: new providers on the cache directory the runs before wrote */
    public function testCachedRunReportsTheIssuesOfItsPhpVersion(): void
    {
        $config = $this->newConfig();

        self::assertSame([], $this->analyze($config, $this->newProviders($config, CacheMode::Persistent), '8.2'));
        self::assertSame(
            self::ISSUES_FOR_7_4,
            $this->analyze($config, $this->newProviders($config, CacheMode::Persistent), '7.4'),
        );
        self::assertSame([], $this->analyze($config, $this->newProviders($config, CacheMode::Persistent), '8.2'));
    }

    /** A run that sets no version analyses for the PHP version of the process, and doesn't use what another stored */
    public function testRunWithoutAVersionDoesNotUseTheCacheOfAnotherVersion(): void
    {
        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Memory);

        self::assertSame(self::ISSUES_FOR_7_4, $this->analyze($config, $providers, '7.4'));
        self::assertSame([], $this->analyze($config, $providers, null));
        self::assertSame(self::ISSUES_FOR_7_4, $this->analyze($config, $providers, '7.4'));
    }

    /**
     * The caches were opened for 8.2 when a new analyzer on the same providers is set to 7.4: the run at 7.4 writes
     * the entries of 7.4, and none for the version of the process, which it never analysed for
     */
    public function testVersionSetAfterTheCachesWereOpenedForAnotherOne(): void
    {
        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Persistent);

        self::assertSame([], $this->analyze($config, $providers, '8.2'));
        self::assertSame(self::ISSUES_FOR_7_4, $this->analyze($config, $providers, '7.4'));

        foreach (['php-parser', 'file_cache', 'classlike_cache', 'file_reference'] as $subdir) {
            self::assertSame([7_04_00, 8_02_00], array_keys(self::versionDirectories($config, $subdir)), $subdir);
        }

        $m_path = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'M.php';
        $other_process = new ParserCacheProvider($config, '');
        $other_process->setAnalysisPhpVersion(7_04_00);
        $statements = $other_process->loadStatementsFromCache($m_path, self::FILES['M.php']);
        self::assertNotNull($statements);
        self::assertCount(1, $statements[1], 'the parse error of 7.4');
        $other_process->setAnalysisPhpVersion(8_02_00);
        $statements = $other_process->loadStatementsFromCache($m_path, self::FILES['M.php']);
        self::assertNotNull($statements);
        self::assertSame([], $statements[1]);
    }

    /**
     * The parser outlives the analyzer: a new analyzer that analyses for another PHP version must not parse with the
     * parser of the one before, and store what it parsed as the statements of its own version
     */
    public function testNewAnalyzerDoesNotParseForThePhpVersionOfTheOneBefore(): void
    {
        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Persistent);
        $m_path = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'M.php';

        $project_analyzer = new ProjectAnalyzer($config, $providers);
        $project_analyzer->setPhpVersion('7.4', 'tests');
        $project_analyzer->getCodebase()->getStatementsForFile($m_path);
        // without RuntimeCaches::clearAll(), which drops the parser
        (new ProjectAnalyzer($config, $providers))->getCodebase()->getStatementsForFile($m_path);

        $statements = (new ParserCacheProvider($config, ''))->loadStatementsFromCache($m_path, self::FILES['M.php']);
        self::assertNotNull($statements);
        self::assertSame([], $statements[1], 'the statements of the PHP version of the process have no parse error');
    }

    /**
     * `check($dir, true)` reports the issues of the files that didn't change from the reference cache, which must be
     * the one of the run's version
     */
    public function testDiffRunReportsTheIssuesOfItsPhpVersion(): void
    {
        $config = $this->newConfig();
        $undefined_function = ['UndefinedFunction S.php:2:38'];

        self::assertSame([], $this->analyzeDiff($config, '8.2'));

        // nothing is cached for 7.4 yet, so every file is analysed
        self::assertSame($undefined_function, $this->analyzeDiff($config, '7.4'));
        self::assertFalse(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);

        self::assertSame($undefined_function, $this->analyzeDiff($config, '7.4'));
        self::assertTrue(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);

        self::assertSame([], $this->analyzeDiff($config, '8.2'));
        self::assertTrue(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);
    }

    public function testEachPhpVersionHasItsOwnEntries(): void
    {
        $config = $this->newConfig();
        $config->array_cache = false;

        $cache = new Cache($config, 'test');
        $cache->setAnalysisPhpVersion(8_02_00);
        $cache->saveItem('key', '8.2', 'hash');
        $cache->setAnalysisPhpVersion(7_04_00);
        self::assertNull($cache->getItem('key', 'hash'));
        self::assertFalse($cache->hasItem('key'));
        $cache->saveItem('key', '7.4', 'hash');

        $other_process = new Cache($config, 'test');
        $other_process->setAnalysisPhpVersion(8_02_00);
        self::assertSame('8.2', $other_process->getItem('key', 'hash'));
        $other_process->setAnalysisPhpVersion(7_04_00);
        self::assertSame('7.4', $other_process->getItem('key', 'hash'));
    }

    public function testConsolidationConsolidatesEveryPhpVersion(): void
    {
        // glob() would read the brackets as a pattern
        $this->cache_directory .= DIRECTORY_SEPARATOR . 'cache[x]';
        $config = $this->newConfig();

        $cache = new Cache($config, 'test');
        $cache->setAnalysisPhpVersion(8_02_00);
        $cache->saveItem('key', '8.2', 'hash');
        $cache->setAnalysisPhpVersion(7_04_00);
        $cache->saveItem('key', '7.4', 'hash');
        // the run is over: its lock no longer keeps --consolidate-cache waiting
        unset($cache);

        (new Cache($config, 'test'))->consolidate();

        $version_directories = self::versionDirectories($config, 'test');
        self::assertSame([7_04_00, 8_02_00], array_keys($version_directories));
        foreach ($version_directories as $version => $directory) {
            $names = self::namesIn($directory);
            self::assertContains('consolidated', $names, "$version is consolidated");
            self::assertNotContains(hash('xxh128', 'key'), $names, "$version has no loose entry");
        }

        $reader = new Cache($config, 'test');
        $reader->setAnalysisPhpVersion(7_04_00);
        self::assertSame('7.4', $reader->getItem('key', 'hash'));
    }

    public function testConsolidationLeavesAPhpVersionWithoutNewEntriesAsItIs(): void
    {
        $config = $this->newConfig();

        $cache = new Cache($config, 'test');
        $cache->setAnalysisPhpVersion(8_02_00);
        $cache->saveItem('key', '8.2', 'hash');
        $cache->setAnalysisPhpVersion(7_04_00);
        $cache->saveItem('key', '7.4', 'hash');
        unset($cache);
        (new Cache($config, 'test'))->consolidate();
        $data_files = array_map(self::dataFileIn(...), self::versionDirectories($config, 'test'));

        $cache = new Cache($config, 'test');
        $cache->setAnalysisPhpVersion(7_04_00);
        $cache->saveItem('other key', '7.4', 'hash');
        unset($cache);
        (new Cache($config, 'test'))->consolidate();
        $consolidated_again = array_map(self::dataFileIn(...), self::versionDirectories($config, 'test'));

        self::assertSame([7_04_00, 8_02_00], array_keys($consolidated_again));
        self::assertSame([7_04_00], array_keys(array_diff_assoc($consolidated_again, $data_files)));
    }

    /**
     * The directory of each analysed PHP version of the cache, read without glob(), which would read wildcards in
     * the path of the cache directory
     *
     * @return array<int, string>
     */
    private static function versionDirectories(Config $config, string $subdir): array
    {
        $identities = $config->getCacheDirectory() . DIRECTORY_SEPARATOR . $subdir;
        $directories = [];
        foreach (self::namesIn($identities) as $identity) {
            foreach (self::namesIn($identities . DIRECTORY_SEPARATOR . $identity) as $version) {
                $directories[(int) $version] = $identities . DIRECTORY_SEPARATOR . $identity
                    . DIRECTORY_SEPARATOR . $version;
            }
        }
        ksort($directories);

        return $directories;
    }

    /** @return list<string> */
    private static function namesIn(string $directory): array
    {
        $names = scandir($directory);
        self::assertNotFalse($names);

        return array_values(array_diff($names, ['.', '..']));
    }

    private static function dataFileIn(string $directory): string
    {
        $data_files = array_values(array_filter(
            self::namesIn($directory),
            static fn(string $name): bool => str_starts_with($name, 'consolidated-'),
        ));
        self::assertCount(1, $data_files);

        return $data_files[0];
    }

    private function newConfig(): Config
    {
        $config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            '<?xml version="1.0"?>
                <psalm cacheDirectory="' . $this->cache_directory . '">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        return $config;
    }

    /** @param array<string, string> $files */
    private function newProviders(Config $config, CacheMode $mode, array $files = self::FILES): Providers
    {
        $file_provider = new FakeFileProvider();
        foreach ($files as $file_name => $code) {
            $file_provider->registerFile(
                $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $file_name,
                $code,
            );
        }

        return new Providers(
            $file_provider,
            new ParserCacheProvider($config, '', $mode),
            new FileStorageCacheProvider($config, '', $mode),
            new ClassLikeStorageCacheProvider($config, '', $mode),
            new FileReferenceCacheProvider($config, '', $mode),
            new ProjectCacheProvider($mode),
        );
    }

    /**
     * A `check($dir, true)` run in a new process, on the persistent caches of the runs before
     *
     * @return list<string>
     */
    private function analyzeDiff(Config $config, string $php_version): array
    {
        return $this->analyze(
            $config,
            $this->newProviders($config, CacheMode::Persistent, self::DIFF_FILES),
            $php_version,
            true,
        );
    }

    /**
     * @param ?string $php_version null for the PHP version of the process
     * @return list<string> the issues as `Type file:line:column`, sorted
     */
    private function analyze(Config $config, Providers $providers, ?string $php_version, bool $is_diff = false): array
    {
        RuntimeCaches::clearAll();

        $project_analyzer = new ProjectAnalyzer($config, $providers);
        if ($php_version !== null) {
            $project_analyzer->setPhpVersion($php_version, 'tests');
        }
        $project_analyzer->check($config->base_dir, $is_diff);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = $issue->type . ' ' . basename($issue->file_name) . ':' . $issue->line_from . ':'
                    . $issue->column_from;
            }
        }
        sort($issues);

        return $issues;
    }
}
