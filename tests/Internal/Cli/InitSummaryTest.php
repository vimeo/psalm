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
    private const CONFIG = '<psalm findUnusedCode="true"/>';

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

    public function testCountsWhatTheNextRunReportsOnceTheChecksWithIssuesAreOff(): void
    {
        $summary = $this->summarize(
            '<?php
                interface Greeter {
                    public function greet(): void;
                }
                final class English implements Greeter {
                    public function greet(): void {
                        $unused = 1;
                    }
                }

                #[NoDiscard]
                function important(): int {
                    return 1;
                }

                important();

                /** @psalm-pure */
                #[NoDiscard]
                function nothingToUse(): void {}

                nothingToUse();
                new RuntimeException();

                /** @psalm-suppress InvalidArgument */
                function untyped($a): void {
                    echo $a;
                }',
            3,
        );

        // the unused variable, the exception that is never thrown, and the call of a pure function with no result,
        // which #[NoDiscard] doesn't report
        $this->assertSame(3, $summary->unused_code_issues);
        $this->assertSame(1, $summary->override_issues);
        // #[NoDiscard] reports the discarded result without findUnusedCode too, as the next run does
        $this->assertSame(1, $summary->errors['UnusedFunctionCall']);
        // only --find-unused-psalm-suppress reports it, which the next run doesn't get
        $this->assertArrayNotHasKey('UnusedPsalmSuppress', $summary->errors);
        $this->assertSame(
            'psalm',
            InitSummary::getNextCommand(['find-unused-psalm-suppress' => false]),
        );
        // MissingParamType, which level 3 only reports as info; MixedArgument isn't reported at all
        $this->assertSame(1, $summary->info_issues);
        $this->assertSame(
            '<psalm findUnusedCode="false"' . "\n    " . 'ensureOverrideAttribute="false"/>',
            $summary->turnOffChecks(self::CONFIG),
        );
    }

    public function testKeepsTheChecksWithoutIssuesOn(): void
    {
        $summary = $this->summarize('<?php echo strlen("a");', 1);

        $this->assertSame(self::CONFIG, $summary->turnOffChecks(self::CONFIG));
    }

    /**
     * @param int<1, 8> $level
     */
    private function summarize(string $code, int $level): InitSummary
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());
        IssueBuffer::processUnusedSuppressions($this->file_provider);

        return InitSummary::fromIssues(
            $this->testConfig,
            array_merge([], ...array_values(IssueBuffer::getIssuesData())),
            $level,
        );
    }
}
