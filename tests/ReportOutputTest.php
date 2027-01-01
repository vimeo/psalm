<?php

declare(strict_types=1);

namespace Psalm\Tests;

use DOMDocument;
use Override;
use Psalm\CodeLocation;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\Providers;
use Psalm\Issue\PluginIssue;
use Psalm\IssueBuffer;
use Psalm\Report;
use Psalm\Report\ByIssueLevelAndTypeReport;
use Psalm\Report\CheckstyleReport;
use Psalm\Report\ConsoleReport;
use Psalm\Report\JsonReport;
use Psalm\Report\PhpStormReport;
use Psalm\Report\ReportOptions;
use Psalm\Report\SarifReport;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use UnexpectedValueException;

use function array_column;
use function array_map;
use function array_merge;
use function array_values;
use function assert;
use function count;
use function file_get_contents;
use function implode;
use function ini_set;
use function iterator_to_array;
use function json_decode;
use function mb_check_encoding;
use function ob_end_clean;
use function ob_start;
use function preg_replace;
use function str_repeat;
use function strlen;
use function unlink;

use const JSON_THROW_ON_ERROR;

final class ReportOutputTest extends TestCase
{
    #[Override]
    protected function setUpProjectAnalyzer(): void
    {
        $config = new TestConfig();
        $config->throw_exception = false;
        $config->setCustomErrorLevel('PossiblyUndefinedGlobalVariable', Config::REPORT_INFO);

        $json_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.json']);

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
            new ReportOptions(),
            $json_report_options,
        );
    }

    public function testReportFormatValid(): void
    {
        $config = new TestConfig();
        $config->throw_exception = false;

        // No exception
        foreach (['.xml', '.txt', '.json', '.emacs'] as $extension) {
            self::assertNotEmpty(ProjectAnalyzer::getFileReportOptions(['/tmp/report' . $extension]));
        }
    }

    public function testCountReportFormat(): void
    {
        self::assertSame(
            Report::TYPE_COUNT,
            ProjectAnalyzer::getFileReportOptions(['/tmp/psalm-count.txt'])[0]->format,
        );
        self::assertSame(Report::TYPE_TEXT, ProjectAnalyzer::getFileReportOptions(['/tmp/psalm.txt'])[0]->format);
    }

    public function testReportFormatException(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $config = new TestConfig();
        $config->throw_exception = false;

        self::assertNotEmpty(ProjectAnalyzer::getFileReportOptions(['/tmp/report.log']));
    }

    public function analyzeTaintFlowFilesForReport(): void
    {
        $vulnerable_file_contents = <<<'EOF'
        <?php

        /**
         * @psalm-pure
         */
        function addPrefixToInput(string $prefix, string $input): string {
            return $prefix . $input;
        }

        $prefixedData = addPrefixToInput('myprefix', (string) ($_POST['cmd'] ?? ''));

        shell_exec($prefixedData);

        echo "Successfully executed the command: " . $prefixedData;
        EOF;

        $this->addFile(
            'taintflow-test/vulnerable.php',
            $vulnerable_file_contents,
        );

        $this->analyzeFile('taintflow-test/vulnerable.php', new Context(), true, true);
    }

    public function testSarifReport(): void
    {
        $this->analyzeTaintFlowFilesForReport();

        $issue_data = json_decode(file_get_contents(__DIR__.'/sarif.json'), true, flags: JSON_THROW_ON_ERROR);

        $sarif_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.sarif'])[0];

        //file_put_contents(__DIR__.'/sarif.json', json_encode(json_decode(IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $sarif_report_options), true, 512, JSON_THROW_ON_ERROR), flags: JSON_PRETTY_PRINT));
        $this->assertSame(
            $issue_data,
            json_decode(IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $sarif_report_options), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function analyzeFileForReport(): void
    {
        $file_contents = <<<'EOF'
        <?php
        /** @psalm-pure */
        function psalmCanVerify(int $your_code): ?string {
          return $as_you_____type;
        }

        // and it supports PHP 5.4 - 7.1
        /** @psalm-suppress MixedArgument */
        echo CHANGE_ME;

        if (rand(0, 100) > 10) {
          $a = 5;
        } else {
          //$a = 2;
        }

        /** @psalm-suppress MixedArgument */
        echo $a;
        EOF;

        $this->addFile(
            'somefile.php',
            $file_contents,
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testJsonReport(): void
    {
        $this->analyzeFileForReport();

        $issue_data = [
            [
                'link' => 'https://psalm.dev/024',
                'severity' => 'error',
                'line_from' => 4,
                'line_to' => 4,
                'type' => 'UndefinedVariable',
                'message' => 'Cannot find referenced variable $as_you_____type',
                'file_name' => 'somefile.php',
                'file_path' => 'somefile.php',
                'snippet' => '  return $as_you_____type;',
                'selected_text' => '$as_you_____type',
                'from' => 85,
                'to' => 101,
                'snippet_from' => 76,
                'snippet_to' => 102,
                'column_from' => 10,
                'column_to' => 26,
                'shortcode' => 24,
                'error_level' => -1,
                'taint_trace' => null,
                'other_references' => null,
                'is_security' => false,
                'cwe_ids' => [],
            ],
            [
                'link' => 'https://psalm.dev/138',
                'severity' => 'error',
                'line_from' => 4,
                'line_to' => 4,
                'type' => 'MixedReturnStatement',
                'message' => 'Could not infer a return type',
                'file_name' => 'somefile.php',
                'file_path' => 'somefile.php',
                'snippet' => '  return $as_you_____type;',
                'selected_text' => '$as_you_____type',
                'from' => 85,
                'to' => 101,
                'snippet_from' => 76,
                'snippet_to' => 102,
                'column_from' => 10,
                'column_to' => 26,
                'shortcode' => 138,
                'error_level' => 1,
                'taint_trace' => null,
                'other_references' => null,
                'is_security' => false,
                'cwe_ids' => [],
            ],
            [
                'link' => 'https://psalm.dev/020',
                'severity' => 'error',
                'line_from' => 9,
                'line_to' => 9,
                'type' => 'UndefinedConstant',
                'message' => 'Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases',
                'file_name' => 'somefile.php',
                'file_path' => 'somefile.php',
                'snippet' => 'echo CHANGE_ME;',
                'selected_text' => 'CHANGE_ME',
                'from' => 181,
                'to' => 190,
                'snippet_from' => 176,
                'snippet_to' => 191,
                'column_from' => 6,
                'column_to' => 15,
                'shortcode' => 20,
                'error_level' => -1,
                'taint_trace' => null,
                'other_references' => null,
                'is_security' => false,
                'cwe_ids' => [],
            ],
            [
                'link' => 'https://psalm.dev/126',
                'severity' => 'info',
                'line_from' => 18,
                'line_to' => 18,
                'type' => 'PossiblyUndefinedGlobalVariable',
                'message' => 'Possibly undefined global variable $a, first seen on line 12',
                'file_name' => 'somefile.php',
                'file_path' => 'somefile.php',
                'snippet' => 'echo $a',
                'selected_text' => '$a',
                'from' => 294,
                'to' => 296,
                'snippet_from' => 289,
                'snippet_to' => 296,
                'column_from' => 6,
                'column_to' => 8,
                'shortcode' => 126,
                'error_level' => 3,
                'taint_trace' => null,
                'other_references' => null,
                'is_security' => false,
                'cwe_ids' => [],
            ],
        ];

        $json_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.json'])[0];

        $this->assertSame(
            $issue_data,
            json_decode(IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $json_report_options), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testFilteredJsonReportIsStillArray(): void
    {
        $issues_data = [
            22 => new IssueData(
                IssueData::SEVERITY_INFO,
                15,
                15,
                'PossiblyUndefinedGlobalVariable',
                'Possibly undefined global variable $a, first seen on line 11',
                'somefile.php',
                'somefile.php',
                'echo $a',
                '$a',
                201,
                203,
                196,
                203,
                6,
                8,
            ),
        ];

        $report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.json'])[0];
        $fixable_issue_counts = [];

        $report = new JsonReport(
            $issues_data,
            $fixable_issue_counts,
            $report_options,
        );
        $this->assertIsArray(json_decode($report->create(), null, 512, JSON_THROW_ON_ERROR));
    }

    public function testSonarqubeReport(): void
    {
        $this->analyzeFileForReport();

        $issue_data = [
            'issues' => [
                [
                    'engineId' => 'Psalm',
                    'ruleId' => 'UndefinedVariable',
                    'primaryLocation' => [
                        'message' => 'Cannot find referenced variable $as_you_____type',
                        'filePath' => 'somefile.php',
                        'textRange' => [
                            'startLine' => 4,
                            'endLine' => 4,
                            'startColumn' => 9,
                            'endColumn' => 25,
                        ],
                    ],
                    'type' => 'CODE_SMELL',
                    'severity' => 'CRITICAL',
                ],
                [
                    'engineId' => 'Psalm',
                    'ruleId' => 'MixedReturnStatement',
                    'primaryLocation' => [
                        'message' => 'Could not infer a return type',
                        'filePath' => 'somefile.php',
                        'textRange' => [
                            'startLine' => 4,
                            'endLine' => 4,
                            'startColumn' => 9,
                            'endColumn' => 25,
                        ],
                    ],
                    'type' => 'CODE_SMELL',
                    'severity' => 'CRITICAL',
                ],
                [
                    'engineId' => 'Psalm',
                    'ruleId' => 'UndefinedConstant',
                    'primaryLocation' => [
                        'message' => 'Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases',
                        'filePath' => 'somefile.php',
                        'textRange' => [
                            'startLine' => 9,
                            'endLine' => 9,
                            'startColumn' => 5,
                            'endColumn' => 14,
                        ],
                    ],
                    'type' => 'CODE_SMELL',
                    'severity' => 'CRITICAL',
                ],
                [
                    'engineId' => 'Psalm',
                    'ruleId' => 'PossiblyUndefinedGlobalVariable',
                    'primaryLocation' => [
                        'message' => 'Possibly undefined global variable $a, first seen on line 12',
                        'filePath' => 'somefile.php',
                        'textRange' => [
                            'startLine' => 18,
                            'endLine' => 18,
                            'startColumn' => 5,
                            'endColumn' => 7,
                        ],
                    ],
                    'type' => 'CODE_SMELL',
                    'severity' => 'MINOR',
                ],
            ],
        ];

        $sonarqube_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-sonarqube.json'])[0];
        $sonarqube_report_options->format = 'sonarqube';

        $this->assertSame(
            $issue_data,
            json_decode(IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $sonarqube_report_options), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testSonarqubeReportLeavesOutTheRangeOfAnIssueWithoutALine(): void
    {
        $sonarqube_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-sonarqube.json'])[0];
        $sonarqube_report_options->format = 'sonarqube';

        $this->assertSame(
            [
                'issues' => [
                    [
                        'engineId' => 'Psalm',
                        'ruleId' => 'UnusedBaselineEntry',
                        'primaryLocation' => [
                            'message' => 'Baseline for issue "MissingReturnType" has 1 extra entry.',
                            'filePath' => 'somefile.php',
                        ],
                        'type' => 'CODE_SMELL',
                        'severity' => 'CRITICAL',
                    ],
                ],
            ],
            json_decode(
                IssueBuffer::getOutput(
                    IssueBuffer::getUnusedBaselineEntries([
                        'somefile.php' => ['MissingReturnType' => ['o' => 1, 's' => []]],
                    ]),
                    $sonarqube_report_options,
                ),
                true,
                512,
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    public function testEmacsReport(): void
    {
        $this->analyzeFileForReport();

        $emacs_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.emacs'])[0];

        $this->assertSame(
            <<<'EOF'
            somefile.php:4:10:error - UndefinedVariable: Cannot find referenced variable $as_you_____type (see https://psalm.dev/024)
            somefile.php:4:10:error - MixedReturnStatement: Could not infer a return type (see https://psalm.dev/138)
            somefile.php:9:6:error - UndefinedConstant: Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases (see https://psalm.dev/020)
            somefile.php:18:6:warning - PossiblyUndefinedGlobalVariable: Possibly undefined global variable $a, first seen on line 12 (see https://psalm.dev/126)

            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $emacs_report_options),
        );
    }

    public function testPylintReport(): void
    {
        $this->analyzeFileForReport();

        $pylint_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.pylint'])[0];

        $this->assertSame(
            <<<'EOF'
            somefile.php:4: [E0001] UndefinedVariable: Cannot find referenced variable $as_you_____type (column 10)
            somefile.php:4: [E0001] MixedReturnStatement: Could not infer a return type (column 10)
            somefile.php:9: [E0001] UndefinedConstant: Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases (column 6)
            somefile.php:18: [W0001] PossiblyUndefinedGlobalVariable: Possibly undefined global variable $a, first seen on line 12 (column 6)

            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $pylint_report_options),
        );
    }

    public function testConsoleReport(): void
    {
        $this->analyzeFileForReport();

        $console_report_options = new ReportOptions();
        $console_report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            ERROR: UndefinedVariable - somefile.php:4:10 - Cannot find referenced variable $as_you_____type (see https://psalm.dev/024)
              return $as_you_____type;

            ERROR: MixedReturnStatement - somefile.php:4:10 - Could not infer a return type (see https://psalm.dev/138)
              return $as_you_____type;

            ERROR: UndefinedConstant - somefile.php:9:6 - Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases (see https://psalm.dev/020)
            echo CHANGE_ME;

            INFO: PossiblyUndefinedGlobalVariable - somefile.php:18:6 - Possibly undefined global variable $a, first seen on line 12 (see https://psalm.dev/126)
            echo $a


            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $console_report_options),
        );
    }

    public function testConsoleReportNoInfo(): void
    {
        $this->analyzeFileForReport();

        $console_report_options = new ReportOptions();
        $console_report_options->use_color = false;
        $console_report_options->show_info = false;

        $this->assertSame(
            <<<'EOF'
            ERROR: UndefinedVariable - somefile.php:4:10 - Cannot find referenced variable $as_you_____type (see https://psalm.dev/024)
              return $as_you_____type;

            ERROR: MixedReturnStatement - somefile.php:4:10 - Could not infer a return type (see https://psalm.dev/138)
              return $as_you_____type;

            ERROR: UndefinedConstant - somefile.php:9:6 - Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases (see https://psalm.dev/020)
            echo CHANGE_ME;


            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $console_report_options),
        );
    }

    /**
     * The console-style and JSON reports come one issue at a time, the others in one part: together they make
     * create()
     */
    public function testReportPartsMakeUpWhatItCreates(): void
    {
        $this->analyzeFileForReport();

        $issues_data = array_merge(...array_values(IssueBuffer::getIssuesData()));
        $report_options = new ReportOptions();
        $report_options->use_color = false;
        $pretty_options = clone $report_options;
        $pretty_options->pretty = true;

        foreach ([
            [new ConsoleReport($issues_data, [], $report_options), count($issues_data)],
            [new PhpStormReport($issues_data, [], $report_options), count($issues_data)],
            // the heading comes before the issues
            [new ByIssueLevelAndTypeReport($issues_data, [], $report_options), count($issues_data) + 1],
            // the opening bracket goes with the first issue, the closing one with the line break
            [new JsonReport($issues_data, [], $report_options), count($issues_data) + 1],
            [new JsonReport($issues_data, [], $pretty_options), count($issues_data) + 1],
            [new SarifReport($issues_data, [], $pretty_options), 1],
            [new CheckstyleReport($issues_data, [], $report_options), 1],
        ] as [$report, $part_count]) {
            $parts = iterator_to_array($report->createParts(), false);

            $this->assertCount($part_count, $parts);
            $this->assertSame($report->create(), implode('', $parts));
        }
    }

    public function testConsoleReportNoSnippet(): void
    {
        $this->analyzeFileForReport();

        $console_report_options = new ReportOptions();
        $console_report_options->show_snippet = false;
        $console_report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            ERROR: UndefinedVariable - somefile.php:4:10 - Cannot find referenced variable $as_you_____type (see https://psalm.dev/024)


            ERROR: MixedReturnStatement - somefile.php:4:10 - Could not infer a return type (see https://psalm.dev/138)


            ERROR: UndefinedConstant - somefile.php:9:6 - Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases (see https://psalm.dev/020)


            INFO: PossiblyUndefinedGlobalVariable - somefile.php:18:6 - Possibly undefined global variable $a, first seen on line 12 (see https://psalm.dev/126)



            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $console_report_options),
        );
    }

    public function testConsoleReportWithLinks(): void
    {
        $this->analyzeFileForReport();

        $console_report_options = new ReportOptions();
        $console_report_options->show_snippet = false;
        $console_report_options->use_color = true;
        $console_report_options->in_ci = false; // we don't output links in CI

        $output  = IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $console_report_options);

        $this->assertStringContainsString(
            "\033]8;;file://somefile.php#L4\033\\\033[1;31msomefile.php:4:10\033[0m\033]8;;\033\\",
            $output,
        );
    }

    public function testConsoleReportLinksAreDisabledInCI(): void
    {
        $this->analyzeFileForReport();

        $console_report_options = new ReportOptions();
        $console_report_options->show_snippet = false;
        $console_report_options->use_color = true;
        $console_report_options->in_ci = true;

        $output  = IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $console_report_options);

        $this->assertStringNotContainsString(
            "\033]8;;file://somefile.php#L3\033\\",
            $output,
        );
    }

    public function testPhpStormReportShowsWhereTheMixedTypeComesFrom(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedVariables();

        $this->addFile(
            'somefile.php',
            '<?php function g($m): void { $a = $m; echo $a; }',
        );

        $this->analyzeFile('somefile.php', new Context());

        $report_options = new ReportOptions();
        $report_options->format = Report::TYPE_PHP_STORM;
        $report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            ERROR: MixedAssignment
            at somefile.php:1:30
            Unable to determine the type that $a is being assigned to (see https://psalm.dev/032)
            <?php function g($m): void { $a
              The type of $a is sourced from here - somefile.php:1:18
            <?php function g($m



            ERROR: MixedArgument
            at somefile.php:1:44
            Argument 1 of echo cannot be mixed, expecting string (see https://psalm.dev/030)
            <?php function g($m): void { $a = $m; echo $a
              The type of $a is sourced from here - somefile.php:1:18
            <?php function g($m



            ERROR: MissingParamType
            at somefile.php:1:18
            Parameter $m has no provided type (see https://psalm.dev/154)
            <?php function g($m


            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $report_options),
        );
    }

    public function testByIssueLevelAndTypeReport(): void
    {
        $this->analyzeFileForReport();

        $report_options = new ReportOptions();
        $report_options->format = Report::TYPE_BY_ISSUE_LEVEL;
        $report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            |----------------------------------------------------------------------------------------|
            |    Issues have been sorted by level and type. Feature-specific issues and the          |
            |    most serious issues that will always be reported are listed first, with             |
            |    remaining issues in level order. Issues near the top are usually the most serious.  |
            |    Reducing the errorLevel in psalm.xml will suppress output of issues further down    |
            |    this report.                                                                        |
            |                                                                                        |
            |    The level at which issue is reported as an error is given in brackets - e.g.        |
            |    `ERROR (2): MissingReturnType` indicates that MissingReturnType is only reported    |
            |    as an error when Psalm's level is set to 2 or below. `(always)` marks the issues    |
            |    reported as errors at every level, `(feature)` those of an enabled feature.         |
            |                                                                                        |
            |    Issues are shown or hidden in this report according to current settings. For        |
            |    the most complete report set Psalm's error level to 1 or use --show-info=true       |
            |    See https://psalm.dev/docs/running_psalm/error_levels/                              |
            |----------------------------------------------------------------------------------------|

            ERROR (always): UndefinedConstant - somefile.php:9:6 - Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases (see https://psalm.dev/020)
            echo CHANGE_ME;

            ERROR (always): UndefinedVariable - somefile.php:4:10 - Cannot find referenced variable $as_you_____type (see https://psalm.dev/024)
              return $as_you_____type;

            INFO (3): PossiblyUndefinedGlobalVariable - somefile.php:18:6 - Possibly undefined global variable $a, first seen on line 12 (see https://psalm.dev/126)
            echo $a

            ERROR (1): MixedReturnStatement - somefile.php:4:10 - Could not infer a return type (see https://psalm.dev/138)
              return $as_you_____type;


            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $report_options),
        );
    }

    public function testTableReport(): void
    {
        $this->analyzeFileForReport();

        $table_report_options = new ReportOptions();
        $table_report_options->format = Report::TYPE_TABLE;
        $table_report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            FILE: somefile.php

            +----------+------+---------------------------------+------------------------------------------------------------------------+
            | SEVERITY | LINE | ISSUE                           | DESCRIPTION                                                            |
            +----------+------+---------------------------------+------------------------------------------------------------------------+
            | ERROR    | 4    | UndefinedVariable               | Cannot find referenced variable $as_you_____type                       |
            | ERROR    | 4    | MixedReturnStatement            | Could not infer a return type                                          |
            | ERROR    | 9    | UndefinedConstant               | Const CHANGE_ME is not defined, consider enabling the allConstantsGlob |
            |          |      |                                 | al config option if scanning legacy codebases                          |
            | INFO     | 18   | PossiblyUndefinedGlobalVariable | Possibly undefined global variable $a, first seen on line 12           |
            +----------+------+---------------------------------+------------------------------------------------------------------------+

            EOF,
            $this->toUnixLineEndings(IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $table_report_options)),
        );
    }

    public function testTableReportPrintsStyleTagsVerbatim(): void
    {
        $messages = [
            // the 70 byte cut lands inside the tag, between "red" and ";options"
            str_repeat('a', 63) . '<fg=red;options=bold>x</>',
            '<comment> unused </comment> and <info> used </info>',
            // a cut right after a backslash, followed by a tag
            str_repeat('b', 66) . 'Foo\\<info>x</info>',
            // adjacent brackets
            'a<<fg=red>>',
            // literal backslash before a bracket
            '/\\<x\\>/',
        ];

        $issues_data = ['somefile.php' => []];
        foreach ($messages as $line => $message) {
            $issues_data['somefile.php'][] = new IssueData(
                IssueData::SEVERITY_ERROR,
                $line + 1,
                1,
                'InvalidDocblock',
                $message,
                'somefile.php',
                'somefile.php',
                '',
                '',
                0,
                20,
                0,
                20,
                1,
                21,
            );
        }

        $table_report_options = new ReportOptions();
        $table_report_options->format = Report::TYPE_TABLE;
        $table_report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            FILE: somefile.php

            +----------+------+-----------------+------------------------------------------------------------------------+
            | SEVERITY | LINE | ISSUE           | DESCRIPTION                                                            |
            +----------+------+-----------------+------------------------------------------------------------------------+
            | ERROR    | 1    | InvalidDocblock | aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa<fg=red |
            |          |      |                 | ;options=bold>x</>                                                     |
            | ERROR    | 2    | InvalidDocblock | <comment> unused </comment> and <info> used </info>                    |
            | ERROR    | 3    | InvalidDocblock | bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbFoo\ |
            |          |      |                 | <info>x</info>                                                         |
            | ERROR    | 4    | InvalidDocblock | a<<fg=red>>                                                            |
            | ERROR    | 5    | InvalidDocblock | /\<x\>/                                                                |
            +----------+------+-----------------+------------------------------------------------------------------------+

            EOF,
            $this->toUnixLineEndings(IssueBuffer::getOutput($issues_data, $table_report_options)),
        );
    }

    public function testCompactReport(): void
    {
        $this->analyzeFileForReport();

        $compact_report_options = new ReportOptions();
        $compact_report_options->format = Report::TYPE_COMPACT;
        $compact_report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            ERROR somefile.php:4:10 UndefinedVariable: Cannot find referenced variable $as_you_____type
            ERROR somefile.php:4:10 MixedReturnStatement: Could not infer a return type
            ERROR somefile.php:9:6 UndefinedConstant: Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases
            INFO somefile.php:18:6 PossiblyUndefinedGlobalVariable: Possibly undefined global variable $a, first seen on line 12

            EOF,
            $this->toUnixLineEndings(IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $compact_report_options)),
        );
    }

    public function testReportsReadLineByLinePrintTheLinesOfAMessageOnTheIssueLine(): void
    {
        $issues_data = ['somefile.php' => [
            self::getMismatchIssueData(
                'Argument 1 of f expects array{a: int, b: int}, but array{a: \'x\'} provided'
                    . "\n  key 'b' is missing\n  offset 'a' expects int, 'x' provided",
            ),
        ]];
        $message = 'Argument 1 of f expects array{a: int, b: int}, but array{a: \'x\'} provided'
            . '; key \'b\' is missing; offset \'a\' expects int, \'x\' provided';

        $expected_outputs = [
            Report::TYPE_COMPACT => 'ERROR somefile.php:3:5 InvalidArgument: ' . $message . "\n",
            Report::TYPE_TEXT => 'somefile.php:3:5:error - InvalidArgument: ' . $message . "\n",
            Report::TYPE_EMACS => 'somefile.php:3:5:error - InvalidArgument: ' . $message
                . ' (see https://psalm.dev/004)' . "\n",
            Report::TYPE_PYLINT => 'somefile.php:3: [E0001] InvalidArgument: ' . $message . ' (column 5)' . "\n",
        ];

        foreach ($expected_outputs as $format => $expected_output) {
            $report_options = new ReportOptions();
            $report_options->format = $format;
            $report_options->use_color = false;

            $this->assertSame(
                $expected_output,
                $this->toUnixLineEndings(IssueBuffer::getOutput($issues_data, $report_options)),
            );
        }

        $checkstyle = self::loadXml(IssueBuffer::getOutput(
            $issues_data,
            ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.checkstyle.xml'])[0],
        ));
        $error = $checkstyle->getElementsByTagName('error')->item(0);
        $this->assertNotNull($error);
        $this->assertSame('InvalidArgument: ' . $message, $error->getAttribute('message'));
    }

    public function testTableReportStartsARowForEachLineOfAMessage(): void
    {
        $issues_data = ['somefile.php' => [self::getMismatchIssueData(
            'Argument 1 of f expects array{a: int}, but array{a: \'x\'} provided'
                . "\n  offset 'a' expects int, 'x' provided\n  extra key 'c'",
        )]];

        $table_report_options = new ReportOptions();
        $table_report_options->format = Report::TYPE_TABLE;
        $table_report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            FILE: somefile.php

            +----------+------+-----------------+-------------------------------------------------------------------+
            | SEVERITY | LINE | ISSUE           | DESCRIPTION                                                       |
            +----------+------+-----------------+-------------------------------------------------------------------+
            | ERROR    | 3    | InvalidArgument | Argument 1 of f expects array{a: int}, but array{a: 'x'} provided |
            |          |      |                 |   offset 'a' expects int, 'x' provided                            |
            |          |      |                 |   extra key 'c'                                                   |
            +----------+------+-----------------+-------------------------------------------------------------------+

            EOF,
            $this->toUnixLineEndings(IssueBuffer::getOutput($issues_data, $table_report_options)),
        );
    }

    public function testTableReportCutsALineOfAMessageBetweenCharacters(): void
    {
        // the 70th character of the reason line is the two-byte `é`
        $key = str_repeat('a', 59) . 'é';
        $issues_data = ['somefile.php' => [self::getMismatchIssueData(
            'Argument 1 of f expects array{"' . $key . '": int}, but array{"' . $key . '": \'s\'} provided'
                . "\n  offset '" . $key . "' expects int, 's' provided",
        )]];

        $table_report_options = new ReportOptions();
        $table_report_options->format = Report::TYPE_TABLE;
        $table_report_options->use_color = false;

        $output = IssueBuffer::getOutput($issues_data, $table_report_options);

        $this->assertTrue(mb_check_encoding($output, 'UTF-8'));
        $this->assertStringContainsString("|   offset '" . $key . " |", $output);
    }

    public function testTableReportKeepsTheBlankLinesOfAMessage(): void
    {
        $table_report_options = new ReportOptions();
        $table_report_options->format = Report::TYPE_TABLE;
        $table_report_options->use_color = false;

        $this->assertMatchesRegularExpression(
            '/\| a +\|\n(\| +){4}\|\n(\| +){3}\| b +\|/',
            $this->toUnixLineEndings(IssueBuffer::getOutput(
                ['somefile.php' => [self::getMismatchIssueData("a\n\nb")]],
                $table_report_options,
            )),
        );
    }

    public function testCodeClimateReportKeepsTheLinesThatExplainAMismatchOutOfTheFingerprintAndTheDescription(): void
    {
        $codeclimate_report_options = new ReportOptions();
        $codeclimate_report_options->format = Report::TYPE_CODECLIMATE;

        $message = 'Argument 1 of f expects array{a: int, b: int}, but array{a: \'x\'} provided';
        $reasons = "\n  key 'b' is missing\n  offset 'a' expects int, 'x' provided";

        /** @var list<array{description: string, fingerprint: string}> $report */
        $report = json_decode(
            IssueBuffer::getOutput(
                ['somefile.php' => [
                    self::getMismatchIssueData($message),
                    self::getMismatchIssueData($message . $reasons, $message),
                    // a plugin's message with lines of its own
                    self::getMismatchIssueData($message . "\n  a line of a plugin"),
                    self::getMismatchIssueData("plugin\n  indented\nnot indented\r\n\tmore"),
                ]],
                $codeclimate_report_options,
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame($report[0]['fingerprint'], $report[1]['fingerprint']);
        $this->assertNotSame($report[0]['fingerprint'], $report[2]['fingerprint']);
        $this->assertSame(
            $message . "; key 'b' is missing; offset 'a' expects int, 'x' provided",
            $report[1]['description'],
        );
        $this->assertArrayNotHasKey('content', $report[1]);
        $this->assertSame('plugin; indented; not indented; more', $report[3]['description']);
    }

    public function testSonarqubeReportPrintsAMessageOnOneLine(): void
    {
        $sonarqube_report_options = new ReportOptions();
        $sonarqube_report_options->format = Report::TYPE_SONARQUBE;

        /** @var array{issues: list<array{primaryLocation: array{message: string}}>} $report */
        $report = json_decode(
            IssueBuffer::getOutput(
                ['somefile.php' => [self::getMismatchIssueData(
                    "Argument 1 of f expects array{a: int}, but array{a: 'x'} provided"
                        . "\n  offset 'a' expects int, 'x' provided",
                    "Argument 1 of f expects array{a: int}, but array{a: 'x'} provided",
                )]],
                $sonarqube_report_options,
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            "Argument 1 of f expects array{a: int}, but array{a: 'x'} provided; offset 'a' expects int, 'x' provided",
            $report['issues'][0]['primaryLocation']['message'],
        );
    }

    public function testSingleLineMessagesOfCodeClimateAndSonarqubeKeepTheCharactersOfTheMessage(): void
    {
        $issues_data = ['somefile.php' => [
            self::getMismatchIssueData(
                "Argument 1 of f expects array{a: int}, but array{a: 'Å'} provided"
                    . "\n  offset 'a' expects int, 'Å' provided",
                "Argument 1 of f expects array{a: int}, but array{a: 'Å'} provided",
            ),
            self::getMismatchIssueData("a plugin's line\r\nanother line"),
        ]];
        $expected = [
            "Argument 1 of f expects array{a: int}, but array{a: 'Å'} provided; offset 'a' expects int, 'Å' provided",
            "a plugin's line; another line",
        ];

        $codeclimate_report_options = new ReportOptions();
        $codeclimate_report_options->format = Report::TYPE_CODECLIMATE;
        /** @var list<array{description: string}> $codeclimate_report */
        $codeclimate_report = json_decode(
            IssueBuffer::getOutput($issues_data, $codeclimate_report_options),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $sonarqube_report_options = new ReportOptions();
        $sonarqube_report_options->format = Report::TYPE_SONARQUBE;
        /** @var array{issues: list<array{primaryLocation: array{message: string}}>} $sonarqube_report */
        $sonarqube_report = json_decode(
            IssueBuffer::getOutput($issues_data, $sonarqube_report_options),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame($expected, array_column($codeclimate_report, 'description'));
        $this->assertSame(
            $expected,
            array_column(array_column($sonarqube_report['issues'], 'primaryLocation'), 'message'),
        );
    }

    public function testConsoleReportLinksTheIssueAfterTheFirstLineOfAMessageThatExplainsAMismatch(): void
    {
        $console_report_options = new ReportOptions();
        $console_report_options->use_color = false;
        $console_report_options->show_snippet = false;

        $this->assertSame(
            "ERROR: InvalidArgument - somefile.php:3:5 - Argument 1 of f expects array{a: int}, but array{a: 'x'}"
                . " provided (see https://psalm.dev/004)\n  offset 'a' expects int, 'x' provided\n\n\n",
            $this->toUnixLineEndings(IssueBuffer::getOutput(
                ['somefile.php' => [self::getMismatchIssueData(
                    "Argument 1 of f expects array{a: int}, but array{a: 'x'} provided"
                        . "\n  offset 'a' expects int, 'x' provided",
                    "Argument 1 of f expects array{a: int}, but array{a: 'x'} provided",
                )]],
                $console_report_options,
            )),
        );
    }

    public function testCompactReportLeavesOutTheEntriesOfAShapeWhenTheReasonsNameEachKeyThatFails(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array{a: int, b: int} $x */
                function f(array $x): void {}

                /** @param array{a: int, b: int, c: int, d: int, e: int, f: int} $x */
                function g(array $x): void {}

                /** @return array{a: int} */
                function h(): array {
                    return ["a" => "x"];
                }

                f(["a" => "x"]);
                g(["a" => "x", "b" => "x", "c" => "x", "d" => "x", "e" => "x", "f" => "x"]);
                f(1);',
        );
        $this->analyzeFile('somefile.php', new Context());

        $compact_report_options = new ReportOptions();
        $compact_report_options->format = Report::TYPE_COMPACT;
        $compact_report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            ERROR somefile.php:10:28 InvalidReturnStatement: The inferred type 'array{…}' does not match the declared return type 'array{a: int}' for h; offset 'a' expects int, 'x' provided
            ERROR somefile.php:8:29 InvalidReturnType: The declared return type 'array{a: int}' for h is incorrect, got 'array{…}'; offset 'a' expects int, 'x' provided
            ERROR somefile.php:13:19 InvalidArgument: Argument 1 of f expects array{a: int, b: int}, but array{…} provided; key 'b' is missing; offset 'a' expects int, 'x' provided
            ERROR somefile.php:14:19 InvalidArgument: Argument 1 of g expects array{a: int, b: int, c: int, d: int, e: int, f: int}, but array{a: 'x', b: 'x', c: 'x', d: 'x', e: 'x', f: 'x'} provided; offsets 'a', 'b', 'c', 'd', 'e' and 1 more expect int, 'x' provided
            ERROR somefile.php:15:19 InvalidArgument: Argument 1 of f expects array{a: int, b: int}, but 1 provided

            EOF,
            $this->toUnixLineEndings(IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $compact_report_options)),
        );
    }

    public function testCompactReportPrintsTheProvidedShapeWhenTheReasonsAreOnlyThoseOfEveryShape(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array{type: "a", a: int}|array{type: "b", b: string} $x */
                function either(array $x): void {}

                /** @param array{a: int, x: int}|array{a: int, y: int} $x */
                function common(array $x): void {}

                /** @param array{u: array{a: int, b: int}} $x */
                function nested(array $x): void {}

                /** @param array{u: list{int}|array{a: string}} $x */
                function f(array $x): void {
                    nested($x);
                }

                /** @param array{u: array{t: string, a: int, b: int}} $x */
                function nestedTAB(array $x): void {}

                function nestedEmptyOrShape(bool $c): void {
                    $v = [];
                    if ($c) {
                        $v = ["t" => "x", "a" => 1];
                    }
                    nestedTAB(["u" => $v]);
                }

                /** @param array{u: array{a: int, b: int, t: string, x?: int, y?: int}} $x */
                function nestedTABXY(array $x): void {}

                /** @param array{u: array{}|array{a: int, t: "x", x: int}|array{a: int, t: "y", y: int}} $x */
                function g(array $x): void {
                    nestedTABXY($x);
                }

                /** @param array{a: int, t?: "x", x?: int}|array{a: int, t?: "y", y?: int} $x */
                function eitherOptional(array $x): void {}

                /** @param array{a: string} $x */
                function h(array $x): void {
                    eitherOptional($x);
                }

                either(["type" => "a", "a" => "1", "c" => true]);
                common(["a" => "no"]);',
        );
        $this->analyzeFile('somefile.php', new Context());

        $compact_report_options = new ReportOptions();
        $compact_report_options->format = Report::TYPE_COMPACT;
        $compact_report_options->use_color = false;

        $this->assertSame(
            <<<'EOF'
            ERROR somefile.php:13:28 InvalidArgument: Argument 1 of nested expects array{u: array{a: int, b: int}}, but array{u: array{a: string}|list{int}} provided; key ['u']['b'] is missing
            ERROR somefile.php:24:31 ArgumentTypeCoercion: Argument 1 of nestedTAB expects array{u: array{a: int, b: int, t: string}}, but parent type array{u: array<never, never>|array{a: 1, t: 'x'}} provided; key ['u']['b'] is missing
            ERROR somefile.php:32:33 ArgumentTypeCoercion: Argument 1 of nestedTABXY expects array{u: array{a: int, b: int, t: string, x?: int, y?: int}}, but parent type array{u: array<never, never>|array{a: int, t: 'x', x: int}|array{a: int, t: 'y', y: int}} provided; key ['u']['b'] is missing
            ERROR somefile.php:40:36 InvalidArgument: Argument 1 of eitherOptional expects array{a: int, t?: 'x', x?: int}|array{a: int, t?: 'y', y?: int}, but array{a: string} provided; offset 'a' expects int, string provided
            ERROR somefile.php:43:24 InvalidArgument: Argument 1 of either expects array{a: int, type: 'a'}|array{b: string, type: 'b'}, but array{a: '1', c: true, type: 'a'} provided; extra key 'c'
            ERROR somefile.php:44:24 InvalidArgument: Argument 1 of common expects array{a: int, x: int}|array{a: int, y: int}, but array{a: 'no'} provided; offset 'a' expects int, 'no' provided

            EOF,
            $this->toUnixLineEndings(IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $compact_report_options)),
        );
    }

    public function testThePropertiesOfAPluginIssueAreNotTheHeadlineOfItsMessage(): void
    {
        $this->addFile('somefile.php', '<?php f();');
        $location = new CodeLocation\Raw('<?php f();', 'somefile.php', 'somefile.php', 6, 9);
        $issue = new class ('message', $location) extends PluginIssue {
            public ?string $headline = 'a property of the plugin';
        };

        $this->assertNull($issue->toIssueData(IssueData::SEVERITY_ERROR)->headline);
    }

    public function testCheckstyleReport(): void
    {
        $this->analyzeFileForReport();

        $checkstyle_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.checkstyle.xml'])[0];

        $this->assertSame(
            <<<'EOF'
            <?xml version="1.0" encoding="UTF-8"?>
            <checkstyle>
            <file name="somefile.php">
             <error line="4" column="10" severity="error" message="UndefinedVariable: Cannot find referenced variable $as_you_____type"/>
            </file>
            <file name="somefile.php">
             <error line="4" column="10" severity="error" message="MixedReturnStatement: Could not infer a return type"/>
            </file>
            <file name="somefile.php">
             <error line="9" column="6" severity="error" message="UndefinedConstant: Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases"/>
            </file>
            <file name="somefile.php">
             <error line="18" column="6" severity="info" message="PossiblyUndefinedGlobalVariable: Possibly undefined global variable $a, first seen on line 12"/>
            </file>
            </checkstyle>

            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $checkstyle_report_options),
        );

        // FIXME: The XML parser only return strings, all int value are casted, so the assertSame failed
        //$this->assertSame(
        //    ['report' => ['item' => $issue_data]],
        //    XML2Array::createArray(IssueBuffer::getOutput(ProjectAnalyzer::TYPE_XML, false), LIBXML_NOCDATA)
        //);
    }

    public function testJunitReport(): void
    {
        $this->analyzeFileForReport();

        $checkstyle_report_options = ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.junit.xml'])[0];

        $xml = IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $checkstyle_report_options);

        $this->assertSame(
            <<<'EOF'
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites failures="3" errors="0" name="psalm" tests="4" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="https://raw.githubusercontent.com/junit-team/junit5/r5.5.1/platform-tests/src/test/resources/jenkins-junit.xsd">
              <testsuite name="somefile.php" failures="3" errors="0" tests="4">
                <testcase name="somefile.php:4" classname="UndefinedVariable" assertions="1">
                  <failure type="UndefinedVariable">message: Cannot find referenced variable $as_you_____type
            type: UndefinedVariable
            snippet: return $as_you_____type;
            selected_text: $as_you_____type
            line: 4
            column_from: 10
            column_to: 26
            </failure>
                </testcase>
                <testcase name="somefile.php:4" classname="MixedReturnStatement" assertions="1">
                  <failure type="MixedReturnStatement">message: Could not infer a return type
            type: MixedReturnStatement
            snippet: return $as_you_____type;
            selected_text: $as_you_____type
            line: 4
            column_from: 10
            column_to: 26
            </failure>
                </testcase>
                <testcase name="somefile.php:9" classname="UndefinedConstant" assertions="1">
                  <failure type="UndefinedConstant">message: Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases
            type: UndefinedConstant
            snippet: echo CHANGE_ME;
            selected_text: CHANGE_ME
            line: 9
            column_from: 6
            column_to: 15
            </failure>
                </testcase>
                <testcase name="somefile.php:18" classname="PossiblyUndefinedGlobalVariable" assertions="1">
                  <skipped>message: Possibly undefined global variable $a, first seen on line 12
            type: PossiblyUndefinedGlobalVariable
            snippet: echo $a
            selected_text: $a
            line: 18
            column_from: 6
            column_to: 8
            </skipped>
                </testcase>
              </testsuite>
            </testsuites>

            EOF,
            $xml,
        );

        // Validate against junit xsd
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);

        // Validate against xsd
        $valid = $dom->schemaValidate(__DIR__ . '/junit.xsd');
        $this->assertTrue($valid, 'Output did not validate against XSD');

        // FIXME: The XML parser only return strings, all int value are casted, so the assertSame failed
        //$this->assertSame(
        //    ['report' => ['item' => $issue_data]],
        //    XML2Array::createArray(IssueBuffer::getOutput(ProjectAnalyzer::TYPE_XML, false), LIBXML_NOCDATA)
        //);
    }

    public function testXmlReportsEscapeIssueText(): void
    {
        // Issue messages and snippets quote the analyzed code, docblocks included
        $message = 'Docblock says <b class="x">a & b</b> ]]> \'c\'';
        $snippet = '/** @var <b>&"]]> */';
        $issues_data = [
            'somefile.php' => [
                new IssueData(
                    IssueData::SEVERITY_ERROR,
                    1,
                    1,
                    'InvalidDocblock',
                    $message,
                    'somefile.php',
                    'somefile.php',
                    $snippet,
                    $snippet,
                    0,
                    20,
                    0,
                    20,
                    1,
                    21,
                ),
            ],
        ];

        $checkstyle_output = IssueBuffer::getOutput(
            $issues_data,
            ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.checkstyle.xml'])[0],
        );
        $this->assertStringNotContainsString('<b', $checkstyle_output);
        $checkstyle = self::loadXml($checkstyle_output);
        $error = $checkstyle->getElementsByTagName('error')->item(0);
        $this->assertNotNull($error);
        $this->assertSame('InvalidDocblock: ' . $message, $error->getAttribute('message'));

        $junit_output = IssueBuffer::getOutput(
            $issues_data,
            ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.junit.xml'])[0],
        );
        $this->assertStringNotContainsString('<b', $junit_output);
        $junit = self::loadXml($junit_output);
        $failure = $junit->getElementsByTagName('failure')->item(0);
        $this->assertNotNull($failure);
        $this->assertStringContainsString('message: ' . $message . "\n", $failure->textContent);
        $this->assertStringContainsString('snippet: ' . $snippet . "\n", $failure->textContent);

        $xml_output = IssueBuffer::getOutput(
            $issues_data,
            ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.xml'])[0],
        );
        $this->assertStringNotContainsString('<b', $xml_output);
        $xml = self::loadXml($xml_output);
        $this->assertSame($message, $xml->getElementsByTagName('message')->item(0)?->textContent);
        $this->assertSame($snippet, $xml->getElementsByTagName('snippet')->item(0)?->textContent);
    }

    public function testXmlReportsReplaceCharactersXmlForbids(): void
    {
        // ESC, NUL, U+FFFE and an invalid UTF-8 byte can't appear in XML 1.0; DEL can
        $file_name = "some\x1Bfile.php";
        $issues_data = [
            $file_name => [
                new IssueData(
                    IssueData::SEVERITY_ERROR,
                    1,
                    1,
                    'InvalidDocblock',
                    "Invalid type 'Foo\x1B' \xEF\xBF\xBE x\x7F",
                    $file_name,
                    $file_name,
                    "echo \"a\x00b\xFFc\";",
                    "a\x00b",
                    0,
                    20,
                    0,
                    20,
                    1,
                    21,
                ),
            ],
        ];

        $checkstyle = self::loadXml(IssueBuffer::getOutput(
            $issues_data,
            ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.checkstyle.xml'])[0],
        ));
        $this->assertSame(
            "some\u{FFFD}file.php",
            $checkstyle->getElementsByTagName('file')->item(0)?->getAttribute('name'),
        );
        $this->assertSame(
            "InvalidDocblock: Invalid type 'Foo\u{FFFD}' \u{FFFD} x\x7F",
            $checkstyle->getElementsByTagName('error')->item(0)?->getAttribute('message'),
        );

        $junit = self::loadXml(IssueBuffer::getOutput(
            $issues_data,
            ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.junit.xml'])[0],
        ));
        $this->assertSame(
            "some\u{FFFD}file.php",
            $junit->getElementsByTagName('testsuite')->item(0)?->getAttribute('name'),
        );
        $this->assertSame(
            "some\u{FFFD}file.php:1",
            $junit->getElementsByTagName('testcase')->item(0)?->getAttribute('name'),
        );
        $failure = $junit->getElementsByTagName('failure')->item(0)?->textContent;
        $this->assertNotNull($failure);
        $this->assertStringContainsString("message: Invalid type 'Foo\u{FFFD}' \u{FFFD} x\x7F\n", $failure);
        $this->assertStringContainsString("snippet: echo \"a\u{FFFD}b\u{FFFD}c\";\n", $failure);
        $this->assertStringContainsString("selected_text: a\u{FFFD}b\n", $failure);
    }

    public function testXmlReportsEncodeUtf8WhateverTheDefaultCharset(): void
    {
        $file_name = 'пример.php';
        $issues_data = [
            $file_name => [
                new IssueData(
                    IssueData::SEVERITY_ERROR,
                    1,
                    1,
                    'InvalidDocblock',
                    'Invalid type пример',
                    $file_name,
                    $file_name,
                    'пример',
                    'пример',
                    0,
                    20,
                    0,
                    20,
                    1,
                    21,
                ),
            ],
        ];

        $default_charset = ini_set('default_charset', 'SJIS');
        try {
            $checkstyle_output = IssueBuffer::getOutput(
                $issues_data,
                ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.checkstyle.xml'])[0],
            );
            $junit_output = IssueBuffer::getOutput(
                $issues_data,
                ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.junit.xml'])[0],
            );
        } finally {
            ini_set('default_charset', (string) $default_charset);
        }

        $checkstyle = self::loadXml($checkstyle_output);
        $this->assertSame($file_name, $checkstyle->getElementsByTagName('file')->item(0)?->getAttribute('name'));
        $this->assertSame(
            'InvalidDocblock: Invalid type пример',
            $checkstyle->getElementsByTagName('error')->item(0)?->getAttribute('message'),
        );

        $junit = self::loadXml($junit_output);
        $this->assertSame($file_name, $junit->getElementsByTagName('testsuite')->item(0)?->getAttribute('name'));
        $this->assertStringContainsString(
            "message: Invalid type пример\n",
            (string) $junit->getElementsByTagName('failure')->item(0)?->textContent,
        );
    }

    public function testGithubActionsOutput(): void
    {
        $this->analyzeFileForReport();

        $github_report_options = new ReportOptions();
        $github_report_options->format = Report::TYPE_GITHUB_ACTIONS;
        $expected_output = <<<'EOF'
        ::error file=somefile.php,line=4,col=10,title=UndefinedVariable::somefile.php:4:10: UndefinedVariable: Cannot find referenced variable $as_you_____type (see https://psalm.dev/024)
        ::error file=somefile.php,line=4,col=10,title=MixedReturnStatement::somefile.php:4:10: MixedReturnStatement: Could not infer a return type (see https://psalm.dev/138)
        ::error file=somefile.php,line=9,col=6,title=UndefinedConstant::somefile.php:9:6: UndefinedConstant: Const CHANGE_ME is not defined, consider enabling the allConstantsGlobal config option if scanning legacy codebases (see https://psalm.dev/020)
        ::warning file=somefile.php,line=18,col=6,title=PossiblyUndefinedGlobalVariable::somefile.php:18:6: PossiblyUndefinedGlobalVariable: Possibly undefined global variable $a, first seen on line 12 (see https://psalm.dev/126)

        EOF;
        $this->assertSame(
            $expected_output,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $github_report_options),
        );
    }

    public function testGithubActionsOutputWithTaintTrace(): void
    {
        $this->analyzeTaintFlowFilesForReport();

        $github_report_options = new ReportOptions();
        $github_report_options->format = Report::TYPE_GITHUB_ACTIONS;
        $expected_output = <<<'EOF'
        ::error file=taintflow-test/vulnerable.php,line=10,col=56,title=PossiblyInvalidCast::taintflow-test/vulnerable.php:10:56: PossiblyInvalidCast: array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput> cannot be cast to string (see https://psalm.dev/190)
        ::error file=taintflow-test/vulnerable.php,line=12,col=1,title=ForbiddenCode::taintflow-test/vulnerable.php:12:1: ForbiddenCode: Unsafe shell_exec (see https://psalm.dev/002)
        ::error file=taintflow-test/vulnerable.php,line=14,col=1,title=TaintedHtml::taintflow-test/vulnerable.php:14:1: TaintedHtml: Detected tainted HTML (CWE-79) (see https://psalm.dev/245)%0A  $_POST - taintflow-test/vulnerable.php:10:56%0A  $_POST['cmd'] - taintflow-test/vulnerable.php:10:56%0A  coalesce - taintflow-test/vulnerable.php:10:56%0A  string-cast - taintflow-test/vulnerable.php:10:56%0A  call to addPrefixToInput - taintflow-test/vulnerable.php:10:46%0A  addPrefixToInput#2 - taintflow-test/vulnerable.php:6:43%0A  $input - taintflow-test/vulnerable.php:6:50%0A  concat - taintflow-test/vulnerable.php:7:12%0A  addPrefixToInput - taintflow-test/vulnerable.php:6:59%0A  $prefixedData - taintflow-test/vulnerable.php:10:1%0A  concat - taintflow-test/vulnerable.php:14:6%0A  call to echo - taintflow-test/vulnerable.php:14:6
        ::error file=taintflow-test/vulnerable.php,line=14,col=1,title=TaintedTextWithQuotes::taintflow-test/vulnerable.php:14:1: TaintedTextWithQuotes: Detected tainted text with possible quotes (CWE-79) (see https://psalm.dev/274)%0A  $_POST - taintflow-test/vulnerable.php:10:56%0A  $_POST['cmd'] - taintflow-test/vulnerable.php:10:56%0A  coalesce - taintflow-test/vulnerable.php:10:56%0A  string-cast - taintflow-test/vulnerable.php:10:56%0A  call to addPrefixToInput - taintflow-test/vulnerable.php:10:46%0A  addPrefixToInput#2 - taintflow-test/vulnerable.php:6:43%0A  $input - taintflow-test/vulnerable.php:6:50%0A  concat - taintflow-test/vulnerable.php:7:12%0A  addPrefixToInput - taintflow-test/vulnerable.php:6:59%0A  $prefixedData - taintflow-test/vulnerable.php:10:1%0A  concat - taintflow-test/vulnerable.php:14:6%0A  call to echo - taintflow-test/vulnerable.php:14:6
        ::error file=taintflow-test/vulnerable.php,line=12,col=1,title=TaintedShell::taintflow-test/vulnerable.php:12:1: TaintedShell: Detected tainted shell code (CWE-78) (see https://psalm.dev/246)%0A  $_POST - taintflow-test/vulnerable.php:10:56%0A  $_POST['cmd'] - taintflow-test/vulnerable.php:10:56%0A  coalesce - taintflow-test/vulnerable.php:10:56%0A  string-cast - taintflow-test/vulnerable.php:10:56%0A  call to addPrefixToInput - taintflow-test/vulnerable.php:10:46%0A  addPrefixToInput#2 - taintflow-test/vulnerable.php:6:43%0A  $input - taintflow-test/vulnerable.php:6:50%0A  concat - taintflow-test/vulnerable.php:7:12%0A  addPrefixToInput - taintflow-test/vulnerable.php:6:59%0A  $prefixedData - taintflow-test/vulnerable.php:10:1%0A  call to shell_exec - taintflow-test/vulnerable.php:12:12

        EOF;
        $this->assertSame(
            $expected_output,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $github_report_options),
        );
    }

    public function testCountOutput(): void
    {
        $this->analyzeFileForReport();

        $report_options = new ReportOptions();
        $report_options->format = Report::TYPE_COUNT;
        $expected_output = <<<'EOF'
        MixedReturnStatement: 1
        PossiblyUndefinedGlobalVariable: 1
        UndefinedConstant: 1
        UndefinedVariable: 1

        EOF;
        $this->assertSame(
            $expected_output,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), $report_options),
        );
    }

    public function testCountReportsSortByCountThenByType(): void
    {
        $issues_data = [
            'a.php' => array_map(
                self::createInfoIssue(...),
                ['UnusedClass', 'MixedAssignment', 'UnusedClass', 'InvalidCast', 'MixedAssignment', 'TypeDoesNotContainType'],
            ),
        ];

        $report_options = new ReportOptions();
        $report_options->format = Report::TYPE_COUNT;
        $this->assertSame(
            "InvalidCast: 1\nTypeDoesNotContainType: 1\nMixedAssignment: 2\nUnusedClass: 2\n",
            IssueBuffer::getOutput($issues_data, $report_options),
        );

        // the summary keeps the order of the issues
        $report_options->format = Report::TYPE_JSON_SUMMARY;
        $this->assertSame(
            '{"issue_counts":{"UnusedClass":2,"MixedAssignment":2,"InvalidCast":1,"TypeDoesNotContainType":1},'
                . '"mixed_expression_count":3,"total_expression_count":10}' . "\n",
            IssueBuffer::getOutput($issues_data, $report_options, [3, 7]),
        );
    }

    public function testAReportFileOfManyChunksHasEveryIssueOnce(): void
    {
        $issues_data = ['a.php' => []];
        for ($i = 0; $i < 600; $i++) {
            $issues_data['a.php'][] = self::createInfoIssue('MixedAssignment', $i + 1);
        }

        $report_options = $this->project_analyzer->generated_report_options[0];
        $expected = IssueBuffer::getOutput($issues_data, $report_options);
        $this->assertGreaterThan(2 * 65_536, strlen($expected));

        $stdout_report_options = $this->project_analyzer->stdout_report_options;
        $this->assertInstanceOf(ReportOptions::class, $stdout_report_options);
        $stdout_report_options->show_info = false;
        IssueBuffer::addIssues($issues_data);

        ob_start();
        IssueBuffer::finish($this->project_analyzer, true, 0);
        ob_end_clean();

        $written = file_get_contents(__DIR__ . '/test-report.json');
        unlink(__DIR__ . '/test-report.json');

        $this->assertSame($expected, $written);
    }

    /**
     * @psalm-pure
     */
    private static function createInfoIssue(string $type, int $line = 1): IssueData
    {
        return new IssueData(
            IssueData::SEVERITY_INFO,
            $line,
            $line,
            $type,
            'message',
            'a.php',
            '/a.php',
            '',
            '',
            0,
            0,
            0,
            0,
            1,
            1,
        );
    }

    public function testEmptyReportIfNotError(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php ?>',
        );

        $this->analyzeFile('somefile.php', new Context());
        $this->assertSame(
            "[]\n",
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.json'])[0]),
        );
        $this->assertSame(
            '',
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.emacs'])[0]),
        );
        $this->assertSame(
            <<<'EOF'
            <?xml version="1.0" encoding="UTF-8"?>
            <report>
              <item/>
            </report>

            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.xml'])[0]),
        );

        $this->assertSame(
            <<<'EOF'
            <?xml version="1.0" encoding="UTF-8"?>
            <checkstyle>
            </checkstyle>

            EOF,
            IssueBuffer::getOutput(IssueBuffer::getIssuesData(), ProjectAnalyzer::getFileReportOptions([__DIR__ . '/test-report.checkstyle.xml'])[0]),
        );

        ob_start();
        IssueBuffer::finish($this->project_analyzer, true, 0);
        ob_end_clean();
        $this->assertFileExists(__DIR__ . '/test-report.json');
        $this->assertSame(
            "[]\n",
            file_get_contents(__DIR__ . '/test-report.json'),
        );
        unlink(__DIR__ . '/test-report.json');
    }

    /**
     * Needed when running on Windows
     *
     * @psalm-pure
     */
    private function toUnixLineEndings(string $output): string
    {
        return (string) preg_replace('~\r\n?~', "\n", $output);
    }

    private static function loadXml(string $xml): DOMDocument
    {
        assert($xml !== '');
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($xml));

        return $document;
    }

    /**
     * @psalm-pure
     */
    private static function getMismatchIssueData(string $message, ?string $headline = null): IssueData
    {
        $issue_data = new IssueData(
            IssueData::SEVERITY_ERROR,
            3,
            3,
            'InvalidArgument',
            $message,
            'somefile.php',
            'somefile.php',
            'f(["a" => "x"]);',
            '["a" => "x"]',
            30,
            42,
            28,
            44,
            5,
            17,
            4,
        );
        $issue_data->headline = $headline;

        return $issue_data;
    }
}
