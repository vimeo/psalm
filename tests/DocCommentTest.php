<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\TestCase as BaseTestCase;
use PhpParser\Comment\Doc;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Internal\RuntimeCaches;
use Psalm\Internal\Scanner\ParsedDocblock;

use function array_values;
use function str_replace;
use function trim;

final class DocCommentTest extends BaseTestCase
{
    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|write-globals
     */
    #[Override]
    public function setUp(): void
    {
        RuntimeCaches::clearAll();
    }

    public function testNewLineIsAddedBetweenAnnotationsByDefault(): void
    {
        $docComment = new ParsedDocblock(
            'some desc',
            [
                'param' =>
                    [
                        2 => 'string $bli',
                        3 => 'int $bla',
                    ],
                'throws' =>
                    [
                        0 => '\Exception',
                    ],
                'return' =>
                    [
                        0 => 'bool',
                    ],
            ],
        );

        $expectedDoc = <<<'PHP'
            /**
             * some desc
             *
             * @param string $bli
             * @param int $bla
             *
             * @throws \Exception
             *
             * @return bool
             */

            PHP;

        $this->assertSame($expectedDoc, $docComment->render(''));
    }

    public function testNewLineIsNotAddedBetweenAnnotationsIfDisabled(): void
    {
        ParsedDocblock::addNewLineBetweenAnnotations(false);

        $docComment = new ParsedDocblock(
            'some desc',
            [
                'param' =>
                    [
                        2 => 'string $bli',
                        3 => 'int $bla',
                    ],
                'throws' =>
                    [
                        0 => '\Exception',
                    ],
                'return' =>
                    [
                        0 => 'bool',
                    ],
            ],
        );

        $expectedDoc = <<<'PHP'
            /**
             * some desc
             *
             * @param string $bli
             * @param int $bla
             * @throws \Exception
             * @return bool
             */

            PHP;

        $this->assertSame($expectedDoc, $docComment->render(''));
    }

    public function testNewLineIsAddedBetweenAnnotationsIfEnabled(): void
    {
        ParsedDocblock::addNewLineBetweenAnnotations(true);

        $docComment = new ParsedDocblock(
            'some desc',
            [
                'param' =>
                    [
                        2 => 'string $bli',
                        3 => 'int $bla',
                    ],
                'throws' =>
                    [
                        0 => '\Exception',
                    ],
                'return' =>
                    [
                        0 => 'bool',
                    ],
            ],
        );

        $expectedDoc = <<<'PHP'
            /**
             * some desc
             *
             * @param string $bli
             * @param int $bla
             *
             * @throws \Exception
             *
             * @return bool
             */

            PHP;

        $this->assertSame($expectedDoc, $docComment->render(''));
    }

    public function testSingleLineDocblockTagHasNoTrailingBlank(): void
    {
        $docComment = DocComment::parsePreservingLength(new Doc('/** @return array{a: int} */'));

        $this->assertSame(['array{a: int}'], array_values($docComment->tags['return']));
    }

    public function testSingleLineDocblockExpandsWithoutTrailingBlank(): void
    {
        $docComment = DocComment::parsePreservingLength(new Doc('/** @return array{a: int} */'));
        $docComment->tags['throws'][] = 'RuntimeException';

        $this->assertSame(
            "/**\n * @return array{a: int}\n *\n * @throws RuntimeException\n */\n",
            $docComment->render(''),
        );
    }

    public function testParsingRoundtrip(): void
    {
        ParsedDocblock::addNewLineBetweenAnnotations(true);

        $expectedDoc = <<<'PHP'
            /**
             * some desc
             *
             * @param string $bli
             * @param int $bla
             *
             * @throws \Exception
             *
             * @return bool
             */

            PHP;
        $docComment = DocComment::parsePreservingLength(
            new Doc($expectedDoc),
        );

        $this->assertSame($expectedDoc, $docComment->render(''));
    }

    public function testParsingWithIndentation(): void
    {
        ParsedDocblock::addNewLineBetweenAnnotations(true);

        $expectedDoc = <<<'PHP'
            /**
                 * some desc
                 *
                 * @param string $bli
                 * @param int $bla
                 *
                 * @throws \Exception
                 *
                 * @return bool
                 */

            PHP
            . "    ";

        $docComment = DocComment::parsePreservingLength(
            new Doc($expectedDoc),
        );

        $this->assertSame($expectedDoc, $docComment->render('    '));
    }

    public function testEmptyLinesAroundADescriptionAreRemoved(): void
    {
        $parsed = DocComment::parsePreservingLength(
            new Doc("/**\n *\n *   \n *     first\n *\n *  second\n *\n * @internal\n *\n */"),
        );

        $this->assertSame("    first\n\n second", $parsed->description);
        $this->assertSame('', DocComment::parsePreservingLength(new Doc("/**\n *\n *\n */"))->description);
    }

