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

use function array_keys;
use function basename;
use function file_put_contents;
use function microtime;
use function mkdir;
use function realpath;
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

    public function testAnalysisForgetsTheContentsOfEachFile(): void
    {
        self::assertSame([[], []], $this->analyze(false, false));
    }

    public function testAnEditorKeepsTheContents(): void
    {
        self::assertSame([[], array_keys(self::FILES)], $this->analyze(true, false));
    }

    public function testIssuesReportedAfterTheAnalysisOfTheirFileReadItAgain(): void
    {
        self::assertSame(
            [
                [
                    'a.php:UnusedClass:A',
                    'b.php:UnusedClass:B',
                ],
                array_keys(self::FILES),
            ],
            $this->analyze(false, true),
        );
    }

    /**
     * @return array{list<string>, list<string>} `file:type:snippet` of the issues, and the files whose contents are
     *                                            kept after the run
     */
    private function analyze(bool $language_server, bool $find_unused_code): array
    {
        $base_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-contents-' . uniqid('', true);
        mkdir($base_dir . DIRECTORY_SEPARATOR . 'src', 0777, true);
        // the paths Psalm reads files by, not a short 8.3 temp path of Windows
        $base_dir = (string) realpath($base_dir);
        $src_dir = $base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        foreach (self::FILES as $name => $contents) {
            file_put_contents($src_dir . $name, $contents);
        }

        $file_provider = new FileProvider();

        try {
            $config = Config::loadFromXML(
                $base_dir,
                '<?xml version="1.0"?>'
                . '<psalm findUnusedCode="' . ($find_unused_code ? 'true' : 'false') . '">'
                . '<projectFiles><directory name="src" /></projectFiles></psalm>',
            );
            $config->setIncludeCollector(new IncludeCollector());

            IssueBuffer::clear();

            $project_analyzer = new ProjectAnalyzer($config, new Providers($file_provider));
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

            $kept = [];
            foreach (self::FILES as $name => $_) {
                if ($file_provider->isOpen($src_dir . $name)) {
                    $kept[] = $name;
                }
            }

            return [$issues, $kept];
        } finally {
            foreach (self::FILES as $name => $_) {
                $file_provider->closeFile($src_dir . $name);
                @unlink($src_dir . $name);
            }
            @rmdir($src_dir);
            @rmdir($base_dir);
        }
    }
}
