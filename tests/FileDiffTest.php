<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser;
use Psalm\Internal\Diff\FileDiffer;
use Psalm\Internal\Diff\FileStatementsDiffer;
use Psalm\Internal\PhpVisitor\CloningVisitor;
use Psalm\Internal\Provider\StatementsProvider;

use function array_map;
use function count;
use function get_class;
use function str_repeat;
use function strpos;
use function substr;
use function var_export;

final class FileDiffTest extends TestCase
{
    /**
     * @param string[] $same_methods
     */
    #[DataProvider('getChanges')]
    public function testCode(
        string $a,
        string $b,
        array $same_methods,
        array $same_signatures,
        array $changed_methods,
        array $diff_map_offsets,
        array $deletion_ranges,
    ): void {
        if (strpos($this->getTestName(), 'SKIPPED-') !== false) {
            $this->markTestSkipped();
        }

        $a_stmts = StatementsProvider::parseStatements($a, 7_04_00);
        $b_stmts = StatementsProvider::parseStatements($b, 7_04_00);

        $diff = FileStatementsDiffer::diff($a_stmts, $b_stmts, $a, $b);

        $this->assertSame(
            $same_methods,
            $diff[0],
        );

        $this->assertSame(
            $same_signatures,
            $diff[1],
        );

        $this->assertSame(
            $changed_methods,
            $diff[2],
        );

        $this->assertCount(count($diff_map_offsets), $diff[3]);

        $found_offsets = array_map(
            /**
             * @param array{0: int, 1: int, 2: int, 3: int} $arr
             * @return array{0: int, 1: int}
             */
            static fn(array $arr): array => [$arr[2], $arr[3]],
            $diff[3],
        );

        $this->assertSame($diff_map_offsets, $found_offsets);

        $this->assertSame($deletion_ranges, $diff[4]);
    }

    public function testAddingAnAttributeChangesTheSignatureOfAFunction(): void
    {
        $a = '<?php
                namespace Foo;

                function foo() : int {
                    return 1;
                }';
        $b = '<?php
                namespace Foo;

                #[\Deprecated]
                function foo() : int {
                    return 1;
                }';

        $diff = FileStatementsDiffer::diff(
            StatementsProvider::parseStatements($a, 8_00_00),
            StatementsProvider::parseStatements($b, 8_00_00),
            $a,
            $b,
        );

        $this->assertSame([[], [], ['foo\foo', 'foo\foo'], [], [[54, 123]]], $diff);
    }

    public function testAddingAnAttributeChangesTheSignatureOfAProperty(): void
    {
        $a = '<?php class A { public int $p = 1; }';
        $b = '<?php class A { #[Foo] public int $p = 1; }';

        $diff = FileStatementsDiffer::diff(
            StatementsProvider::parseStatements($a, 8_00_00),
            StatementsProvider::parseStatements($b, 8_00_00),
            $a,
            $b,
        );

        $this->assertSame([[], [], ['a::$p', 'a::$p'], [], [[16, 33]]], $diff);
    }

    public function testAFirstClassCallableOfDefineDeclaresNoConstant(): void
    {
        $a = '<?php $f = define(...);';
        $b = '<?php $f = define(...); echo 1;';

        $diff = FileStatementsDiffer::diff(
            StatementsProvider::parseStatements($a, 8_01_00),
            StatementsProvider::parseStatements($b, 8_01_00),
            $a,
            $b,
        );

        $this->assertSame([[], [], [], [], [[6, 22]]], $diff);
    }

    public function testChangingAHookChangesThePropertyItPromotesWithoutAVisibility(): void
    {
        $a = '<?php
            class A {
                public function __construct(string $x { set(string $v) { $this->x = $v; } }) {}
            }';
        $b = '<?php
            class A {
                public function __construct(string $x { set(string|int $v) { $this->x = (string) $v; } }) {}
            }';

        $diff = FileStatementsDiffer::diff(
            StatementsProvider::parseStatements($a, 8_04_00),
            StatementsProvider::parseStatements($b, 8_04_00),
            $a,
            $b,
        );

        $this->assertContains('a::$x', $diff[2]);
    }

    public function testTheLinesOfALargeEditAreNotDiffed(): void
    {
        $lines = str_repeat("a\n", 251);

        $this->assertSame([[0, 500, 0, 500, 0]], FileDiffer::getDiff(substr($lines, 2), str_repeat("b\n", 250)));
        $this->assertNull(FileDiffer::getDiff($lines, str_repeat("b\n", 251)));
    }

