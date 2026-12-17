<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\TestCase;

use function array_map;
use function assert;
use function dirname;
use function file_put_contents;
use function glob;
use function is_dir;
use function mkdir;
use function realpath;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function var_export;

use const GLOB_BRACE;

final class PluginReadingIssuesTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project_dir;

    #[Override]
    protected function setUp(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'PsalmPluginReadingIssues_');
        assert($tmp !== false);
        unlink($tmp);
        mkdir($tmp);
        $this->project_dir = (string) realpath($tmp);

        // Psalm's own autoloader, so that the plugin code below finds the classes of the plugin API
        file_put_contents(
            $this->project_dir . '/autoloader.php',
            sprintf("<?php\nrequire %s;\n", var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true)),
        );
        file_put_contents($this->project_dir . '/psalm.xml', <<<'XML'
            <?xml version="1.0"?>
            <psalm errorLevel="1" runTaintAnalysis="false" findUnusedCode="false" resolveFromConfigFile="true"
                autoloader="autoloader.php" xmlns="https://getpsalm.org/schema/config">
                <projectFiles><file name="Plugin.php"/></projectFiles>
            </psalm>
            XML);
        file_put_contents($this->project_dir . '/Plugin.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PluginReadingIssues;

            use Override;
            use Psalm\Internal\Analyzer\DataFlowNodeData;
            use Psalm\Internal\Analyzer\IssueData;
            use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
            use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;

            final class Plugin implements AfterAnalysisInterface
            {
                #[Override]
                public static function afterAnalysis(AfterAnalysisEvent $event): void
                {
                    foreach ($event->getIssues() as $file_issues) {
                        foreach ($file_issues as $issue) {
                            self::printTaintTrace($issue);
                        }
                    }
                }

                private static function printTaintTrace(IssueData $issue): void
                {
                    echo $issue->type, ' ', $issue->file_name, ':', $issue->line_from, "\n";
                    foreach ($issue->taint_trace ?? [] as $node) {
                        if ($node instanceof DataFlowNodeData) {
                            echo '  ', $node->label, ' ', $node->file_name, ':', $node->line_from, "\n";
                        }
                    }
                }
            }
            PHP);
    }

    #[Override]
    protected function tearDown(): void
    {
        self::removeDirectory($this->project_dir);
    }

    public function testAPluginReadsTheIssuesAndTheirTaintTraceWithoutInternalIssues(): void
    {
        $output = $this->runPsalm(['--no-cache'], $this->project_dir)['STDOUT'];

        $this->assertStringContainsString('No errors found!', $output);
    }

    private static function removeDirectory(string $dir): void
    {
        foreach (array_map('strval', (array) glob($dir . '/{,.}[!.]*', GLOB_BRACE)) as $entry) {
            if (is_dir($entry)) {
                self::removeDirectory($entry);
            } else {
                unlink($entry);
            }
        }

        rmdir($dir);
    }
}
