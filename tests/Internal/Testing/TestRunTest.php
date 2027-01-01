<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Testing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Testing\TestRun;

use function array_filter;
use function array_map;
use function array_values;
use function ksort;
use function range;

final class TestRunTest extends TestCase
{
    /**
     * @param list<array{int, string, ?string}> $markers line, type and text
     */
    #[DataProvider('provideMarkers')]
    public function testMarkers(string $code, array $markers): void
    {
        self::assertSame($markers, array_map(
            static fn(array $marker): array => [$marker['line'], $marker['type'], $marker['text']],
            TestRun::getMarkers("<?php\n" . $code),
        ));
    }

    /**
     * @return iterable<string, array{string, list<array{int, string, ?string}>}>
     * @psalm-pure
     */
    public static function provideMarkers(): iterable
    {
        yield 'after code' => ['f(); // error: A', [[2, 'A', null]]];
        yield 'after a call of several lines' => ["f(\n1,\n); // error: A", [[4, 'A', null]]];
        yield 'after another comment' => ["/* f */ // error: A\nf();", [[2, 'A', null]]];
        yield 'before code' => ["// error: A\n\n/** f */\nf(\n1\n);", [[5, 'A', null]]];
        yield 'several before code' => [
            "// error: A\n# error: B\nf(); // error: C",
            [[4, 'A', null], [4, 'B', null], [4, 'C', null]],
        ];
        yield 'a text with quotes and commas' => ['f(); // error: A "b, "c" d"', [[2, 'A', 'b, "c" d']]];
        yield 'a list' => ['f(); // error: A, B "c, d" , E', [[2, 'A', null], [2, 'B', 'c, d'], [2, 'E', null]]];
        yield 'no marker' => ["f('// error: A', \"// error: A \$a\"); // an error: A\n/* an error: A */", []];

        // line 0
        yield 'no code follows' => ["f();\n// error: A", [[0, 'A', null]]];
        yield 'no type' => ['f(); // error:', [[0, '', null]]];
        yield 'two words' => ['f(); // error: A B', [[0, '', null]]];
        yield 'an open text' => ['f(); // error: A "b', [[0, '', null]]];
        yield 'an empty text' => ['f(); // error: A ""', [[0, '', null]]];
        yield 'an empty item' => ['f(); // error: A, , B', [[0, '', null]]];
        yield 'a comma at the end' => ['f(); // error: A,', [[0, '', null]]];
        yield 'a capital letter' => ['f(); // Error: A', [[0, '', null]]];
        yield 'block comments' => ["f(); /* error: A */\n/** error: A */", [[0, '', null], [0, '', null]]];
    }

