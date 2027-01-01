<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Fork\ShutdownAnalyzerTask;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;

use function array_fill_keys;
use function array_intersect_key;
use function sprintf;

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

    public function testBodiesOfAnIncludedFileAreAnalysedAndFixedOnceForTheFilesIncludingIt(): void
    {
        $hook = new class implements AfterExpressionAnalysisInterface {
            /** @var array<string, int> */
            public static array $counts = [];

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof FuncCall && $expr->name instanceof Name) {
                    self::$counts[$expr->name->toString()] = (self::$counts[$expr->name->toString()] ?? 0) + 1;
                }

                return null;
            }
        };
        $hook::$counts = [];
        $this->project_analyzer = $this->createProjectAnalyzer(['MissingReturnType']);
        $this->project_analyzer->getCodebase()->config->eventDispatcher->after_expression_checks[] = $hook::class;
        $this->addFile(self::$src_dir_path . 'library.php', '<?php
            function shorten(string $s) {
                return substr($s, 0, 10);
            }

            final class Text {
                public function isLong(string $s) {
                    return strlen($s) > 10;
                }
            }');

        foreach (['page1', 'page2', 'page3'] as $name) {
            $this->addFile(self::$src_dir_path . $name . '.php', '<?php
                require_once __DIR__ . "/library.php";

                echo shorten("' . $name . '");');
        }

        $this->analyzeFilesTogether(['library.php', 'page1.php', 'page2.php', 'page3.php']);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->analyzer->updateFile(self::$src_dir_path . 'library.php', false);

        $this->assertSame(['substr' => 1, 'strlen' => 1], array_intersect_key(
            $hook::$counts,
            ['substr' => true, 'strlen' => true],
        ));
        $this->assertSame('<?php
            function shorten(string $s): string {
                return substr($s, 0, 10);
            }

            final class Text {
                public function isLong(string $s): bool {
                    return strlen($s) > 10;
                }
            }', $codebase->getFileContents(self::$src_dir_path . 'library.php'));
    }

    /**
     * @param list<string> $file_names
     */
    #[DataProvider('providerIncludersGivingOtherTypes')]
    public function testCastOfAnIncludedFileIsRemovedWhenNoIncluderNeedsIt(array $file_names, string $cast): void
    {
        $this->project_analyzer = $this->createProjectAnalyzer(['RedundantCast']);
        $library = '<?php
            function count_items(): int {
                global $count;

                return %s$count;
            }';
        $this->addFile(self::$src_dir_path . 'library.php', sprintf($library, '(int) '));
        $this->addFile(self::$src_dir_path . 'int.php', '<?php
            $count = 1;
            require_once __DIR__ . "/library.php";');
        $this->addFile(self::$src_dir_path . 'other_int.php', '<?php
            $count = 1;
            require_once __DIR__ . "/library.php";');
        $this->addFile(self::$src_dir_path . 'string.php', '<?php
            $count = "1";
            require_once __DIR__ . "/library.php";');

        $this->analyzeFilesTogether($file_names);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->analyzer->updateFile(self::$src_dir_path . 'library.php', false);

        $this->assertSame(
            sprintf($library, $cast),
            $codebase->getFileContents(self::$src_dir_path . 'library.php'),
        );
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function providerIncludersGivingOtherTypes(): iterable
    {
        yield 'needed last' => [['int.php', 'other_int.php', 'string.php'], '(int) '];
        yield 'needed first' => [['string.php', 'int.php', 'other_int.php'], '(int) '];
        yield 'not needed' => [['int.php', 'other_int.php'], ''];
    }

    /**
     * @param list<string> $file_names
     */
    #[DataProvider('providerOrdersOfIncluders')]
    public function testReturnTypeIsTheOneOfTheLastFileIncludingTheFunction(
        array $file_names,
        string $return_type,
    ): void {
        $this->project_analyzer = $this->createProjectAnalyzer(['MissingReturnType']);
        $library = '<?php
            function get_id()%s {
                global $id;

                return $id;
            }';
        $this->addFile(self::$src_dir_path . 'library.php', sprintf($library, ''));

        foreach (['int' => '1', 'other_int' => '1', 'string' => '"a"', 'other_string' => '"a"'] as $name => $id) {
            $this->addFile(self::$src_dir_path . $name . '.php', '<?php
                $id = ' . $id . ';
                require_once __DIR__ . "/library.php";');
        }

        $this->analyzeFilesTogether($file_names);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->analyzer->updateFile(self::$src_dir_path . 'library.php', false);

        $this->assertSame(
            sprintf($library, ': ' . $return_type),
            $codebase->getFileContents(self::$src_dir_path . 'library.php'),
        );
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function providerOrdersOfIncluders(): iterable
    {
        yield 'string last' => [['string.php', 'int.php', 'other_string.php'], 'string'];
        yield 'int last' => [['int.php', 'string.php', 'other_int.php'], 'int'];
    }

    public function testReturnTypeIsTheOneOfTheLastFileIncludingTheFunctionAfterItsOwnFile(): void
    {
        $this->project_analyzer = $this->createProjectAnalyzer(['MissingReturnType']);
        $this->addFile(self::$src_dir_path . 'library.php', '<?php
            function get_ids() {
                global $id;

                return [$id];
            }');

        // the scan doesn't know that they include the library
        foreach (['first', 'second'] as $name) {
            $this->addFile(self::$src_dir_path . $name . '.php', '<?php
                $id = 1;
                $library = "library.php";
                require_once __DIR__ . "/" . $library;');
        }

        $this->analyzeFilesTogether(['first.php', 'library.php', 'second.php']);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->analyzer->updateFile(self::$src_dir_path . 'library.php', false);

        $this->assertStringContainsString(
            '@psalm-return list{int}',
            $codebase->getFileContents(self::$src_dir_path . 'library.php'),
        );
    }

    /**
     * @param list<string> $file_names
     */
    #[DataProvider('providerOrdersOfAFileAndItsIncluder')]
    public function testThrowsTagsAreInTheSameOrderWhicheverFileIsAnalysedFirst(array $file_names): void
    {
        $this->project_analyzer = $this->createProjectAnalyzer(['MissingThrowsDocblock']);
        $library = '<?php
            %sfunction check(int $i): void {
                if ($i > 1) {
                    throw new RuntimeException();
                }

                throw new InvalidArgumentException();
            }';
        $this->addFile(self::$src_dir_path . 'library.php', sprintf($library, ''));
        $this->addFile(self::$src_dir_path . 'page.php', '<?php
            require_once __DIR__ . "/library.php";');

        $this->analyzeFilesTogether($file_names);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->analyzer->updateFile(self::$src_dir_path . 'library.php', false);

        $this->assertSame(
            sprintf($library, '/**
             * @throws RuntimeException|InvalidArgumentException
             */
            '),
            $codebase->getFileContents(self::$src_dir_path . 'library.php'),
        );
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function providerOrdersOfAFileAndItsIncluder(): iterable
    {
        yield 'included file first' => [['library.php', 'page.php']];
        yield 'included file last' => [['page.php', 'library.php']];
    }

    /**
     * @param list<string> $file_names
     */
    private function analyzeFilesTogether(array $file_names): void
    {
        // a test before this one may have left it: it analyses again the bodies that are not
        IncludedBodies::$check = null;

        $codebase = $this->project_analyzer->getCodebase();

        foreach (['library.php', ...$file_names] as $file_name) {
            $file_path = self::$src_dir_path . $file_name;
            $codebase->scanner->addFilesToDeepScan([$file_path => $file_path]);
            $codebase->addFilesToAnalyze([$file_path => $file_path]);
        }

        $codebase->scanFiles();

        foreach ($file_names as $file_name) {
            $file_path = self::$src_dir_path . $file_name;
            (new FileAnalyzer(
                $this->project_analyzer,
                $file_path,
                $codebase->config->shortenFileName($file_path),
            ))->analyze();
        }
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
