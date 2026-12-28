<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Codebase\UnshippedCode;

use function array_filter;
use function array_values;

final class UnshippedCodeTest extends TestCase
{
    private const FILES = [
        'bench.php',
        'docs/x/D.php',
        'lib/Fixtures/deep/F.php',
        'lib/Keep.php',
        'lib/src/X.php',
        'src/A.php',
        'src/tests/S.php',
        'tests/a/T.php',
    ];

    /**
     * The expected files are those that git archive keeps with each .gitattributes.
     *
     * @param list<string> $shipped
     */
    #[DataProvider('providerGitattributes')]
    public function testExportIgnore(string $gitattributes, array $shipped): void
    {
        $code = UnshippedCode::fromContents('/root', [], $gitattributes);

        $this->assertSame(
            $shipped,
            array_values(array_filter(
                self::FILES,
                static fn(string $file): bool => !$code->contains('Foo', '/root/' . $file),
            )),
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerGitattributes(): iterable
    {
        yield 'anchored directory' => [
            "/tests/ export-ignore\n",
            ['bench.php', 'docs/x/D.php', 'lib/Fixtures/deep/F.php', 'lib/Keep.php', 'lib/src/X.php', 'src/A.php',
                'src/tests/S.php'],
        ];
        yield 'directory at any depth' => [
            "src/ export-ignore\n",
            ['bench.php', 'docs/x/D.php', 'lib/Fixtures/deep/F.php', 'lib/Keep.php', 'tests/a/T.php'],
        ];
        yield 'name at any depth' => [
            "src export-ignore\n",
            ['bench.php', 'docs/x/D.php', 'lib/Fixtures/deep/F.php', 'lib/Keep.php', 'tests/a/T.php'],
        ];
        yield 'everything inside, but one file' => [
            "/lib/** export-ignore\n/lib/Keep.php -export-ignore\n",
            ['bench.php', 'docs/x/D.php', 'lib/Keep.php', 'src/A.php', 'src/tests/S.php', 'tests/a/T.php'],
        ];
        yield 'a file in an ignored directory' => [
            "/docs export-ignore\n/docs/x/D.php -export-ignore\n",
            ['bench.php', 'lib/Fixtures/deep/F.php', 'lib/Keep.php', 'lib/src/X.php', 'src/A.php', 'src/tests/S.php',
                'tests/a/T.php'],
        ];
        yield 'directory pattern on a file' => [
            "bench.php/ export-ignore\n",
            self::FILES,
        ];
        yield 'value' => [
            "bench.php export-ignore=yes\n",
            self::FILES,
        ];
        yield 'unspecified' => [
            "bench.php export-ignore\nbench.php !export-ignore\n",
            self::FILES,
        ];
        yield 'extension' => [
            "*.php export-ignore\n",
            [],
        ];
        yield 'wildcard directory' => [
            "lib/*/deep export-ignore\n",
            ['bench.php', 'docs/x/D.php', 'lib/Keep.php', 'lib/src/X.php', 'src/A.php', 'src/tests/S.php',
                'tests/a/T.php'],
        ];
        yield 'any directories' => [
            "**/Fixtures export-ignore\n",
            ['bench.php', 'docs/x/D.php', 'lib/Keep.php', 'lib/src/X.php', 'src/A.php', 'src/tests/S.php',
                'tests/a/T.php'],
        ];
        yield 'character class' => [
            "b[a-e]nch.php export-ignore\n# comment export-ignore\n[attr]macro export-ignore\n",
            ['docs/x/D.php', 'lib/Fixtures/deep/F.php', 'lib/Keep.php', 'lib/src/X.php', 'src/A.php',
                'src/tests/S.php', 'tests/a/T.php'],
        ];
    }

    /**
     * The expected results are those of git check-attr.
     */
    #[DataProvider('providerCharacterClasses')]
    public function testCharacterClass(string $pattern, string $file, bool $export_ignored): void
    {
        $code = UnshippedCode::fromContents('/root', [], $pattern . " export-ignore\n");

        $this->assertSame($export_ignored, $code->contains('Foo', '/root/' . $file));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     * @psalm-pure
     */
    public static function providerCharacterClasses(): iterable
    {
        yield 'named class' => ['/docs/My[[:space:]]File.md', 'docs/My File.md', true];
        yield 'named class, other character' => ['/docs/My[[:space:]]File.md', 'docs/My-File.md', false];
        yield 'several named classes' => ['a[[:upper:][:digit:]]b', 'a1b', true];
        yield 'named class and characters' => ['a[_[:digit:]-]b', 'a-b', true];
        yield 'negated named class' => ['a[![:digit:]]b', 'a1b', false];
        yield 'unknown named class' => ['a[[:word:]]b', 'aab', false];
        yield 'unclosed named class' => ['a[[:digit]b', 'atb', true];
        yield 'hyphen after a named class' => ['a[[:digit:]-z]b', 'a-b', true];
        yield 'reversed range' => ['a[z-a]b', 'abb', false];
        yield 'first character of a reversed range' => ['a[z-a]b', 'azb', true];
        yield 'reversed range and a character' => ['a[z-ac]b', 'acb', true];
        yield 'negated reversed range' => ['a[!z-a]b', 'abb', true];
        yield 'escaped closing bracket' => ['a[x\]y]b', 'a]b', true];
        yield 'escaped letter' => ['a[\d]b', 'a1b', false];
        yield 'range to an escaped character' => ['a[+-\-]b', 'a,b', true];
        yield 'leading closing bracket' => ['a[]x]b', 'a]b', true];
        yield 'negated leading closing bracket' => ['a[!]x]b', 'a]b', false];
        yield 'negated with a caret' => ['a[^x]b', 'axb', false];
        yield 'delimiter of the regex' => ['a[#]b', 'a#b', true];
        yield 'negated class on a slash' => ['/a[!x]b', 'a/b', false];
        yield 'range around a slash' => ['/a[+-9]b', 'a/b', false];
        yield 'class at the start' => ['[Tt]ests', 'tests/T.php', true];
        yield 'unclosed class' => ['a[b', 'a[b', false];
        yield 'class closed by an escaped bracket' => ['a[b\]', 'ab', false];
    }

    public function testAutoloadDev(): void
    {
        $code = UnshippedCode::fromContents(
            '/root',
            [
                'autoload' => ['psr-4' => ['Lib\\' => 'src/']],
                'autoload-dev' => [
                    'psr-4' => ['Lib\\Tests\\' => ['tests/', './benchmarks'], 'Fallback\\' => ''],
                    'psr-0' => ['Legacy_' => 'legacy-tests/'],
                    'classmap' => ['fixtures/', 'Stub.php'],
                    'files' => ['tests/functions.php'],
                ],
            ],
            '',
        );

        $this->assertTrue($code->contains('Lib\\Tests\\FooTest', '/root/tests/FooTest.php'));
        $this->assertTrue($code->contains('lib\\tests\\Bench', '/root/benchmarks/Bench.php'));
        $this->assertTrue($code->contains('Fallback\\Foo', '/root/src/Foo.php'));
        $this->assertTrue($code->contains('Legacy_FooTest', '/root/legacy-tests/Legacy/FooTest.php'));
        $this->assertTrue($code->contains('Anything', '/root/fixtures/deep/Fixture.php'));
        $this->assertTrue($code->contains('Anything', '/root/Stub.php'));
        $this->assertTrue($code->contains('Anything', '/root/tests/functions.php'));
        $this->assertTrue($code->contains('Lib\\Tests\\FooTest', '\\root\\tests\\FooTest.php'));

        $this->assertFalse($code->contains('Lib\\Foo', '/root/src/Foo.php'));
        // composer only loads the classes of the namespace from the directory
        $this->assertFalse($code->contains('Lib\\Foo', '/root/tests/Foo.php'));
        $this->assertFalse($code->contains('Lib\\Tests\\FooTest', '/root/tests-other/FooTest.php'));
        $this->assertFalse($code->contains('Anything', '/root/Stub.php.dist'));
        $this->assertFalse($code->contains('Lib\\Tests\\FooTest', '/elsewhere/tests/FooTest.php'));
    }

    public function testAutoloadDevOverlappingAutoload(): void
    {
        $code = UnshippedCode::fromContents(
            '/root',
            [
                'autoload' => [
                    'psr-4' => ['App\\' => '.', 'Lib\\' => 'lib/'],
                    'classmap' => ['legacy/'],
                ],
                'autoload-dev' => [
                    'psr-4' => [
                        'App\\' => './',
                        'Lib\\' => ['lib/', 'lib-tests/'],
                        'Lib\\Tests\\' => 'lib/tests/',
                        'Other\\' => 'lib/',
                        'Legacy\\' => 'legacy/',
                    ],
                    'classmap' => ['lib/stubs/'],
                ],
            ],
            '',
        );

        // autoload loads the classes from the same directories too
        $this->assertFalse($code->contains('App\\Foo', '/root/src/Foo.php'));
        $this->assertFalse($code->contains('App\\Foo', '/root/Foo.php'));
        $this->assertFalse($code->contains('Lib\\Foo', '/root/lib/Foo.php'));
        $this->assertFalse($code->contains('Lib\\Tests\\FooTest', '/root/lib/tests/FooTest.php'));
        $this->assertFalse($code->contains('Lib\\Stub', '/root/lib/stubs/Stub.php'));
        $this->assertFalse($code->contains('Legacy\\Foo', '/root/legacy/Foo.php'));

        // but not what only autoload-dev loads
        $this->assertTrue($code->contains('Lib\\FooTest', '/root/lib-tests/FooTest.php'));
        $this->assertTrue($code->contains('Other\\Foo', '/root/lib/Foo.php'));
        $this->assertTrue($code->contains('Anything', '/root/lib/stubs/Stub.php'));
    }
}
