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
use function sort;
use function sprintf;

use const DIRECTORY_SEPARATOR;

/**
 * ProjectAnalyzer::$full_run says that every project file was analysed in the run: a diff run analyses the changed
 * files and the files that depend on them, and replays the cached results of the others.
 */
final class FullRunTest extends TestCase
{
    private const CALLEE = '<?php
        final class A {
            public function f(): int {
                return 1;
            }
        }';

    private const CALLEE_CHANGED = '<?php
        final class A {
            public function f(): string {
                return "a";
            }
        }';

    private const CALLER = '<?php
        function g(A $a): string {
            return $a->f();
        }';

    private const UNRELATED = '<?php
        function h(): int {
            return 1;
        }';

    private const UNRELATED_CHANGED = '<?php
        function h(): int {
            return 2;
        }';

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
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
        );
        $this->config->setIncludeCollector(new IncludeCollector());

        $this->files = new FakeFileProvider();
        $this->registerFiles(self::CALLEE, self::UNRELATED);

        $this->parser_cache = new ParserCacheProvider($this->config, '', CacheMode::Memory);
        $this->file_storage_cache = new FileStorageCacheProvider($this->config, '', CacheMode::Memory);
        $this->classlike_storage_cache = new ClassLikeStorageCacheProvider($this->config, '', CacheMode::Memory);
        $this->reference_cache = new FileReferenceCacheProvider($this->config, '', CacheMode::Memory);
        $this->project_cache = new ProjectCacheProvider();
    }

    public function testCheckWithoutDiffIsAFullRun(): void
    {
        $project_analyzer = $this->check(false);

        self::assertTrue($project_analyzer->full_run);
        self::assertFalse($project_analyzer->getCodebase()->diff_run);
    }

    public function testDiffRunWithoutACacheToDiffIsAFullRun(): void
    {
        $project_analyzer = $this->check(true);

        self::assertTrue($project_analyzer->full_run);
        self::assertFalse($project_analyzer->getCodebase()->diff_run);
    }

    public function testDiffRunOfAChangedFileAndItsDependentsIsNotAFullRun(): void
    {
        $this->check(true);

        $this->registerFiles(self::CALLEE_CHANGED, self::UNRELATED);
        $project_analyzer = $this->check(true);

        self::assertTrue($project_analyzer->getCodebase()->diff_run);
        self::assertFalse($project_analyzer->full_run);
    }

    public function testDiffRunWithNoChangedFileIsNotAFullRun(): void
    {
        $this->check(true);

        $project_analyzer = $this->check(true);

        self::assertTrue($project_analyzer->getCodebase()->diff_run);
        self::assertFalse($project_analyzer->full_run);
    }

    public function testDiffRunReplaysTheIssuesOfTheFilesItDoesNotAnalyse(): void
    {
        $this->check(true);

        $this->registerFiles(self::CALLEE, self::UNRELATED_CHANGED);
        $project_analyzer = $this->check(true);

        self::assertTrue($project_analyzer->getCodebase()->diff_run);
        self::assertFalse($project_analyzer->full_run);
        self::assertSame(
            ['InvalidReturnStatement B.php:3:20', 'InvalidReturnType B.php:2:27'],
            self::issues(),
        );
    }

    public function testDiffRunOfTooManyChangedFilesIsAFullRun(): void
    {
        $this->registerManyFiles('return 1;');
        $this->check(true);

        $this->registerManyFiles('return 2;');
        $project_analyzer = $this->check(true);

        self::assertFalse($project_analyzer->getCodebase()->diff_run);
        self::assertTrue($project_analyzer->full_run);
    }

    public function testCheckingPathsIsNotAFullRun(): void
    {
        $project_analyzer = $this->newProjectAnalyzer();
        $project_analyzer->checkPaths([$this->config->base_dir . DIRECTORY_SEPARATOR . 'src']);

        self::assertFalse($project_analyzer->full_run);
    }

    private function registerFiles(string $callee, string $unrelated): void
    {
        $src = $this->config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $this->files->registerFile($src . 'A.php', $callee);
        $this->files->registerFile($src . 'B.php', self::CALLER);
        $this->files->registerFile($src . 'C.php', $unrelated);
    }

    /** More changed files than a diff run takes (200) */
    private function registerManyFiles(string $body): void
    {
        $src = $this->config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        for ($i = 0; $i <= 200; $i++) {
            $this->files->registerFile(
                $src . 'Many' . $i . '.php',
                sprintf('<?php function many%d(): int { %s }', $i, $body),
            );
        }
    }

    /**
     * A run in a new process: the providers are new, the caches are the ones of the earlier runs.
     */
    private function newProjectAnalyzer(): ProjectAnalyzer
    {
        RuntimeCaches::clearAll();

        $project_analyzer = new ProjectAnalyzer($this->config, new Providers(
            $this->files,
            $this->parser_cache,
            $this->file_storage_cache,
            $this->classlike_storage_cache,
            $this->reference_cache,
            $this->project_cache,
        ));
        $project_analyzer->setPhpVersion('8.3', 'tests');

        return $project_analyzer;
    }

    private function check(bool $is_diff): ProjectAnalyzer
    {
        $project_analyzer = $this->newProjectAnalyzer();
        $project_analyzer->check($this->config->base_dir, $is_diff);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        return $project_analyzer;
    }

    /**
     * @return list<string>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function issues(): array
    {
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
