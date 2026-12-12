<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psalm\CodeLocation;
use Psalm\CodeLocation\Raw;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\EventDispatcher;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\MixedIssue;
use Psalm\IssueBuffer;
use Psalm\Report;
use Psalm\Report\ReportOptions;

use function array_keys;
use function ksort;
use function microtime;
use function ob_end_clean;
use function ob_get_clean;
use function ob_start;
use function sort;

final class IssueBufferTest extends TestCase
{

    public function testFinishDoesNotCorruptInternalState(): void
    {
        IssueBuffer::clear();
        IssueBuffer::addIssues([
            '/path/one.php' => [
                new IssueData(
                    IssueData::SEVERITY_ERROR,
                    0,
                    0,
                    "MissingPropertyType",
                    'Message',
                    "one.php",
                    "/path/one.php",
                    "snippet-1",
                    "snippet-1",
                    0,
                    0,
                    0,
                    0,
                    0,
                    0,
                ),
            ],
            '/path/two.php' => [
                new IssueData(
                    IssueData::SEVERITY_ERROR,
                    0,
                    0,
                    "MissingPropertyType",
                    'Message',
                    "two.php",
                    "/path/two.php",
                    "snippet-2",
                    "snippet-2",
                    0,
                    0,
                    0,
                    0,
                    0,
                    0,
                ),
            ],
            '/path/three.php' => [
                new IssueData(
                    IssueData::SEVERITY_ERROR,
                    0,
                    0,
                    "MissingPropertyType",
                    'Message',
                    "three.php",
                    "/path/three.php",
                    "snippet-3-has-carriage-return\r",
                    "snippet-3-has-carriage-return\r",
                    0,
                    0,
                    0,
                    0,
                    0,
                    0,
                ),
            ],
            '/path/four.php' => [
                new IssueData(
                    IssueData::SEVERITY_ERROR,
                    0,
                    0,
                    "MissingPropertyType",
                    'Message',
                    "four.php",
                    "/path/four.php",
                    "snippet-4-multiline\r\nwith-carriage-return\r",
                    "snippet-4-multiline\r\nwith-carriage-return\r",
                    0,
                    0,
                    0,
                    0,
                    0,
                    0,
                ),
            ],
        ]);
        $baseline = [
            'one.php' => ['MissingPropertyType' => ['o' => 1, 's' => ['snippet-1']] ],
            'two.php' => ['MissingPropertyType' => ['o' => 1, 's' => ['snippet-2']] ],
            'three.php' => ['MissingPropertyType' => ['o' => 1, 's' => ['snippet-3-has-carriage-return']] ],
            'four.php' => ['MissingPropertyType' => ['o' => 1, 's' => ["snippet-4-multiline\nwith-carriage-return"]] ],
        ];

        $analyzer = $this->createMock(Analyzer::class);
        $analyzer->method('getTotalTypeCoverage')->willReturn([0, 0]);

        $eventDispatcher = $this->createMock(EventDispatcher::class);

        $config = $this->createMock(Config::class);
        $config->eventDispatcher = $eventDispatcher;
        $config->method('isSuppressible')->willReturn(true);

        $codebase = $this->createMock(Codebase::class);
        $codebase->analyzer = $analyzer;
        $codebase->config = $config;

        $projectAnalyzer = $this->createMock(ProjectAnalyzer::class);
        $projectAnalyzer->method('getCodebase')->willReturn($codebase);

        $projectAnalyzer->stdout_report_options = new ReportOptions();
        // the report goes to STDOUT, keep the baselined issues out of it
        $projectAnalyzer->stdout_report_options->show_info = false;
        $projectAnalyzer->generated_report_options = [];

        ob_start();
        IssueBuffer::finish($projectAnalyzer, false, microtime(true), false, $baseline);
        $output = (string) ob_get_clean();
        $this->assertStringContainsString('No errors found!', $output, 'all issues baselined');
        IssueBuffer::clear();
    }