    /**
     * @param string[] $same_methods
     * @param string[] $same_signatures
     * @param string[] $changed_methods
     * @param array<array-key,array{int,int}> $diff_map_offsets
     * @param array<array-key,array{int,int}> $_deletion_ranges the same data sets serve testCode()
     */
    #[DataProvider('getChanges')]
    public function testPartialAstDiff(
        string $a,
        string $b,
        array $same_methods,
        array $same_signatures,
        array $changed_methods,
        array $diff_map_offsets,
        array $_deletion_ranges,
    ): void {
        if (strpos($this->getTestName(), 'SKIPPED-') !== false) {
            $this->markTestSkipped();
        }

        $file_changes = FileDiffer::getDiff($a, $b);

        $a_stmts = StatementsProvider::parseStatements($a, 7_04_00);

        $traverser = new PhpParser\NodeTraverser;
        $traverser->addVisitor(new CloningVisitor);
        // performs a deep clone
        /** @var list<PhpParser\Node\Stmt> */
        $a_stmts_copy = $traverser->traverse($a_stmts);

        $this->assertTreesEqual($a_stmts, $a_stmts_copy);

        $b_stmts = StatementsProvider::parseStatements(
            $b,
            7_04_00,
            existing_file_contents: $a,
            existing_statements: $a_stmts_copy,
            file_changes: $file_changes,
        );
        $b_clean_stmts = StatementsProvider::parseStatements($b, 7_04_00);

        $this->assertTreesEqual($b_clean_stmts, $b_stmts);

        $diff = FileStatementsDiffer::diff($a_stmts, $b_clean_stmts, $a, $b);

        $this->assertSame(
            $same_methods,
            $diff[0],
        );

        $this->assertSame(
            $same_signatures,
            $diff[1],
        );

        $this->assertSame(
            $changed_methods,
            $diff[2],
        );

        $this->assertCount(count($diff_map_offsets), $diff[3]);

        $found_offsets = array_map(
            /**
             * @param array{0: int, 1: int, 2: int, 3: int} $arr
             * @return array{0: int, 1: int}
             */
            static fn(array $arr): array => [$arr[2], $arr[3]],
            $diff[3],
        );

        $this->assertSame($diff_map_offsets, $found_offsets);
    }

    /**
     * @param  array<int, PhpParser\Node\Stmt>  $a
     * @param  array<int, PhpParser\Node\Stmt>  $b
     */
    private function assertTreesEqual(array $a, array $b): void
    {
        $this->assertCount(count($a), $b);

        foreach ($a as $i => $a_stmt) {
            $b_stmt = $b[$i];

            $this->assertNotSame($a_stmt, $b_stmt);

            $this->assertSame(get_class($a_stmt), get_class($b_stmt));

            if ($a_stmt instanceof PhpParser\Node\Stmt\Expression
                && $b_stmt instanceof PhpParser\Node\Stmt\Expression
            ) {
                $this->assertSame(get_class($a_stmt->expr), get_class($b_stmt->expr));
            }

            if ($a_doc = $a_stmt->getDocComment()) {
                $b_doc = $b_stmt->getDocComment();

                $this->assertNotNull($b_doc, var_export($a_doc, true));

                $this->assertNotSame($a_doc, $b_doc);

                $this->assertSame($a_doc->getStartLine(), $b_doc->getStartLine());
            }

            $this->assertSame(
                $a_stmt->getAttribute('startFilePos'),
                $b_stmt->getAttribute('startFilePos'),
            );
            $this->assertSame(
                $a_stmt->getAttribute('endFilePos'),
                $b_stmt->getAttribute('endFilePos'),
                ($a_stmt instanceof PhpParser\Node\Stmt\Expression
                    ? get_class($a_stmt->expr)
                    : get_class($a_stmt))
                    . ' on line ' . $a_stmt->getLine(),
            );
            $this->assertSame($a_stmt->getLine(), $b_stmt->getLine());

            if (isset($a_stmt->stmts)) {
                $this->assertTrue(isset($b_stmt->stmts));

                /**
                 * @psalm-suppress MixedArgument
                 */
                $this->assertTreesEqual($a_stmt->stmts, $b_stmt->stmts);
            }
        }
    }

