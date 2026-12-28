<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\VersionUtils;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function chmod;
use function dirname;
use function explode;
use function extension_loaded;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function glob;
use function is_readable;
use function json_decode;
use function mkdir;
use function realpath;
use function sort;
use function str_repeat;
use function str_replace;
use function strpos;
use function strtr;
use function symlink;
use function trim;
use function var_export;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_EOL;

/** @psalm-type Receipt = array{plugins: list<string>, plugin_files: array<string, string>, file_plugins: array<string, string>, analyzed: list<string>, calls: array<string, array<int, mixed>>, issues: list<mixed>, failed_policy: ?string, selection: ?list<string>, ...} */
final class FixtureTestingEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private const ATTRIBUTES = 'errorLevel="1" runTaintAnalysis="true"';

    private const USE = "<?php\nuse function Psalm\\Testing\\assertType;\n";

    private string $dir;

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
                echo (string) $_GET['a']; // error: TaintedHtml, TaintedTextWithQuotes, PossiblyInvalidCast
                final class Unused {} // error: UnusedClass
                Library::get(); // error: UndefinedDocblockClass
                Library::get(); // error: UndefinedDocblockClass
                // error: UndefinedDocblockClass "NotThere"
                /**
                 * @param NotThere $value
                 */
                function documented($value): void {}
                PHP,
        ]);

        $this->assertRun(0, '', $this->runTests(['--test']));
        $this->assertNotSame([], glob($this->dir . '/cache/*/file_cache'));
        $this->assertSame([], glob($this->dir . '/cache/*/file_reference'), 'Servers reuse the issues in this cache');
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
                Library::get(); // error: UndefinedDocblockClass
                Library::get();
                ids(); // errors: UndefinedMethod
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
            ERROR Extra.php:2:8 ErrorCommentMismatch: Line 2 has no (other) error: UndefinedMethod
            ERROR fixtures/Loop.php:5:5 AssertTypeMismatch: Expected null, actual int|null
            ERROR fixtures/Markers.php:3:1 UndefinedMethod: Method Library::nope does not exist
            ERROR fixtures/Markers.php:9:1 UndefinedDocblockClass: Docblock-defined class, interface or enum named Missing does not exist
            ERROR fixtures/Markers.php:2:8 ErrorCommentMismatch: Line 2 has no (other) error: UndefinedMethod
            ERROR fixtures/Markers.php:3:18 ErrorCommentMismatch: Expected `error: IssueType "text"`, or a list of such items, on or before a line of code
            ERROR fixtures/Markers.php:4:18 ErrorCommentMismatch: Line 4 has no (other) error: UndefinedMethod
            ERROR fixtures/Markers.php:6:18 ErrorCommentMismatch: Line 6 has no (other) error: UndefinedMethod
            ERROR fixtures/Markers.php:7:14 ErrorCommentMismatch: Line 7 has no (other) error: UndefinedGlobalVariable
            ERROR fixtures/Markers.php:10:8 ErrorCommentMismatch: Expected `error: IssueType "text"`, or a list of such items, on or before a line of code
            ERROR fixtures/Trait.php:3:39 AssertTypeMismatch: Analyzed with different types, float and int
            ERROR fixtures/Types.php:7:12 InvalidArgument: Argument 1 of psalm\\testing\\asserttype expects string, but list<int> provided
            ERROR fixtures/Types.php:9:23 ErrorCommentMismatch: Line 9 has no (other) error: AssertTypeMismatch
            ERROR fixtures/Types.php:3:21 AssertTypeMismatch: Expected 1, actual 2
            ERROR fixtures/Types.php:6:1 AssertTypeMismatch: "?" is not a type (Unexpected token ?), actual SplQueue<1>
            ERROR fixtures/Types.php:7:1 AssertTypeMismatch: assertType() takes a literal type string and a value Psalm infers a type for
            ERROR fixtures/Types.php:8:1 AssertTypeMismatch: assertType() takes a literal type string and a value Psalm infers a type for
            ERROR fixtures/Types.php:9:1 AssertTypeMismatch: Expected int, actual 1
            ERROR fixtures/Types.php:10:1 AssertTypeMismatch: Expected '{$long}b', actual '{$long}...'
            ERROR fixtures/Types.php:15:34 AssertTypeMismatch: Expected mixed, actual T:fn-generic as mixed
            ERROR support/functions.php:4:1 UndefinedMethod: Method Library::nope does not exist

            TXT;
        $cold = $this->dir . '/cold.json';
        $warm = $this->dir . '/warm.json';

        $this->assertRun(2, $issues, $this->runTests(['--threads=1', '--test', '--test-receipt=' . $cold]));
        // a SARIF report makes an ordinary taint analysis in GitHub Actions successful
        $this->assertRun(2, $issues, $this->runTests(
            ['--threads=4', '--test', '--test-receipt=warm.json', '--report=report.sarif'],
            env: ['GITHUB_WORKFLOW' => 'test'],
        ));
        $this->assertFileEquals($cold, $warm);

        $receipt = $this->readReceipt($cold);
        $this->assertSame(
            ['version' => 1, 'psalm' => VersionUtils::getPsalmVersion(), 'exit_code' => 2, 'plugins' => ['SuitePlugin']],
            array_slice($receipt, 0, 4),
        );
        $this->assertNull($receipt['failed_policy']);
        $this->assertCount(6, $receipt['analyzed']);
        $this->assertCount(8, $receipt['issues']);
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
        $support = "ERROR support/functions.php:3:1 UndefinedMethod: Method Library::nope does not exist\n";

        $this->assertRun(2, $support, $this->runTests(['--test', 'fixtures/B.php']));
        $this->assertRun(
            2,
            "ERROR fixtures/A.php:4:8 ErrorCommentMismatch: Line 4 has no (other) error: UndefinedFunction\n"
                . "ERROR fixtures/A.php:3:1 AssertTypeMismatch: Expected int, actual 1\n" . $support,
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
        $this->assertStringContainsString('fixtures/Page.php:2:6 UndefinedClass', $process->getOutput());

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
            'ERROR fixtures/Input.php:1:1 UncheckedTest: A checked file uses this one, which Psalm did not analyze:'
                . " select it too\n",
            $this->runTests(['--test', 'fixtures/Page.php']),
        );

        $process = $this->runTests(['--test', 'fixtures/Page.php', 'fixtures/Input.php']);
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('fixtures/Page.php:2:1 TaintedHtml', $process->getOutput());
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
        $extra = "ERROR Extra.php:3:44 $unchecked\n"
            . "ERROR Extra.php:5:30 UncheckedTest: Only a run of --test without paths can check this error: UnusedClass\n";
        $run = fn(string ...$paths): Process => $this->runTests(['--test', ...array_values($paths)]);

        $process = $run();
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('Extra.php:3:44 ErrorCommentMismatch', $process->getOutput());
        $this->assertStringContainsString('fixtures/Trait.php:5:9 AssertTypeMismatch', $process->getOutput());

        $this->assertRun(255, $extra, $run('fixtures/UsesExtra.php'));
        $this->assertRun(
            255,
            $extra . "ERROR fixtures/Trait.php:6:20 $unchecked\nERROR fixtures/Trait.php:5:9 $unchecked\n",
            $run('fixtures/Trait.php'),
        );
        $this->assertRun(
            255,
            $extra . "ERROR fixtures/Mismatch.php:3:39 AssertTypeMismatch: Expected string, actual 1\n",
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
                ERROR fixtures/Left.php:2:7 ClassMustBeFinal: Class Open is never extended and is not part of the public API, and thus must be made final.
                ERROR fixtures/Left.php:2:7 UnusedClass: Class Open is never used
                ERROR fixtures/Left.php:5:21 UnusedPsalmSuppress: This suppression is never used

                TXT,
            $run(),
        );
        $this->assertRun(0, '', $run('fixtures/Left.php'));
        $this->assertRun(0, '', $run('fixtures/User.php'));
        $this->assertRun(
            255,
            <<<'TXT'
                ERROR fixtures/Marked.php:2:24 UncheckedTest: Only a run of --test without paths can check this error: UnusedClass
                ERROR fixtures/Marked.php:3:42 UncheckedTest: Only a run of --test without paths can check this error: UnusedPsalmSuppress

                TXT,
            $run('fixtures/Marked.php'),
        );
        $this->assertRun(
            255,
            <<<'TXT'
                ERROR support/functions.php:5:32 UncheckedTest: Only a run of --test without paths can check this error: UnusedClass
                ERROR support/functions.php:7:60 UncheckedTest: Only a run of --test without paths can check this error: UnusedParam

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
                ERROR support/functions.php:2:46 ErrorCommentMismatch: Line 2 has no (other) error: UnusedParam
                ERROR support/functions.php:6:58 ErrorCommentMismatch: Line 6 has no (other) error: UnusedParam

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

        if (!@symlink('../shared', $this->dir . '/fixtures/linked')
            || !@symlink('../../more', $this->dir . '/fixtures/nested/linked')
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
            "ERROR fixtures/nested/linked:1:1 UncheckedTest: Psalm did not analyze more/D.php $not_analyzed",
            $run('fixtures/nested'),
        );
        $process = $run('fixtures/linked');
        $this->assertStringContainsString('C.php: it is not in <projectFiles>', $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());

        $resolve = ' resolveSymlinks="true"';
        $c = "ERROR shared/C.php:3:1 AssertTypeMismatch: Expected int, actual 1\n";
        $this->assertRun(0, '', $run('fixtures/A.php', $resolve));
        $this->assertRun(2, $c, $run('fixtures/linked', $resolve));
        $this->assertRun(2, $c, $run('fixtures/linked/C.php', $resolve));
        $this->assertRun(
            2,
            "ERROR more/D.php:3:1 AssertTypeMismatch: Expected int, actual 1\n",
            $run('fixtures/nested', $resolve),
        );

        symlink('../shared', $this->dir . '/support/linked');
        $this->assertRun(
            255,
            "ERROR support/linked:1:1 UncheckedTest: Psalm did not analyze shared/C.php $not_analyzed",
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
        $this->assertStringContainsString('fixtures/nested/B.phtml:2:1 UndefinedFunction', $process->getOutput());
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

    public function testASelectionUsesTheScanCacheOfOtherRuns(): void
    {
        $this->write([
            'fixtures/A.php' => "<?php\nfinal class A {}\necho A::class;",
            'fixtures/B.php' => "<?php\nfinal class B {}\necho B::class;",
            'support/functions.php' => "<?php\nfinal class S {}\necho S::class;",
        ]);
        $log = $this->dir . '/scan.log';
        $scanned = function (string ...$paths) use ($log): array {
            file_put_contents($log, '');
            $this->assertRun(0, '', $this->runTests(['--test', ...array_values($paths)], env: ['SCAN_LOG' => $log]));
            $files = array_filter(explode("\n", (string) file_get_contents($log)));
            sort($files);

            return $files;
        };

        $this->assertSame(['A.php', 'functions.php'], $scanned('fixtures/A.php'));
        $this->assertSame(['B.php'], $scanned('fixtures/B.php'));
        $this->assertSame([], $scanned('fixtures/A.php'));
        $this->assertSame([], $scanned());
        $this->assertSame([], $scanned('fixtures'));
    }

    public function testTheReceiptNamesTheFilesOfThePlugins(): void
    {
        $library = (string) file_get_contents($this->dir . '/vendor/library.php');
        $autoload = (string) file_get_contents($this->dir . '/vendor/autoload.php');
        $this->write([
            'fixtures/A.php' => "<?php\n",
            'other/autoload.php' => $autoload,
            'other/library.php' => $library,
            'plugins/FilePlugin.php' => "<?php\nfinal class FilePlugin {}",
            'SuitePlugin' => "<?php\nfinal class OptionPlugin {}",
        ]);

        // another Composer installation has a class of the same name, and a plugin file has that name too
        foreach (['vendor', 'other'] as $vendor_dir) {
            $receipt = $this->dir . '/' . $vendor_dir . '.json';
            $this->assertRun(0, '', $this->runTests(
                ['--test', '--test-receipt=' . $receipt, '--plugin=SuitePlugin'],
                env: ['COMPOSER_VENDOR_DIR' => $vendor_dir],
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
     * @param array<string, string> $files
     */
    #[DataProvider('providePluginFilesThatMove')]
    public function testTheReceiptNamesThePluginFileThatPhpLoaded(array $files, string $loaded): void
    {
        $this->write(['fixtures/A.php' => "<?php\n", 'OptionPlugin.php' => "<?php\nfinal class OptionPlugin {}", ...$files]);

        // the cache directory is a relative path too
        $this->assertRun(0, '', $this->runTests(
            ['--no-cache', '--test', '--test-receipt=' . $this->dir . '/receipt.json', '--plugin=OptionPlugin.php'],
            plugins: isset($files['FilePlugin.php']) ? '<plugin filename="FilePlugin.php"/>' : '',
        ));
        $this->assertSame(
            (string) realpath($this->dir . '/' . $loaded),
            $this->readReceipt($this->dir . '/receipt.json')['file_plugins']['OptionPlugin.php'] ?? null,
        );
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     * @psalm-pure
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

    public function testAMismatchAloneFailsTheRun(): void
    {
        $this->write([
            'fixtures/A.php' => self::USE . "function provided(): int { return 1; }\nassertType('int', provided());",
        ]);
        $issues = "ERROR fixtures/A.php:4:1 AssertTypeMismatch: Expected int, actual 42\n";

        $this->assertRun(2, $issues, $this->runTests(['--test']));
        $this->assertRun(255, $issues, $this->runTests(['--test', '--test-receipt=a.json', '--report=a.json']));
        $this->assertStringContainsString('"AssertTypeMismatch"', (string) file_get_contents($this->dir . '/a.json'));
    }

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
     * @param array<string, string> $files
     * @param array<string, string> $links the target of each link
     */
    #[DataProvider('provideLinks')]
    public function testLinks(string $directory, array $files, array $links, int $exit_code, string $issues): void
    {
        $this->write($files);

        foreach ($links as $path => $target) {
            if (!@symlink($target, $this->dir . '/' . $path)) {
                $this->markTestSkipped('Links cannot be created here');
            }
        }

        $this->assertRun($exit_code, $issues, $this->runTests(['--test'], fixtures: $directory));
    }

    #[RequiresOperatingSystem('^(?!WIN)')]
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
                'ERROR fixtures/linked:1:1 UncheckedTest: '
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
            "ERROR shared/B.php:3:1 AssertTypeMismatch: Expected int, actual 1\n",
        ];
        yield 'to a directory the config includes' => [
            '<directory name="fixtures" resolveSymlinks="true"/>',
            ['fixtures/A.php' => "<?php\n", 'shared/B.php' => $failing],
            ['fixtures/linked' => '../shared', 'fixtures/again' => '../shared'],
            2,
            "ERROR shared/B.php:3:1 AssertTypeMismatch: Expected int, actual 1\n",
        ];
        yield 'to a directory the config does not include' => [
            '<directory name="fixtures"/>',
            ['shared/B.php' => $failing, 'shared/C.php' => $failing],
            ['fixtures/linked' => '../shared', 'fixtures/linked2' => '../shared', 'support/linked' => '../shared'],
            255,
            <<<'TXT'
                ERROR fixtures/linked:1:1 UncheckedTest: Psalm did not analyze shared/B.php behind this link. Include it in <projectFiles>
                ERROR support/linked:1:1 UncheckedTest: Psalm did not analyze shared/B.php behind this link. Include it in <projectFiles>

                TXT,
        ];
        yield 'to a directory behind another link' => [
            '<directory name="fixtures" resolveSymlinks="true"/>',
            ['shared/B.php' => "<?php\n", 'more/C.php' => $failing],
            ['fixtures/linked' => '../shared', 'shared/more' => '../more'],
            255,
            'ERROR fixtures/linked/more:1:1 UncheckedTest: '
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
                'fixtures/loop' => '.',
                'fixtures/nested/parent' => '..',
                'fixtures/linked' => '../shared',
                'shared/back' => '../fixtures',
                'shared/loop' => '.',
            ],
            2,
            <<<'TXT'
                ERROR fixtures/nested/B.php:3:1 AssertTypeMismatch: Expected int, actual 1
                ERROR shared/C.php:3:1 AssertTypeMismatch: Expected int, actual 1

                TXT,
        ];
        yield 'to nothing' => [
            '<directory name="fixtures"/>',
            [],
            ['fixtures/B.php' => '../missing/B.php', 'fixtures/linked' => '../missing'],
            255,
            <<<'TXT'
                ERROR fixtures/B.php:1:1 UncheckedTest: The target of this link does not exist
                ERROR fixtures/linked:1:1 UncheckedTest: The target of this link does not exist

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

    public function testAStubInANewerPhpVersion(): void
    {
        $this->write([
            'fixtures/A.php' => "<?php\necho Suit::class;",
            'support/functions.php' => "<?php\nenum Suit { case Hearts; }",
        ]);

        $this->assertRun(
            2,
            'ERROR support/functions.php:2:13 PossiblyUnusedEnumCase: '
                . "Cannot find any references to enum case Suit::Hearts\n",
            $this->runTests(
                ['--test', '--php-version=7.4'],
                config: '<stubs><file name="support/functions.php" preloadClasses="true"/></stubs>',
            ),
        );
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

    public function testRelativeExpectedTypeMismatchShowsResolvedType(): void
    {
        $this->write([
            'fixtures/Relative.php' => <<<'PHP'
                <?php

                namespace Shop {
                    final class Cart {}
                }

                namespace App {
                    use function Psalm\Testing\assertType;

                    assertType('Shop\Cart', new \Shop\Cart());
                    assertType('\Shop\Cart', new \Shop\Cart());

                    function nullable(?\Shop\Cart $cart): void
                    {
                        assertType('?Shop\Cart', $cart);
                    }
                }
                PHP,
        ]);

        $this->assertRun(
            2,
            "ERROR fixtures/Relative.php:10:5 AssertTypeMismatch: Expected App\\Shop\\Cart, actual Shop\\Cart\n"
                . "ERROR fixtures/Relative.php:15:9 AssertTypeMismatch: Expected App\\Shop\\Cart|null, actual Shop\\Cart|null\n",
            $this->runTests(['--threads=1', '--test']),
        );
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
    private function runPsalm(array $args, array $env = []): Process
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
     * @psalm-capabilities read-props
     */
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

    private function assertRun(int $exit_code, string $issues, Process $process): void
    {
        $output = str_replace(
            ['fixtures\\', 'support\\', 'shared\\', 'more\\', 'linked\\', 'nested\\'],
            ['fixtures/', 'support/', 'shared/', 'more/', 'linked/', 'nested/'],
            $process->getOutput(),
        );

        $this->assertSame($issues, $output, $process->getErrorOutput());
        $this->assertSame($exit_code, $process->getExitCode(), $process->getErrorOutput());
    }
}