    /**
     * The place a mixed value comes from follows the first line of a message that explains a type mismatch; the
     * origin message of another issue is kept as it is
     */
    #[DataProvider('provideMixedOriginMessages')]
    public function testTheOriginOfAMixedValueFollowsTheHeadline(
        string $message,
        ?string $headline,
        string $origin_message,
        string $expected,
    ): void {
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php');
        $location = new Raw('<?php', $file_path, 'somefile.php', 0, 5);

        $issue = new class ($message, $location, $origin_message) extends CodeIssue implements MixedIssue {
            /**
             * @psalm-capabilities read-props
             */
            public function __construct(
                string $message,
                CodeLocation $location,
                private readonly string $origin_message,
            ) {
                parent::__construct($message, $location);
            }

            #[Override]
            public function getMixedOriginMessage(): string
            {
                return $this->origin_message;
            }

            /**
             * @psalm-pure
             */
            #[Override]
            public function getOriginalLocation(): ?CodeLocation
            {
                return null;
            }
        };

        if ($headline !== null) {
            IssueBuffer::setHeadline($issue, $headline, null);
        }

        try {
            IssueBuffer::add($issue);
            $this->fail('The issue was not thrown');
        } catch (CodeException $e) {
            $this->assertStringEndsWith(' - ' . $expected, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, list{string, ?string, string, string}>
     * @psalm-pure
     */
    public static function provideMixedOriginMessages(): iterable
    {
        yield 'without a headline' => ['alpha', null, 'custom origin', 'custom origin'];
        yield 'with a headline' => [
            "alpha\n  reason",
            'alpha',
            "alpha\n  reason. Consider improving the type at somefile.php:1:1",
            "alpha. Consider improving the type at somefile.php:1:1\n  reason",
        ];
        yield 'with a headline the origin message does not start with' => [
            "alpha\n  reason",
            'alpha',
            'custom origin',
            'custom origin',
        ];
    }

    #[DataProvider('providerWorkerOrders')]
    #[RunInSeparateProcess]
    public function testBaselinePicksTheSameIssueAtOneLocationRegardlessOfWorkerOrder(bool $reverse): void
    {
        $first = self::issue('one.php', 3, 4, 'same code', 'Alpha', type: 'UndefinedClass', group_key: null);
        $second = self::issue('one.php', 3, 4, 'same code', 'Beta', type: 'UndefinedClass', group_key: null);
        $second->severity = IssueData::SEVERITY_INFO;
        IssueBuffer::clear();
        foreach ($reverse ? [$second, $first] : [$first, $second] as $issue) {
            IssueBuffer::addIssues(['/path/one.php' => [$issue]]);
        }

        $project_analyzer = $this->project_analyzer;
        $project_analyzer->getCodebase()->config->find_unused_issue_handler_suppression = false;
        $project_analyzer->stdout_report_options = self::reportOptions(Report::TYPE_JSON);
        $project_analyzer->stdout_report_options->show_info = true;

        ob_start();
        try {
            IssueBuffer::finish($project_analyzer, false, microtime(true), false, [
                'one.php' => ['UndefinedClass' => ['o' => 1, 's' => ['same code']]],
            ]);
            self::assertSame([$first, $second], IssueBuffer::getIssuesDataForFile('/path/one.php'));
            self::assertSame(IssueData::SEVERITY_INFO, $first->severity);
        } finally {
            ob_end_clean();
            IssueBuffer::clear();
        }
    }

    public function testTheUnusedBaselineEntriesAreKeyedByTheirFile(): void
    {
        $entries = IssueBuffer::getUnusedBaselineEntries([
            'src/one.php' => [
                'MissingPropertyType' => ['o' => 2, 's' => []],
                'InvalidReturnType' => ['o' => 0, 's' => []],
            ],
        ]);

        $this->assertSame(['src/one.php'], array_keys($entries));
        $this->assertCount(1, $entries['src/one.php']);
        $this->assertSame('src/one.php', $entries['src/one.php'][0]->file_name);
        $this->assertSame(
            'Baseline for issue "MissingPropertyType" has 2 extra entries.',
            $entries['src/one.php'][0]->message,
        );
    }

    public function testPrintSuccessMessageWorks(): void
    {
        $project_analyzer = $this->createMock(ProjectAnalyzer::class);
        $project_analyzer->stdout_report_options = new ReportOptions;
        ob_start();
        IssueBuffer::printSuccessMessage($project_analyzer);
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('No errors found!', $output);
    }

    /**
     * @param Report::TYPE_* $format
     * @psalm-pure
     */
    private static function reportOptions(string $format): ReportOptions
    {
        $options = new ReportOptions();
        $options->format = $format;

        return $options;
    }

    public function testASarifReportAmongTheGeneratedReportsIsRecognised(): void
    {
        self::assertTrue(IssueBuffer::hasSarifReport(
            [self::reportOptions(Report::TYPE_JSON), self::reportOptions(Report::TYPE_SARIF)],
        ));
    }

    public function testOtherReportsAreNotSarif(): void
    {
        self::assertFalse(IssueBuffer::hasSarifReport(
            [self::reportOptions(Report::TYPE_JSON), self::reportOptions(Report::TYPE_CHECKSTYLE)],
        ));
    }

    public function testNoGeneratedReportIsNotSarif(): void
    {
        self::assertFalse(IssueBuffer::hasSarifReport([]));
    }

    /**
     * @param array{int, int} $type_coverage
     */
    #[DataProvider('providerTypeCoverageAndMinimum')]
    public function testTypeCoverageBelowTheMinimumIsReported(
        array $type_coverage,
        float $min_type_coverage,
        ?string $message,
    ): void {
        self::assertSame($message, IssueBuffer::getTypeCoverageBelowMinimumMessage($type_coverage, $min_type_coverage));
    }

    /**
     * @return iterable<string, array{array{int, int}, float, ?string}>
     * @psalm-pure
     */
    public static function providerTypeCoverageAndMinimum(): iterable
    {
        yield 'equal to the minimum' => [[5, 95], 95.0, null];
        // 64.07 * 100 is just below 6407
        yield 'equal to a minimum with decimals' => [[3_593, 6_407], 64.07, null];
        yield 'just below a minimum with decimals' => [[3_594, 6_406], 64.07, 'Type coverage 64.06% is below the minimum of 64.07%'];
        yield 'just below, rounded down' => [[5_001, 94_999], 95.0, 'Type coverage 94.99% is below the minimum of 95.00%'];
        // computed with floats, 100 * 23 / 125 * 100 is just below 1840, which would print 18.39%
        yield 'two decimals without float error' => [[102, 23], 95.0, 'Type coverage 18.40% is below the minimum of 95.00%'];
        yield 'no expressions' => [[0, 0], 95.0, null];
    }

    /**
     * The issues of a group that two workers send, in either order, leave the one at the earliest location: by file
     * path, then line, then column. An issue of another type or message, or of no group, stays.
     */
    #[DataProvider('providerWorkerOrders')]
    public function testGroupedIssuesOfTwoWorkersLeaveTheEarliest(bool $reverse): void
    {
        self::addIssuesOfTwoWorkers($reverse);

        self::assertSame(
            [
                '/path/a.php' => ['a 3:4', 'a 3:4 UndefinedClass', 'a 3:4 Unknown2'],
                '/path/c.php' => ['c ungrouped'],
            ],
            self::labels(IssueBuffer::getIssuesData()),
        );
    }

    /**
     * The issues held back for their group are kept with the others, so that a later analysis (of the changed
     * a.php, which no longer has its issues) reports the earliest of the rest from the cache
     */
    #[DataProvider('providerWorkerOrders')]
    public function testHeldBackIssueIsReportedOnceTheReportedOneIsGone(bool $reverse): void
    {
        self::addIssuesOfTwoWorkers($reverse);
        $cached_issues = IssueBuffer::getAllIssuesData();
        unset($cached_issues['/path/a.php']);

        IssueBuffer::clear();
        IssueBuffer::addIssues($cached_issues);

        self::assertSame(
            ['/path/b.php' => ['b 1:1'], '/path/c.php' => ['c ungrouped']],
            self::labels(IssueBuffer::getIssuesData()),
        );
    }

    /**
     * @param Closure(): mixed $clear
     */
    #[DataProvider('providerClears')]
    public function testClearingForgetsTheGroups(Closure $clear): void
    {
        IssueBuffer::clear();
        IssueBuffer::addIssues([
            '/path/a.php' => [self::issue('a.php', 3, 4, 'a 3:4')],
            '/path/b.php' => [self::issue('b.php', 1, 1, 'b 1:1')],
        ]);

        $clear();

        self::assertSame([], IssueBuffer::getAllIssuesData());

        IssueBuffer::addIssues(['/path/b.php' => [self::issue('b.php', 1, 1, 'b 1:1')]]);

        self::assertSame(['/path/b.php' => ['b 1:1']], self::labels(IssueBuffer::getIssuesData()));
    }

    /**
     * @return iterable<string, array{bool}>
     * @psalm-pure
     */
    public static function providerWorkerOrders(): iterable
    {
        yield 'first worker first' => [false];
        yield 'second worker first' => [true];
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     * @psalm-pure
     */
    public static function providerClears(): iterable
    {
        yield 'clear' => [IssueBuffer::clear(...)];
        yield 'clearCache' => [IssueBuffer::clearCache(...)];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addIssuesOfTwoWorkers(bool $reverse): void
    {
        $first_worker = [
            '/path/b.php' => [self::issue('b.php', 1, 1, 'b 1:1')],
            '/path/c.php' => [self::issue('c.php', 5, 5, 'c ungrouped', group_key: null)],
        ];
        $second_worker = [
            '/path/a.php' => [
                self::issue('a.php', 3, 9, 'a 3:9'),
                self::issue('a.php', 3, 4, 'a 3:4'),
                self::issue('a.php', 8, 1, 'a 8:1'),
                self::issue('a.php', 3, 4, 'a 3:4 Unknown2', 'Unknown2'),
                self::issue('a.php', 3, 4, 'a 3:4 UndefinedClass', type: 'UndefinedClass'),
            ],
        ];

        IssueBuffer::clear();

        foreach ($reverse ? [$second_worker, $first_worker] : [$first_worker, $second_worker] as $worker_issues) {
            IssueBuffer::addIssues($worker_issues);
        }
    }

    /**
     * @param string $label told apart from the others by the selected text
     * @psalm-pure
     */
    private static function issue(
        string $file_name,
        int $line,
        int $column,
        string $label,
        string $class = 'Unknown',
        ?string $group_key = '/vendor/lib.php:120',
        string $type = 'UndefinedDocblockClass',
    ): IssueData {
        return new IssueData(
            IssueData::SEVERITY_ERROR,
            $line,
            $line,
            $type,
            'Docblock-defined class, interface or enum named ' . $class . ' does not exist',
            $file_name,
            '/path/' . $file_name,
            '',
            $label,
            0,
            0,
            0,
            0,
            $column,
            $column,
            group_key: $group_key,
        );
    }

    /**
     * @param array<string, list<IssueData>> $issues_data
     * @return array<string, list<string>>
     * @psalm-capabilities read-props
     */
    private static function labels(array $issues_data): array
    {
        $labels = [];

        foreach ($issues_data as $file_path => $file_issues) {
            $file_labels = [];

            foreach ($file_issues as $issue) {
                $file_labels[] = $issue->selected_text;
            }

            sort($file_labels);
            $labels[$file_path] = $file_labels;
        }

        ksort($labels);

        return $labels;
    }
}
