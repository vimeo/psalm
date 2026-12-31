<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Tests\Config\Plugin\FileHooksPlugin;

use function array_unique;
use function dirname;
use function end;
use function extension_loaded;
use function fclose;
use function file;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function is_resource;
use function json_decode;
use function posix_kill;
use function preg_match;
use function proc_close;
use function proc_terminate;
use function sprintf;
use function str_replace;
use function substr_count;
use function time;
use function touch;
use function trim;
use function unlink;

use const FILE_IGNORE_NEW_LINES;
use const PHP_OS_FAMILY;

/**
 * The checks of the whole project by psalm-mcp: the issues they report, and how they run and stop
 */
final class PsalmMcpProjectCheckEndToEndTest extends PsalmMcpEndToEndTestCase
{
    public function testTheWholeProjectIsCheckedInTheCodebaseOfTheWorker(): void
    {
        // each process that loads the project writes its id
        file_put_contents(
            self::$tmpDir . '/src/Pid.php',
            '<?php file_put_contents(__DIR__ . "/pids", (string) getmypid() . "\n", FILE_APPEND);',
        );
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm autoloader="src/Pid.php"', $config),
        );
        $this->startServer();

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringContainsString('InvalidReturnType', $output);

        $output = $this->callTool('psalm_check', []);
        $this->assertCount(1, array_unique((array) file(self::$tmpDir . '/src/pids', FILE_IGNORE_NEW_LINES)));
        $this->assertStringContainsString('InvalidReturnType', $output);
        $this->assertStringContainsString('2 issues found in 2 files.', $output);
    }

    public function testATypeCoverageBelowTheMinimumIsReported(): void
    {
        file_put_contents(self::$tmpDir . '/src/FileWithErrors.php', "<?php\n\$typed = 1;\necho \$typed;\n");
        file_put_contents(
            self::$tmpDir . '/src/Mixed.php',
            "<?php\nfunction mixed(array \$a): void { \$b = \$a['b']; }\n",
        );
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm minTypeCoverage="100"', $config),
        );
        $this->startServer();

        $below = '% is below the minimum of 100.00%, so a full `psalm` run fails.';
        $output = $this->callTool('psalm_check', []);
        $this->assertStringContainsString($below, $output);

        // a check of paths measures nothing, and doesn't change what the last full one found
        $this->assertStringNotContainsString('Type coverage', $this->callTool('psalm_check', ['paths' => ['src']]));
        $this->assertStringContainsString($below, $this->callTool('psalm_check', ['types' => ['InvalidReturnType']]));

        unlink(self::$tmpDir . '/src/Mixed.php');
        $this->assertStringNotContainsString('Type coverage', $this->callTool('psalm_check', []));
    }

    public function testACallThatFiltersTheIssuesDoesNotAnalyseAnUnchangedProjectAgain(): void
    {
        $this->initPsalm();
        $dir = self::$tmpDir;
        file_put_contents($dir . '/LogPlugin.php', <<<'PHP'
            <?php
            use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
            use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;

            final class LogPlugin implements AfterFileAnalysisInterface
            {
                public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
                {
                    if (basename($event->getStatementsSource()->getFilePath()) === 'FileWithErrors.php') {
                        file_put_contents(__DIR__ . '/analyses.txt', "1\n", FILE_APPEND);
                    }
                }
            }
            PHP);
        // a server loads the project again if one of these was written in the second it started
        touch($dir . '/LogPlugin.php', time() - 60);
        $config = (string) file_get_contents($dir . '/psalm.xml');
        file_put_contents($dir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="LogPlugin.php" /></plugins></psalm>',
            $config,
        ));
        $this->startServer();
        $filtered = ['types' => ['InvalidReturnType']];

        $this->assertStringContainsString('InvalidReturnType', $this->callTool('psalm_check', []));
        $this->assertStringStartsWith('1 issue of type InvalidReturnType', $this->callTool('psalm_check', $filtered));
        $this->assertCount(1, self::readLines($dir . '/analyses.txt'));

        // the taint analysis is another one
        $this->callTool('psalm_trace', []);
        $this->callTool('psalm_trace', ['types' => ['TaintedHtml']]);
        $this->callTool('psalm_check', $filtered);
        $this->assertCount(2, self::readLines($dir . '/analyses.txt'));

        // without a filter, the project is analysed again
        $this->callTool('psalm_check', []);
        $this->assertCount(3, self::readLines($dir . '/analyses.txt'));

        file_put_contents($dir . '/src/FileWithErrors.php', '<?php function nowFixed(): int { return 1; }');
        $this->assertStringStartsWith('0 issues of type InvalidReturnType', $this->callTool('psalm_check', $filtered));
        $this->assertCount(4, self::readLines($dir . '/analyses.txt'));
    }

    public function testTheIssuesFoundWhileScanningAreReportedByEveryCheck(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        $this->initPsalm();
        $this->startServer();

        $this->assertStringContainsString('DuplicateClass - src/CopyAgain.php:4:', $this->callTool('psalm_check', []));
        $this->assertStringContainsString('DuplicateClass - src/CopyAgain.php:4:', $this->callTool('psalm_check', []));

        $output = $this->callTool('psalm_check', ['paths' => ['src/CopyAgain.php']]);
        $this->assertStringContainsString('DuplicateClass - src/CopyAgain.php:4:', $output);

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringNotContainsString('DuplicateClass', $output);

        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', str_replace('Copy', 'Other', $class));

        $this->assertStringNotContainsString('DuplicateClass', $this->callTool('psalm_check', []));
    }

    public function testAnIssueFoundWhileScanningIsGoneOnceTheFileItDependsOnChanges(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        $this->initPsalm();
        $this->startServer();

        $this->assertStringContainsString('DuplicateClass - src/CopyAgain.php:4:', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/Copy.php', str_replace('Copy', 'Other', $class));

        foreach ([1, 2] as $_) {
            $this->assertStringNotContainsString('DuplicateClass', $this->callTool('psalm_check', []));
        }

        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        $this->assertStringContainsString('DuplicateClass', $this->callTool('psalm_check', []));

        unlink(self::$tmpDir . '/src/Copy.php');

        foreach ([1, 2] as $_) {
            $this->assertStringNotContainsString('DuplicateClass', $this->callTool('psalm_check', []));
        }
    }

    public function testTheIssuesFoundWhileScanningAgainAFileInheritingFromAChangedOneReplaceThoseFoundBefore(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nclass %s extends %s {}\n";
        file_put_contents(self::$tmpDir . '/src/Base.php', sprintf($class, 'Base', 'Child'));
        file_put_contents(self::$tmpDir . '/src/Child.php', sprintf($class, 'Child', 'Base'));
        $this->initPsalm();
        $this->startServer();

        $this->assertStringContainsString('CircularReference - src/Base.php:4:', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/Child.php', "<?php\nnamespace Acme\\SampleProject;\n\nclass Child {}\n");

        $this->assertStringNotContainsString('CircularReference', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/Child.php', sprintf($class, 'Child', 'Base'));

        foreach ([1, 2] as $_) {
            $this->assertStringContainsString('CircularReference', $this->callTool('psalm_check', []));
        }
    }

    public function testAnIssueFoundWhileScanningIsGoneOnceTheFileItInheritsFromIsDeleted(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nclass %s extends %s {}\n";
        file_put_contents(self::$tmpDir . '/src/Base.php', sprintf($class, 'Base', 'Child'));
        file_put_contents(self::$tmpDir . '/src/Child.php', sprintf($class, 'Child', 'Base'));
        $this->initPsalm();
        $this->startServer();

        $this->assertStringContainsString('CircularReference - src/Base.php:4:', $this->callTool('psalm_check', []));

        unlink(self::$tmpDir . '/src/Child.php');

        foreach ([1, 2] as $_) {
            $this->assertStringNotContainsString('CircularReference', $this->callTool('psalm_check', []));
        }
    }

    public function testAnIssueHandlerThatSuppressesAnIssueFoundWhileScanningIsUsed(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        file_put_contents(self::$tmpDir . '/src/Third.php', str_replace('Copy', 'Third', $class));
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '</projectFiles>',
            '</projectFiles><issueHandlers><DuplicateClass>'
                . '<errorLevel type="suppress"><file name="src/CopyAgain.php"/></errorLevel>'
                . '<errorLevel type="suppress"><file name="src/Third.php"/></errorLevel>'
                . '</DuplicateClass></issueHandlers>',
            $config,
        ));
        $this->startServer();

        foreach ([1, 2] as $_) {
            $output = $this->callTool('psalm_check', []);
            $this->assertStringContainsString('InvalidReturnType', $output);
            $this->assertStringNotContainsString('DuplicateClass -', $output);
            $this->assertSame(1, substr_count($output, 'UnusedIssueHandlerSuppression'));
            $this->assertStringContainsString('Third.php was not thrown', $output);
        }

        file_put_contents(self::$tmpDir . '/src/Third.php', $class);

        $output = $this->callTool('psalm_check', []);
        $this->assertStringNotContainsString('DuplicateClass -', $output);
        $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $output);
    }

    public function testAnIssueHandlerThatSuppressedAnIssueFoundWhileScanningIsUnusedOnceTheIssueIsGone(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '</projectFiles>',
            '</projectFiles><issueHandlers><DuplicateClass>'
                . '<errorLevel type="suppress"><file name="src/CopyAgain.php"/></errorLevel>'
                . '</DuplicateClass></issueHandlers>',
            $config,
        ));
        $this->startServer();

        $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', str_replace('Copy', 'Other', $class));

        foreach ([1, 2] as $_) {
            $output = $this->callTool('psalm_check', []);
            $this->assertStringNotContainsString('DuplicateClass -', $output);
            $this->assertStringContainsString('CopyAgain.php was not thrown', $output);
        }
    }

    public function testTheIssuesOfTheStubsAreReportedByEveryCheck(): void
    {
        $this->initPsalmWithAStubWithAnIssue('');
        $this->startServer();

        $this->assertStringContainsString('Unrecognised annotation @psalm-supress', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/Added.php', "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Added {}\n");

        foreach ([1, 2] as $_) {
            $this->assertStringContainsString(
                'Unrecognised annotation @psalm-supress',
                $this->callTool('psalm_check', []),
            );
        }
    }

    public function testTheParseErrorsOfTheStubsAreReportedByEveryCheck(): void
    {
        $this->initPsalmWithAStubWithAnIssue('');
        file_put_contents(self::$tmpDir . '/stub.phpstub', "<?php\nfunction broken(: int {}\n");
        touch(self::$tmpDir . '/stub.phpstub', time() - 60);
        $this->startServer();

        $this->assertStringContainsString('ParseError', $this->callTool('psalm_check', []));

        file_put_contents(
            self::$tmpDir . '/src/Added.php',
            "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Added {}\n",
        );

        foreach ([1, 2] as $_) {
            $this->assertStringContainsString('ParseError', $this->callTool('psalm_check', []));
        }
    }

    public function testAnIssueHandlerThatSuppressesAnIssueOfAStubIsUsedByEveryCheck(): void
    {
        $this->initPsalmWithAStubWithAnIssue(
            '<issueHandlers><InvalidDocblock>'
                . '<errorLevel type="suppress"><file name="stub.phpstub"/></errorLevel>'
                . '</InvalidDocblock></issueHandlers>',
        );
        $this->startServer();

        $output = $this->callTool('psalm_check', []);
        $this->assertStringNotContainsString('@psalm-supress', $output);
        $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $output);

        file_put_contents(self::$tmpDir . '/src/Added.php', "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Added {}\n");

        foreach ([1, 2] as $_) {
            $output = $this->callTool('psalm_check', []);
            $this->assertStringNotContainsString('@psalm-supress', $output);
            $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $output);
        }
    }

    private function initPsalmWithAStubWithAnIssue(string $issue_handlers): void
    {
        $this->initPsalm();
        file_put_contents(self::$tmpDir . '/stub.phpstub', <<<'PHP'
            <?php
            final class StubbedThing
            {
                /**
                 * @psalm-supress MixedReturnStatement
                 */
                public function get(): string {}
            }
            PHP);
        // a server loads the project again if it was written in the second it started
        touch(self::$tmpDir . '/stub.phpstub', time() - 60);
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '</projectFiles>',
            '</projectFiles><stubs><file name="stub.phpstub"/></stubs>' . $issue_handlers,
            $config,
        ));
    }

    public function testTheIssuesOfThePluginsThatHandleTheCodebaseBeingPopulatedAreReportedByEveryCheck(): void
    {
        $this->initPsalm();
        $dir = self::$tmpDir;
        file_put_contents($dir . '/PopulatedPlugin.php', <<<'PHP'
            <?php
            use Psalm\Issue\PluginIssue;
            use Psalm\IssueBuffer;
            use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;

            final class PopulatedIssue extends PluginIssue
            {
            }

            final class PopulatedPlugin implements AfterCodebasePopulatedInterface
            {
                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
                {
                    $storage = $event->getCodebase()->classlike_storage_provider->get('acme\sampleproject\populated');
                    if ($storage->location !== null) {
                        IssueBuffer::maybeAdd(new PopulatedIssue('populated', $storage->location));
                    }
                }
            }
            PHP);
        // a server loads the project again if one of these was written in the second it started
        touch($dir . '/PopulatedPlugin.php', time() - 60);
        file_put_contents($dir . '/src/Populated.php', "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Populated {}\n");
        $config = (string) file_get_contents($dir . '/psalm.xml');
        file_put_contents($dir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins>' . FileHooksPlugin::getDeclaration('PopulatedPlugin', $dir . '/PopulatedPlugin.php') . '</plugins></psalm>',
            $config,
        ));
        $this->startServer();

        $this->assertStringContainsString('PopulatedIssue - src/Populated.php:4:', $this->callTool('psalm_check', []));
        $this->assertStringContainsString('PopulatedIssue - src/Populated.php:4:', $this->callTool('psalm_check', []));

        $output = $this->callTool('psalm_check', ['paths' => ['src/Populated.php']]);
        $this->assertStringContainsString('PopulatedIssue - src/Populated.php:4:', $output);

        file_put_contents($dir . '/src/Populated.php', "<?php\nnamespace Acme\\SampleProject;\n\n\nfinal class Populated {}\n");

        foreach ([1, 2] as $_) {
            $this->assertStringContainsString('PopulatedIssue - src/Populated.php:5:', $this->callTool('psalm_check', []));
        }
    }

    public function testTheUnusedCodeAndSuppressionsOfTheWholeProjectAreCheckedAgainAfterAChange(): void
    {
        file_put_contents(self::$tmpDir . '/src/Helper.php', <<<'PHP'
            <?php
            namespace Acme\SampleProject;

            final class Helper
            {
                public static function help(): int
                {
                    /** @psalm-suppress MixedAssignment */
                    $value = $GLOBALS['value'];
                    return (int) $value;
                }
            }

            echo Helper::help();
            PHP);
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm findUnusedPsalmSuppress="true"', $config),
        );
        $this->startServer();

        $output = $this->callTool('psalm_check', []);
        $this->assertStringNotContainsString('PossiblyUnusedMethod', $output);
        $this->assertStringNotContainsString('UnusedPsalmSuppress', $output);

        $file = self::$tmpDir . '/src/Helper.php';
        $contents = (string) file_get_contents($file);
        file_put_contents($file, str_replace(
            ['Helper::help()', "\$GLOBALS['value']"],
            ['Helper::class', "'1'"],
            $contents,
        ));

        $output = $this->callTool('psalm_check', []);
        $this->assertStringContainsString('PossiblyUnusedMethod - src/Helper.php:6:', $output);
        $this->assertStringContainsString('UnusedPsalmSuppress - src/Helper.php:8:', $output);

        file_put_contents($file, $contents);

        $output = $this->callTool('psalm_check', []);
        $this->assertStringNotContainsString('PossiblyUnusedMethod', $output);
        $this->assertStringNotContainsString('UnusedPsalmSuppress', $output);
    }

    public function testTheTaintIssuesOfTheWholeProjectAreCheckedAgainAfterAChange(): void
    {
        file_put_contents(self::$tmpDir . '/src/Input.php', <<<'PHP'
            <?php
            namespace Acme\SampleProject;

            final class Input
            {
                public static function name(): string
                {
                    return (string) $_GET['name'];
                }
            }
            PHP);
        file_put_contents(self::$tmpDir . '/src/Page.php', "<?php\nnamespace Acme\\SampleProject;\n\necho Input::name();\n");
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('runTaintAnalysis="false"', 'runTaintAnalysis="true"', $config),
        );
        $this->startServer();

        $this->assertStringContainsString('TaintedHtml - src/Page.php:4:1', $this->callTool('psalm_check', []));

        $file = self::$tmpDir . '/src/Input.php';
        $contents = (string) file_get_contents($file);
        file_put_contents($file, str_replace("(string) \$_GET['name']", "'name'", $contents));

        $this->assertStringNotContainsString('src/Page.php', $this->callTool('psalm_check', []));
        $this->assertSame('No taint issue found there.', $this->callTool('psalm_trace', ['file' => 'src/Page.php']));

        file_put_contents($file, $contents);

        $this->assertStringContainsString('TaintedHtml - src/Page.php:4:1', $this->callTool('psalm_check', []));
        $output = $this->callTool('psalm_trace', ['file' => 'src/Page.php']);
        $this->assertStringContainsString("  1. \$_GET at src/Input.php:8:", $output);
        $this->assertStringContainsString('call to echo at src/Page.php:4:', $output);
    }

    public function testTheInfoIssuesOfALenientLevelAreReportedAsBugsToFix(): void
    {
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace('errorLevel="1"', 'errorLevel="7"', $config));
        $this->startServer();

        foreach ([['paths' => ['src/FileWithErrors.php']], []] as $arguments) {
            $output = $this->callTool('psalm_check', $arguments);
            $this->assertStringContainsString('InvalidReturnType', $output);
            $this->assertStringContainsString('errorLevel is 7 in psalm.xml, not 1', $output);
            $this->assertStringContainsString('INFO issues are bugs', $output);
        }

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php'], 'show_info' => false]);
        $this->assertStringNotContainsString('InvalidReturnType', $output);
        $this->assertStringContainsString('the stricter levels report more issues', $output);
    }

    public function testALongResultIsCutAndWrittenToAReport(): void
    {
        $code = "<?php\nnamespace Acme\\SampleProject;\n";
        for ($i = 0; $i < 300; $i++) {
            $code .= "undefined_function_with_a_long_name_$i('a long argument, so that the snippet is long');\n";
        }
        file_put_contents(self::$tmpDir . '/src/Long.php', $code);
        $this->initPsalm();
        $this->startServer();

        // of the given paths, and of the whole project
        $reports = [];
        foreach ([['paths' => ['src']], []] as $arguments) {
            $output = $this->callTool('psalm_check', $arguments);
            $this->assertStringContainsString('302 issues' . "\n", $output);
            $this->assertStringContainsString('UndefinedFunction 300', $output);
            $this->assertSame(1, preg_match('/Showing (\d+) of 302: (\d+) issues NOT shown/', $output, $matches));
            $this->assertSame(302, (int) $matches[1] + (int) $matches[2]);

            $this->assertSame(1, preg_match('/with their taint traces: (.+)$/m', $output, $matches));
            $report = trim($matches[1]);
            $this->assertFileExists($report);
            /** @var mixed $issues */
            $issues = json_decode((string) file_get_contents($report), true);
            $this->assertIsArray($issues);
            $this->assertCount(302, $issues);
            $reports[] = $report;

            $output = $this->callTool('psalm_check', $arguments + ['types' => ['InvalidReturnType']]);
            $this->assertStringContainsString('1 issue of type InvalidReturnType', $output);
            $this->assertStringNotContainsString('UndefinedFunction', $output);
            $this->assertStringContainsString('Of all types: 302 issues found in 2 files.', $output);
        }

        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }
        $this->assertNull($this->readLine());
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
        foreach ($reports as $report) {
            $this->assertFileDoesNotExist($report);
        }
    }

    public function testTheReportsAreRemovedWhenASignalStopsTheServer(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('Needs pcntl');
        }

        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_check', ['paths' => ['src'], 'types' => ['InvalidReturnType']]);
        $this->assertSame(1, preg_match('/with their taint traces: (.+)$/m', $output, $matches));
        $report = trim($matches[1]);
        $this->assertFileExists($report);
        $this->assertSame('0700', sprintf('%04o', (int) fileperms(dirname($report)) & 0777));

        if (is_resource($this->process)) {
            proc_terminate($this->process);
        }
        $this->assertNull($this->readLine());

        $this->assertDirectoryDoesNotExist(dirname($report));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerStops(): iterable
    {
        yield 'a signal' => ['signal'];
        yield 'the end of the input' => ['end'];
        yield 'a cancellation' => ['cancellation'];
    }

    #[DataProvider('providerStops')]
    public function testNoProcessOfAStoppedCheckIsLeft(string $stop): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            $this->markTestSkipped('Needs pcntl and posix');
        }

        $this->initPsalm();
        // loaded after Psalm restarted itself without Xdebug
        file_put_contents(
            self::$tmpDir . '/src/Slow.php',
            '<?php file_put_contents(__DIR__ . "/slow.pid", (string) getmypid()); sleep(60);',
        );
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm autoloader="src/Slow.php"', $config),
        );
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);

        $pid = 0;
        $this->waitFor(static function () use (&$pid): bool {
            $pid = (int) @file_get_contents(self::$tmpDir . '/src/slow.pid');
            return $pid > 0;
        });
        $this->assertTrue(posix_kill($pid, 0));

        if ($stop === 'signal' && is_resource($this->process)) {
            proc_terminate($this->process);
        } elseif ($stop === 'end' && is_resource($this->stdin)) {
            fclose($this->stdin);
        } else {
            $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1]]);
        }

        $this->waitFor(static fn(): bool => !posix_kill($pid, 0));
        $this->assertFalse(posix_kill($pid, 0));
    }

    public function testAPingIsAnsweredWhileTheWholeProjectIsChecked(): void
    {
        $this->skipOnWindows();
        $this->initPsalm();
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);

        $this->assertSame(['jsonrpc' => '2.0', 'id' => 2, 'result' => []], $this->readResponse());

        $response = $this->readResponse();
        $this->assertSame(1, self::at($response, 'id'));
        $this->assertStringContainsString('2 issues found in 1 file.', self::string($response, 'result', 'content', 0, 'text'));
    }

    public function testAFixWaitsForTheCheckOfTheWholeProject(): void
    {
        $this->skipOnWindows();
        // slows the check down: the worker loads it, `psalm --alter` doesn't
        file_put_contents(
            self::$tmpDir . '/src/Slow.php',
            '<?php if (in_array("--worker", (array) ($_SERVER["argv"] ?? []), true)) { sleep(3); }',
        );
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm autoloader="src/Slow.php"', $config),
        );
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_fix',
            'arguments' => ['types' => ['MissingReturnType']],
        ]]);

        $this->assertSame(1, self::at($this->readResponse(), 'id'));
        $this->assertSame(2, self::at($this->readResponse(), 'id'));
    }

    public function testACancelledCheckIsStoppedAndGetsNoResponse(): void
    {
        $this->skipOnWindows();
        $this->initPsalm();
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1]]);
        // it waits for the first check to stop
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping']);

        $this->assertSame(3, self::at($this->readResponse(), 'id'));
        $this->assertSame(2, self::at($this->readResponse(), 'id'));
    }

    public function testClosingTheInputStopsTheCheckThatRuns(): void
    {
        $this->skipOnWindows();
        $this->initPsalm();
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);
        $this->assertSame(2, self::at($this->readResponse(), 'id'));

        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }

        $this->assertNull($this->readLine(), 'the check was answered');
    }

    public function testACrashedAnalysisLeavesNoIssuesBehind(): void
    {
        $this->initPsalm();
        $dir = self::$tmpDir;
        file_put_contents($dir . '/CrashPlugin.php', <<<'PHP'
            <?php
            use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
            use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;

            final class CrashPlugin implements AfterFileAnalysisInterface
            {
                public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
                {
                    if (basename($event->getStatementsSource()->getFilePath()) !== 'FileWithErrors.php') {
                        return;
                    }

                    file_put_contents(__DIR__ . '/pids.txt', getmypid() . "\n", FILE_APPEND);
                    if (is_file(__DIR__ . '/crash.txt')) {
                        throw new RuntimeException('test analysis crash');
                    }
                }
            }
            PHP);
        // a server loads the project again if one of these was written in the second it started
        touch($dir . '/CrashPlugin.php', time() - 60);
        $config = (string) file_get_contents($dir . '/psalm.xml');
        file_put_contents($dir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="CrashPlugin.php" /></plugins></psalm>',
            $config,
        ));
        $this->startServer([__DIR__ . '/../../psalm-mcp', '--threads=1']);

        $check = ['paths' => ['src/FileWithErrors.php']];
        $this->assertStringContainsString('InvalidReturnType', $this->callTool('psalm_check', $check));
        $this->callFailingTool('psalm_check', ['paths' => ['no-such-file.php']]);
        $this->assertStringContainsString('InvalidReturnType', $this->callTool('psalm_check', $check));
        $this->assertCount(1, array_unique(self::readLines($dir . '/pids.txt')), 'an error kept the worker');

        touch($dir . '/crash.txt');
        $this->assertStringContainsString('test analysis crash', $this->callFailingTool('psalm_check', $check));
        $pids = self::readLines($dir . '/pids.txt');
        $crashed = end($pids);

        unlink($dir . '/crash.txt');
        file_put_contents($dir . '/src/FileWithErrors.php', '<?php function nowFixed(): int { return 1; }');
        $this->assertStringContainsString('No issues found in 1 file.', $this->callTool('psalm_check', $check));
        $pids = self::readLines($dir . '/pids.txt');
        $this->assertNotSame($crashed, end($pids), 'a crash stopped the worker');
    }

    private function skipOnWindows(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('On Windows, psalm-mcp handles one message at a time');
        }
    }

    /**
     * @return list<string>
     */
    private static function readLines(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);

        return $lines;
    }
}
