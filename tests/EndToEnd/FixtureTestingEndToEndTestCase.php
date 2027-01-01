<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function mkdir;
use function str_replace;
use function var_export;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Runs `psalm --test` as a process on a project with fixtures.
 *
 * The tests are split over several classes so that ParaTest, which runs a test file per process,
 * can run them in parallel.
 *
 * @psalm-type Receipt = array{plugins: list<string>, plugin_files: array<string, string>, file_plugins: array<string, string>, analyzed: list<string>, calls: array<string, array<int, mixed>>, issues: list<mixed>, failed_policy: ?string, selection: ?list<string>, ...}
 */
abstract class FixtureTestingEndToEndTestCase extends TestCase
{
    use PsalmRunnerTrait;

    protected const ATTRIBUTES = 'errorLevel="1" runTaintAnalysis="true"';

    protected const USE = "<?php\nuse function Psalm\\Testing\\assertType;\n";

    protected string $dir;

    #[Override]
    public function setUp(): void
    {
        $this->dir = TemporaryDirectory::create('PsalmTesting_');
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->write([
            'vendor/autoload.php' => "<?php\n\$loader = require $autoload;\nrequire_once 'library.php';\nreturn \$loader;",
            'vendor/library.php' => <<<'PHP'
                <?php
                final class Library {
                    /** @return Missing */
                    public static function get() { return new Missing(); }
                }
                function exitInShutdownFunction(string $registered_by): void {
                    if (getenv('EXIT_IN_SHUTDOWN_FUNCTION_OF') === $registered_by) {
                        register_shutdown_function(static function (): void { exit((int) getenv('EXIT_STATUS')); });
                    }
                }
                exitInShutdownFunction('autoloader');
                final class SuitePlugin implements
                    Psalm\Plugin\PluginEntryPointInterface,
                    Psalm\Plugin\EventHandler\BeforeAddIssueInterface,
                    Psalm\Plugin\EventHandler\AfterFileAnalysisInterface,
                    Psalm\Plugin\EventHandler\AfterAnalysisInterface,
                    Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface,
                    Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface
                {
                    public function __construct() {
                        exitInShutdownFunction('plugin');
                        if (getenv('EXIT_IN_CONSTRUCTOR')) { exit(0); }
                    }
                    public static function beforeAddIssue($event): ?bool {
                        $issue = $event->getIssue();
                        return $issue instanceof Psalm\Issue\ParseError
                            && $issue->code_location->getLineNumber() === (int) getenv('HIDE_PARSE_ERRORS_OF_LINE')
                                ? false
                                : null;
                    }
                    public static function getFunctionIds(): array { return ['provided']; }
                    public static function getFunctionReturnType($event): ?Psalm\Type\Union {
                        return Psalm\Type::getInt(false, 42);
                    }
                    public function __invoke($registration, $config = null): void {
                        $registration->registerHooksFromClass(self::class);
                    }
                    public static function afterAnalyzeFile($event): void {
                        $path = $event->getStatementsSource()->getFilePath();
                        match (basename($path)) {
                            'Exit.php' => exit(0),
                            'Changed.php' => file_put_contents($path, '<?php echo 1;'),
                            default => null,
                        };
                    }
                    // not called for a file that comes from the cache
                    public static function afterClassLikeVisit($event): void {
                        $path = $event->getStatementsSource()->getFilePath();
                        if (basename($path) === 'ExitScan.php') { exit(0); }
                        if (getenv('SCAN_LOG') && preg_match('~[\\\\/](fixtures|support)[\\\\/]~', $path)) {
                            file_put_contents(getenv('SCAN_LOG'), basename($path) . "\n", FILE_APPEND);
                        }
                    }
                    public static function afterAnalysis($event): void {
                        $issues = array_merge([], ...array_values(Psalm\IssueBuffer::getIssuesData()));
                        echo in_array('Witness', array_column($issues, 'type'), true) ? 'a witness is reported' : '';
                    }
                }
                PHP,
            'Extra.php' => "<?php\n",
            'fixtures/README.md' => '',
            'support/functions.php' => "<?php\n/** @return list<int> */\nfunction ids(): array { return [1]; }\n",
        ]);
    }

    #[Override]
    public function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * @param array<string, string> $files
     */
    protected function write(array $files): void
    {
        foreach ($files as $path => $contents) {
            @mkdir(dirname($this->dir . '/' . $path));
            file_put_contents($this->dir . '/' . $path, $contents);
        }
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     */
    protected function runTests(
        array $args,
        string $attributes = self::ATTRIBUTES,
        array $env = [],
        string $issue_handler = '',
        string $config = '',
        string $fixtures = '<directory name="fixtures"/>',
        string $plugins = '',
    ): Process {
        $this->write(['psalm.xml' => <<<XML
            <psalm $attributes allFunctionsGlobal="true" cacheDirectory="cache" errorBaseline="baseline.xml">
                <fileExtensions><extension name=".php"/><extension name=".inc"/></fileExtensions>
                <projectFiles>
                    $fixtures
                    <file name="support/functions.php"/>
                    <file name="Extra.php"/>
                    <ignoreFiles allowMissingFiles="true"><file name="fixtures/Ignored.inc"/></ignoreFiles>
                </projectFiles>
                <plugins>$plugins<pluginClass class="SuitePlugin"/></plugins>
                $config
                <issueHandlers><UndefinedGlobalVariable errorLevel="info"/>$issue_handler</issueHandlers>
            </psalm>
            XML]);

        return $this->runPsalm($args, $env);
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     */
    protected function runPsalm(array $args, array $env = []): Process
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--output-format=compact', '--monochrome', '--no-progress', ...$args],
            $this->dir,
            $env + self::agentEnvVarsToUnset(),
        );
        $process->run();

        return $process;
    }

    /**
     * @return Receipt
     */
    protected function readReceipt(string $path): array
    {
        /** @var Receipt */
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function assertRun(int $exit_code, string $issues, Process $process): void
    {
        $output = str_replace(
            ['fixtures\\', 'support\\', 'shared\\', 'more\\', 'linked\\', 'nested\\', 'vendor\\'],
            ['fixtures/', 'support/', 'shared/', 'more/', 'linked/', 'nested/', 'vendor/'],
            $process->getOutput(),
        );

        $this->assertSame($issues, $output, $process->getErrorOutput());
        $this->assertSame($exit_code, $process->getExitCode(), $process->getErrorOutput());
    }
}
