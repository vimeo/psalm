<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\Provider\Providers;
use Psalm\Progress\Progress;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;

final class UnchangedFileTest extends DeferredAnalyzerTestCase
{
    protected ProjectAnalyzer $project_analyzer;

    public function testFileWhoseManipulationsLeaveItUnchangedIsNeitherReportedNorRewritten(): void
    {
        $progress = $this->createMock(Progress::class);
        $progress->expects($this->never())->method('alterFileDone');

        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers($this->file_provider, new FakeParserCacheProvider()),
            null,
            [],
            1,
            1,
            $progress,
        );
        $codebase = $this->project_analyzer->getCodebase();
        $this->project_analyzer->alterCodeAfterCompletion();

        $file_path = self::$src_dir_path . 'somefile.php';
        $contents = '<?php echo 1;';
        $this->addFile($file_path, $contents);

        // replaces "<?php" with itself
        FileManipulationBuffer::add($file_path, [new FileManipulation(0, 5, '<?php')]);

        $codebase->analyzer->updateFile($file_path, false);

        $this->assertSame(0, $codebase->analyzer->getChangedFilesCount());
        $this->assertSame($contents, $codebase->getFileContents($file_path));
    }

    public function testOnlyTheFileWithAParseErrorIsLeftUnchanged(): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        );
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->setIssuesToFix(['MissingReturnType' => true]);
        $this->project_analyzer->alterCodeAfterCompletion();
        $codebase = $this->project_analyzer->getCodebase();

        $broken_path = self::$src_dir_path . 'broken.php';
        $broken_contents = '<?php
            function one() { return 1; }
            final class A { private readonly int $i; }';
        $valid_path = self::$src_dir_path . 'valid.php';
        $this->addFile($broken_path, $broken_contents);
        $this->addFile($valid_path, '<?php
            function two() { return 2; }');

        $this->analyzeFile($broken_path, new Context());
        $this->analyzeFile($valid_path, new Context());
        $codebase->analyzer->updateFile($broken_path, false);
        $codebase->analyzer->updateFile($valid_path, false);

        $this->assertSame($broken_contents, $codebase->getFileContents($broken_path));
        $this->assertSame('<?php
            function two(): int { return 2; }', $codebase->getFileContents($valid_path));
    }

    #[TestWith([
        'InvalidReturnType',
        '<?php
            interface HasId { public function id(): int; }
            class A implements HasId { public function id(): int { return "a"; } }',
    ])]
    #[TestWith([
        'InvalidReturnType',
        '<?php
            interface HasId { public function id(): int; }
            class A { /** @return positive-int */ public function id(): int { echo 1; } }
            class B extends A implements HasId {}',
    ])]
    #[TestWith([
        'InvalidNullableReturnType',
        '<?php
            interface HasId { public function id(): string; }
            class A implements HasId { public function id(): string { return rand(0, 1) ? "a" : null; } }',
    ])]
    #[TestWith([
        'InvalidFalsableReturnType',
        '<?php
            interface HasId { public function id(): string; }
            class A implements HasId { public function id(): string { return rand(0, 1) ? "a" : false; } }',
    ])]
    #[TestWith([
        'MissingReturnType',
        '<?php
            interface HasId { public function id(string $s): int; }
            class A { public function id(string $s) { return $s; } }
            class B extends A implements HasId {}',
    ])]
    public function testIssueWhoseFixIsRefusedIsReported(string $issue, string $contents): void
    {
        $config = new TestConfig();

        foreach (['InvalidReturnStatement', 'NullableReturnStatement', 'FalsableReturnStatement'] as $other_issue) {
            $config->setCustomErrorLevel($other_issue, Config::REPORT_SUPPRESS);
        }

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        );
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->setIssuesToFix([$issue => true]);
        $this->project_analyzer->alterCodeAfterCompletion(false, false);
        $this->project_analyzer->getCodebase()->allow_backwards_incompatible_changes = true;
        $this->project_analyzer->show_issues = true;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $contents);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($issue . ' - ');
        $this->analyzeFile($file_path, new Context());
    }
}
