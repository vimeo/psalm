<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;

use function array_map;

final class BadFormatTest extends TestCase
{
    public function testMissingSemicolon(): void
    {
        $this->expectExceptionMessage('ParseError - somefile.php:9');
        $this->expectException(CodeException::class);
        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    /** @var int|null */
                    protected $hello;

                    /** @return void */
                    function foo() {
                        $this->hello = 5
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCodeAroundUnclosedBracketIsAnalyzed(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function f(): void {
                    echo strlen(new stdClass());
                    echo strlen(1
                }

                function g(): int {
                    return "a";
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            [
                [5, 17, 'ParseError'],
                [3, 33, 'InvalidArgument'],
                [4, 33, 'InvalidScalarArgument'],
                [8, 28, 'InvalidReturnStatement'],
                [7, 31, 'InvalidReturnType'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testClassMethodWithNoStmts(): void
    {
        $this->expectExceptionMessage('ParseError - somefile.php:3');
        $this->expectException(CodeException::class);
        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    public function foo() : void;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testInterfaceWithProperties(): void
    {
        $this->expectExceptionMessage('ParseError - somefile.php:3');
        $this->expectException(CodeException::class);
        $this->addFile(
            'somefile.php',
            '<?php
                interface foo {
                    public static $foo = ["bar"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testTypingReturnType(): void
    {
        $this->expectExceptionMessage('ParseError - somefile.php:5');
        $this->expectException(CodeException::class);
        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    /** @return void */
                    protected function _getCollaborators(User $user, User $cur_user = null) :
                    {
                        return $a;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testOverriddenUse(): void
    {
        $this->expectExceptionMessage('ParseError - somefile.php:6');
        $this->expectException(CodeException::class);
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Demo;

                use A\B;

                interface B {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testBadArray(): void
    {
        $this->expectExceptionMessage('ParseError - somefile.php:2');
        $this->expectException(CodeException::class);
        $this->addFile(
            'somefile.php',
            '<?php
                [1,,2];',
        );

        $this->analyzeFile('somefile.php', new Context());
    }
}