    #[DataProvider('provideNearMisses')]
    public function testNearMissesAreMalformed(string $comment): void
    {
        $markers = TestRun::getMarkers("<?php\nf(); " . $comment . "\nf();");

        self::assertSame([['', 0]], array_map(static fn(array $m): array => [$m['type'], $m['line']], $markers));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideNearMisses(): iterable
    {
        yield 'a missing letter' => ['// eror: InvalidArgument'];
        yield 'a missing first letter' => ['// rror: InvalidArgument'];
        yield 'a doubled first letter' => ['// eerror: InvalidArgument'];
        yield 'another first letter' => ['# wrror: InvalidArgument'];
        yield 'swapped first letters' => ['// reror: InvalidArgument'];
        yield 'an additional letter' => ['// errror: InvalidArgument'];
        yield 'another letter' => ['// errot: InvalidArgument'];
        yield 'swapped letters' => ['// erorr: InvalidArgument'];
        yield 'an abbreviation' => ['# err: InvalidArgument'];
        yield 'the plural' => ['// errors: InvalidArgument'];
        yield 'capital letters' => ['// ERROR: InvalidArgument'];
        yield 'a tag' => ['// @error: InvalidArgument'];
        yield 'a space before the colon' => ['// error : InvalidArgument'];
        yield 'an offset' => ['// error@-2: InvalidArgument'];
        yield 'an offset without @' => ['// error+1: InvalidArgument'];
        yield 'a line' => ['// error 12: InvalidArgument'];
        yield 'a condition' => ['// error (PHP >= 8.4): InvalidArgument'];
        yield 'a condition in brackets' => ['// error[8.4]: InvalidArgument'];
        yield 'no colon' => ['// error InvalidArgument'];
        yield 'no colon, a type of one word' => ['// error Trace'];
        yield 'no colon, a type of one letter with a text' => ['# error X "message"'];
        yield 'no colon, a capital letter' => ['// Error InvalidArgument'];
        yield 'no colon, a capital letter, a type of one word first' => ['// Error Trace, InvalidArgument'];
        yield 'no colon, a capital letter, a type of one word last' => ['// Error InvalidArgument, Trace'];
        yield 'no colon, a capital letter, a type of one word with a text' => ['# Error Trace "message"'];
        yield 'a text with a comma and quotes' => ['// errors: InvalidArgument "a, "b" c", Trace'];
        yield 'a sentence after the exact word' => ['// error: invalid state'];
        yield 'a sentence after a capital letter' => ['// Error: invalid state'];
        yield 'a capital letter, a comma at the end' => ['// Error: InvalidArgument,'];
        yield 'a capital letter, two words' => ['// Error: A B'];
        yield 'a capital letter, no items' => ['// Error:'];
        yield 'a capital letter, an open text' => ['// Error: InvalidArgument "expects int'];
        yield 'capital letters, an empty item' => ['# ERROR: A, , B'];
        yield 'a static call after the exact word' => ['// error::clear();'];
        yield 'no colon, a text' => ['// error InvalidArgument "expects int"'];
        yield 'no colon, a list' => ['// error InvalidArgument, MixedArgument'];
        yield 'a semicolon' => ['// error; InvalidArgument'];
        yield 'an equals sign' => ['// error=InvalidArgument'];
        yield 'an equals sign, a list' => ['// error = InvalidArgument, Trace "message"'];
        yield 'an equals sign, a type of one word' => ['// Error = Trace'];
        yield 'an equals sign after a typo' => ['// eror = InvalidArgument'];
        yield 'an equals sign after a typo, a type of one word first' => ['// eror = Trace, InvalidArgument'];
        yield 'a semicolon after a typo' => ['// eror; InvalidArgument'];
        yield 'three slashes' => ['/// error: InvalidArgument'];
        yield 'two hashes' => ['## error: InvalidArgument'];
        yield 'a block comment without a colon' => ['/* error InvalidArgument */'];
        yield 'a docblock of several lines' => ["/**\n * error: InvalidArgument\n */"];
    }

    #[DataProvider('provideOrdinaryComments')]
    public function testOrdinaryCommentsAreNoMarkers(string $comment): void
    {
        self::assertSame([], TestRun::getMarkers("<?php\nf(); " . $comment . "\nf();"));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideOrdinaryComments(): iterable
    {
        yield 'the word alone' => ['// error'];
        yield 'a sentence' => ['// errors are fine here'];
        yield 'a sentence with a colon' => ['// error handling: the plugin has none'];
        yield 'a compound with a colon' => ['// error-prone: the type is lost'];
        yield 'a sentence after an abbreviation' => ['// err: retry'];
        yield 'a sentence after the plural' => ['// errors: what the plugin reports'];
        yield 'a sentence after a typo in the first letter' => ['// eerror: retry'];
        yield 'a number' => ['# errno: 2 (No such file or directory)'];
        yield 'a static call' => ['// Errors::clear();'];
        yield 'a class constant' => ['// Errors::Fatal'];
        yield 'a label without items' => ['// Errors:'];
        yield 'a heading' => ['// Error Handling'];
        yield 'a heading in a block comment' => ['/* Error Codes */'];
        yield 'an assignment' => ['// $error = InvalidArgument::class;'];
        yield 'an assignment to a constant' => ['// ERROR = InvalidArgument::class;'];
        yield 'a comparison' => ['// error == InvalidArgument'];
        yield 'an error number' => ['// errno = ENOENT'];
        yield 'an error number after a hash' => ['# errno = EACCES'];
        yield 'an error number after a colon' => ['// errno: ENOENT'];
        yield 'an error number without a separator' => ['// errno ENOENT'];
        yield 'an error number in an abbreviation' => ['// err = ENOENT'];
        yield 'an error number after a semicolon' => ['// err; ENOENT'];
        yield 'an error number with a text' => ['// err = ENOENT "InvalidArgument"'];
        yield 'a sentence with a type of one word' => ['// error Trace is not reported here'];
        yield 'a sentence with an issue type' => ['// Error InvalidArgument is not reported here'];
        yield 'a sentence with an issue type and a comma' => [
            '// Error InvalidArgument, however, is not reported here',
        ];
        yield 'a sentence with a type and a quote' => ['// error InvalidArgument "expects int" is fine'];
        yield 'a sentence that ends with an issue type' => ['// errors such as InvalidArgument'];
        yield 'an issue type in brackets' => ['// error (see InvalidArgument, below)'];
        yield 'an identifier' => ['// errorHandlerFactory'];
        yield 'the word later in the comment' => ['// no error: InvalidArgument is for others'];
        yield 'another word with a colon' => ['// mirror: InvalidArgument'];
        yield 'another word with a colon and a sentence' => ['// mirror: see below'];
        yield 'a word that is not close to it' => ['// result: InvalidArgument'];
        yield 'a tag of Psalm' => ['/** @return InvalidArgument */'];
        yield 'an attribute' => ['#[Error]'];
    }

    /**
     * @param list<int> $lines that the marker covers
     */
    #[DataProvider('provideCoveredLines')]
    public function testCoveredLines(string $code, array $lines): void
    {
        $markers = TestRun::getMarkers("<?php\n" . $code);
        $covered = array_filter(
            range(1, 9),
            static fn(int $line): bool => TestRun::matchMarkers($markers, [self::issue('b', $line)]) !== [],
        );

        self::assertSame($lines, array_values($covered));
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     * @psalm-pure
     */
    public static function provideCoveredLines(): iterable
    {
        yield 'above a docblock' => ["// error: A\n/**\n * f\n */\nf();\nf();", [3, 4, 5, 6]];
        yield 'above a docblock, with a blank line and a comment' => [
            "// error: A\n\n/** f */\n// f\nf();",
            [4, 5, 6],
        ];
        yield 'above two docblocks' => ["// error: A\n/** f */\n/** f */\nf();", [3, 4, 5]];
        yield 'above a docblock and an attribute' => ["// error: A\n/** f */\n#[B]\nfunction f() {}", [3, 4]];
        yield 'above code with a docblock in it' => ["// error: A\nf(\n/** f */\n1);", [3]];
        yield 'above code, a docblock follows' => ["// error: A\nf();\n/** f */\nf();", [3]];
        yield 'between a docblock and code' => ["/** f */\n// error: A\nf();", [4]];
        yield 'after code, above a docblock' => ["f(); // error: A\n/** f */\nf();", [2]];
        yield 'after a docblock, on its line' => ["/** f */ // error: A\nf();", [2]];
        yield 'after code with a docblock' => ["/** f */\nf(); // error: A", [3]];
        yield 'above a docblock that no code follows' => ["f();\n// error: A\n/** f */", []];
    }

    public function testOneErrorForADocblockAndItsCode(): void
    {
        $markers = TestRun::getMarkers("<?php\n// error: A\n/** f */\nf(); // error: A");

        self::assertSame([0 => 0], TestRun::matchMarkers([$markers[0]], [self::issue('b', 3), self::issue('b', 4)]));
        self::assertCount(2, TestRun::matchMarkers($markers, [self::issue('b', 4), self::issue('b', 3)]));
    }

    /**
     * @param list<int> $lines of the errors
     */
    #[DataProvider('provideErrorsOfTwoMarkers')]
    public function testAMarkerAboveADocblockAndOneAfterIt(array $lines, int $matches): void
    {
        $markers = TestRun::getMarkers("<?php\n// error: A\n/** f */ // error: A\nf();");
        $issues = array_map(static fn(int $line): IssueData => self::issue('b', $line), $lines);

        self::assertCount($matches, TestRun::matchMarkers($markers, $issues));
    }

    /**
     * @return iterable<string, array{list<int>, int}>
     * @psalm-pure
     */
    public static function provideErrorsOfTwoMarkers(): iterable
    {
        yield 'the docblock, then the code' => [[3, 4], 2];
        yield 'the code, then the docblock' => [[4, 3], 2];
        yield 'two of the docblock' => [[3, 3], 2];
        yield 'one of the docblock' => [[3], 1];
        yield 'two of the code, which only the marker above covers' => [[4, 4], 1];
    }

    /**
     * @param list<string> $messages of the errors of type A on the line of the marker
     * @param array<int, int> $matches the item that has each error
     */
    #[DataProvider('provideMatches')]
    public function testMatches(string $marker, array $messages, array $matches): void
    {
        $issues = array_map(self::issue(...), $messages);
        $actual = TestRun::matchMarkers(TestRun::getMarkers("<?php\nf(); // error: " . $marker), $issues);
        ksort($actual);

        self::assertSame($matches, $actual);
    }

    /**
     * @return iterable<string, array{string, list<string>, array<int, int>}>
     * @psalm-pure
     */
    public static function provideMatches(): iterable
    {
        yield 'a part of the message' => ['A "b.c"', ['abc', 'ab.cd'], [1 => 0]];
        yield 'another type' => ['B', ['b'], []];
        yield 'one item for two errors' => ['A', ['b', 'c'], [0]];
        yield 'two items for one error' => ['A, A', ['b'], [0]];
        yield 'the item with a text first' => ['A, A "b"', ['b'], [1]];
        yield 'an item gives its error to one that takes no other' => ['A "b", A "bc"', ['bc', 'b'], [1, 0]];
    }

    public function testOnlyErrorsOfTheLineMatch(): void
    {
        $markers = TestRun::getMarkers("<?php\nf(); // error: A");

        self::assertSame([], TestRun::matchMarkers($markers, [self::issue('b', 3)]));
        self::assertSame([], TestRun::matchMarkers($markers, [self::issue('b', 2, IssueData::SEVERITY_INFO)]));
    }

    /**
     * @param IssueData::SEVERITY_* $severity
     * @psalm-pure
     */
    private static function issue(
        string $message,
        int $line = 2,
        string $severity = IssueData::SEVERITY_ERROR,
    ): IssueData {
        return new IssueData($severity, $line, $line, 'A', $message, 'a.php', '/a.php', '', '', 0, 0, 0, 0, 1, 1);
    }
}
