<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Cli;

use Override;
use Psalm\Context;
use Psalm\Internal\Cli\InitSummary;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;

use function array_merge;
use function array_values;

final class InitSummaryTest extends TestCase
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->testConfig->throw_exception = false;
        $this->testConfig->ensure_override_attribute = true;
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $this->project_analyzer->getCodebase()->reportUnusedCode();
        $this->project_analyzer->trackUnusedSuppressions();
    }

    public function testCountsWhatTheNextRunReports(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, <<<'PHP'
            <?php
            interface Greeter {
                public function greet(): void;
            }
            final class English implements Greeter {
                public function greet(): void {
                    $unused = 1;
                }
            }

            /** @psalm-suppress InvalidArgument */
            function untyped($a): void {
                echo $a;
            }
            PHP);
        $this->analyzeFile($file_path, new Context());
        IssueBuffer::processUnusedSuppressions($this->file_provider);

        $summary = InitSummary::fromIssues(
            $this->testConfig,
            array_merge([], ...array_values(IssueBuffer::getIssuesData())),
            3,
        );

        // without UnusedPsalmSuppress, which only --find-unused-psalm-suppress reports: the next run doesn't get it
        $this->assertSame(['MissingOverrideAttribute' => 1, 'UnusedVariable' => 1], $summary->errors);
        // MissingParamType, which level 3 only reports as info; MixedArgument isn't reported at all
        $this->assertSame(1, $summary->info_issues);
        $this->assertSame(
            'psalm',
            InitSummary::getNextCommand(['find-unused-psalm-suppress' => false]),
        );
    }
}