    public function testRenderKeepsTheLinesOfTheDescription(): void
    {
        $docblock = <<<'PHP'
            /**
             * Reads:
             *   - one
             *     * two
             * * three
             *
             *     $a = 1;
             * 	$tab = 2;
             * ***
             * 0
             *
             * @internal
             */

            PHP;

        $this->assertSame($docblock, DocComment::parsePreservingLength(new Doc(trim($docblock)))->render(''));
        $this->assertSame(
            $docblock,
            DocComment::parsePreservingLength(new Doc(str_replace("\n", "\r\n", trim($docblock))))->render(''),
        );
    }

    public function testTheBorderOfADocblockIsNotInItsDescription(): void
    {
        $this->assertSame(
            "one\n\ntwo\nthree",
            DocComment::parsePreservingLength(
                new Doc("/**\n ***********\n ** one\n **\n    two\n\t*three\n ***********/"),
            )->description,
        );
        $this->assertSame('one', DocComment::parsePreservingLength(new Doc('/**   one   */'))->description);
        $this->assertSame('**one**', DocComment::parsePreservingLength(new Doc('/** **one** */'))->description);
    }

    public function testSinceIsAPhpVersionInAStubOrWithThePhpSuffix(): void
    {
        $version = DocComment::parsePreservingLength(new Doc('/** @since 8.3.1 */'));
        $php_version = DocComment::parsePreservingLength(new Doc('/** @since 8.3.1 PHP */'));

        $this->assertSame(80_300, $version->parseSincePhpVersionId('a.phpstub'));
        $this->assertSame(80_300, $php_version->parseSincePhpVersionId('a.phpstub'));
        $this->assertNull($version->parseSincePhpVersionId('a.php', true));
        $this->assertSame(80_300, $php_version->parseSincePhpVersionId('a.php', true));
        $this->assertNull($php_version->parseSincePhpVersionId('a.php'));
    }

    public function testParsingWithCommonPrefixes(): void
    {
        ParsedDocblock::addNewLineBetweenAnnotations(true);

        $expectedDoc = <<<'PHP'
            /**
             * some self-referential desc with " * @return bool
             * " as part of it.
             *
             * @param string $bli
             * @param string $bli_this_suffix_is_kept
             * @param int $bla
             *
             * @throws \Exception
             *
             * @return bool
             */

            PHP;
        $docComment = DocComment::parsePreservingLength(
            new Doc($expectedDoc),
        );

        $this->assertSame($expectedDoc, $docComment->render(''));
    }

    public function testParsingNumericComment(): void
    {
        ParsedDocblock::addNewLineBetweenAnnotations(true);

        $expectedDoc = <<<'PHP'
            /**
             * @42 Should not crash
             */

            PHP;
        $docComment = DocComment::parsePreservingLength(
            new Doc($expectedDoc),
        );

        $this->assertSame($expectedDoc, $docComment->render(''));
    }

    public function testEachParseOfADocblockReturnsItsOwnCopy(): void
    {
        $doc = new Doc(<<<'PHP'
            /**
             * @param int $a
             */
            PHP);

        $first = DocComment::parsePreservingLength($doc);
        $first->tags['param'] = ['string $a'];
        $first->combined_tags = [];

        $second = DocComment::parsePreservingLength($doc);

        $this->assertSame(['int $a'], array_values($second->tags['param']));
        $this->assertSame(['int $a'], array_values($second->combined_tags['param']));
    }

    public function testParsingAnotherDocblockInBetweenReturnsTheRightOne(): void
    {
        $a = new Doc('/** @return int */');
        $b = new Doc('/** @return string */');

        DocComment::parsePreservingLength($a);

        $this->assertSame(['string'], array_values(DocComment::parsePreservingLength($b)->tags['return']));
        $this->assertSame(['int'], array_values(DocComment::parsePreservingLength($a)->tags['return']));
    }

    public function testSuppressListIsKeyedByTheOffsetOfEachIssue(): void
    {
        $this->assertSame(
            [0 => 'InvalidArgument', 17 => 'UnusedVariable', 33 => 'MixedAssignment', 49 => 'MixedClone'],
            DocComment::parseSuppressList('InvalidArgument, UnusedVariable, MixedAssignment,MixedClone because'),
        );
    }

    public function testUnrecognisedPsalmTagIsReportedOnEveryParse(): void
    {
        $doc = new Doc('/** @psalm-foo */');

        $this->assertArrayHasKey('psalm-foo', DocComment::parsePreservingLength($doc, true)->tags);

        for ($i = 0; $i < 2; $i++) {
            try {
                DocComment::parsePreservingLength($doc);
                $this->fail('Expected a DocblockParseException');
            } catch (DocblockParseException $e) {
                $this->assertSame('Unrecognised annotation @psalm-foo', $e->getMessage());
            }
        }
    }
}
