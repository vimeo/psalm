<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\CodeUseGraph;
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

use function microtime;
use function mkdir;
use function realpath;
use function sort;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

/**
 * The issues of the `<capabilityRestrictions>` at a call depend on the code of the callee: a `--diff` run from the
 * cache of the earlier runs that analyses only the callee again reports what a run of all the code reports.
 */
final class CapabilityRestrictionCacheTest extends TestCase
{
    private const CALLER = '<?php
        namespace App;

        final class A
        {
            public function run(\Support\B $b): void
            {
                $b->set(1);
            }
        }';

    private const CALLEE = '<?php
        namespace Support;

        class B
        {
            private static int $n = 0;

            public function set(int $n): void
            {
                echo $n + self::$n;
            }
        }';

    /** The project: the restriction names a directory of it, which must exist */
    private static string $base_dir;

    private Config $config;

    private FakeFileProvider $files;

    private ParserCacheProvider $parser_cache;

    private FileStorageCacheProvider $file_storage_cache;

    private ClassLikeStorageCacheProvider $classlike_storage_cache;

    private FileReferenceCacheProvider $reference_cache;

    private ProjectCacheProvider $project_cache;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];

        self::$base_dir = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR
            . uniqid('psalm-capability-restrictions-', true);
        mkdir(self::$base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'App', 0o777, true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        Config::removeCacheDirectory(self::$base_dir);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->config = Config::loadFromXML(
            self::$base_dir,
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <capabilityRestrictions>
                    <restriction capabilities="!write-globals">
                        <directory name="src/App" />
                    </restriction>
                </capabilityRestrictions>
            </psalm>',
        );
        $this->config->setIncludeCollector(new IncludeCollector());

        $this->files = new FakeFileProvider();

        // the runs share them like the ones on disk
        $this->parser_cache = new ParserCacheProvider($this->config, '', CacheMode::Memory);
        $this->file_storage_cache = new FileStorageCacheProvider($this->config, '', CacheMode::Memory);
        $this->classlike_storage_cache = new ClassLikeStorageCacheProvider($this->config, '', CacheMode::Memory);
        $this->reference_cache = new FileReferenceCacheProvider($this->config, '', CacheMode::Memory);
        $this->project_cache = new ProjectCacheProvider();
    }

    public function testDiffRunsFromTheCacheMatchARunOfAllTheCode(): void
    {
        $src = 'src' . DIRECTORY_SEPARATOR;
        $issue = $src . 'App' . DIRECTORY_SEPARATOR . 'A.php:8:17 App\A::run() needs write-globals through'
            . ' Support\B::set(), which writes Support\B::$n (' . $src . 'Support' . DIRECTORY_SEPARATOR . 'B.php:10),'
            . ' but psalm.xml restricts this file to !write-globals';

        $this->registerFiles(self::CALLEE);
        // a diff run records the code use edges, which the next ones need
        $this->assertSame([], $this->analyze());

        // the callee starts writing global state: only its file is analysed again
        $this->registerFiles(str_replace('echo $n + self::$n;', 'self::$n = $n;', self::CALLEE));
        $this->assertSame([$issue], $this->analyze('app\a::run'));
        $this->assertSame([$issue], $this->freshRun());

        // nothing changed
        $this->assertSame([$issue], $this->analyze('app\a::run'));

        // it stops
        $this->registerFiles(self::CALLEE);
        $this->assertSame([], $this->analyze('app\a::run'));
        $this->assertSame([], $this->freshRun());
    }

    private function registerFiles(string $callee): void
    {
        $src = self::$base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $this->files->registerFile($src . 'App' . DIRECTORY_SEPARATOR . 'A.php', self::CALLER);
        $this->files->registerFile($src . 'Support' . DIRECTORY_SEPARATOR . 'B.php', $callee);
    }

    /**
     * A run of all the code, with empty caches
     *
     * @return list<string>
     */
    private function freshRun(): array
    {
        return $this->analyzeWith(
            new Providers(
                $this->files,
                new ParserCacheProvider($this->config, '', CacheMode::Memory),
                new FileStorageCacheProvider($this->config, '', CacheMode::Memory),
                new ClassLikeStorageCacheProvider($this->config, '', CacheMode::Memory),
                new FileReferenceCacheProvider($this->config, '', CacheMode::Memory),
                new ProjectCacheProvider(),
            ),
            false,
        );
    }

    /**
     * A `--diff` run in a new process, with the caches of the earlier runs
     *
     * @param ?lowercase-string $skipped_method a method the run must not analyse again
     * @return list<string>
     */
    private function analyze(?string $skipped_method = null): array
    {
        return $this->analyzeWith(
            new Providers(
                $this->files,
                $this->parser_cache,
                $this->file_storage_cache,
                $this->classlike_storage_cache,
                $this->reference_cache,
                $this->project_cache,
            ),
            true,
            $skipped_method,
        );
    }

    /**
     * @param ?lowercase-string $skipped_method
     * @return list<string> the RestrictedCapability issues
     */
    private function analyzeWith(Providers $providers, bool $is_diff, ?string $skipped_method = null): array
    {
        RuntimeCaches::clearAll();

        $project_analyzer = new ProjectAnalyzer($this->config, $providers);
        $project_analyzer->setPhpVersion('8.3', 'tests');
        $project_analyzer->check(self::$base_dir, $is_diff);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        if ($skipped_method !== null) {
            $info = $project_analyzer->getCodebase()->code_use_graph->getMutationInfo()[
                CodeUseGraph::functionLikeNode($skipped_method)
            ];
            $this->assertFalse($info['fresh'], $skipped_method . ' is analysed again');
        }

        $issues = [];

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->type === 'RestrictedCapability') {
                    $issues[] = $issue->file_name . ':' . $issue->line_from . ':' . $issue->column_from . ' '
                        . $issue->message;
                }
            }
        }

        sort($issues);

        return $issues;
    }
}
