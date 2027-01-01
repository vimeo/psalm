<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\VersionUtils;
use Symfony\Component\Filesystem\Filesystem;

use function extension_loaded;
use function file_get_contents;
use function function_exists;

use const PHP_EOL;

/**
 * The runs of `psalm --test` that cannot succeed: files that are not analyzed, exits, parse errors, refused arguments
 */
final class FixtureTestingFailureEndToEndTest extends FixtureTestingEndToEndTestCase
{
    /**
     * @param array<string, string> $files
     */
    #[DataProvider('provideIncompleteSuites')]
    public function testWhatPsalmDoesNotAnalyze(array $files, string $issues): void
    {
        $this->write($files);

        // with workers this process doesn't see that Changed.php changes
        $this->assertRun(255, $issues, $this->runTests(['--threads=4', '--test']));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     * @psalm-pure
     */
    public static function provideIncompleteSuites(): iterable
    {
        yield 'calls' => [
            [
                'fixtures/A.php' => self::USE . <<<'PHP'
                    assertType('int', 1);
                    echo gettype(assertType(...));
                    exit;
                    assertType('1', 1); // error: UnevaluatedCode
                    PHP,
                'fixtures/B.php' => "<?php\nnamespace Psalm\\Testing;\nexit;\nassertType('1', 1); // error: UnevaluatedCode",
                'Extra.php' => self::USE . "exit;\nassertType('1', 1); // error: UnevaluatedCode",
            ],
            <<<'TXT'
                ERROR Extra.php:4:1 UncheckedTest: Psalm did not analyze this assertType() call
                ERROR fixtures/A.php:3:1 AssertTypeMismatch: Expected int, actual 1
                ERROR fixtures/A.php:4:14 UncheckedTest: Psalm did not analyze this assertType() call
                ERROR fixtures/A.php:6:1 UncheckedTest: Psalm did not analyze this assertType() call
                ERROR fixtures/B.php:4:1 UncheckedTest: Psalm did not analyze this assertType() call

                TXT,
        ];
        yield 'files' => [
            [
                'Included.php' => self::USE . "assertType('int', 1);",
                'fixtures/A.php' => "<?php\nrequire __DIR__ . '/../support/Included.php';\nrequire __DIR__ . '/../Included.php';",
                'fixtures/B.php' => "<?php\nuse A\\B;\nfinal class B {} // error: ParseError, UnusedClass",
                'fixtures/Changed.php' => "<?php\n",
                'fixtures/Ignored.inc' => "<?php\n",
                'support/Included.php' => "<?php\n",
            ],
            <<<'TXT'
                ERROR Included.php:3:1 AssertTypeMismatch: Expected int, actual 1
                ERROR Included.php:1:1 UncheckedTest: Psalm did not analyze all of this file, or it changed since
                ERROR fixtures/B.php:3:13 ParseError: Class name B clashes with a use statement alias
                ERROR fixtures/B.php:3:18 ErrorCommentMismatch: Line 3 has no (other) error: ParseError
                ERROR fixtures/B.php:1:1 UncheckedTest: Psalm did not analyze all of this file, or it changed since
                ERROR fixtures/Changed.php:1:1 UncheckedTest: Psalm did not analyze all of this file, or it changed since
                ERROR fixtures/Ignored.inc:1:1 UncheckedTest: Psalm did not analyze all of this file, or it changed since
                ERROR support/Included.php:1:1 UncheckedTest: Psalm did not analyze all of this file, or it changed since

                TXT,
        ];
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $files
     * @param array<string, string> $env
     */
    #[DataProvider('provideExitsOfAPlugin')]
    public function testAnExitOfAPlugin(string $error, array $args, array $files = [], array $env = []): void
    {
        $this->write(['fixtures/A.php' => "<?php\n", ...$files]);

        $process = $this->runTests(['--test', '--test-receipt=receipt.json', ...$args], env: $env);

        $this->assertRun(255, '', $process);
        $this->assertStringContainsString($error, $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->dir . '/receipt.json');
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2?: array<string, string>, 3?: array<string, string>}>
     * @psalm-pure
     */
    public static function provideExitsOfAPlugin(): iterable
    {
        $forks = function_exists('pcntl_fork') && extension_loaded('posix');

        yield 'in its constructor' => ['', [], [], ['EXIT_IN_CONSTRUCTOR' => '1']];
        yield 'in a file the autoloader loads' => [
            'Psalm stopped while loading the autoloader',
            [],
            ['vendor/library.php' => "<?php\nexit(0);"],
        ];
        yield 'when its file is loaded' => [
            'Psalm stopped while loading the plugin file',
            ['--plugin=ExitPlugin.php'],
            ['ExitPlugin.php' => "<?php\nexit(0);\nfinal class ExitPlugin {}"],
        ];
        yield 'during the analysis' => ['', ['--threads=1'], ['fixtures/Exit.php' => "<?php\n"]];
        yield 'in a worker' => [
            $forks ? "Psalm crashed on fixtures/Exit.php\nThe worker process died" : '',
            ['--threads=2'],
            ['fixtures/Exit.php' => "<?php\n"],
        ];

        // enough files for a pool
        $files = ['fixtures/ExitScan.php' => "<?php\nfinal class ExitScan {}"];
        for ($i = 0; $i < 600; $i++) {
            $files["fixtures/scan/F$i.php"] = "<?php\n";
        }
        yield 'in a worker that scans' => [
            $forks ? "Psalm crashed on fixtures/ExitScan.php\nThe worker process died" : '',
            ['--threads=2'],
            $files,
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('provideExitsInAShutdownFunction')]
    public function testAnExitInAShutdownFunction(int $exit_code, string $fixture, array $env): void
    {
        $this->write(['fixtures/A.php' => $fixture]);

        foreach (['autoloader', 'plugin'] as $registered_by) {
            $env['EXIT_IN_SHUTDOWN_FUNCTION_OF'] = $registered_by;
            $process = $this->runTests(['--test'], env: $env);

            $this->assertSame($exit_code, $process->getExitCode(), $registered_by . $process->getErrorOutput());
        }
    }

    /**
     * @return iterable<string, array{int, string, array<string, string>}>
     * @psalm-pure
     */
    public static function provideExitsInAShutdownFunction(): iterable
    {
        yield 'after a failed run' => [2, "<?php\nmissing();", ['EXIT_STATUS' => '0']];
        yield 'after an incomplete run' => [255, "<?php\nids(1", ['EXIT_STATUS' => '0', 'HIDE_PARSE_ERRORS_OF_LINE' => '2']];
        yield 'after an exit' => [255, "<?php\n", ['EXIT_STATUS' => '0', 'EXIT_IN_CONSTRUCTOR' => '1']];
        yield 'that fails after a passed run' => [3, "<?php\n", ['EXIT_STATUS' => '3']];
    }

    public function testARefusedOptionAfterTheAutoloader(): void
    {
        $env = ['EXIT_IN_SHUTDOWN_FUNCTION_OF' => 'autoloader', 'EXIT_STATUS' => '0'];

        foreach (['--threads=x', '--php-version=x', '--error-level=x', 'missing.php'] as $arg) {
            $this->assertSame(1, $this->runTests(['--test', $arg], env: $env)->getExitCode(), $arg);
        }
    }

    public function testAParseErrorThatIsReported(): void
    {
        $this->write(['fixtures/A.php' => "<?php\nfunction ( {"]);

        $this->assertRun(
            2,
            "ERROR fixtures/A.php:2:12 ParseError: Syntax error, unexpected '{', expecting T_VARIABLE on line 2\n",
            $this->runTests(['--test']),
        );
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('provideWhatHidesParseErrors')]
    public function testAParseErrorThatIsNotReported(string $issue_handler, array $env): void
    {
        $this->write(['fixtures/A.php' => "<?php\nfunction ( {"]);

        $this->assertRun(
            255,
            'ERROR fixtures/A.php:1:1 UncheckedTest: Psalm could not parse all of this file: '
                . "Syntax error, unexpected '{', expecting T_VARIABLE on line 2\n",
            $this->runTests(['--test'], env: $env, issue_handler: $issue_handler),
        );
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     * @psalm-pure
     */
    public static function provideWhatHidesParseErrors(): iterable
    {
        yield 'a plugin' => ['', ['HIDE_PARSE_ERRORS_OF_LINE' => '2']];
        yield 'an issue handler' => ['<ParseError errorLevel="suppress"/>', []];
        yield 'an issue handler that makes it an info issue' => ['<PluginIssue name="ParseError" errorLevel="info"/>', []];
    }

    public function testOneOfTwoParseErrorsIsNotReported(): void
    {
        $this->write(['fixtures/A.php' => "<?php\nfunction ( {\n}\nfunction f(): void {}\nclass ( {"]);

        $this->assertRun(
            255,
            <<<'TXT'
                ERROR fixtures/A.php:5:1 ParseError: Syntax error, unexpected T_CLASS on line 5
                ERROR fixtures/A.php:1:1 UncheckedTest: Psalm could not parse all of this file: Syntax error, unexpected '{', expecting T_VARIABLE on line 2

                TXT,
            $this->runTests(['--test'], env: ['HIDE_PARSE_ERRORS_OF_LINE' => '2']),
        );
    }

    public function testNoFixtures(): void
    {
        $issues = "ERROR psalm.xml:1:1 UncheckedTest: There is no PHP file in fixtures/ next to the config\n";

        $this->assertRun(255, $issues, $this->runTests(['--test', '--test-receipt=receipt.json']));
        $this->assertStringContainsString('"calls":{}', (string) file_get_contents($this->dir . '/receipt.json'));
    }

    public function testTypeCoverageBelowTheMinimum(): void
    {
        $this->write(['fixtures/A.php' => self::USE . "assertType('1', 1);\n\$a = json_decode('1');\necho gettype(\$a);"]);

        $attributes = 'errorLevel="2" minTypeCoverage="100" throwExceptionOnError="true"';
        $process = $this->runTests(['--test', '--test-receipt=receipt.json'], $attributes);

        $this->assertRun(2, '', $process);
        $this->assertStringStartsWith(
            'Type coverage ',
            (string) $this->readReceipt($this->dir . '/receipt.json')['failed_policy'],
        );
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideRefusedArguments')]
    public function testRefusedArguments(array $args, string $error): void
    {
        $this->write(['fixtures/Ignored.inc' => "<?php\n", 'fixtures/empty/README.md' => '', 'fixtures2/A.php' => "<?php\n"]);

        $process = $this->runTests($args);

        $this->assertStringContainsString($error, $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());
        $this->assertDirectoryDoesNotExist($this->dir . '/.github');
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function provideRefusedArguments(): iterable
    {
        yield 'a value' => [['--test=fixtures/A.php'], '--test takes no value'];
        yield 'an empty value' => [['--test='], '--test takes no value'];
        yield 'an empty value as the path of the receipt' => [['--test-receipt', '--test='], '--test-receipt needs --test'];
        yield 'a receipt alone' => [['--test-receipt=a.json'], '--test-receipt needs --test'];
        yield 'a file outside the project' => [['--test', __FILE__], '--test only takes paths in fixtures/ and support/'];
        yield 'a project file outside fixtures' => [['--test', 'Extra.php'], '--test only takes paths in fixtures/'];
        yield 'a directory with a similar name' => [['--test', 'fixtures2'], '--test only takes paths in fixtures/'];
        yield 'an ignored file' => [['--test', 'fixtures/Ignored.inc'], 'Ignored.inc: it is not in <projectFiles>'];
        yield 'a directory with an ignored file' => [['--test', 'fixtures'], 'Ignored.inc: it is not in <projectFiles>'];
        yield 'a file that is not PHP' => [['--test', 'fixtures/README.md'], 'README.md: it is not in <projectFiles>'];
        yield 'a directory without PHP files' => [['--test', 'fixtures/empty'], 'There is no PHP file in '];
        yield 'paths in two ways' => [
            ['--test', '-f', 'support/functions.php', 'fixtures/README.md'],
            '--test takes its paths with -f or as arguments, not both',
        ];
        yield 'a type coverage of some files' => [
            ['--test', '--min-type-coverage=50', 'support/functions.php'],
            'Cannot check the minimum type coverage',
        ];
        yield 'a time limit' => [['--test', '--timeout=5'], '--timeout cannot be used with --test'];
        yield 'a run that only clears the cache' => [['--test', '--clear-cache'], '--test cannot be combined'];
        yield 'a new config' => [['--test', '--init'], '--test cannot be combined with --init'];
        yield 'a new workflow' => [['--test', '--init-ci'], '--test cannot be combined with --init'];
    }

    public function testNoConfigIsCreated(): void
    {
        $process = $this->runPsalm(['--test', '--init', '--error-level=1']);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->dir . '/psalm.xml');
    }

    public function testTheVersionTakesPrecedence(): void
    {
        foreach ([['--test', '-v'], ['--test=', '-v'], ['--test', '--init', '-v']] as $args) {
            $this->assertRun(0, 'Psalm ' . VersionUtils::getPsalmVersion() . PHP_EOL, $this->runPsalm($args));
        }
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('provideRefusedSetups')]
    public function testRefusedSetups(array $files, string $error): void
    {
        $this->write($files);
        if (isset($files['composer.json'])) {
            (new Filesystem())->remove($this->dir . '/vendor');
        }

        $process = $this->runPsalm(['--test']);

        $this->assertStringContainsString($error, $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     * @psalm-pure
     */
    public static function provideRefusedSetups(): iterable
    {
        yield 'a malformed config' => [['psalm.xml' => '<psalm'], 'psalm.xml'];
        yield 'no config' => [[], 'Config not found'];
        yield 'no Composer installation' => [['composer.json' => '{}'], 'Could not find any composer autoloaders'];
    }
}