    /**
     * @return array<string,array{string,string,string[],string[],string[],array<array-key,array{int,int}>,list<array{int,int}>}>
     * @psalm-pure
     */
    public static function getChanges(): array
    {
        return [
            'sameFile' => [
                '<?php
                namespace Foo;

                class A {
                    public $aB = 5;

                    const F = 1;

                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public $aB = 5;

                    const F = 1;

                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                ['foo\a::$aB', 'foo\a::F', 'foo\a::foo', 'foo\a::bar'],
                [],
                [],
                [[0, 0], [0, 0], [0, 0], [0, 0]],
                [],
            ],
            'sameFileWithDoubleDocblocks' => [
                '<?php
                namespace Foo;

                class A {
                    public $aB = 5;

                    const F = 1;

                    /*
                     * another
                     */
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    // this is one line
                    // this is another
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public $aB = 5;

                    const F = 1;

                    /*
                     * another
                     */
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    // this is one line
                    // this is another
                    public function bar() {
                        $b = 1;
                    }
                }',
                ['foo\a::$aB', 'foo\a::F', 'foo\a::foo', 'foo\a::bar'],
                [],
                [],
                [[0, 0], [0, 0], [0, 0], [0, 0]],
                [],
            ],
            'lineChanges' => [
                '<?php
                namespace Foo;

                class A {
                    public $aB = 5;

                    const F = 1;

                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {

                    public $aB = 5;


                    const F = 1;

                    public function foo() {
                        $a = 1;
                    }



                    public function bar() {
                        $b = 1;
                    }
                }',
                ['foo\a::$aB', 'foo\a::F', 'foo\a::foo', 'foo\a::bar'],
                [],
                [],
                [[1, 1], [2, 2], [2, 2], [5, 5]],
                [],
            ],
            'simpleBodyChangeWithoutSignatureChange' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() : void {
                        $a = 1;
                    }
                    public function bar() : void {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() : void {
                        $a = 12;
                    }
                    public function bar() : void {
                        $b = 1;
                    }
                }',
                ['foo\a::bar'],
                ['foo\a::foo'],
                [],
                [[1, 0]],
                [
                    [84, 167],
                ],
            ],
            'deletingTheLineThatReportsAnIssueFromTheBodyOfTheFirstMethod' => [
                '<?php
                class A {
                    public function a(): bool
                    {
                        return $a;
                    }

                    public function b(): string
                    {
                        return \'\';
                    }
                }',
                '<?php
                class A {
                    public function a(): bool
                    {
                    }

                    public function b(): string
                    {
                        return \'\';
                    }
                }',
                ['a::b'],
                ['a::a'],
                [],
                [[-35, -1]],
                [
                    [52, 155],
                ],
            ],
            'simpleBodyChangesWithoutSignatureChange' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() : void {
                        $a = 1;
                    }
                    public function bar() : void {
                        $c = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() : void {
                        $a = 1;
                        $b = 2;
                    }
                    public function bar() : void {
                        $c = 1;
                    }
                }',
                ['foo\a::bar'],
                ['foo\a::foo'],
                [],
                [[32, 1]],
                [
                    [84, 167],
                ],
            ],
            'simpleBodyChangeWithSignatureChange' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar(string $a) {
                        $b = 1;
                    }
                }',
                ['foo\a::foo'],
                [],
                ['foo\a::bar', 'foo\a::bar'],
                [[0, 0]],
                [[182, 258]],
            ],
            'propertyChange' => [
                '<?php
                namespace Foo;

                class A {
                    public $a;
                }',
                '<?php
                namespace Foo;

                class A {
                    public $b;
                }',
                [],
                [],
                ['foo\a::$a', 'foo\a::$b'],
                [],
                [[84, 93]],
            ],
            'propertyDefaultChange' => [
                '<?php
                namespace Foo;

                class A {
                    public $a = 1;
                }',
                '<?php
                namespace Foo;

                class A {
                    public $a = 2;
                }',
                [],
                ['foo\a::$a'],
                [],
                [],
                [],
            ],
            'propertyDefaultAddition' => [
                '<?php
                namespace Foo;

                class A {
                    public $a;
                }',
                '<?php
                namespace Foo;

                class A {
                    public $a = 2;
                }',
                [],
                ['foo\a::$a'],
                [],
                [],
                [],
            ],
            'propertySignatureChange' => [
                '<?php
                namespace Foo;

                class A {
                    /** @var ?string */
                    public $a;
                }',
                '<?php
                namespace Foo;

                class A {
                    /** @var ?int */
                    public $a;
                }',
                [],
                [],
                ['foo\a::$a', 'foo\a::$a'],
                [],
                [[84, 133]],
            ],
            'propertyStaticChange' => [
                '<?php
                namespace Foo;

                class A {
                    /** @var ?string */
                    public static $a;
                }',
                '<?php
                namespace Foo;

                class A {
                    /** @var ?string */
                    public $a;
                }',
                [],
                [],
                ['foo\a::$a', 'foo\a::$a'],
                [],
                [[84, 140]],
            ],
            'propertyVisibilityChange' => [
                '<?php
                namespace Foo;

                class A {
                    /** @var ?string */
                    public $a;
                }',
                '<?php
                namespace Foo;

                class A {
                    /** @var ?string */
                    private $a;
                }',
                [],
                [],
                ['foo\a::$a', 'foo\a::$a'],
                [],
                [[84, 133]],
            ],
            'propertyTypeAddition' => [
                '<?php
                namespace Foo;

                class A {
                    public $a;
                }',
                '<?php
                namespace Foo;

                class A {
                    public string $a;
                }',
                [],
                [],
                ['foo\a::$a', 'foo\a::$a'],
                [],
                [[84, 93]],
            ],
            'propertyTypeRemoval' => [
                '<?php
                namespace Foo;

                class A {
                    public string $a;
                }',
                '<?php
                namespace Foo;

                class A {
                    public $a;
                }',
                [],
                [],
                ['foo\a::$a', 'foo\a::$a'],
                [],
                [[84, 100]],
            ],
            'propertyTypeChange' => [
                '<?php
                namespace Foo;

                class A {
                    public string $a;
                }',
                '<?php
                namespace Foo;

                class A {
                    public ?string $a;
                }',
                [],
                [],
                ['foo\a::$a', 'foo\a::$a'],
                [],
                [[84, 100]],
            ],
            'addDocblockToFirst' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 2;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 2;
                    }
                }',
                ['foo\a::bar'],
                [],
                ['foo\a::foo', 'foo\a::foo'],
                [[84, 3]],
                [[84, 160]],
            ],
            'addDocblockToSecond' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 2;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 2;
                    }
                }',
                ['foo\a::foo'],
                [],
                ['foo\a::bar', 'foo\a::bar'],
                [[0, 0]],
                [[182, 258]],
            ],
            'removeDocblock' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 2;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 2;
                    }
                }',
                ['foo\a::foo'],
                [],
                ['foo\a::bar', 'foo\a::bar'],
                [[0, 0]],
                [[182, 342]],
            ],
            'changeDocblock' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    /**
                     * @return string
                     */
                    public function bar() {
                        $b = 2;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 2;
                    }
                }',
                ['foo\a::foo'],
                [],
                ['foo\a::bar', 'foo\a::bar'],
                [[0, 0]],
                [[182, 344]],
            ],
            'changeMethodVisibility' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 2;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    private function bar() {
                        $b = 2;
                    }
                }',
                ['foo\a::foo'],
                [],
                ['foo\a::bar', 'foo\a::bar'],
                [[0, 0]],
                [[182, 258]],
            ],
            'removeFunctionAtEnd' => [
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bat() {
                        $c = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }
                }',
                ['foo\a::foo', 'foo\a::bar'],
                [],
                ['foo\a::bat'],
                [[0, 0], [0, 0]],
                [[450, 610]],
            ],
            'addSpaceInFunction' => [
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                        $b = 2;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $c = 3;
                        $d = 4;

                        if (true) {

                        }
                    }

                    /**
                     * @return void
                     */
                    public function bat() {
                        $e = 5;
                        $f = 6;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                        $b = 2;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $c = 3;




                        $d = 4;

                        if (true) {

                        }
                    }

                    /**
                     * @return void
                     */
                    public function bat() {
                        $e = 5;
                        $f = 6;
                    }
                }',
                ['foo\a::foo', 'foo\a::bat'],
                ['foo\a::bar'],
                [],
                [[0, 0], [4, 4]],
                [
                    [299, 555],
                ],
            ],
            'addLineBeforeTheFirstStatementOfAMethod' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() : void {
                        $a = 1;
                    }
                    public function bar() : void {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() : void {

                        $a = 1;
                    }
                    public function bar() : void {
                        $b = 1;
                    }
                }',
                ['foo\a::bar'],
                ['foo\a::foo'],
                [],
                [[1, 1]],
                [
                    [84, 167],
                ],
            ],
            'removeSpaceInFunction' => [
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                        $b = 2;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $c = 3;




                        $d = 4;

                        if (true) {

                        }
                    }

                    /**
                     * @return void
                     */
                    public function bat() {
                        $e = 5;
                        $f = 6;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                        $b = 2;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $c = 3;
                        $d = 4;

                        if (true) {

                        }
                    }

                    /**
                     * @return void
                     */
                    public function bat() {
                        $e = 5;
                        $f = 6;
                    }
                }',
                ['foo\a::foo', 'foo\a::bat'],
                ['foo\a::bar'],
                [],
                [[0, 0], [-4, -4]],
                [
                    [299, 559],
                ],
            ],
            'removeFunctionAtBeginning' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                    public function bat() {
                        $c = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function bar() {
                        $b = 1;
                    }
                    public function bat() {
                        $c = 1;
                    }
                }',
                ['foo\a::bar', 'foo\a::bat'],
                [],
                ['foo\a::foo'],
                [[-98, -3], [-98, -3]],
                [[84, 160]],
            ],
            'removeFunctionInMiddle' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                    public function bat() {
                        $c = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bat() {
                        $c = 1;
                    }
                }',
                ['foo\a::foo', 'foo\a::bat'],
                [],
                ['foo\a::bar'],
                [[0, 0], [-98, -3]],
                [[182, 258]],
            ],
            'changeNamespace' => [
                '<?php
                namespace Bar;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    public function bar() {
                        $b = 2;
                    }
                }',
                [],
                [],
                ['bar\a::foo', 'bar\a::bar', 'foo\a::bar'],
                [],
                [],
            ],
            'removeNamespace' => [
                '<?php
                namespace Bar;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                class A {
                    public function bar() {
                        $b = 2;
                    }
                }',
                [],
                [],
                ['bar\a::foo', 'bar\a::bar', 'a::bar'],
                [],
                [],
            ],
            'changeNamespacedConstValue' => [
                '<?php
                    namespace Foo;

                    const X = 1;',
                '<?php
                    namespace Foo;

                    const X = 2;',
                [],
                [],
                ['const:foo\\X', 'const:foo\\X'],
                [],
                [[62, 73]],
            ],
            'changeGuardedDefineValue' => [
                '<?php
                    defined("X") || define("X", 1);',
                '<?php
                    defined("X") || define("X", "a");',
                [],
                [],
                ['const:X', 'const:X'],
                [],
                [[26, 56]],
            ],
            'unchangedConstantWhenAnotherStatementChanges' => [
                '<?php
                    const X = 1;

                    echo 1;',
                '<?php
                    const X = 1;

                    echo 2;',
                [],
                [],
                [],
                [],
                [[26, 37], [60, 66]],
            ],
            'unchangedFunctionWithDefineWhenAnotherStatementChanges' => [
                '<?php
                    function foo(): void {
                        define("X", 1);
                    }

                    echo 1;',
                '<?php
                    function foo(): void {
                        define("X", 1);
                    }

                    echo 2;',
                ['foo'],
                [],
                [],
                [[0, 0]],
                [[26, 109], [132, 138]],
            ],
            'changeDefineInsideFunction' => [
                '<?php
                    function foo(): void {
                        define("X", 1);
                    }',
                '<?php
                    function foo(): void {
                        define("X", 2);
                    }',
                [],
                ['foo'],
                ['const:X', 'const:X'],
                [],
                [[26, 109]],
            ],
            'addNamespacedConst' => [
                '<?php
                    namespace Foo;',
                '<?php
                    namespace Foo;

                    const X = 1;',
                [],
                [],
                ['const:foo\\X'],
                [],
                [],
            ],
            'removeNamespaceWithConst' => [
                '<?php
                    namespace Foo;

                    const X = 1;',
                '<?php',
                [],
                [],
                ['const:foo\\X'],
                [],
                [],
            ],
            'newFunctionAtEnd' => [
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bat() {
                        $c = 1;
                    }
                }',
                ['foo\a::foo', 'foo\a::bar'],
                [],
                ['foo\a::bat'],
                [[0, 0], [0, 0]],
                [],
            ],
            'newFunctionAtBeginning' => [
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function bat() {
                        $c = 1;
                    }

                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }
                }',
                ['foo\a::foo', 'foo\a::bar'],
                [],
                ['foo\a::bat'],
                [[183, 7], [183, 7]],
                [],
            ],
            'newFunctionInMiddle' => [
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bat() {
                        $c = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }
                }',
                ['foo\a::foo', 'foo\a::bar'],
                [],
                ['foo\a::bat'],
                [[0, 0], [183, 7]],
                [],
            ],
            'removeAdditionalComments' => [
                '<?php
                namespace Foo;

                class A {
                    /**
                     * more Comments
                     *
                     * @return void
                     */
                    public function foo() {
                        $a = 1;
                    }

                    /**
                     * more Comments
                     *
                     * @return void
                     */
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                use D;
                use E;

                class A {
                    /**
                     * @return void
                     */
                    public function foo() {
                        $c = 1;
                    }

                    /**
                     * @return void
                     */
                    public function bar() {
                        $a = 1;
                    }
                }',
                [],
                [],
                ['use:D', 'use:E', 'foo\a::foo', 'foo\a::bar', 'foo\a::foo', 'foo\a::bar'],
                [],
                [[84, 304], [327, 547]],
            ],
            'whiteSpaceOnly' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                    namespace Foo;
                 class A {
                    public function foo() {

                            $a  = 1  ;
                    }

                    public function bar() {
                          $b  =   1;

                    }
                }',
                [],
                ['foo\a::foo', 'foo\a::bar'],
                [],
                [],
                [[84, 160], [182, 258]],
            ],
            'changeDeclaredMethodId' => [
                '<?php
                    namespace Foo;

                    class A {
                        public function __construct() {}
                        public static function bar() : void {}
                    }

                    class B extends A {
                        public static function bat() : void {}
                    }

                    class C extends B { }',
                '<?php
                    namespace Foo;

                    class A {
                        public function __construct() {}
                        public static function bar() : void {}
                    }

                    class B extends A {
                        public function __construct() {}
                        public static function bar() : void {}
                        public static function bat() : void {}
                    }

                    class C extends B { }',
                ['foo\a::__construct', 'foo\a::bar', 'foo\b::bat'],
                [],
                ['foo\b::__construct', 'foo\b::bar'],
                [[0, 0], [0, 0], [120, 2]],
                [],
            ],
            'sameTrait' => [
                '<?php
                namespace Foo;

                trait T {
                    public $aB = 5;

                    const F = 1;

                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                '<?php
                namespace Foo;

                trait T {
                    public $aB = 5;

                    const F = 1;

                    public function foo() {
                        $a = 1;
                    }
                    public function bar() {
                        $b = 1;
                    }
                }',
                ['foo\t::$aB', 'foo\t::F', 'foo\t::foo', 'foo\t::bar'],
                [],
                [],
                [[0, 0], [0, 0], [0, 0], [0, 0]],
                [],
            ],
            'traitPropertyChange' => [
                '<?php
                namespace Foo;

                trait T {
                    public $a;
                }',
                '<?php
                namespace Foo;

                trait T {
                    public $b;
                }',
                [],
                [],
                ['foo\t::$a', 'foo\t::$b'],
                [],
                [[84, 93]],
            ],
            'traitMethodReturnTypeChange' => [
                '<?php
                    namespace Foo;

                    trait T {
                        public function barBar(): string {
                            return "hello";
                        }

                        public function bat(): string {
                            return "hello";
                        }
                    }',
                '<?php
                    namespace Foo;

                    trait T {
                        public function barBar(): int {
                            return 5;
                        }

                        public function bat(): string {
                            return "hello";
                        }
                    }',
                ['foo\t::bat'],
                [],
                ['foo\t::barbar', 'foo\t::barbar'],
                [[-9, 0]],
                [[96, 199]],
            ],
            'removeManyArguments' => [
                '<?php
                    namespace Foo;

                    class C {
                        public function barBar() {
                            foo(
                                $a,
                                $b
                            );
                        }

                        public function bat() {
                            return "hello";
                        }
                    }',
                '<?php
                    namespace Foo;

                    class C {
                        public function barBar() {
                            foo(
                                $a
                            );
                        }

                        public function bat() {
                            return "hello";
                        }
                    }',
                ['foo\c::bat'],
                ['foo\c::barbar'],
                [],
                [[-36, -1]],
                [
                    [96, 282],
                ],
            ],
            'docblockTwiceOver' => [
                '<?php
                    namespace Bar;

                    class Foo
                    {
                        public function a()
                        {
                            return 5;
                        }

                        /**
                         * @return bool
                         */
                        public function c()
                        {
                            return true;
                        }
                    }',
                '<?php
                    namespace Bar;

                    class Foo
                    {
                        public function a()
                        {
                            return 5;
                        }

                        /**
                         * @return void
                         */
                        public function b()
                        {
                            $a = 1;
                        }

                        /**
                         * @return bool
                         */
                        public function c()
                        {
                            return true;
                        }
                    }',
                ['bar\foo::a', 'bar\foo::c'],
                [],
                ['bar\foo::b'],
                [[0, 0], [229, 8]],
                [],
            ],
            'removeStatementsAbove' => [
                '<?php
                    namespace A;

                    class B
                    {
                        /**
                         * @return void
                         */
                        public static function foo() {
                            echo 4;
                            echo 5;
                        }

                        /**
                         * @return void
                         */
                        public static function bar() {
                            echo 4;
                            echo 5;
                        }
                    }',
                '<?php
                    namespace A;

                    class B
                    {
                        /**
                         * @return void
                         */
                        public static function foo() {
                            echo 5;
                        }

                        /**
                         * @return void
                         */
                        public static function bar() {
                            echo 5;
                        }
                    }',
                [],
                [
                    'a\b::foo',
                    'a\b::bar',
                ],
                [],
                [],
                [
                    [114, 337],
                    [364, 587],
                ],
            ],
            'removeUse' => [
                '<?php
                    namespace Foo;

                    use Exception;

                    class A {
                        public function foo() : void {
                            throw new Exception();
                        }
                    }',
                '<?php
                    namespace Foo;

                    class A {
                        public function foo() : void {
                            throw new Exception();
                        }
                    }',
                [],
                ['foo\a::foo'],
                ['use:Exception'],
                [[-36, -2]],
                [],
            ],
            'addDocblockToFirstFunctionStatement' => [
                '<?php
                    namespace Foo;

                    class C {
                        public function foo(array $a) : void {
                            foreach ($a as $b) {
                                $b->bar();
                            }
                        }
                    }',
                '<?php
                    namespace Foo;

                    class C {
                        public function foo(array $a) : void {
                            /**
                             * @psalm-suppress MixedAssignment
                             */
                            foreach ($a as $b) {
                                $b->bar();
                            }
                        }
                    }',
                [],
                ['foo\c::foo'],
                [],
                [],
                [
                    [96, 281],
                ],
            ],
            'vimeoDiff' => [
                '<?php
                    namespace C;

                    class A extends B
                    {
                        /**
                         * Another thing
                         *
                         * @return D
                         */
                        public function foo() {
                            $a = 1;
                            $b = 2;
                        }

                        /**
                         * Other thing
                         *
                         * @return D
                         */
                        public function bar() {
                            $a = 1;
                            $b = 2;
                        }

                        /**
                         * Some thing
                         *
                         * @return D
                         */
                        public function zap() {
                            $a = 1;
                            $b = 2;
                        }

                        /**
                         * @return Foo
                         */
                        private function top(
                            D $c
                        ) {
                            return $c;
                        }
                    }
                    ',
                '<?php
                    namespace C;

                    class A extends B
                    {
                        /**
                         * @return D
                         */
                        public function rot() {
                            $c = 1;
                        }

                        /**
                         * @return D
                         */
                        public function bar() {
                            return $c;
                        }
                    }',
                [],
                [],
                ['c\a::foo', 'c\a::bar', 'c\a::zap', 'c\a::top', 'c\a::rot', 'c\a::bar'],
                [],
                [[124, 405], [432, 711], [738, 1_016], [1_043, 1_284]],
            ],
            'changedImportUsedInABody' => [
                '<?php
                    use function X\b;

                    class A {
                        public function foo() : int {
                            return b();
                        }
                        public function bar() : int {
                            return $this->foo();
                        }
                        public function baz(A $a) : int {
                            return $a->b() + A::B;
                        }
                    }',
                '<?php
                    use function Y\b;

                    class A {
                        public function foo() : int {
                            return b();
                        }
                        public function bar() : int {
                            return $this->foo();
                        }
                        public function baz(A $a) : int {
                            return $a->b() + A::B;
                        }
                    }',
                ['a::bar', 'a::baz'],
                ['a::foo'],
                ['use:b', 'use:b'],
                [[0, 0], [0, 0], [0, 0]],
                [],
            ],
            'noUseChange' => [
                '<?php
                    namespace A;

                    use PhpParser;
                    use Psalm\Aliases;

                    class C
                    {
                        /**
                         * @return D
                         */
                        public function foo() {
                            $c = 1;
                        }
                    }
                    ',
                '<?php
                    namespace A;

                    use PhpParser;
                    use Psalm\Aliases;

                    class C
                    {
                        /**
                         * @return D
                         */
                        public function foo() {
                            $d = 1;
                        }
                    }
                    ',
                [],
                ['a\c::foo'],
                [],
                [],
                [
                    [189, 366],
                ],
            ],
            'diffMultipleBadDocblocks' => [
                '<?php
                    namespace Foo;

                    class A
                    {
                        /**
                         * @param string $s
                         * @param string $t
                         * @return Database
                         */
                        public static function foo()
                        {
                            return D::eep();
                        }

                        /**
                         * @param string $s
                         * @param string $t
                         * @return bool
                         */
                        public static function bar()
                        {
                            return 2;
                        }

                        /**
                         * @return C|null
                         */
                        public static function bat()
                        {
                            return 1;
                        }
                    }
                    ',
                    '<?php
                    namespace Foo;

                    class A
                    {
                        /**
                         * @param string $s
                         * @param string
                         * @return Database
                         */
                        public static function foo()
                        {
                            return D::eep();
                        }

                        /**
                         * @param string $s
                         * @param string
                         * @return bool
                         */
                        public static function bar()
                        {
                            return 2;
                        }

                        /**
                         * @return C|null
                         */
                        public static function bat()
                        {
                            return 1;
                        }
                    }
                    ',
                ['foo\a::bat'],
                [],
                ['foo\a::foo', 'foo\a::bar', 'foo\a::foo', 'foo\a::bar'],
                [[-6, 0]],
                [[116, 428], [455, 756]],
            ],
            'keepMethodsOfClassWithDocblock' => [
                '<?php
                    /** @psalm-immutable */
                    class A {
                        public function foo() : int { return 1; }
                        public function bar() : int { return 1; }
                    }',
                '<?php
                    /** @psalm-immutable */
                    class A {
                        public function foo() : int { return 1; }
                        public function bar() : int { return 2; }
                    }',
                ['a::foo'],
                ['a::bar'],
                [],
                [[0, 0]],
                [[170, 210]],
            ],
            'keepMethodsOfNamespacedClassWithDocblock' => [
                '<?php
                    namespace Foo;

                    /** @psalm-immutable */
                    class A {
                        public function foo() : int { return 1; }
                        public function bar() : int { return 1; }
                    }',
                '<?php
                    namespace Foo;

                    /** @psalm-immutable */
                    class A {
                        public function foo() : int { return 1; }
                        public function bar() : int { return 2; }
                    }',
                ['foo\a::foo'],
                ['foo\a::bar'],
                [],
                [[0, 0]],
                [[206, 246]],
            ],
            'changeClassDocblock' => [
                '<?php
                    /** @template K */
                    class A {
                        public function foo() : void {}
                    }',
                '<?php
                    /** @template T */
                    class A {
                        public function foo() : void {}
                    }',
                [],
                [],
                ['a::foo', 'class:a'],
                [[0, 0]],
                [],
            ],
            'changeNamespacedClassDocblock' => [
                '<?php
                    namespace Foo;

                    /** @template K */
                    class A {
                        public function foo() : void {}
                    }',
                '<?php
                    namespace Foo;

                    /** @template T */
                    class A {
                        public function foo() : void {}
                    }',
                [],
                [],
                ['foo\a::foo', 'class:foo\a'],
                [[0, 0]],
                [],
            ],
            'changeInterfaceParent' => [
                '<?php
                    namespace Foo;

                    interface A extends B {
                        public function foo() : void;
                    }',
                '<?php
                    namespace Foo;

                    interface A extends C {
                        public function foo() : void;
                    }',
                [],
                [],
                ['foo\a::foo', 'class:foo\a'],
                [[0, 0]],
                [],
            ],
            'changeClassModifier' => [
                '<?php
                    namespace Foo;

                    abstract class A {
                        public function foo() : void {}
                    }',
                '<?php
                    namespace Foo;

                    final class A {
                        public function foo() : void {}
                    }',
                [],
                [],
                ['foo\a::foo', 'class:foo\a'],
                [[-3, 0]],
                [],
            ],
            'changeClassAttribute' => [
                '<?php
                    namespace Foo;

                    #[Attr(1)]
                    class A {
                        public function foo() : void {}
                    }',
                '<?php
                    namespace Foo;

                    #[Attr(2)]
                    class A {
                        public function foo() : void {}
                    }',
                [],
                [],
                ['foo\a::foo', 'class:foo\a'],
                [[0, 0]],
                [],
            ],
            'removeNamespacedFunction' => [
                '<?php
                    namespace Foo;

                    class A {
                        public function foo() : void {}
                    }

                    /** @return int */
                    function bar() {
                        return 1;
                    }',
                '<?php
                    namespace Foo;

                    class A {
                        public function foo() : void {}
                    }',
                ['foo\a::foo'],
                [],
                ['foo\bar'],
                [[0, 0]],
                [[171, 281]],
            ],
            'functionBodyChangeWithoutSignatureChange' => [
                '<?php
                namespace Foo;

                function foo() : void {
                    $a = 1;
                }

                function bar() : void {
                    $b = 1;
                }',
                '<?php
                namespace Foo;

                function foo() : void {
                    $a = 12;
                }

                function bar() : void {
                    $b = 1;
                }',
                ['foo\bar'],
                ['foo\foo'],
                [],
                [[1, 0]],
                [[54, 122], [141, 209]],
            ],
            'addLineBeforeTheFirstStatementOfAFunction' => [
                '<?php
                namespace Foo;

                function foo() : void {
                    $a = 1;
                }',
                '<?php
                namespace Foo;

                function foo() : void {

                    $a = 1;
                }',
                [],
                ['foo\foo'],
                [],
                [],
                [[54, 122]],
            ],
            'functionSignatureChange' => [
                '<?php
                namespace Foo;

                function foo() : int {
                    return 1;
                }

                function bar() : void {
                    $b = 1;
                }',
                '<?php
                namespace Foo;

                function foo() : string {
                    return "a";
                }

                function bar() : void {
                    $b = 1;
                }',
                ['foo\bar'],
                [],
                ['foo\foo', 'foo\foo'],
                [[5, 0]],
                [[54, 123], [142, 210]],
            ],
            'signatureChangeOfAFunctionDeclaredIfItDoesNotExist' => [
                '<?php
                namespace Foo;

                if (!function_exists("Foo\helper")) {
                    function helper() : int {
                        return 1;
                    }
                }

                function bar() : void {
                    $b = 1;
                }',
                '<?php
                namespace Foo;

                if (!function_exists("Foo\helper")) {
                    function helper() : string {
                        return "a";
                    }
                }

                function bar() : void {
                    $b = 1;
                }',
                ['foo\bar'],
                [],
                ['foo\helper', 'foo\helper'],
                [[5, 0]],
                [[54, 210], [229, 297]],
            ],
            'unchangedFunctionDeclaredIfItDoesNotExist' => [
                '<?php
                namespace Foo;

                if (!function_exists("Foo\helper")) {
                    function helper() : int {
                        return 1;
                    }
                }

                function bar() : void {
                    $b = 1;
                }',
                '<?php
                namespace Foo;

                if (!function_exists("Foo\helper")) {
                    function helper() : int {
                        return 1;
                    }
                }

                function bar() : void {
                    $b = 2;
                }',
                [],
                ['foo\bar'],
                [],
                [],
                [[54, 210], [229, 297]],
            ],
            'signatureChangeOfAClassDeclaredIfItDoesNotExist' => [
                '<?php
                namespace Foo;

                if (!class_exists("Foo\A")) {
                    class A {
                        public function f() : int {
                            return 1;
                        }
                    }
                }

                function bar() : void {
                    $b = 1;
                }',
                '<?php
                namespace Foo;

                if (!class_exists("Foo\A")) {
                    class A {
                        public function f() : string {
                            return "a";
                        }
                    }
                }

                function bar() : void {
                    $b = 1;
                }',
                ['foo\bar'],
                [],
                ['foo\a::f', 'foo\a::f'],
                [[5, 0]],
                [[54, 268], [287, 355]],
            ],
            'unchangedClassDeclaredIfItDoesNotExist' => [
                '<?php
                namespace Foo;

                if (!class_exists("Foo\A")) {
                    class A {
                        public function f() : int {
                            return 1;
                        }
                    }
                }

                function bar() : void {
                    $b = 1;
                }',
                '<?php
                namespace Foo;

                if (!class_exists("Foo\A")) {
                    class A {
                        public function f() : int {
                            return 1;
                        }
                    }
                }

                function bar() : void {
                    $b = 2;
                }',
                [],
                ['foo\bar'],
                ['foo\a::f'],
                [],
                [[54, 268], [287, 355]],
            ],
            'removedNamespaceWithAClassDeclaredIfItDoesNotExist' => [
                '<?php
                namespace Foo {
                    if (!class_exists("Foo\A")) {
                        class A {
                            public int $p = 1;
                        }
                    }
                }',
                '<?php
                namespace Bar {
                }',
                [],
                [],
                ['foo\a::$p'],
                [],
                [],
            ],
            'functionsOfARenamedNamespace' => [
                '<?php
                namespace Foo {
                    function helper() : int {
                        return 1;
                    }
                }',
                '<?php
                namespace Bar {
                    function helper() : int {
                        return 1;
                    }
                }',
                [],
                [],
                ['foo\helper', 'bar\helper'],
                [],
                [],
            ],
            'addingAModifierInFrontOfAMethodChangesItsSignature' => [
                '<?php
                namespace Foo;

                class A {
                    public function foo() : void {
                        $a = 1;
                    }
                }',
                '<?php
                namespace Foo;

                class A {
                    final public function foo() : void {
                        $a = 1;
                    }
                }',
                [],
                [],
                ['foo\a::foo', 'foo\a::foo'],
                [],
                [[84, 167]],
            ],
        ];
    }
}
