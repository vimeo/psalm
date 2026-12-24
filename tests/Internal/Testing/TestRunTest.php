<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Testing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Testing\TestRun;

use function array_map;
use function ksort;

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
