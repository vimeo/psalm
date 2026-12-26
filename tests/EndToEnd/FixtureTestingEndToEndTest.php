<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\VersionUtils;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function array_column;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function assert;
use function chmod;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_readable;
use function json_decode;
use function mkdir;
use function realpath;
use function str_contains;
use function str_repeat;
use function str_replace;
use function strpos;
use function strtr;
use function substr_count;
use function symlink;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function var_export;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_EOL;

/** @psalm-type Receipt = array{plugins: list<string>, plugin_files: array<string, string>, file_plugins: array<string, string>, analyzed: list<string>, calls: array<string, array<int, list<array<string, mixed>>>>, issues: list<array<string, mixed>>, failed_policy: null, selection: ?list<string>, ...} */
final class FixtureTestingEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private const ATTRIBUTES = 'errorLevel="1"';

    private const USE = "<?php\nuse function Psalm\\Testing\\assertType;\n";

    private string $dir;

    #[Override]
    public function setUp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'PsalmTesting_');
        assert($file !== false);
        unlink($file);
        mkdir($file);
        $this->dir = (string) realpath($file);
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->write([
            'vendor/autoload.php' => "<?php\n\$loader = require $autoload;\nrequire_once 'library.php';\nreturn \$loader;",
            'vendor/library.php' => <<<'PHP'
                <?php
                final class Library {}
                final class InvalidUtf extends Psalm\Issue\PluginIssue {}
                function exitInShutdownFunction(string $registered_by): void {
                    if (getenv('EXIT_IN_SHUTDOWN_FUNCTION_OF') === $registered_by) {
                        register_shutdown_function(static function (): void { exit((int) getenv('EXIT_STATUS')); });
                    }
                }
                exitInShutdownFunction('autoloader');
                final class SuitePlugin implements
                    Psalm\Plugin\PluginEntryPointInterface,
                    Psalm\Plugin\EventHandler\AfterFileAnalysisInterface,
                    Psalm\Plugin\EventHandler\AfterAnalysisInterface,
                    Psalm\Plugin\EventHandler\BeforeAddIssueInterface,
                    Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface
                {
                    public function __construct() {
                        exitInShutdownFunction('plugin');
                        if (getenv('EXIT_IN_CONSTRUCTOR')) { exit(0); }
                    }
                    public static function getFunctionIds(): array { return ['provided']; }
                    public static function getFunctionReturnType($event): ?Psalm\Type\Union {
                        return Psalm\Type::getInt(false, 42);
                    }
                    public function __invoke($registration, $config = null): void {
                        $registration->registerHooksFromClass(self::class);
                    }
                    public static function beforeAddIssue($event): ?bool {
                        $issue = $event->getIssue();
                        return $issue instanceof Psalm\Issue\ParseError
                            && $issue->code_location->getLineNumber() === (int) getenv('HIDE_PARSE_ERRORS_OF_LINE')
                                ? false
                                : null;
                    }
                    public static function afterAnalyzeFile($event): void {
                        $source = $event->getStatementsSource();
                        $path = $source->getFilePath();
                        match (basename($path)) {
                            'InvalidUtf.php' => Psalm\IssueBuffer::maybeAdd(new InvalidUtf(
                                "\xed\xa3\xb0",
                                new Psalm\CodeLocation\Raw('<?php', $path, $source->getFileName(), 0, 1),
                            )),
                            'Exit.php' => exit(0),
                            'Changed.php' => file_put_contents($path, '<?php echo 1;'),
                            default => null,
                        };
                    }
                    public static function afterAnalysis($event): void {
                        $files = [...array_values(Psalm\IssueBuffer::getIssuesData()), ...array_values($event->getIssues())];
                        $types = array_column(array_merge(...$files), 'type');
                        echo in_array(Psalm\Internal\Testing\Witness::class, $types, true) ? 'a witness is reported' : '';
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

    public function testExpectationsThatHold(): void
    {
        $this->write([
            'fixtures/Types.php' => self::USE . <<<'PHP'
                assertType('list<int>', ids());
                assertType(value: 1, expected: '1');
                $one = assertType('1', 1); assertType('1', $one);
                $last = null;
                foreach (ids() as $id) {
                    assertType('int|null', $last);
                    $last = $id;
                }
                function stop(): never { exit; }
                /** @param SplQueue<int> $queue */
                function total(SplQueue $queue): int { return count($queue); }
                $queue = assertType('SplQueue<mixed>', new SplQueue());
                $queue->enqueue(1);
                assertType('SplQueue<1>', $queue);
                echo total($queue);
                assertType('mixed', assertType('never', stop()));
                PHP,
            'fixtures/Trait.php' => self::USE . <<<'PHP'
                trait T { public function f(): void { assertType('int', $this->p); } }
                final class A { use T; public int $p = 1; }
                final class B { use T; public int $p = 2; }
                (new A())->f();
                (new B())->f();
                PHP,
            'Extra.php' => <<<'PHP'
                <?php
                // Errors::clear();
                # errno: 2 (No such file or directory)
                // err: retry
                // Error Handling
                ids();
                PHP,
            'fixtures/Errors.php' => <<<'PHP'
                <?php
                // error: UndefinedFunction "outer"
                outer(inner()); // error: UndefinedFunction "inner"
                echo (string) $_GET['a']; // error: PossiblyInvalidCast
                final class Unused {} // error: UnusedClass
                Library::nope(); // error: UndefinedMethod
                Library::nope(); // error: UndefinedMethod
                // error: UndefinedDocblockClass "NotThere"
                /**
                 * @param NotThere $value
                 */
                function documented($value): void {}
                PHP,
        ]);

        $this->assertRun(0, '', $this->runTests(['--test']));
        $this->assertDirectoryDoesNotExist($this->dir . '/cache');
    }

    public function testACacheDoesNotHideIssues(): void
    {
        $this->write([
            // the parser drops the call
            'fixtures/A.php' => self::USE . "assertType('1', 1);\nassertType('int', 1;",
            'fixtures/B.php' => "<?php\nclass B { public const A = 1; } // error: ClassMustBeFinal, UnusedClass",
        ]);
        $issues = <<<'TXT'
            fixtures/A.php:4:20:error - ParseError: Syntax error, unexpected ';', expecting ')' on line 4
            fixtures/B.php:2:24:error - MissingClassConstType: Class constant "B::A" should have a declared type.

            TXT;
        $attributes = self::ATTRIBUTES . ' phpVersion="8.3"';

        $this->assertSame(2, $this->runTests(['--ignore-baseline'], $attributes)->getExitCode());
        $this->assertNotSame([], glob($this->dir . '/cache/*/file_cache'));
        $this->assertRun(2, $issues, $this->runTests(['--test'], $attributes));
        $this->assertRun(2, $issues, $this->runTests(['--test'], $attributes));
    }

    public function testExpectationsThatDoNotHold(): void
    {
        // the id of a longer string shows its first 80 characters
        $long = str_repeat('a', 80);
        $types = self::USE . <<<PHP
            assertType('1', 1); assertType('1', 2);
            \$queue = new SplQueue();
            \$queue->enqueue(1);
            assertType('?', \$queue);
            assertType(ids(), 1);
            assertType('list{1}', ...[1]);
            assertType('int', 1); // error: AssertTypeMismatch
            assertType("'{$long}b'", '{$long}c');
            /**
             * @template T
             * @param T \$value
             */
            function generic(\$value): void { assertType('mixed', \$value); }
            generic(1);
            PHP;
        $this->write([
            'Extra.php' => "<?php\nids(); // error: UndefinedMethod",
            'fixtures/Loop.php' => self::USE . <<<'PHP'
                $last = null;
                foreach (ids() as $id) {
                    assertType('null', $last);
                    $last = $id;
                }
                PHP,
            'fixtures/Markers.php' => <<<'PHP'
                <?php
                ids(); // error: UndefinedMethod
                Library::nope(); // error: Undefined Method
                Library::nope(); // error: UndefinedMethod, UndefinedMethod "nope"
                /** @psalm-suppress UndefinedMethod */
                Library::nope(); // error: UndefinedMethod
                echo $_nope; // error: MixedArgument, UndefinedGlobalVariable
                Library::nope(); // error: UndefinedMethod
                Library::nope();
                $null = null;
                ids(); // errors: UndefinedMethod
                $null->f(); // error: NullReference
                PHP,
            'fixtures/Trait.php' => self::USE . <<<'PHP'
                trait T { public function f(): void { assertType('int', $this->p); } }
                final class A { use T; public int $p = 1; }
                final class B { use T; public float $p = 2.0; }
                (new A())->f();
                (new B())->f();
                PHP,
            'fixtures/Types.php' => $types,
            'support/functions.php' => "<?php\n/** @return list<int> */\nfunction ids(): array { return [1]; }\nLibrary::nope();",
            'baseline.xml' => '<files><file src="support/functions.php"><UndefinedMethod><code>nope</code>'
                . '</UndefinedMethod></file></files>',
        ]);
        $issues = <<<TXT
            Extra.php:2:8:error - ErrorCommentMismatch: Line 2 has no (other) error: UndefinedMethod
            fixtures/Loop.php:5:5:error - AssertTypeMismatch: Expected null, actual int|null
            fixtures/Markers.php:3:1:error - UndefinedMethod: Method Library::nope does not exist
            fixtures/Markers.php:9:1:error - UndefinedMethod: Method Library::nope does not exist
            fixtures/Markers.php:2:8:error - ErrorCommentMismatch: Line 2 has no (other) error: UndefinedMethod
            fixtures/Markers.php:3:18:error - ErrorCommentMismatch: Expected `error: IssueType "text"`, or a list of such items, on or before a line of code
            fixtures/Markers.php:4:18:error - ErrorCommentMismatch: Line 4 has no (other) error: UndefinedMethod
            fixtures/Markers.php:6:18:error - ErrorCommentMismatch: Line 6 has no (other) error: UndefinedMethod
            fixtures/Markers.php:7:14:error - ErrorCommentMismatch: Line 7 has no (other) error: UndefinedGlobalVariable
            fixtures/Markers.php:11:8:error - ErrorCommentMismatch: Expected `error: IssueType "text"`, or a list of such items, on or before a line of code
            fixtures/Trait.php:3:39:error - AssertTypeMismatch: Analyzed with different types, float and int
            fixtures/Types.php:7:12:error - InvalidArgument: Argument 1 of psalm\\testing\\asserttype expects string, but list<int> provided
            fixtures/Types.php:7:12:error - InvalidCast: list<int> cannot be cast to string
            fixtures/Types.php:9:23:error - ErrorCommentMismatch: Line 9 has no (other) error: AssertTypeMismatch
            fixtures/Types.php:3:21:error - AssertTypeMismatch: Expected 1, actual 2
            fixtures/Types.php:6:1:error - AssertTypeMismatch: "?" is not a type (Unexpected token ?), actual SplQueue<1>
            fixtures/Types.php:7:1:error - AssertTypeMismatch: assertType() takes a literal type string and a value Psalm infers a type for
            fixtures/Types.php:8:1:error - AssertTypeMismatch: assertType() takes a literal type string and a value Psalm infers a type for
            fixtures/Types.php:9:1:error - AssertTypeMismatch: Expected int, actual 1
            fixtures/Types.php:10:1:error - AssertTypeMismatch: Expected '{$long}b', actual '{$long}...'
            fixtures/Types.php:15:34:error - AssertTypeMismatch: Expected mixed, actual T:fn-generic as mixed
            support/functions.php:4:1:error - UndefinedMethod: Method Library::nope does not exist

            TXT;
        $cold = $this->dir . '/cold.json';
        $warm = $this->dir . '/warm.json';

        $this->assertRun(2, $issues, $this->runTests(['--threads=1', '--test', '--test-receipt=' . $cold]));
        $this->assertRun(2, $issues, $this->runTests(['--threads=4', '--test', '--test-receipt', 'warm.json']));
        $this->assertFileEquals($cold, $warm);

        $receipt = $this->readReceipt($cold);
        $this->assertSame(
            ['version' => 1, 'psalm' => VersionUtils::getPsalmVersion(), 'exit_code' => 2, 'plugins' => ['SuitePlugin']],
            array_slice($receipt, 0, 4),
        );
        $this->assertSame(
            [
                'version', 'psalm', 'exit_code', 'plugins', 'plugin_files', 'file_plugins', 'analyzed', 'calls', 'issues',
                'failed_policy', 'selection',
            ],
            array_keys($receipt),
        );
        $this->assertNull($receipt['failed_policy']);
        $this->assertCount(6, $receipt['analyzed']);
        $this->assertCount(10, $receipt['issues']);

        foreach ($receipt['issues'] as $issue) {
            $this->assertSame([
                'link',
                'severity',
                'line_from',
                'line_to',
                'type',
                'message',
                'file_name',
                'file_path',
                'snippet',
                'selected_text',
                'from',
                'to',
                'snippet_from',
                'snippet_to',
                'column_from',
                'column_to',
                'shortcode',
                'error_level',
                'taint_trace',
                'other_references',
                'is_security',
                'cwe_ids',
            ], array_keys($issue));
            $this->assertFalse($issue['is_security']);
            $this->assertSame($issue['type'] === 'NullReference' ? [476] : [], $issue['cwe_ids']);
        }

        $this->assertContains('NullReference', array_column($receipt['issues'], 'type'));
        $calls = $receipt['calls'][$this->dir . strtr('/fixtures/Types.php', '/', DIRECTORY_SEPARATOR)];
        $this->assertSame([[
            'line' => 6,
            'expected' => '?',
            'actual' => 'SplQueue<1>',
            'mismatch' => '"?" is not a type (Unexpected token ?), actual SplQueue<1>',
            'suggested_type' => 'SplQueue<1>',
        ]], $calls[strpos($types, "assertType('?'")] ?? null);

        $process = $this->runTests(['--test', '--test-receipt=' . $cold]);
        $this->assertStringEndsWith('/cold.json already exists', trim($process->getErrorOutput()));
        $this->assertSame(1, $process->getExitCode());
    }

    public function testTheReceiptNamesTheFilesOfThePlugins(): void
    {
        $library = (string) file_get_contents($this->dir . '/vendor/library.php');
        $autoload = (string) file_get_contents($this->dir . '/vendor/autoload.php');
        $this->write([
            'fixtures/A.php' => "<?php\n",
            'other/library.php' => $library,
            'plugins/FilePlugin.php' => "<?php\nfinal class FilePlugin {}",
            'SuitePlugin' => "<?php\nfinal class OptionPlugin {}",
        ]);

        // the autoloader finds the class in another installation that has one of the same name, and a plugin file
        // has that name too
        foreach (['vendor', 'other'] as $vendor_dir) {
            $library = var_export($this->dir . '/' . $vendor_dir . '/library.php', true);
            $this->write(['vendor/autoload.php' => str_replace("'library.php'", $library, $autoload)]);
            $receipt = $this->dir . '/' . $vendor_dir . '.json';
            $this->assertRun(0, '', $this->runTests(
                ['--test', '--test-receipt=' . $receipt, '--plugin=SuitePlugin'],
                plugins: '<plugin filename="fixtures/../plugins/FilePlugin.php"/>',
            ));

            $receipt = $this->readReceipt($receipt);
            $this->assertSame(['SuitePlugin'], $receipt['plugins']);
            $this->assertSame(
                ['SuitePlugin' => (string) realpath($this->dir . '/' . $vendor_dir . '/library.php')],
                $receipt['plugin_files'],
            );
            $this->assertSame([
                $this->dir . DIRECTORY_SEPARATOR . 'fixtures/../plugins/FilePlugin.php'
                    => (string) realpath($this->dir . '/plugins/FilePlugin.php'),
                'SuitePlugin' => (string) realpath($this->dir . '/SuitePlugin'),
            ], $receipt['file_plugins']);
        }
    }

    /**
     * @dataProvider providePluginFilesThatMove
     * @param array<string, string> $files
     */
    public function testTheReceiptNamesThePluginFileThatPhpLoaded(array $files, string $loaded): void
    {
        $this->write(['fixtures/A.php' => "<?php\n", 'OptionPlugin.php' => "<?php\nfinal class OptionPlugin {}", ...$files]);

        $this->assertRun(0, '', $this->runTests(
            ['--test', '--test-receipt=' . $this->dir . '/receipt.json', '--plugin=OptionPlugin.php'],
            plugins: isset($files['FilePlugin.php']) ? '<plugin filename="FilePlugin.php"/>' : '',
        ));
        $this->assertSame(
            (string) realpath($this->dir . '/' . $loaded),
            $this->readReceipt($this->dir . '/receipt.json')['file_plugins']['OptionPlugin.php'] ?? null,
        );
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function providePluginFilesThatMove(): iterable
    {
        yield 'the include_path has another file of that name' => [
            [
                'FilePlugin.php' => "<?php\nfinal class FilePlugin {}\nset_include_path(__DIR__ . '/include');",
                'include/OptionPlugin.php' => "<?php\nfinal class OptionPlugin {}",
            ],
            'include/OptionPlugin.php',
        ];
        yield 'a hook changes the working directory' => [
            [
                'OptionPlugin.php' => <<<'PHP'
                    <?php
                    final class OptionPlugin implements Psalm\Plugin\EventHandler\AfterAnalysisInterface {
                        public static function afterAnalysis($event): void { chdir(__DIR__ . '/include'); }
                    }
                    PHP,
                'include/OptionPlugin.php' => "<?php\nfinal class OptionPlugin {}",
            ],
            'OptionPlugin.php',
        ];
    }

    public function testTaintAnalysis(): void
    {
        $this->write([
            'fixtures/A.php' => self::USE . <<<'PHP'
                $one = assertType('1', 1);
                assertType('int', $one);
                echo (string) $_GET['a']; // error: TaintedHtml, TaintedTextWithQuotes, PossiblyInvalidCast
                Library::nope(); // error: UndefinedMethod
                PHP,
            'fixtures/B.php' => self::USE . "assertType('int', 1;",
        ]);
        $issues = <<<'TXT'
            fixtures/A.php:4:1:error - AssertTypeMismatch: Expected int, actual 1
            fixtures/B.php:3:20:error - ParseError: Syntax error, unexpected ';', expecting ')' on line 3

            TXT;
        $attributes = self::ATTRIBUTES . ' runTaintAnalysis="true"';

        // a SARIF report makes an ordinary taint analysis in GitHub Actions successful
        $process = $this->runTests(
            ['--test', '--test-receipt=receipt.json', '--report=report.sarif'],
            $attributes,
            ['GITHUB_WORKFLOW' => 'test'],
        );

        $this->assertRun(2, $issues, $process);
        $receipt = $this->readReceipt($this->dir . '/receipt.json');
        $this->assertCount(2, $receipt['calls'][$this->dir . strtr('/fixtures/A.php', '/', DIRECTORY_SEPARATOR)]);
        $this->assertSame(
            ['TaintedHtml', 'TaintedTextWithQuotes', 'PossiblyInvalidCast', 'UndefinedMethod', 'ParseError'],
            array_column($receipt['issues'], 'type'),
        );
        $this->assertSame([true, true, false, false, false], array_column($receipt['issues'], 'is_security'));
        $this->assertSame([[79], [79], [], [], []], array_column($receipt['issues'], 'cwe_ids'));
    }

    public function testTaintAnalysisReportsEveryIssue(): void
    {
        $attributes = self::ATTRIBUTES . ' runTaintAnalysis="true" findUnusedPsalmSuppress="true"';
        $this->write([
            'fixtures/A.php' => <<<'PHP'
                <?php
                /** @param list<int> $ids */
                function sum(array $ids, int $start): int {
                    /** @psalm-suppress UnusedVariable */
                    $unused = 1;

                    return array_reduce($ids, fn(int $sum, int $id): int => $sum + $id, $start);
                }
                echo sum([1], 2);
                /** @psalm-suppress PossiblyInvalidCast */
                echo (string) $_GET['a']; // error: TaintedHtml, TaintedTextWithQuotes
                missing(); // error: UndefinedFunction
                PHP,
        ]);
        $this->assertRun(0, '', $this->runTests(['--test'], $attributes));

        $this->write(['fixtures/A.php' => "<?php\nmissing();"]);
        $process = $this->runTests(['--test'], $attributes);
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('fixtures/A.php:2:1:error - UndefinedFunction', $this->getOutput($process));

        // an ordinary taint analysis only reports the taints
        $process = $this->runTests(['--ignore-baseline'], $attributes);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    public function testSkippedCode(): void
    {
        $codes = [
            '$x->go(); // error: NullReference',
            '$x::go(); // error: NullReference',
            'if ($x->go()) { // error: NullReference',
            'if (rand()) { $x->go(); // error: NullReference',
            'if (rand()) { $x->go(); /* the end of the block */ } else { // error: NullReference',
            'while ($x->go()) { // error: NullReference',
            'while (rand()) { $x->go(); // error: NullReference',
            'for (; $x->go();) { // error: NullReference',
            'foreach (null as $_) { // error: NullIterator',
            'switch ($x->go()) { default: // error: NullReference',
            'switch (rand()) { case $x->go(): break; default: // error: NullReference',
            'try { $x->go(); } finally { // error: NullReference',
            '$x->go(static function (): void { // error: NullReference',
            '$x->go(1, // error: NullReference',
            '$x->go()->go(1, // error: NullReference',
            '$this->go(1, // error: InvalidScope',
            'foreach (null as $_) { function g(): void { // error: NullIterator',
            'foreach (null as $_) { final class D { public function f(): void { // error: NullIterator',
            '$this->go(); // error: InvalidScope',
            'new Missing(); // error: UndefinedClass',
            'Missing::go(); // error: UndefinedClass',
            'Missing::$p; // error: UndefinedClass',
            'function f(Missing $_): void { // error: UndefinedClass',
            'final class A extends Missing { public function f(): void { // error: UndefinedClass',
            'final class B implements Missing { public function f(): void { // error: UndefinedClass',
            'final class C implements Countable { public function f(): void { // error: UnimplementedInterfaceMethod',
        ];

        foreach ($codes as $i => $code) {
            $closing = str_repeat('}', substr_count($code, '{') - substr_count($code, '}'));
            $closing .= str_contains($code, 'go(static') ? ');' : '';
            $missing = str_contains($code, 'go(1,') ? 'missing());' : 'missing();';
            $this->write(["fixtures/$i.php" => "<?php\n\$x = null;\n$code\n$missing $closing"]);
        }

        $process = $this->runTests(['--test', '--test-receipt=receipt.json', '--threads=4']);
        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $output = $this->getOutput($process);

        foreach ($codes as $i => $code) {
            $this->assertMatchesRegularExpression(
                "~^fixtures/$i\\.php:[34]:\\d+:error - (UncheckedTest: Psalm did not analyze the code from|UndefinedFunction)~m",
                $output,
                $code,
            );
        }
    }

    public function testNoCodeAfterAnExpectedError(): void
    {
        $this->write([
            'fixtures/A.php' => self::USE . <<<'PHP'
                function branches(): void {
                    $x = null;
                    if (rand() > 1) { echo 1; } else { echo 2; $x->go(); } // error: NullReference
                }
                function loop(): void {
                    $x = null;
                    foreach ([1, 2] as $y) { echo $y; $x->go(); } // error: NullReference
                    // the end
                }
                /** @param array{x?: int} $a */
                function offset(array $a): void {
                    $v = $a['x']; // error: PossiblyUndefinedArrayOffset
                    assertType('int|null', $v);
                }
                final class A extends Missing { // error: UndefinedClass, UnusedClass
                    // empty
                }
                /** @psalm-import-type Foo from Missing */ // error: UndefinedDocblockClass
                final class B {}
                function deadCode(): void {
                    $x = null;
                    if (rand() > 1) {
                        return;
                        $f = static fn(): int => 1; // error: UnevaluatedCode
                    } else { $x->go(); } // error: NullReference
                }
                function arguments(int $a): void {
                    $x = null;
                    $class = new class { public function f(): void { echo 1; } };
                    $x->go(1, $a, $class, static fn(): int => 1, new class { public function f(): void {} }); // error: NullReference
                }
                branches();
                deadCode();
                arguments(1);
                loop();
                offset([]);
                new B();
                $x = null;
                $x->go(); // error: NullReference
                PHP,
        ]);

        $this->assertRun(0, '', $this->runTests(['--test']));
    }

    public function testTaintAnalysisContinuesAfterAnExpectedError(): void
    {
        $this->write([
            'fixtures/A.php' => <<<'PHP'
                <?php
                function show(): void {
                    /** @psalm-suppress PossiblyInvalidArgument */
                    echo $_GET['a']; // error: TaintedHtml, TaintedTextWithQuotes
                    $x = null;
                    $x->go(); // error: NullReference
                    missing();
                }
                show();
                PHP,
        ]);

        $process = $this->runTests(['--test'], self::ATTRIBUTES . ' runTaintAnalysis="true"');
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringStartsWith('fixtures/A.php:7:5:error - UndefinedFunction', $this->getOutput($process));
        $this->assertStringNotContainsString('ErrorCommentMismatch', $process->getOutput());
    }

    public function testTaintAnalysisKeepsTheSuppressionOfAComplexFunction(): void
    {
        $complex = "<?php\n/** @psalm-suppress ComplexFunction */\nfunction complex(string \$a): string {\n    \$b = '';\n"
            . str_repeat("    if (rand() > 1) {\n        \$b = \$a;\n    }\n    echo \$a . \$b;\n", 60)
            . "    return \$b;\n}\necho complex('a');";
        $this->write(['fixtures/A.php' => $complex]);
        $attributes = self::ATTRIBUTES . ' limitMethodComplexity="true" findUnusedPsalmSuppress="true"';

        $this->assertRun(0, '', $this->runTests(['--test'], $attributes));
        $this->assertRun(0, '', $this->runTests(['--test'], $attributes . ' runTaintAnalysis="true"'));

        $this->write(['fixtures/A.php' => str_replace('ComplexFunction', 'UndefinedFunction', $complex)]);
        $process = $this->runTests(['--test'], $attributes);
        $this->assertStringContainsString('ComplexFunction', $process->getOutput());
    }

    public function testOnlyTestRunsKnowAssertType(): void
    {
        $this->write(['fixtures/A.php' => self::USE . "assertType('1', 1);\necho 1; // error: UndefinedFunction"]);

        $this->assertRun(
            2,
            'fixtures/A.php:3:1:error - UndefinedFunction: Function Psalm\Testing\assertType does not exist,'
                . " consider enabling the allFunctionsGlobal config option if scanning legacy codebases\n",
            $this->runTests(['--ignore-baseline']),
        );
    }

    public function testAMismatchAloneFailsTheRun(): void
    {
        $this->write([
            'fixtures/A.php' => self::USE . "function provided(): int { return 1; }\nassertType('int', provided());",
        ]);
        $issues = "fixtures/A.php:4:1:error - AssertTypeMismatch: Expected int, actual 42\n";

        $attributes = self::ATTRIBUTES . ' throwExceptionOnError="true"';
        $this->assertRun(2, $issues, $this->runTests(['--test'], $attributes));
        $this->assertRun(255, $issues, $this->runTests(['--test', '--test-receipt=a.json', '--report=a.json']));
        $this->assertStringContainsString('"AssertTypeMismatch"', (string) file_get_contents($this->dir . '/a.json'));
    }

    /**
     * @dataProvider provideIncompleteSuites
     * @param array<string, string> $files
     */
    public function testWhatPsalmDoesNotAnalyze(array $files, string $issues): void
    {
        $this->write($files);

        // with workers this process doesn't see that Changed.php changes
        $this->assertRun(255, $issues, $this->runTests(['--threads=4', '--test']));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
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
                Extra.php:4:1:error - UncheckedTest: Psalm did not analyze this assertType() call
                fixtures/A.php:3:1:error - AssertTypeMismatch: Expected int, actual 1
                fixtures/A.php:4:14:error - UncheckedTest: Psalm did not analyze this assertType() call
                fixtures/A.php:6:1:error - UncheckedTest: Psalm did not analyze this assertType() call
                fixtures/B.php:4:1:error - UncheckedTest: Psalm did not analyze this assertType() call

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
                Included.php:3:1:error - AssertTypeMismatch: Expected int, actual 1
                Included.php:1:1:error - UncheckedTest: Psalm did not analyze all of this file, or it changed since
                fixtures/B.php:3:13:error - ParseError: Class name B clashes with a use statement alias
                fixtures/B.php:3:18:error - ErrorCommentMismatch: Line 3 has no (other) error: ParseError
                fixtures/B.php:1:1:error - UncheckedTest: Psalm did not analyze all of this file, or it changed since
                fixtures/Changed.php:1:1:error - UncheckedTest: Psalm did not analyze all of this file, or it changed since
                fixtures/Ignored.inc:1:1:error - UncheckedTest: Psalm did not analyze all of this file, or it changed since
                support/Included.php:1:1:error - UncheckedTest: Psalm did not analyze all of this file, or it changed since

                TXT,
        ];
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $links the target of each link: `resolveSymlinks` needs an absolute one
     * @dataProvider provideLinks
     */
    public function testLinks(string $directory, array $files, array $links, int $exit_code, string $issues): void
    {
        $this->write($files);

        foreach ($links as $path => $target) {
            if (!@symlink(str_replace('DIR', $this->dir, $target), $this->dir . '/' . $path)) {
                $this->markTestSkipped('Links cannot be created here');
            }
        }

        $this->assertRun($exit_code, $issues, $this->runTests(['--test'], fixtures: $directory));
    }

    /**
     * @requires OS ^(?!WIN)
     */
    public function testALinkToADirectoryThatCannotBeRead(): void
    {
        $this->write(['fixtures/A.php' => "<?php\n", 'shared/B.php' => "<?php\n"]);
        symlink('../shared', $this->dir . '/fixtures/linked');
        chmod($this->dir . '/shared', 0);

        try {
            if (is_readable($this->dir . '/shared')) {
                $this->markTestSkipped('Directory permissions are not enforced');
            }

            $this->assertRun(
                255,
                'fixtures/linked:1:1:error - UncheckedTest: '
                    . "Psalm could not read all of this directory: check its permissions\n",
                $this->runTests(['--test']),
            );
        } finally {
            chmod($this->dir . '/shared', 0777);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, string>, int, string}>
     * @psalm-pure
     */
    public static function provideLinks(): iterable
    {
        $failing = self::USE . "assertType('int', 1);";

        yield 'to a file' => [
            '<directory name="fixtures"/>',
            ['shared/B.php' => $failing],
            ['fixtures/B.php' => '../shared/B.php', 'fixtures/C.php' => '../shared/B.php'],
            2,
            "shared/B.php:3:1:error - AssertTypeMismatch: Expected int, actual 1\n",
        ];
        yield 'to a directory the config includes' => [
            '<directory name="fixtures" resolveSymlinks="true"/>',
            ['fixtures/A.php' => "<?php\n", 'shared/B.php' => $failing],
            ['fixtures/linked' => 'DIR/shared', 'fixtures/again' => 'DIR/shared'],
            2,
            "shared/B.php:3:1:error - AssertTypeMismatch: Expected int, actual 1\n",
        ];
        yield 'to a directory the config does not include' => [
            '<directory name="fixtures"/>',
            ['shared/B.php' => $failing, 'shared/C.php' => $failing],
            ['fixtures/linked' => '../shared', 'fixtures/linked2' => '../shared', 'support/linked' => '../shared'],
            255,
            <<<'TXT'
                fixtures/linked:1:1:error - UncheckedTest: Psalm did not analyze shared/B.php behind this link. Include it in <projectFiles>
                support/linked:1:1:error - UncheckedTest: Psalm did not analyze shared/B.php behind this link. Include it in <projectFiles>

                TXT,
        ];
        yield 'to a directory behind another link' => [
            '<directory name="fixtures" resolveSymlinks="true"/>',
            ['shared/B.php' => "<?php\n", 'more/C.php' => $failing],
            ['fixtures/linked' => 'DIR/shared', 'shared/more' => 'DIR/more'],
            255,
            'fixtures/linked/more:1:1:error - UncheckedTest: '
                . "Psalm did not analyze more/C.php behind this link. Include it in <projectFiles>\n",
        ];
        yield 'to a directory without PHP files' => [
            '<directory name="fixtures"/>',
            ['fixtures/A.php' => "<?php\n", 'data/b.json' => '{}'],
            ['fixtures/data' => '../data'],
            0,
            '',
        ];
        yield 'in a cycle' => [
            '<directory name="fixtures" resolveSymlinks="true"/>',
            ['fixtures/nested/B.php' => $failing, 'shared/C.php' => $failing],
            [
                'fixtures/loop' => 'DIR/fixtures',
                'fixtures/nested/parent' => 'DIR/fixtures',
                'fixtures/linked' => 'DIR/shared',
                'shared/back' => 'DIR/fixtures',
                'shared/loop' => 'DIR/shared',
            ],
            2,
            <<<'TXT'
                fixtures/nested/B.php:3:1:error - AssertTypeMismatch: Expected int, actual 1
                shared/C.php:3:1:error - AssertTypeMismatch: Expected int, actual 1

                TXT,
        ];
        yield 'to nothing' => [
            '<directory name="fixtures"/>',
            [],
            ['fixtures/B.php' => '../missing/B.php', 'fixtures/linked' => '../missing'],
            255,
            <<<'TXT'
                fixtures/B.php:1:1:error - UncheckedTest: The target of this link does not exist
                fixtures/linked:1:1:error - UncheckedTest: The target of this link does not exist

                TXT,
        ];
    }

    /**
     * @dataProvider provideExitsOfAPlugin
     * @param list<string> $args
     * @param array<string, string> $files
     * @param array<string, string> $env
     */
    public function testAnExitOfAPlugin(array $args, array $files = [], array $env = []): void
    {
        $this->write(['fixtures/A.php' => "<?php\n", ...$files]);

        $process = $this->runTests(['--test', '--test-receipt=receipt.json', ...$args], env: $env);

        $this->assertRun(255, '', $process);
        $this->assertFileDoesNotExist($this->dir . '/receipt.json');
    }

    /**
     * @return iterable<string, array{0: list<string>, 1?: array<string, string>, 2?: array<string, string>}>
     */
    public static function provideExitsOfAPlugin(): iterable
    {
        yield 'in its constructor' => [[], [], ['EXIT_IN_CONSTRUCTOR' => '1']];
        yield 'in a file the autoloader loads' => [[], ['vendor/library.php' => "<?php\nexit(0);"]];
        yield 'when its file is loaded' => [
            ['--plugin=ExitPlugin.php'],
            ['ExitPlugin.php' => "<?php\nexit(0);\nfinal class ExitPlugin {}"],
        ];
        yield 'during the analysis' => [['--threads=1'], ['fixtures/Exit.php' => "<?php\n"]];
        yield 'in a worker' => [['--threads=2'], ['fixtures/Exit.php' => "<?php\n"]];
    }

    /**
     * @dataProvider provideExitsInAShutdownFunction
     * @param array<string, string> $env
     */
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

        foreach (['--php-version=x', '--error-level=9', '--clear-cache', 'missing.php'] as $arg) {
            $this->assertSame(1, $this->runTests(['--test', $arg], env: $env)->getExitCode(), $arg);
        }
    }

    /**
     * @dataProvider provideHiddenParseErrors
     * @param array<string, string> $env
     */
    public function testAHiddenParseError(string $issue_handlers, array $env): void
    {
        // the parser drops the call
        $this->write(['fixtures/A.php' => self::USE . "assertType('int', 1;"]);

        $this->assertRun(
            255,
            'fixtures/A.php:1:1:error - UncheckedTest: Psalm could not parse all of this file: '
                . "Syntax error, unexpected ';', expecting ')' on line 3\n",
            $this->runTests(['--test'], env: $env, issue_handlers: $issue_handlers),
        );
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function provideHiddenParseErrors(): iterable
    {
        yield 'by a plugin' => ['', ['HIDE_PARSE_ERRORS_OF_LINE' => '3']];
        yield 'by the config' => ['<PluginIssue name="ParseError" errorLevel="info"/>', []];
    }

    public function testOneOfTwoParseErrorsIsNotReported(): void
    {
        $this->write(['fixtures/A.php' => "<?php\nfunction ( {\n}\nfunction f(): void {}\nclass ( {"]);

        $this->assertRun(
            255,
            <<<'TXT'
                fixtures/A.php:5:1:error - ParseError: Syntax error, unexpected T_CLASS on line 5
                fixtures/A.php:1:1:error - UncheckedTest: Psalm could not parse all of this file: Syntax error, unexpected '{', expecting T_VARIABLE on line 2

                TXT,
            $this->runTests(['--test'], env: ['HIDE_PARSE_ERRORS_OF_LINE' => '2']),
        );
    }

    public function testAnIssueWithInvalidUtf8(): void
    {
        $this->write(['fixtures/InvalidUtf.php' => "<?php // error: InvalidUtf\n"]);

        $this->assertRun(0, '', $this->runTests(['--test', '--test-receipt=receipt.json']));
        $this->assertSame(
            ['<Invalid UTF-8: 0xed><Invalid UTF-8: 0xa3><Invalid UTF-8: 0xb0>'],
            array_column($this->readReceipt($this->dir . '/receipt.json')['issues'], 'message'),
        );
    }

    /**
     * Above 512 files, workers scan them too
     */
    public function testManyFiles(): void
    {
        $files = ['fixtures/Suppressed.php' => "<?php\n/** @param array<int \$a */\nfunction suppressed(array \$a): int { return count(\$a); }"];

        for ($i = 0; $i < 550; $i++) {
            $files["fixtures/F$i.php"] = self::USE . <<<PHP
                /** @param list<int> \$ids */
                function f$i(array \$ids): int { return \$ids[0] ?? $i; }
                assertType('int', f$i(ids()));
                nope$i(); // error: UndefinedFunction "nope$i"
                PHP;
        }

        $this->write($files);
        $issue_handlers = '<InvalidDocblock><errorLevel type="suppress"><file name="fixtures/Suppressed.php"/>'
            . '</errorLevel></InvalidDocblock>';

        foreach (['1', '4'] as $threads) {
            $args = ["--threads=$threads", '--test', "--test-receipt=$threads.json"];
            $this->assertRun(0, '', $this->runTests($args, issue_handlers: $issue_handlers));
        }

        $this->assertFileEquals($this->dir . '/1.json', $this->dir . '/4.json');
        $this->assertCount(553, $this->readReceipt($this->dir . '/4.json')['analyzed']);

        $process = $this->runTests(['--threads=4', '--ignore-baseline', '--no-cache'], issue_handlers: $issue_handlers);
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('UndefinedFunction', $process->getOutput());
        $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $process->getOutput());
    }

    public function testSelectedFiles(): void
    {
        $this->write([
            'Extra.php' => "<?php\nfunction extra(): int { return 1; }",
            'fixtures/A.php' => self::USE . <<<'PHP'
                assertType('int', extra());
                assertType('list<int>', ids());
                missing(); // error: UndefinedFunction
                PHP,
            'fixtures/B.php' => self::USE . <<<'PHP'
                assertType('string', 1);
                missing();
                ids(); // error: UndefinedFunction
                PHP,
            'fixtures/Exit.php' => "<?php\n",
            'fixtures/ParseError.php' => "<?php\nfunction ( {",
            'fixtures/nested/C.php' => "<?php\nmissing(); // error: UndefinedFunction",
            'fixtures/nested/D.php' => "<?php\nids();",
        ]);
        $others = [$this->path('Extra.php'), $this->path('support/functions.php')];

        foreach ([
            'one file' => [['fixtures/A.php'], ['fixtures/A.php'], 1],
            'a file and a directory' => [
                ['fixtures/A.php', 'fixtures/nested'],
                ['fixtures/A.php', 'fixtures/nested/C.php', 'fixtures/nested/D.php'],
                2,
            ],
            'support' => [['support'], [], 0],
        ] as $name => [$paths, $fixtures, $issues]) {
            $this->assertRun(0, '', $this->runTests(['--test', '--test-receipt=' . $name . '.json', ...$paths]));
            $receipt = $this->readReceipt($this->dir . '/' . $name . '.json');
            $this->assertSame(array_map($this->path(...), $paths), $receipt['selection']);
            $this->assertEqualsCanonicalizing(
                [...array_map($this->path(...), $fixtures), ...$others],
                $receipt['analyzed'],
            );
            $this->assertCount($issues, $receipt['issues']);
        }

        (new Filesystem())->remove($this->dir . '/fixtures/Exit.php');
        $process = $this->runTests(['--test', '--test-receipt=all.json']);
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertNull($this->readReceipt($this->dir . '/all.json')['selection']);
    }

    public function testASelectedFileThatFails(): void
    {
        $this->write([
            'fixtures/A.php' => self::USE . "assertType('int', 1);\nids(); // error: UndefinedFunction",
            'fixtures/B.php' => "<?php\n",
            'support/functions.php' => "<?php\nfunction ids(): void {}\nLibrary::nope();",
        ]);
        $support = "support/functions.php:3:1:error - UndefinedMethod: Method Library::nope does not exist\n";

        $this->assertRun(2, $support, $this->runTests(['--test', 'fixtures/B.php']));
        $this->assertRun(
            2,
            "fixtures/A.php:4:8:error - ErrorCommentMismatch: Line 4 has no (other) error: UndefinedFunction\n"
                . "fixtures/A.php:3:1:error - AssertTypeMismatch: Expected int, actual 1\n" . $support,
            $this->runTests(['--test', 'fixtures/A.php']),
        );
    }

    public function testASelectedFileThatUsesAnotherOne(): void
    {
        $this->write([
            'fixtures/Input.php' => <<<'PHP'
                <?php
                final class Input {
                    public static function name(): string { return is_string($_GET['a']) ? $_GET['a'] : ''; }
                }
                PHP,
            'fixtures/Page.php' => "<?php\necho Input::name();",
        ]);

        $process = $this->runTests(['--test', 'fixtures/Page.php']);
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('fixtures/Page.php:2:6:error - UndefinedClass', $this->getOutput($process));

        // Psalm finds the class with the autoloader, as code outside the fixtures
        $input = var_export($this->path('fixtures/Input.php'), true);
        $autoload = (string) file_get_contents($this->dir . '/vendor/autoload.php');
        $this->write([
            'vendor/autoload.php' => str_replace(
                'return $loader;',
                "\$loader->addClassMap(['Input' => $input]);\nreturn \$loader;",
                $autoload,
            ),
        ]);

        $this->assertRun(
            255,
            'fixtures/Input.php:1:1:error - UncheckedTest: A checked file uses this one, which Psalm did not analyze:'
                . " select it too\n",
            $this->runTests(['--test', 'fixtures/Page.php']),
        );

        $process = $this->runTests(['--taint-analysis', '--test', 'fixtures/Page.php', 'fixtures/Input.php']);
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('fixtures/Page.php:2:6:error - TaintedHtml', $this->getOutput($process));
    }

    public function testExpectationsInATrait(): void
    {
        $unchecked = 'UncheckedTest: Only a run of --test without paths checks what a trait expects';
        $this->write([
            'Extra.php' => <<<'PHP'
                <?php
                trait InExtra {
                    public function f(): int { return 1; } // error: UndefinedFunction
                }
                final class UnusedInExtra {} // error: UnusedClass
                PHP,
            'fixtures/Trait.php' => self::USE . <<<'PHP'
                trait T {
                    public function f(): void {
                        assertType('int', $this->p);
                        missing(); // error: UndefinedFunction
                    }
                }
                final class A { use T; public int $p = 1; }
                (new A())->f();
                assertType('1', 1);
                missing(); // error: UndefinedFunction
                PHP,
            'fixtures/Wrapped.php' => <<<'PHP'
                <?php
                final class B { use Wrapper; public float $p = 2.0; }
                (new B())->f();
                PHP,
            'fixtures/Alias.php' => <<<'PHP'
                <?php
                class_alias(T::class, 'TAlias');
                final class C { use TAlias; public string $p = ''; }
                (new C())->f();
                PHP,
            'fixtures/UsesExtra.php' => "<?php\nfinal class D { use InExtra; }\necho (new D())->f();",
            'fixtures/Mismatch.php' => self::USE . <<<'PHP'
                trait M { public function f(): void { assertType('string', 1); } }
                final class E { use M; }
                (new E())->f();
                PHP,
            'support/functions.php' => "<?php\ntrait Wrapper { use T; }",
        ]);
        $extra = "Extra.php:3:44:error - $unchecked\n"
            . "Extra.php:5:30:error - UncheckedTest: Only a run of --test without paths can check this error: UnusedClass\n";
        $run = fn(string ...$paths): Process => $this->runTests(['--test', ...array_values($paths)]);

        $process = $run();
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('Extra.php:3:44:error - ErrorCommentMismatch', $this->getOutput($process));
        $this->assertStringContainsString('fixtures/Trait.php:5:9:error - AssertTypeMismatch', $this->getOutput($process));

        $this->assertRun(255, $extra, $run('fixtures/UsesExtra.php'));
        $this->assertRun(
            255,
            $extra . "fixtures/Trait.php:6:20:error - $unchecked\nfixtures/Trait.php:5:9:error - $unchecked\n",
            $run('fixtures/Trait.php'),
        );
        $this->assertRun(
            255,
            $extra . "fixtures/Mismatch.php:3:39:error - AssertTypeMismatch: Expected string, actual 1\n",
            $run('fixtures/Mismatch.php'),
        );
    }

    public function testIssuesThatNeedAllFiles(): void
    {
        $this->write([
            'fixtures/Left.php' => <<<'PHP'
                <?php
                class Open {}
                /** @psalm-suppress UnusedClass */
                final class Unused {}
                /** @psalm-suppress UndefinedFunction */
                ids();
                PHP,
            'fixtures/Marked.php' => <<<'PHP'
                <?php
                final class Unused2 {} // error: UnusedClass
                /** @psalm-suppress UndefinedFunction */ // error: UnusedPsalmSuppress
                ids();
                function f(int $unused): void {} // error: UnusedParam
                f(1);
                PHP,
            'fixtures/User.php' => <<<'PHP'
                <?php
                (new WithParams())->f(1);
                PHP,
            'support/functions.php' => self::USE . <<<'PHP'
                /** @return list<int> */
                function ids(): array { return [1]; }
                final class UnusedInSupport {} // error: UnusedClass
                final class WithParams {
                    final public function f(int $a): void { $this->g(1); } // error: UnusedParam
                    private function g(int $a): void {} // error: UnusedParam
                }
                PHP,
        ]);
        $attributes = self::ATTRIBUTES . ' findUnusedPsalmSuppress="true"';
        $run = fn(string ...$paths): Process => $this->runTests(['--test', ...array_values($paths)], $attributes);

        $this->assertRun(
            2,
            <<<'TXT'
                fixtures/Left.php:2:7:error - ClassMustBeFinal: Class Open is never extended and is not part of the public API, and thus must be made final.
                fixtures/Left.php:2:7:error - UnusedClass: Class Open is never used
                fixtures/Left.php:5:21:error - UnusedPsalmSuppress: This suppression is never used

                TXT,
            $run(),
        );
        $this->assertRun(0, '', $run('fixtures/Left.php'));
        $this->assertRun(0, '', $run('fixtures/User.php'));
        $this->assertRun(
            255,
            <<<'TXT'
                fixtures/Marked.php:2:24:error - UncheckedTest: Only a run of --test without paths can check this error: UnusedClass
                fixtures/Marked.php:3:42:error - UncheckedTest: Only a run of --test without paths can check this error: UnusedPsalmSuppress

                TXT,
            $run('fixtures/Marked.php'),
        );
        $this->assertRun(
            255,
            <<<'TXT'
                support/functions.php:5:32:error - UncheckedTest: Only a run of --test without paths can check this error: UnusedClass
                support/functions.php:7:60:error - UncheckedTest: Only a run of --test without paths can check this error: UnusedParam

                TXT,
            $run('support'),
        );
    }

    public function testAnUnusedParamThatIsNotInSupport(): void
    {
        $this->write([
            'fixtures/A.php' => "<?php\n",
            'support/functions.php' => <<<'PHP'
                <?php
                function f(int $used): int { return $used; } // error: UnusedParam
                echo f(1);
                final class A {
                    public function f(): int { return $this->g(1); }
                    private function g(int $used): int { return $used; } // error: UnusedParam
                }
                echo (new A())->f();
                PHP,
        ]);

        $this->assertRun(
            2,
            <<<'TXT'
                support/functions.php:2:46:error - ErrorCommentMismatch: Line 2 has no (other) error: UnusedParam
                support/functions.php:6:58:error - ErrorCommentMismatch: Line 6 has no (other) error: UnusedParam

                TXT,
            $this->runTests(['--test', 'fixtures/A.php']),
        );
    }

    public function testLinkedFiles(): void
    {
        $this->write([
            'shared/A.php' => "<?php\necho shared();",
            'shared/B.php' => "<?php\nfunction shared(): int { return 1; }",
            'fixtures/C.php' => "<?php\nmissing();",
        ]);

        if (!@symlink('../shared/A.php', $this->dir . '/fixtures/A.php')
            || !@symlink('../shared/B.php', $this->dir . '/support/B.php')
        ) {
            self::markTestSkipped('Cannot create links');
        }

        $this->assertRun(0, '', $this->runTests(
            ['--test', 'fixtures/A.php'],
            fixtures: '<directory name="fixtures"/><directory name="support"/>',
        ));
    }

    public function testLinkedDirectoriesInASelection(): void
    {
        $failing = self::USE . "assertType('int', 1);";
        $this->write([
            'fixtures/A.php' => "<?php\n",
            'fixtures/nested/B.php' => "<?php\n",
            'shared/C.php' => $failing,
            'more/D.php' => $failing,
        ]);

        if (!@symlink($this->dir . '/shared', $this->dir . '/fixtures/linked')
            || !@symlink($this->dir . '/more', $this->dir . '/fixtures/nested/linked')
        ) {
            self::markTestSkipped('Links cannot be created here');
        }

        $run = fn(string $path, string $attribute = ''): Process => $this->runTests(
            ['--test', $path],
            fixtures: '<directory name="fixtures"' . $attribute . '/>',
        );
        $not_analyzed = "behind this link. Include it in <projectFiles>\n";

        $this->assertRun(0, '', $run('fixtures/A.php'));
        $this->assertRun(
            255,
            "fixtures/nested/linked:1:1:error - UncheckedTest: Psalm did not analyze more/D.php $not_analyzed",
            $run('fixtures/nested'),
        );
        $process = $run('fixtures/linked');
        $this->assertStringContainsString('C.php: it is not in <projectFiles>', $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());

        $resolve = ' resolveSymlinks="true"';
        $c = "shared/C.php:3:1:error - AssertTypeMismatch: Expected int, actual 1\n";
        $this->assertRun(0, '', $run('fixtures/A.php', $resolve));
        $this->assertRun(2, $c, $run('fixtures/linked', $resolve));
        $this->assertRun(2, $c, $run('fixtures/linked/C.php', $resolve));
        $this->assertRun(
            2,
            "more/D.php:3:1:error - AssertTypeMismatch: Expected int, actual 1\n",
            $run('fixtures/nested', $resolve),
        );

        symlink($this->dir . '/shared', $this->dir . '/support/linked');
        $this->assertRun(
            255,
            "support/linked:1:1:error - UncheckedTest: Psalm did not analyze shared/C.php $not_analyzed",
            $run('fixtures/A.php'),
        );
    }

    public function testAnIgnoredFileThatTheConfigNames(): void
    {
        $this->write(['fixtures/A.php' => "<?php\n", 'fixtures/Ignored.inc' => "<?php\nmissing();"]);
        $process = $this->runTests(
            ['--test', 'fixtures/Ignored.inc'],
            fixtures: '<directory name="fixtures"/><file name="fixtures/Ignored.inc"/>',
        );

        $this->assertStringContainsString('Ignored.inc: it is not in <projectFiles>', $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());
    }

    public function testADirectoryWithAFileOfAnotherExtension(): void
    {
        $this->write(['fixtures/A.php' => "<?php\n", 'fixtures/nested/B.phtml' => "<?php\nmissing();"]);
        $process = $this->runTests(
            ['--test', 'fixtures/nested'],
            fixtures: '<directory name="fixtures"/><file name="fixtures/nested/B.phtml"/>',
        );

        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('fixtures/nested/B.phtml:2:1:error - UndefinedFunction', $this->getOutput($process));
    }

    public function testAttributesOfADirectoryApplyToASelectedFile(): void
    {
        $code = "<?php\necho strlen(1);";
        $this->write(['fixtures/A.php' => $code, 'fixtures/strict/B.php' => $code]);
        $project_files = '<directory name="fixtures/strict" useStrictTypes="true"/><directory name="fixtures"/>';
        $run = fn(string ...$paths): Process => $this->runTests(
            ['--test', ...array_values($paths)],
            fixtures: $project_files,
        );
        $all = $run()->getOutput();
        $a = $run('fixtures/A.php')->getOutput();
        $b = $run('fixtures/strict/B.php')->getOutput();

        $this->assertStringContainsString('InvalidScalarArgument', $a);
        $this->assertStringContainsString('InvalidArgument', $b);
        $this->assertSame($all, $a . $b);
    }

    public function testNoFixtures(): void
    {
        $issues = "psalm.xml:1:1:error - UncheckedTest: There is no PHP file in fixtures/ next to the config\n";

        $this->assertRun(255, $issues, $this->runTests(['--test', '--test-receipt=receipt.json']));
        $this->assertStringContainsString('"calls":{}', (string) file_get_contents($this->dir . '/receipt.json'));
    }

    /**
     * @dataProvider provideRefusedArguments
     * @param list<string> $args
     */
    public function testRefusedArguments(array $args, string $error): void
    {
        $this->write(['fixtures/Ignored.inc' => "<?php\n", 'fixtures/empty/README.md' => '', 'fixtures2/A.php' => "<?php\n"]);

        $process = $this->runTests($args);

        $this->assertStringContainsString($error, $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function provideRefusedArguments(): iterable
    {
        yield 'a value' => [['--test=fixtures/A.php'], '--test takes no value'];
        yield 'an empty value' => [['--test='], '--test takes no value'];
        yield 'an option that takes it as its value' => [
            ['--show-info', '--test'],
            '--test was read as the value of --show-info',
        ];
        yield 'an option that takes the receipt as its value' => [
            ['--test', '--report', '--test-receipt=a.json'],
            '--test-receipt=a.json was read as the value of --report',
        ];
        yield 'an empty value as the path of the receipt' => [
            ['--test-receipt', '--test='],
            '--test= was read as the value of --test-receipt',
        ];
        yield 'a new config' => [['--test', '--init'], '--test cannot be combined with --init'];
        yield 'a receipt alone' => [['--test-receipt=a.json'], '--test-receipt needs --test'];
        yield 'an empty receipt path' => [['--test', '--test-receipt='], '--test-receipt takes one path'];
        yield 'no receipt path' => [['--test', '--test-receipt'], '--test-receipt takes one path'];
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
        yield 'files first' => [[__FILE__, '--test'], '--test must come before the file paths'];
        yield 'files before a value' => [[__FILE__, '--test=1'], '--test=1 must come before the file paths'];
        yield 'files before a receipt' => [
            [__FILE__, '--test-receipt=a.json'],
            '--test-receipt=a.json must come before the file paths',
        ];
        yield 'files before another option' => [
            ['--test', 'support/functions.php', '-c', 'other.xml'],
            '-c must come before the file paths',
        ];
        yield 'a run that only clears the cache' => [['--test', '--clear-cache'], '--test cannot be combined'];
    }

    public function testNoConfigIsCreated(): void
    {
        $process = $this->runPsalmIn(['--test', '--init', 'fixtures', '1']);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->dir . '/psalm.xml');
    }

    public function testTheVersionTakesPrecedence(): void
    {
        foreach ([['--test', '-v'], ['--test=', '-v'], ['--test', '--init', '-v']] as $args) {
            $this->assertRun(0, 'Psalm ' . VersionUtils::getPsalmVersion() . PHP_EOL, $this->runPsalmIn($args));
        }
    }

    /**
     * @dataProvider provideRefusedSetups
     * @param array<string, string> $files
     */
    public function testRefusedSetups(array $files, string $error): void
    {
        $this->write($files);
        if (isset($files['composer.json'])) {
            (new Filesystem())->remove($this->dir . '/vendor');
        }

        $process = $this->runPsalmIn(['--test']);

        $this->assertStringContainsString($error, $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function provideRefusedSetups(): iterable
    {
        yield 'a malformed config' => [['psalm.xml' => '<psalm'], 'psalm.xml'];
        yield 'no config' => [[], 'Config not found'];
        yield 'no Composer installation' => [['composer.json' => '{"name": "a/b"}'], 'Could not find any composer autoloaders'];
    }

    /**
     * @param array<string, string> $files
     */
    private function write(array $files): void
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
    private function runTests(
        array $args,
        string $attributes = self::ATTRIBUTES,
        array $env = [],
        string $issue_handlers = '',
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
                <issueHandlers><UndefinedGlobalVariable errorLevel="info"/>$issue_handlers</issueHandlers>
            </psalm>
            XML]);

        return $this->runPsalmIn($args, $env);
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     */
    private function runPsalmIn(array $args, array $env = []): Process
    {
        $process = new Process(
            [PHP_BINARY, $this->psalm, '--output-format=text', '--no-progress', ...$args],
            $this->dir,
            $env + self::agentEnvVarsToUnset(),
        );
        $process->run();

        return $process;
    }

    private function path(string $path): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . strtr($path, '/', DIRECTORY_SEPARATOR);
    }

    /**
     * @return Receipt
     */
    private function readReceipt(string $path): array
    {
        /** @var Receipt */
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * With paths relative to the project, and separated by a slash on Windows too
     */
    private function getOutput(Process $process): string
    {
        return str_replace(
            [$this->dir . DIRECTORY_SEPARATOR, 'fixtures\\', 'support\\', 'shared\\', 'more\\', 'linked\\', 'nested\\'],
            ['', 'fixtures/', 'support/', 'shared/', 'more/', 'linked/', 'nested/'],
            $process->getOutput(),
        );
    }

    private function assertRun(int $exit_code, string $issues, Process $process): void
    {
        $this->assertSame($issues, $this->getOutput($process), $process->getErrorOutput());
        $this->assertSame($exit_code, $process->getExitCode(), $process->getErrorOutput());
    }
}
