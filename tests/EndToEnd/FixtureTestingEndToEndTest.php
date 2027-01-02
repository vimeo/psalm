<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\VersionUtils;
use Symfony\Component\Process\Process;

use function array_slice;
use function array_values;
use function file_get_contents;
use function glob;
use function realpath;
use function str_repeat;
use function strpos;
use function strtr;
use function trim;

use const DIRECTORY_SEPARATOR;

/**
 * What `psalm --test` expects of the fixtures, and what the receipt names
 */
final class FixtureTestingEndToEndTest extends FixtureTestingEndToEndTestCase
{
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
                function documented($value): void {} // error: UnusedParam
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
            ERROR fixtures/Markers.php:9:1 UndefinedDocblockClass: Docblock-defined class, interface or enum named Missing does not exist (the return type of Library::get(), declared in vendor/library.php:3:17)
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
}
