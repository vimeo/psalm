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

    public function testAFileWithAParseErrorFoundByAWorkerIsLeftUnchanged(): void
    {
        $contents = '<?php
            class A {
                public $u;

                public function __construct(int $i) {
                    $this->u = $i;
                }

                public private(set) int $v = 1;
            }';
        $this->project_analyzer = $this->createProjectAnalyzer();
        $this->addFile(self::$src_dir_path . 'somefile.php', $contents);
        $this->analyzeFile(self::$src_dir_path . 'somefile.php', new Context());

        $data = ShutdownAnalyzerTask::collect($this->project_analyzer->getCodebase());

        // the main process has not analysed the file
        RuntimeCaches::clearAll();
        $this->project_analyzer = $this->createProjectAnalyzer();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->analyzer->mergeWorkerData($codebase, $data);
        $codebase->analyzer->updateFile(self::$src_dir_path . 'somefile.php', false);

        $this->assertSame($contents, $codebase->getFileContents(self::$src_dir_path . 'somefile.php'));
    }

    public function testPropertyTypeOfAClassAnalysedAgainInAFileIncludingItIsKept(): void
    {
        $class_file_path = self::$src_dir_path . 'Service.php';
        $including_file_path = self::$src_dir_path . 'somefile.php';
        $this->project_analyzer = $this->createProjectAnalyzer();
        $this->addFile($class_file_path, '<?php
            final class Service {
                private $set;
                private $left;

                public function __construct() {
                    $this->set = 1;
                }

                public function leave(): void {
                    $this->left = 2;
                }
            }');
        $this->addFile($including_file_path, '<?php
            require_once __DIR__ . "/Service.php";');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->addFilesToAnalyze([$class_file_path => $class_file_path]);
        $this->analyzeFile($class_file_path, new Context());
        $this->analyzeFile($including_file_path, new Context());
        $codebase->analyzer->updateFile($class_file_path, false);

        $this->assertSame('<?php
            final class Service {
                private int $set;
                private int|null $left = null;

                public function __construct() {
                    $this->set = 1;
                }

                public function leave(): void {
                    $this->left = 2;
                }
            }', $codebase->getFileContents($class_file_path));
    }

    public function testNoPropertyTypeIsAddedForAWriteFoundByAnotherWorker(): void
    {
        $this->project_analyzer = $this->createProjectAnalyzer();
        $this->addFile(self::$src_dir_path . 'class.php', '<?php
            final class A {
                public $u = 1;
            }');
        $this->addFile(self::$src_dir_path . 'write.php', '<?php
            function write(A $a): void {
                $a->u = "none";
            }');

        $data = [];

        foreach (['write.php', 'class.php'] as $file_name) {
            RuntimeCaches::clearAll();
            $this->project_analyzer = $this->createProjectAnalyzer();
            $codebase = $this->project_analyzer->getCodebase();
            $codebase->addFilesToAnalyze([
                self::$src_dir_path . 'class.php' => self::$src_dir_path . 'class.php',
            ]);
            $this->analyzeFile(self::$src_dir_path . $file_name, new Context());
            $data[] = ShutdownAnalyzerTask::collect($codebase);
        }

        RuntimeCaches::clearAll();
        $this->project_analyzer = $this->createProjectAnalyzer();
        $codebase = $this->project_analyzer->getCodebase();

        foreach ($data as $worker_data) {
            $codebase->analyzer->mergeWorkerData($codebase, $worker_data);
        }

        $codebase->analyzer->updateFile(self::$src_dir_path . 'class.php', false);

        $this->assertSame('<?php
            final class A {
                /**
                 * @var int
                 */
                public $u = 1;
            }', $codebase->getFileContents(self::$src_dir_path . 'class.php'));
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

        $this->alterTraitWithWorkers(['trait.php', 'class.php']);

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
            }', $this->project_analyzer->getCodebase()->getFileContents(self::$src_dir_path . 'trait.php'));
    }

    public function testFixesOfTheSameMethodByTwoWorkersAreMerged(): void
    {
        $this->project_analyzer = $this->createProjectAnalyzer();
        $this->addFile(self::$src_dir_path . 'trait.php', '<?php
            trait T {
                public function foo(): void {
                    $this->bar();
                }

                abstract public function bar(): void;
            }');

        foreach (['a.php' => 'RuntimeException', 'b.php' => 'LogicException'] as $file_name => $exception) {
            $this->addFile(self::$src_dir_path . $file_name, '<?php
                final class UsesT' . $exception . ' {
                    use T;

                    /** @throws ' . $exception . ' */
                    public function bar(): void {
                        throw new ' . $exception . '();
                    }
                }');
        }

        $this->alterTraitWithWorkers(['a.php', 'b.php']);

        $this->assertSame('<?php
            trait T {
                /**
                 * @throws LogicException|RuntimeException
                 */
                public function foo(): void {
                    $this->bar();
                }

                abstract public function bar(): void;
            }', $this->project_analyzer->getCodebase()->getFileContents(self::$src_dir_path . 'trait.php'));
    }

    /**
     * @param list<string> $analyzed_files the file each worker analyses
     */
    private function alterTraitWithWorkers(array $analyzed_files): void
    {
        $data = [];

        foreach ($analyzed_files as $file_name) {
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
