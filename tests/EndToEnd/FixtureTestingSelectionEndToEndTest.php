<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_map;
use function array_values;
use function chmod;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function is_readable;
use function sort;
use function str_replace;
use function strtr;
use function symlink;
use function var_export;

use const DIRECTORY_SEPARATOR;

/**
 * The files `psalm --test` analyzes: a selection of them, and links
 */
final class FixtureTestingSelectionEndToEndTest extends FixtureTestingEndToEndTestCase
{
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
     * @psalm-capabilities read-props
     */
    private function path(string $path): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . strtr($path, '/', DIRECTORY_SEPARATOR);
    }
}
