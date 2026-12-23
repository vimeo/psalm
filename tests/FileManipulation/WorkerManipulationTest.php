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

use function array_fill_keys;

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

    public function testFixesOfTheSameFileByTwoWorkersAreAdded(): void
    {
        $this->project_analyzer = $this->createProjectAnalyzer();
        $this->addFile(self::$src_dir_path . 'trait.php', '<?php
            trait T {
                public function foo(): void {
                    throw new LogicException();
                }
            }

            function bar() {
                return new stdClass();
            }');
        $this->addFile(self::$src_dir_path . 'class.php', '<?php
            final class A {
                use T;
            }');

        $data = [];

        foreach (['trait.php', 'class.php'] as $file_name) {
            RuntimeCaches::clearAll();
            $this->project_analyzer = $this->createProjectAnalyzer(['MissingReturnType', 'MissingThrowsDocblock']);
            $codebase = $this->project_analyzer->getCodebase();
            $codebase->addFilesToAnalyze([
                self::$src_dir_path . 'trait.php' => self::$src_dir_path . 'trait.php',
            ]);
            $this->analyzeFile(self::$src_dir_path . $file_name, new Context());
            $data[] = ShutdownAnalyzerTask::collect($codebase);
        }

        RuntimeCaches::clearAll();
        $this->project_analyzer = $this->createProjectAnalyzer(['MissingReturnType', 'MissingThrowsDocblock']);
        $codebase = $this->project_analyzer->getCodebase();

        foreach ($data as $worker_data) {
            $codebase->analyzer->mergeWorkerData($codebase, $worker_data);
        }

        $codebase->analyzer->updateFile(self::$src_dir_path . 'trait.php', false);

        $this->assertSame('<?php
            trait T {
                /**
                 * @throws LogicException
                 */
                public function foo(): void {
                    throw new LogicException();
                }
            }

            function bar(): stdClass {
                return new stdClass();
            }', $codebase->getFileContents(self::$src_dir_path . 'trait.php'));
    }

    /**
     * @param list<string> $issues_to_fix
     */
    private function createProjectAnalyzer(array $issues_to_fix = ['MissingPropertyType']): ProjectAnalyzer
    {
        $config = new TestConfig();
        $config->check_for_throws_docblock = true;
        $project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        );
        $project_analyzer->setPhpVersion('8.2', 'tests');
        $project_analyzer->setIssuesToFix(array_fill_keys($issues_to_fix, true));
        $project_analyzer->alterCodeAfterCompletion();

        return $project_analyzer;
    }
}
