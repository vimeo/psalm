<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Psalm\Context;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Fork\ShutdownAnalyzerTask;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;

final class WorkerManipulationTest extends DeferredAnalyzerTestCase
{
    protected ProjectAnalyzer $project_analyzer;

    public function testPropertyTypeFoundByAWorkerIsAdded(): void
    {
        $this->project_analyzer = $this->createProjectAnalyzer();
        $this->addFile(self::$src_dir_path . 'somefile.php', '<?php
            class A {
                public $u;

                public function __construct(int $i) {
                    $this->u = $i;
                }
            }');
        $this->analyzeFile(self::$src_dir_path . 'somefile.php', new Context());

        $data = ShutdownAnalyzerTask::collect($this->project_analyzer->getCodebase());

        // the main process has not analysed the file
        RuntimeCaches::clearAll();
        $this->project_analyzer = $this->createProjectAnalyzer();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->analyzer->mergeWorkerData($codebase, $data);
        $codebase->analyzer->updateFile(self::$src_dir_path . 'somefile.php', false);

        $this->assertSame('<?php
            class A {
                public int $u;

                public function __construct(int $i) {
                    $this->u = $i;
                }
            }', $codebase->getFileContents(self::$src_dir_path . 'somefile.php'));
    }

    private function createProjectAnalyzer(): ProjectAnalyzer
    {
        $project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        );
        $project_analyzer->setPhpVersion('8.2', 'tests');
        $project_analyzer->setIssuesToFix(['MissingPropertyType' => true]);
        $project_analyzer->alterCodeAfterCompletion();

        return $project_analyzer;
    }
}
