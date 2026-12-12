<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;

use function basename;
use function file_put_contents;
use function microtime;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * The contents of a file read from disk are not kept in memory once the file is analysed, except by an editor.
 */
final class ContentsAfterAnalysisTest extends TestCase
{
    private const FILES = [
        'a.php' => <<<'PHP'
            <?php
            final class A {
                public function f(): void {}
            }
            PHP,
        'b.php' => <<<'PHP'
            <?php
            final class B {
                public function g(): void {
                    (new A())->f();
                }
            }
            PHP,
    ];

    private string $base_dir;

    private FileProvider $disk_file_provider;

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
        $this->base_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-contents-' . uniqid('', true);
        mkdir($this->base_dir . DIRECTORY_SEPARATOR . 'src', 0777, true);
        foreach (self::FILES as $name => $contents) {
            file_put_contents($this->srcPath($name), $contents);
        }
        $this->disk_file_provider = new FileProvider();
    }

    #[Override]
    public function tearDown(): void
    {
        foreach (self::FILES as $name => $_) {
            $this->disk_file_provider->closeFile($this->srcPath($name));
            @unlink($this->srcPath($name));
        }
        @rmdir($this->base_dir . DIRECTORY_SEPARATOR . 'src');
        @rmdir($this->base_dir);
        RuntimeCaches::clearAll();

        parent::tearDown();
    }

    public function testAnalysisForgetsTheContentsOfEachFile(): void
    {
        self::assertSame([], $this->analyze(false, false));

        foreach (self::FILES as $name => $_) {
            self::assertFalse($this->disk_file_provider->isOpen($this->srcPath($name)), $name);
        }
    }

    public function testAnEditorKeepsTheContents(): void
    {
        self::assertSame([], $this->analyze(true, false));

        foreach (self::FILES as $name => $_) {
            self::assertTrue($this->disk_file_provider->isOpen($this->srcPath($name)), $name);
        }
    }

    public function testIssuesReportedAfterTheAnalysisOfTheirFileReadItAgain(): void
    {
        self::assertSame(
            [
                'a.php:UnusedClass:A',
                'b.php:UnusedClass:B',
            ],
            $this->analyze(false, true),
        );
    }

    private function srcPath(string $name): string
    {
        return $this->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * @return list<string> `file:type:snippet` of the issues
     */
    private function analyze(bool $language_server, bool $find_unused_code): array
    {
        $config = Config::loadFromXML(
            $this->base_dir,
            '<?xml version="1.0"?>'
            . '<psalm findUnusedCode="' . ($find_unused_code ? 'true' : 'false') . '">'
            . '<projectFiles><directory name="src" /></projectFiles></psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        IssueBuffer::clear();

        $project_analyzer = new ProjectAnalyzer($config, new Providers($this->disk_file_provider));
        $codebase = $project_analyzer->getCodebase();
        $codebase->language_server = $language_server;
        if ($find_unused_code) {
            $codebase->reportUnusedCode();
        }
        $project_analyzer->check($config->base_dir);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = basename($issue->file_path) . ':' . $issue->type . ':' . $issue->selected_text;
            }
        }

        return $issues;
    }
}
