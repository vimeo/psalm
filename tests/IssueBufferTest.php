<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\EventDispatcher;
use Psalm\Issue\UnresolvableConstant;
use Psalm\IssueBuffer;
use Psalm\Report;
use Psalm\Report\ReportOptions;
use Psalm\Tests\Config\Plugin\DirectCodeIssue;
use ReflectionClass;

use function array_keys;
use function getcwd;
use function ksort;
use function microtime;
use function ob_end_clean;
use function ob_get_clean;
use function ob_start;
use function sort;

use const DIRECTORY_SEPARATOR;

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
        $config->method('isBaselinable')->willReturn(true);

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

    public function testOnlyIssuesPsalterCanFixAreFixable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Foo {
                    public const BAR = ["bar"];

                    /**
                     * @param key-of<self::BAT> $key
                     */
                    public function bar(int $key): void {}

                    /**
                     * @return value-of<static::BAT>
                     */
                    public function baz(): string {
                        return "bar";
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $fixable = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $fixable[$issue->type . ' ' . $issue->line_from] = $issue->is_fixable;
        }
        ksort($fixable);

        $this->assertSame(
            [
                'InvalidReturnStatement 14' => false,
                'InvalidReturnType 11' => true,
                'MismatchingDocblockReturnType 11' => true,
                'UndefinedConstant 11' => false,
                'UndefinedConstant 6' => false,
                'UnresolvableConstant 11' => false,
                'UnresolvableConstant 6' => false,
            ],
            $fixable,
        );
    }

    public function testLessSpecificReturnTypeIsNotFixableInATrait(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                trait T {
                    private function inTrait(): ?string {
                        return "a";
                    }
                }

                final class A {
                    use T;

                    private function inClass(): ?string {
                        return "a";
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $fixable = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $fixable[$issue->type . ' ' . $issue->line_from] = $issue->is_fixable;
        }
        ksort($fixable);

        $this->assertSame(
            [
                'LessSpecificReturnType 11' => true,
                'LessSpecificReturnType 3' => false,
            ],
            $fixable,
        );
    }

    public function testAnIssuePsalterFixesOnlyWhenNamedStaysFixable(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(): void {
                    throw new RuntimeException();
                }',
        );

        $context = new Context();
        $context->collect_exceptions = true;
        $this->analyzeFile($file_path, $context, false);

        $fixable = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $fixable[$issue->type] = $issue->is_fixable;
        }

        $this->assertSame(['MissingThrowsDocblock' => true], $fixable);
    }

    public function testAPluginIssueThatExtendsCodeIssueStaysFixable(): void
    {
        $this->assertTrue(ProjectAnalyzer::canFixIssue(
            (new ReflectionClass(DirectCodeIssue::class))->newInstanceWithoutConstructor(),
        ));
        $this->assertFalse(ProjectAnalyzer::canFixIssue(
            (new ReflectionClass(UnresolvableConstant::class))->newInstanceWithoutConstructor(),
        ));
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
        $project_analyzer = $this->createStub(ProjectAnalyzer::class);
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
     * The issue of a trait that the analyses of two classes find is the one of the first file, whose class it names
     *
     * @param list<string> $order
     */
    #[DataProvider('providerAnalysisOrders')]
    public function testAnIssueOfATraitNamesTheClassOfTheFirstFile(array $order, bool $by_workers): void
    {
        $dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $this->addFile(
            $dir . 'T.php',
            '<?php
                trait T {
                    public function f(): void {
                        if (isset(self::$counts)) {}
                    }
                }',
        );
        $this->addFile($dir . 'A.php', '<?php class A { use T; private static array $counts = []; }');
        $this->addFile($dir . 'B.php', '<?php class B { use T; private static array $counts = []; }');
        $config = Config::getInstance();
        $config->throw_exception = false;
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->addFilesToAnalyze([$dir . 'A.php' => $dir . 'A.php', $dir . 'B.php' => $dir . 'B.php']);
        $codebase->scanFiles();
        $issues = [];

        foreach ($order as $file) {
            Analyzer::analysisWorker($config, $this->project_analyzer->progress, $dir . $file);

            if ($by_workers) {
                $issues[] = IssueBuffer::clear();
            }
        }

        foreach ($issues as $worker_issues) {
            IssueBuffer::addIssues($worker_issues);
        }

        $messages = [];
        foreach (IssueBuffer::getIssuesData()[$dir . 'T.php'] as $issue) {
            $messages[] = $issue->message;
        }

        self::assertSame(['Type array<array-key, mixed> for A::$counts is always isset'], $messages);
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     * @psalm-pure
     */
    public static function providerAnalysisOrders(): iterable
    {
        yield 'first file first' => [['A.php', 'B.php'], false];
        yield 'last file first' => [['B.php', 'A.php'], false];
        yield 'two workers' => [['A.php', 'B.php'], true];
        yield 'two workers, last file first' => [['B.php', 'A.php'], true];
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

    public function testClearCacheEndsTheRecordingsLeftOpen(): void
    {
        IssueBuffer::startUnrepeatedRecording();
        IssueBuffer::startRecording();

        IssueBuffer::clearCache();

        self::assertFalse(IssueBuffer::isRecording());

        IssueBuffer::startRecording();
        $is_repeated = IssueBuffer::isRecordingRepeatedAnalysis();
        IssueBuffer::stopRecording();

        self::assertTrue($is_repeated);
    }

    public function testAFixableIssueAPluginCountsItselfIsAddedToThoseOfTheIssues(): void
    {
        IssueBuffer::clearCache();
        $issue = self::issue('a.php', 3, 1, 'fixable', group_key: null, type: 'MissingReturnType');
        $issue->is_fixable = true;
        IssueBuffer::addIssues(['/path/a.php' => [$issue]]);
        IssueBuffer::addFixableIssue('MissingReturnType');
        IssueBuffer::addFixableIssues(['APluginIssue' => 2]);

        $counts = IssueBuffer::getFixableIssues();
        IssueBuffer::clearCache();

        self::assertSame(['APluginIssue' => 2, 'MissingReturnType' => 2], $counts);
    }

    public function testFixableIssuesAreCountedOnceFromTheIssuesOfTheWorkers(): void
    {
        $fixable = static function (string $type, int $line): IssueData {
            $issue = self::issue('a.php', $line, 1, $type, group_key: null, type: $type);
            $issue->is_fixable = true;

            return $issue;
        };
        $not_fixable = self::issue('a.php', 9, 1, 'not fixable', group_key: null, type: 'MissingReturnType');

        $info = $fixable('MissingParamType', 5);
        $info->severity = IssueData::SEVERITY_INFO;

        IssueBuffer::clear();

        // a trait method the classes of two workers use is analysed by both
        IssueBuffer::addIssues(['/path/a.php' => [$fixable('MissingReturnType', 3), $not_fixable]]);
        IssueBuffer::addIssues(['/path/a.php' => [
            $fixable('MissingReturnType', 3),
            $fixable('MissingReturnType', 5),
            $info,
        ]]);

        $counts = IssueBuffer::getFixableIssues();
        IssueBuffer::remove('/path/a.php', 'MissingParamType', 0);
        $counts_after_removal = IssueBuffer::getFixableIssues();
        IssueBuffer::clear();

        self::assertSame(['MissingParamType' => 1, 'MissingReturnType' => 2], $counts);
        self::assertSame(['MissingReturnType' => 2], $counts_after_removal);
        self::assertSame([], IssueBuffer::getFixableIssues());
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
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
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
