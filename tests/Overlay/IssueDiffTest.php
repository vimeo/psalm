<?php

declare(strict_types=1);

namespace Psalm\Tests\Overlay;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Overlay\IssueDiff;
use Psalm\Internal\Overlay\ReferenceIndex;
use Psalm\Tests\TestConfig;

use function array_column;
use function array_map;
use function str_repeat;
use function substr;

/**
 * @psalm-import-type IssueArray from IssueDiff
 */
final class IssueDiffTest extends TestCase
{
    private const FILE = '/project/src/A.php';

    /**
     * @param list<IssueArray> $base
     * @param list<IssueArray> $overlay
     * @param array{string, string} $contents the overlaid file without and with the overlay
     * @param array<string, array<string, array{o: int, s: list<string>}>> $baseline
     * @param list<string> $expected "severity type message @offset" of the new issues
     */
    #[DataProvider('provideCases')]
    #[DataProvider('provideLiteralCases')]
    #[DataProvider('provideMessageCases')]
    #[DataProvider('provideOccurrenceCases')]
    #[DataProvider('provideValueCases')]
    public function testNewIssues(array $base, array $overlay, array $contents, array $baseline, array $expected): void
    {
        $new_issues = IssueDiff::getNewIssues(
            $base,
            $overlay,
            [self::FILE => $contents],
            $baseline,
            new TestConfig(),
        );

        $this->assertSame(
            $expected,
            array_map(
                static fn(array $issue): string => $issue['severity'] . ' ' . $issue['type'] . ' '
                    . $issue['message'] . ' @' . $issue['from'],
                $new_issues,
            ),
        );
    }

    public function testTheBaselineOfTheCallerIsNotUsedUp(): void
    {
        $old = str_repeat('x', 100);
        $baseline = ['src/A.php' => ['InvalidReturnStatement' => ['o' => 2, 's' => ['a', 'b']]]];
        $arguments = [
            [self::issue('InvalidReturnStatement', 'old', 10, 'a')],
            [self::issue('InvalidReturnStatement', 'old', 10, 'a'), self::issue('InvalidReturnStatement', 'new', 80, 'b')],
            [self::FILE => [$old, $old]],
        ];

        // one baseline serves every request of a server
        for ($request = 0; $request < 2; ++$request) {
            $new_issues = IssueDiff::getNewIssues(...$arguments, baseline: $baseline, config: new TestConfig());

            $this->assertSame(['info'], array_map(static fn(array $issue): string => $issue['severity'], $new_issues));
        }
    }

    /**
     * @param list<IssueArray> $recorded the issues of the whole project, of which $base has those of some files
     * @param list<IssueArray> $base
     * @param list<IssueArray> $overlay
     * @param list<string> $expected
     */
    #[DataProvider('provideRecordedCases')]
    public function testIssuesOfFilesThatAreNotAnalysed(
        array $recorded,
        array $base,
        array $overlay,
        array $expected,
    ): void {
        $keys = [];
        foreach ($recorded as $issue) {
            /** @var string $place */
            $place = $issue['group'] ?? $issue['file_path'] . ':' . $issue['from'];
            $keys[ReferenceIndex::getIssueKey($issue['type'], $issue['message'], $place)] = true;
        }
        $old = str_repeat('x', 100);

        $new_issues = IssueDiff::getNewIssues(
            $base,
            $overlay,
            [self::FILE => [$old, str_repeat('y', 10) . $old]],
            [],
            new TestConfig(),
            $keys,
        );

        $this->assertSame(
            $expected,
            array_map(
                static fn(array $issue): string => $issue['file_name'] . ' ' . $issue['message'] . ' @' . $issue['from'],
                $new_issues,
            ),
        );
        $this->assertSame([], array_column($new_issues, 'group'));
    }

    /**
     * @return iterable<string, array{list<IssueArray>, list<IssueArray>, list<IssueArray>, list<string>}>
     * @psalm-pure
     */
    public static function provideRecordedCases(): iterable
    {
        $in_trait = static fn(int $from): array => self::issue('InvalidArgument', 'bad', $from, 'x', 'src/T.php');
        $grouped = static fn(string $file): array => [
            ...self::issue('UndefinedDocblockClass', 'Missing does not exist', 50, 'x', 'src/' . $file),
            'group' => '/project/vendor/V.php:10',
        ];
        $direct = self::issue('UndefinedDocblockClass', 'Missing does not exist', 70);

        yield 'an issue of a trait another class has already is not new' => [
            [$in_trait(50)],
            [],
            [$in_trait(50)],
            [],
        ];

        yield 'an issue at another place of the trait is new' => [
            [$in_trait(50)],
            [$in_trait(50)],
            [$in_trait(50), $in_trait(80)],
            ['src/T.php bad @80'],
        ];

        yield 'an issue that is at another place of the trait instead is not new' => [
            [$in_trait(50)],
            [$in_trait(50)],
            [$in_trait(80)],
            [],
        ];

        yield 'the place says nothing in an overlaid file' => [
            [self::issue('InvalidArgument', 'bad', 50)],
            [],
            [self::issue('InvalidArgument', 'bad', 50)],
            ['src/A.php bad @50'],
        ];

        yield 'an issue reported once for all calls is not new at another one' => [
            [$grouped('Z.php')],
            [],
            [$grouped('a.php')],
            [],
        ];

        yield 'the same issue reported for the code itself is new' => [
            [$grouped('Z.php')],
            [],
            [$grouped('a.php'), $direct],
            ['src/A.php Missing does not exist @70'],
        ];

        $of = static fn(string $file, int $declared_at): array => [
            ...self::issue('UndefinedDocblockClass', 'Missing does not exist', 50, 'x', 'src/' . $file),
            'group' => self::FILE . ':' . $declared_at,
        ];

        yield 'an overlaid declaration that is where another one was does not make the issue of its calls new' => [
            [$of('a.php', 10), $of('b.php', 20)],
            [$of('a.php', 10), $of('b.php', 20)],
            [$of('a.php', 20), $of('b.php', 30)],
            [],
        ];

        yield 'an issue reported once for all calls is not new at another one with an overlaid declaration' => [
            [$of('Z.php', 10)],
            [$of('Z.php', 10)],
            [$of('a.php', 20)],
            [],
        ];

        yield 'an issue reported once for all calls that no call had is new' => [
            [],
            [],
            [$grouped('a.php')],
            ['src/a.php Missing does not exist @50'],
        ];
    }

    public function testTheBaselineDoesNotCoverAnUnsuppressibleIssue(): void
    {
        $config = new TestConfig();
        $config->addUnsuppressibleIssue('InvalidReturnStatement');
        $old = str_repeat('x', 100);

        $new_issues = IssueDiff::getNewIssues(
            [],
            [self::issue('InvalidReturnStatement', 'new', 80, 'b')],
            [self::FILE => [$old, $old]],
            ['src/A.php' => ['InvalidReturnStatement' => ['o' => 1, 's' => ['b']]]],
            $config,
        );

        $this->assertSame(['error'], array_map(static fn(array $issue): string => $issue['severity'], $new_issues));
    }

    /**
     * @return iterable<string, array{list<IssueArray>, list<IssueArray>, array{string, string},
     *     array<string, array<string, array{o: int, s: list<string>}>>, list<string>}>
     * @psalm-pure
     */
    public static function provideCases(): iterable
    {
        $old = str_repeat('x', 100);

        yield 'an issue the lines moved is not new' => [
            [self::issue('InvalidReturnStatement', 'bad', 50)],
            [self::issue('InvalidReturnStatement', 'bad', 60)],
            [$old, str_repeat('y', 10) . $old],
            [],
            [],
        ];

        yield 'an issue the edit rewrote is not new' => [
            [self::issue('InvalidReturnStatement', 'bad', 50, 'a')],
            [self::issue('InvalidReturnStatement', 'bad', 50, 'b')],
            [$old, substr($old, 0, 45) . 'zzzzzzzzzz' . substr($old, 55)],
            [],
            [],
        ];

        yield 'an edit inside a baselined snippet introduces nothing' => [
            [self::issue('InvalidReturnStatement', 'bad', 50, 'return "a";')],
            [self::issue('InvalidReturnStatement', 'bad', 50, 'return "b";')],
            [$old, substr($old, 0, 45) . 'zzzzzzzzzz' . substr($old, 55)],
            ['src/A.php' => ['InvalidReturnStatement' => ['o' => 1, 's' => ['return "a";']]]],
            [],
        ];

        yield 'one more occurrence is new, the one that was not there' => [
            [self::issue('InvalidReturnStatement', 'bad', 10)],
            [self::issue('InvalidReturnStatement', 'bad', 10), self::issue('InvalidReturnStatement', 'bad', 80)],
            [$old, substr($old, 0, 70) . 'zz' . substr($old, 72)],
            [],
            ['error InvalidReturnStatement bad @80'],
        ];

        yield 'an issue that moved inside the edit is not new' => [
            [self::issue('InvalidReturnStatement', 'bad', 20)],
            [self::issue('InvalidReturnStatement', 'bad', 40)],
            [$old, substr($old, 0, 10) . str_repeat('z', 50) . substr($old, 60)],
            [],
            [],
        ];

        yield 'the baseline covers what was there first' => [
            [self::issue('InvalidReturnStatement', 'old', 10, 'a')],
            [self::issue('InvalidReturnStatement', 'old', 10, 'a'), self::issue('InvalidReturnStatement', 'new', 80, 'b')],
            [$old, $old],
            ['src/A.php' => ['InvalidReturnStatement' => ['o' => 1, 's' => ['a', 'b']]]],
            // the count of the entry is spent on the old issue: the snippet list no longer matches
            ['error InvalidReturnStatement new @80'],
        ];

        yield 'a new issue takes a spare baseline entry' => [
            [self::issue('InvalidReturnStatement', 'old', 10, 'a')],
            [self::issue('InvalidReturnStatement', 'old', 10, 'a'), self::issue('InvalidReturnStatement', 'new', 80, 'b')],
            [$old, $old],
            ['src/A.php' => ['InvalidReturnStatement' => ['o' => 2, 's' => ['a', 'b']]]],
            ['info InvalidReturnStatement new @80'],
        ];

        yield 'a new issue never takes the entry of an old one' => [
            [self::issue('InvalidReturnStatement', 'old', 90, 'a')],
            [self::issue('InvalidReturnStatement', 'new', 10, 'a'), self::issue('InvalidReturnStatement', 'old', 90, 'a')],
            [$old, $old],
            ['src/A.php' => ['InvalidReturnStatement' => ['o' => 1, 's' => ['a']]]],
            ['error InvalidReturnStatement new @10'],
        ];

        yield 'bookkeeping issues are never new' => [
            [],
            [self::issue('UnusedPsalmSuppress', 'unused', 10), self::issue('UnusedBaselineEntry', 'unused', 0)],
            [$old, $old],
            [],
            [],
        ];
    }

    /**
     * @return iterable<string, array{list<IssueArray>, list<IssueArray>, array{string, string},
     *     array<string, array<string, array{o: int, s: list<string>}>>, list<string>}>
     * @psalm-pure
     */
    public static function provideLiteralCases(): iterable
    {
        $old = str_repeat('x', 100);
        foreach (['' => [], ', the old one in the baseline' => ["'old'"]] as $suffix => $snippets) {
            $baseline = $snippets
                ? ['src/A.php' => ['InvalidScalarArgument' => ['o' => 1, 's' => $snippets]]]
                : [];

            yield 'another literal before an old one inside the edit is the new one' . $suffix => [
                [self::issue('InvalidScalarArgument', self::argument('old'), 50, "'old'")],
                [
                    self::issue('InvalidScalarArgument', self::argument('new'), 30, "'new'"),
                    self::issue('InvalidScalarArgument', self::argument('old'), 70, "'old'"),
                ],
                [$old, substr($old, 0, 20) . str_repeat('z', 60) . substr($old, 60)],
                $baseline,
                ['error InvalidScalarArgument ' . self::argument('new') . ' @30'],
            ];

            yield 'another literal where an old one was is the new one' . $suffix => [
                [self::issue('InvalidScalarArgument', self::argument('old'), 50, "'old'")],
                [
                    self::issue('InvalidScalarArgument', self::argument('new'), 50, "'new'"),
                    self::issue('InvalidScalarArgument', self::argument('old'), 60, "'old'"),
                ],
                [$old, substr($old, 0, 51) . str_repeat('z', 10) . substr($old, 51)],
                $baseline,
                ['error InvalidScalarArgument ' . self::argument('new') . ' @50'],
            ];
        }

        // `h('old'); $x = 'old'; h($x);` to `h('old'); h('new'); $x = 'other'; h($x);`, with and without a comment
        // before it
        foreach (['' => [25, 10], ', without a comment' => [20, 30]] as $suffix => [$offset, $prefix]) {
            yield 'an old issue inside the edit leaves the one after it its place' . $suffix => [
                [
                    self::issue('InvalidScalarArgument', self::argument('old'), 20, "'old'"),
                    self::issue('InvalidScalarArgument', self::argument('old'), 70, '$x'),
                ],
                [
                    self::issue('InvalidScalarArgument', self::argument('old'), $offset, "'old'"),
                    self::issue('InvalidScalarArgument', self::argument('new'), 40, "'new'"),
                    self::issue('InvalidScalarArgument', self::argument('other'), 90, '$x'),
                ],
                [$old, substr($old, 0, $prefix) . str_repeat('z', 60) . substr($old, $prefix + 40)],
                ['src/A.php' => ['InvalidScalarArgument' => ['o' => 1, 's' => ["'new'"]]]],
                ['info InvalidScalarArgument ' . self::argument('new') . ' @40'],
            ];
        }
    }

    /**
     * Which one of the occurrences is the new one
     *
     * @return iterable<string, array{list<IssueArray>, list<IssueArray>, array{string, string},
     *     array<string, array<string, array{o: int, s: list<string>}>>, list<string>}>
     * @psalm-pure
     */
    public static function provideOccurrenceCases(): iterable
    {
        $old = str_repeat('x', 100);

        // `$x = 'old'; h($x);` to `$x = 'other'; h('old'); h($x);`
        yield 'a new issue with the message of an old one that kept its place is the new one' => [
            [self::issue('InvalidScalarArgument', self::argument('old'), 50, '$x')],
            [
                self::issue('InvalidScalarArgument', self::argument('old'), 40, "'old'"),
                self::issue('InvalidScalarArgument', self::argument('other'), 60, '$x'),
            ],
            [$old, substr($old, 0, 30) . str_repeat('z', 20) . substr($old, 40)],
            ['src/A.php' => ['InvalidScalarArgument' => ['o' => 1, 's' => ["'old'"]]]],
            ['info InvalidScalarArgument ' . self::argument('old') . ' @40'],
        ];

        // `h($x);` to `h($y); h($x);`
        yield 'new code before old code with the same message is the new one' => [
            [self::issue('InvalidScalarArgument', self::argument('old'), 50, '$x')],
            [
                self::issue('InvalidScalarArgument', self::argument('old'), 50, '$y'),
                self::issue('InvalidScalarArgument', self::argument('old'), 60, '$x'),
            ],
            [$old, substr($old, 0, 51) . str_repeat('z', 10) . substr($old, 51)],
            [],
            ['error InvalidScalarArgument ' . self::argument('old') . ' @50'],
        ];

        // `$x = 'old'; h($x);` to `$x = 'other'; h('old'); h($x); // comment`
        yield 'a new issue with the message of an old one inside the edit is the new one' => [
            [self::issue('InvalidScalarArgument', self::argument('old'), 50, '$x')],
            [
                self::issue('InvalidScalarArgument', self::argument('old'), 40, "'old'"),
                self::issue('InvalidScalarArgument', self::argument('other'), 60, '$x'),
            ],
            [$old, substr($old, 0, 30) . str_repeat('z', 50) . substr($old, 60)],
            [],
            ['error InvalidScalarArgument ' . self::argument('old') . ' @40'],
        ];

        // the same code in a function after it, which ends like the old one
        yield 'the same code with another literal after an old one is the new one' => [
            [self::issue('InvalidScalarArgument', self::argument('old'), 50, '$x')],
            [
                self::issue('InvalidScalarArgument', self::argument('old'), 50, '$x'),
                self::issue('InvalidScalarArgument', self::argument('new'), 80, '$x'),
            ],
            [$old, substr($old, 0, 40) . str_repeat('z', 30) . substr($old, 40)],
            [],
            ['error InvalidScalarArgument ' . self::argument('new') . ' @80'],
        ];

        yield 'an old issue with a rewritten literal stays where it is' => [
            [self::issue('InvalidScalarArgument', self::argument('a'), 10)],
            [
                self::issue('InvalidScalarArgument', self::argument('b'), 10),
                self::issue('InvalidScalarArgument', self::argument('c'), 80),
            ],
            [$old, substr($old, 0, 12) . str_repeat('z', 70) . substr($old, 82)],
            [],
            ['error InvalidScalarArgument ' . self::argument('c') . ' @80'],
        ];
    }

    /**
     * Positions and generated names a message quotes, and what only looks like one
     *
     * @return iterable<string, array{list<IssueArray>, list<IssueArray>, array{string, string},
     *     array<string, array<string, array{o: int, s: list<string>}>>, list<string>}>
     * @psalm-pure
     */
    public static function provideMessageCases(): iterable
    {
        $old = str_repeat('x', 100);

        yield 'a line quoted in the message does not make it new' => [
            [self::issue('PossiblyUndefinedVariable', 'Possibly undefined variable $a, first seen on line 3', 50)],
            [self::issue('PossiblyUndefinedVariable', 'Possibly undefined variable $a, first seen on line 5', 60)],
            [$old, "\n\n" . str_repeat('y', 8) . $old],
            [],
            [],
        ];

        yield 'another variable is new' => [
            [self::issue('PossiblyUndefinedVariable', 'Possibly undefined variable $a, first seen on line 3', 50)],
            [self::issue('PossiblyUndefinedVariable', 'Possibly undefined variable $b, first seen on line 3', 50)],
            [$old, $old],
            [],
            ['error PossiblyUndefinedVariable Possibly undefined variable $b, first seen on line 3 @50'],
        ];

        yield 'a line quoted for a global variable does not make it new' => [
            [self::issue('PossiblyUndefinedGlobalVariable', 'Possibly undefined global variable $a, first seen on line 3', 50)],
            [self::issue('PossiblyUndefinedGlobalVariable', 'Possibly undefined global variable $a, first seen on line 4', 60)],
            [$old, "\n" . str_repeat('y', 9) . $old],
            [],
            [],
        ];

        yield 'a parse error the lines moved is not new' => [
            [self::issue('ParseError', "Syntax error, unexpected '}' on line 6", 50)],
            [self::issue('ParseError', "Syntax error, unexpected '}' on line 7", 60)],
            [$old, "\n" . str_repeat('y', 9) . $old],
            [],
            [],
        ];

        yield 'an anonymous class the lines moved is not new' => [
            [self::issue('UndefinedMethod', 'Method App\_project_src_A_php_3_40::f does not exist', 50)],
            [self::issue('UndefinedMethod', 'Method App\_project_src_A_php_4_50::f does not exist', 60)],
            [$old, "\n" . str_repeat('y', 9) . $old],
            [],
            [],
        ];

        yield 'a class named like an anonymous class is new' => [
            [self::issue('UndefinedClass', 'Class App\foo_php_1_2 does not exist', 50)],
            [self::issue('UndefinedClass', 'Class App\foo_php_1_3 does not exist', 50)],
            [$old, $old],
            [],
            ['error UndefinedClass Class App\foo_php_1_3 does not exist @50'],
        ];

        yield 'the subject of a switch the lines moved is not new' => [
            [self::issue('DocblockTypeContradiction', "Docblock-defined type 'b' for \$__tmp_switch__172 is never 'q'", 50)],
            [self::issue('DocblockTypeContradiction', "Docblock-defined type 'b' for \$__tmp_switch__173 is never 'q'", 51)],
            [$old, 'y' . $old],
            [],
            [],
        ];

        yield 'an item of array_filter the lines moved is not new' => [
            [self::issue('DocblockTypeContradiction', 'Docblock-defined type string for '
                . '$__fake_205_array_var__[$__fake_205_offset_var__] is never int', 50)],
            [self::issue('DocblockTypeContradiction', 'Docblock-defined type string for '
                . '$__fake_208_array_var__[$__fake_208_offset_var__] is never int', 53)],
            [$old, 'yyy' . $old],
            [],
            [],
        ];

        yield 'a type variable with another number is not new' => [
            [self::issue('InvalidArgument', "Argument 1 of App\ti expects int, but App\Coll<`_1:'x'|1> provided", 50)],
            [self::issue('InvalidArgument', "Argument 1 of App\ti expects int, but App\Coll<`_0:'x'|1> provided", 40)],
            [$old, substr($old, 10)],
            [],
            [],
        ];
    }

    /**
     * The values a message quotes, and what makes it another issue
     *
     * @return iterable<string, array{list<IssueArray>, list<IssueArray>, array{string, string},
     *     array<string, array<string, array{o: int, s: list<string>}>>, list<string>}>
     * @psalm-pure
     */
    public static function provideValueCases(): iterable
    {
        $old = str_repeat('x', 100);

        $value_changes = [
            'another string literal is not new' => [
                'InvalidReturnStatement',
                "The inferred type ''1'' does not match the declared return type 'int' for App\K::f",
                "The inferred type ''2'' does not match the declared return type 'int' for App\K::f",
            ],
            'another string literal in the return type message is not new' => [
                'InvalidReturnType',
                "The declared return type 'int' for App\K::f is incorrect, got ''1''",
                "The declared return type 'int' for App\K::f is incorrect, got ''2''",
            ],
            'a string literal without a control character is not new' => [
                'InvalidReturnType',
                "The declared return type 'int' for App\K::f is incorrect, got '\"foo\\nx\"'",
                "The declared return type 'int' for App\K::f is incorrect, got ''x''",
            ],
            'a string literal that starts with a space is not new' => [
                'InvalidReturnStatement',
                "The inferred type ''foo bar'' does not match the declared return type 'int' for App\K::f",
                "The inferred type '' bar'' does not match the declared return type 'int' for App\K::f",
            ],
            'another path in a nullable type is not new' => [
                'InvalidNullableReturnType',
                "The declared return type 'string' for App\K::f is not nullable, but ''/bar'|null' contains null",
                "The declared return type 'string' for App\K::f is not nullable, but ''/foo'|null' contains null",
            ],
            'another path in a falsable type is not new' => [
                'InvalidFalsableReturnType',
                "The declared return type 'string' for App\K::f does not allow false, but ''/bar'|false' contains false",
                "The declared return type 'string' for App\K::f does not allow false, but ''/foo'|false' contains false",
            ],
            'another literal in a nullable type of a property is not new' => [
                'PossiblyNullPropertyAssignmentValue',
                "\$this->p with non-nullable declared type 'string' cannot be assigned nullable type '''|null'",
                "\$this->p with non-nullable declared type 'string' cannot be assigned nullable type ''x'|null'",
            ],
            'another path in a falsable type of a property is not new' => [
                'PossiblyFalsePropertyAssignmentValue',
                "\$this->p with non-falsable declared type 'string' cannot be assigned possibly false type ''/a'|false'",
                "\$this->p with non-falsable declared type 'string' cannot be assigned possibly false type ''/b'|false'",
            ],
            'another path in a possibly different type of a property is not new' => [
                'PossiblyInvalidPropertyAssignmentValue',
                "\$this->p with declared type 'int' cannot be assigned possibly different type ''/x'|1'",
                "\$this->p with declared type 'int' cannot be assigned possibly different type '''|1'",
            ],
            'another path in a parent type of a property is not new' => [
                'PropertyTypeCoercion',
                "\$this->c expects 'class-string<App\P>',  parent type ''/x'|class-string' provided",
                "\$this->c expects 'class-string<App\P>',  parent type '''|class-string' provided",
            ],
            'another literal that is no object is not new' => [
                'InvalidPropertyAssignment',
                "\$x with non-object type ''/foo'' cannot treated as an object",
                "\$x with non-object type '''' cannot treated as an object",
            ],
            'another path in a possibly null type is not new' => [
                'PossiblyNullPropertyAssignment',
                "\$x with possibly null type ''/foo'|null' cannot be assigned to",
                "\$x with possibly null type ''/bar'|null' cannot be assigned to",
            ],
            'another possibly undefined array offset is not new' => [
                'PossiblyUndefinedStringArrayOffset',
                "Possibly undefined array offset ''/x'' is risky given expected type 'string'. "
                    . 'Consider using isset beforehand.',
                "Possibly undefined array offset '''' is risky given expected type 'string'. "
                    . 'Consider using isset beforehand.',
            ],
            'an empty string literal is not new' => [
                'InvalidScalarArgument',
                "Argument 1 of App\\ti expects int, but 'it\\'s' provided",
                "Argument 1 of App\\ti expects int, but '' provided",
            ],
            'another string literal in a shape is not new' => [
                'InvalidReturnStatement',
                "The inferred type 'array{a: 'x'}' does not match the declared return type 'int' for App\K::f",
                "The inferred type 'array{a: ' - y'}' does not match the declared return type 'int' for App\K::f",
            ],
            'another string literal in the explanation of a mismatch is not new' => [
                'InvalidArgument',
                "Argument 1 of App\sh expects array{a: int, b: int}, but array{a: 'x', b: 'x'} provided\n"
                    . "  offsets 'a', 'b' expect int, 'x' provided",
                "Argument 1 of App\sh expects array{a: int, b: int}, but array{a: 'x', b: 'y'} provided\n"
                    . "  offset 'a' expects int, 'x' provided\n"
                    . "  offset 'b' expects int, 'y' provided",
            ],
            'another string literal with a line break in a condition is not new' => [
                'ParadoxicalCondition',
                "Condition (\$s is string(a\nb)) contradicts a previously-established condition (\$s is not string(a\nb))",
                "Condition (\$s is string(a\nc)) contradicts a previously-established condition (\$s is not string(a\nc))",
            ],
            'another int literal is not new' => [
                'InvalidReturnStatement',
                "The inferred type '5' does not match the declared return type 'string' for App\K::f",
                "The inferred type '6' does not match the declared return type 'string' for App\K::f",
            ],
            'a negative int literal is not new' => [
                'InvalidReturnType',
                "The declared return type 'string' for App\K::f is incorrect, got '5'",
                "The declared return type 'string' for App\K::f is incorrect, got '-5'",
            ],
            'another float literal is not new' => [
                'InvalidScalarArgument',
                'Argument 1 of App\ti expects int, but float(1) provided',
                'Argument 1 of App\ti expects int, but float(1.5E+30) provided',
            ],
            'a union of fewer int literals is not new' => [
                'InvalidReturnStatement',
                "The inferred type '1|2' does not match the declared return type 'string' for App\K::f",
                "The inferred type '2' does not match the declared return type 'string' for App\K::f",
            ],
            'a union of fewer string literals is not new' => [
                'InvalidReturnStatement',
                "The inferred type ''a'|'b'' does not match the declared return type 'int' for App\K::f",
                "The inferred type ''b'' does not match the declared return type 'int' for App\K::f",
            ],
            'another bound of an int range is not new' => [
                'InvalidArgument',
                'Argument 1 of App\tl expects 1|2, but int<6, max> provided',
                'Argument 1 of App\tl expects 1|2, but int<5, max> provided',
            ],
            'one of the booleans is not new' => [
                'InvalidScalarArgument',
                'Argument 1 of App\ti expects int, but bool provided',
                'Argument 1 of App\ti expects int, but true provided',
            ],
            'another string literal in a condition is not new' => [
                'ParadoxicalCondition',
                'Condition ($s is string(a)) contradicts a previously-established condition ($s is not string(a))',
                'Condition ($s is string(b)) contradicts a previously-established condition ($s is not string(b))',
            ],
            'another array offset of a variable is not new' => [
                'RedundantConditionGivenDocblockType',
                "Docblock-defined type 1 for \$a['k-a'] is always 1",
                "Docblock-defined type 1 for \$a['k-b'] is always 1",
            ],
            'another literal of a type variable is not new' => [
                'InvalidArgument',
                'Argument 1 of App\ti expects int, but App\Coll<`_0:5|7> provided',
                'Argument 1 of App\ti expects int, but App\Coll<`_0:6|7> provided',
            ],
            'another size of a complex method is not new' => [
                'ComplexMethod',
                'This method’s complexity is greater than the project limit '
                    . '(method graph size = 743, average path length = 148)',
                'This method’s complexity is greater than the project limit '
                    . '(method graph size = 774, average path length = 142)',
            ],
            'another position of a reference is not new' => [
                'ReferenceReusedFromConfusingScope',
                '$r is possibly a reference defined at src/A.php:3:41. '
                    . 'Reusing this variable may cause the referenced value to change.',
                '$r is possibly a reference defined at src/A.php:4:21. '
                    . 'Reusing this variable may cause the referenced value to change.',
            ],
            'another string literal of a constant is not new' => [
                'InvalidConstantAssignmentValue',
                "App\A::B with declared type int cannot be assigned type 'a'",
                "App\A::B with declared type int cannot be assigned type 'b'",
            ],
            'another number of arguments is not new' => [
                'TooManyArguments',
                'Too many arguments for App\ti - expecting 1 but saw 3',
                'Too many arguments for App\ti - expecting 1 but saw 2',
            ],
        ];

        foreach ($value_changes as $name => [$type, $base, $overlay]) {
            yield $name => [[self::issue($type, $base, 50)], [self::issue($type, $overlay, 50)], [$old, $old], [], []];
        }

        yield 'a literal that makes it another type of issue is new' => [
            [self::issue(
                'InvalidReturnStatement',
                "The inferred type 'true' does not match the declared return type 'string' for App\K::f",
                50,
            )],
            [self::issue(
                'FalsableReturnStatement',
                "The declared return type 'string' for App\K::f does not allow false, but the function returns 'false'",
                50,
            )],
            [$old, $old],
            [],
            ["error FalsableReturnStatement The declared return type 'string' for App\K::f does not allow false, "
                . "but the function returns 'false' @50"],
        ];

        yield 'one more issue with another literal is new, the one that was not there' => [
            [self::issue('InvalidScalarArgument', "Argument 1 of App\\ti expects int, but 'a' provided", 50)],
            [
                self::issue('InvalidScalarArgument', "Argument 1 of App\\ti expects int, but 'b' provided", 10),
                self::issue('InvalidScalarArgument', "Argument 1 of App\\ti expects int, but 'a' provided", 50),
            ],
            [$old, substr($old, 0, 5) . str_repeat('z', 10) . substr($old, 15)],
            [],
            ["error InvalidScalarArgument Argument 1 of App\\ti expects int, but 'b' provided @10"],
        ];

        $other_issues = [
            'another argument is new' => [
                'InvalidScalarArgument',
                "Argument 1 of App\h expects int, but 'x' provided",
                "Argument 2 of App\h expects int, but 'x' provided",
            ],
            'another class is new' => [
                'InvalidReturnType',
                "The declared return type 'int' for App\K::f is incorrect, got 'stdClass'",
                "The declared return type 'int' for App\K::f is incorrect, got 'ArrayObject'",
            ],
            'another type is new' => [
                'InvalidReturnType',
                "The declared return type 'stdClass' for App\K::f is incorrect, got 'string'",
                "The declared return type 'stdClass' for App\K::f is incorrect, got 'int'",
            ],
            'another type in a message with an explanation is new' => [
                'InvalidArgument',
                "Argument 1 of App\sh expects array{a: int}, but array{a: 'x'} provided\n"
                    . "  offset 'a' expects int, 'x' provided",
                "Argument 1 of App\sh expects array{a: int}, but array{a: null} provided\n"
                    . "  offset 'a' expects int, null provided",
            ],
            'another type in a union is new' => [
                'NullableReturnStatement',
                "The declared return type 'string' for App\K::f is not nullable, but the function returns 'null|string'",
                "The declared return type 'string' for App\K::f is not nullable, but the function returns 'null|int'",
            ],
            'another type assigned to a property is new' => [
                'InvalidPropertyAssignmentValue',
                "\$k->p with declared type 'int' cannot be assigned type 'string'",
                "\$k->p with declared type 'int' cannot be assigned type 'stdClass'",
            ],
            'another type of literal is new' => [
                'InvalidArgument',
                "Argument 1 of App\\tl expects array<never, never>, but '1' provided",
                'Argument 1 of App\tl expects array<never, never>, but 1 provided',
            ],
            'another property is new' => [
                'InvalidPropertyAssignmentValue',
                "\$k->p1 with declared type 'int' cannot be assigned type ''x''",
                "\$k->p2 with declared type 'int' cannot be assigned type ''x''",
            ],
            'another method is new' => [
                'UndefinedMethod',
                'Method App\K::a1 does not exist',
                'Method App\K::a2 does not exist',
            ],
        ];

        foreach ($other_issues as $name => [$type, $base, $overlay]) {
            yield $name => [
                [self::issue($type, $base, 50)],
                [self::issue($type, $overlay, 50)],
                [$old, $old],
                [],
                ['error ' . $type . ' ' . $overlay . ' @50'],
            ];
        }
    }

    #[DataProvider('provideMessages')]
    public function testMessageNormalization(string $message, string $expected): void
    {
        $this->assertSame(
            $expected,
            IssueDiff::normalizeMessage($message, IssueDiff::getGeneratedNames([self::FILE])),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideMessages(): iterable
    {
        yield 'first seen on line' => [
            'Possibly undefined variable $a, first seen on line 12',
            'Possibly undefined variable $a, first seen on line #',
        ];

        yield 'closure id' => [
            'Closure /project/src/a.php:12:345:-:closure has no return type',
            'Closure /project/src/a.php:#:#:-:closure has no return type',
        ];

        yield 'anonymous class' => [
            'Class App\_project_src_A_php_12_345 is never used',
            'Class App\_project_src_A_php_#_# is never used',
        ];

        yield 'anonymous class in lower case' => [
            'Method app\_project_src_a_php_12_345::f does not exist',
            'Method app\_project_src_a_php_#_#::f does not exist',
        ];

        yield 'class named like an anonymous class' => [
            'Class App\foo_php_1_2 does not exist',
            'Class App\foo_php_1_2 does not exist',
        ];

        yield 'line of a parse error' => [
            "Syntax error, unexpected '}' on line 6",
            "Syntax error, unexpected '#' on line #",
        ];

        yield 'literals of an expected and a provided type' => [
            "Argument 1 of f expects 'a'|'b', but 'c'|int|2|3 provided",
            "Argument 1 of f expects '#', but '#'|int|# provided",
        ];

        yield 'types of a property' => [
            "\$k->p with declared type ''a'|int' cannot be assigned type 'stdClass'",
            "\$k->p with declared type ''#'|int' cannot be assigned type 'stdClass'",
        ];

        yield 'two types with only a comma between them' => [
            "\$a->p expects 'array<int, ', '>|string', ''/foo'|App\S' provided with a __toString method",
            "\$a->p expects 'array<int, '#'>|string', inferred type ''#'|App\S' provided with a __toString method",
        ];

        yield 'an unquoted and a quoted type with only a comma between them' => [
            "Left side of concat op expects string, 'App\S|string' provided with a __toString method",
            "Left side of concat op expects string, inferred type 'App\S|string' provided with a __toString method",
        ];

        yield 'punctuation after a comma in a type' => [
            "The declared return type 'array<string, int>' for App\K::f is incorrect, got 'array<string, ','|'|'>'",
            "The declared return type 'array<string, int>' for App\K::f is incorrect, got 'array<string, '#'>'",
        ];

        yield 'a space and a comma in a type that is nullable' => [
            "\$a->p with declared type 'string' cannot be assigned type 'list{int, ' '|', '|null}'",
            "\$a->p with declared type 'string' cannot be assigned type 'list{int, '#'|null}'",
        ];

        yield 'types of a docblock and a signature' => [
            "Parameter \$x has wrong type 'string', should be 'int'",
            "Parameter \$x has wrong type 'string', should be 'int'",
        ];

        yield 'types of a method and the one it implements' => [
            "Argument 1 of App\B::f has the more specific type ''a'', expecting 'string' as defined by App\A::f",
            "Argument 1 of App\B::f has the more specific type ''#', expecting 'string' as defined by App\A::f",
        ];

        yield 'type after the method it is of' => [
            "The inherited return type 'int' for App\A::f is different to the implemented return type for App\B::f 'bool'",
            "The inherited return type 'int' for App\A::f is different to the implemented return type for App\B::f 'bool'",
        ];

        yield 'types without quotes of an overload and its signature' => [
            "The type 'a'|'b' of parameter \$x of an @psalm-overload of App\K::f is not accepted by its signature,"
                . " which declares 'json'|'xml'",
            "The type '#' of parameter \$x of an @psalm-overload of App\K::f is not accepted by its signature,"
                . " which declares '#'",
        ];

        yield 'return types without quotes of an overload and its signature' => [
            "The return type 'a'|'b' of an @psalm-overload of App\K::f is not contained by the declared one, 'json'",
            "The return type '#' of an @psalm-overload of App\K::f is not contained by the declared one, '#'",
        ];

        yield 'return type without quotes' => [
            "Not all code paths of App\K::f end in a return statement, return type 'json'|'xml' expected",
            "Not all code paths of App\K::f end in a return statement, return type '#' expected",
        ];

        yield 'types without quotes of a constant' => [
            "App\K::LIMIT with declared type 'a'|'b' cannot be assigned type 'json'",
            "App\K::LIMIT '#' '#'",
        ];

        yield 'types without quotes of a static variable' => [
            "\$cache of type 'a'|'b' cannot be assigned type 'json'",
            "\$cache of '#' '#'",
        ];

        yield 'type without quotes of a static variable whose name is not ASCII' => [
            "\$caché of type 'ok' cannot be assigned type 'a'",
            "\$caché of '#' '#'",
        ];

        yield 'class whose name does not end in ASCII' => [
            "\$a->p with declared type 'Café' cannot be assigned type ''/foo''",
            "\$a->p with declared type 'Café' cannot be assigned type ''#'",
        ];

        yield 'literal that looks like the message about a constant' => [
            "\$a->p with declared type 'array{key: 'A::B type x'}' cannot be assigned type 'int'",
            "\$a->p with declared type 'array{key: '#'}' cannot be assigned type 'int'",
        ];

        yield 'types without quotes of an argument' => [
            "Argument 1 of App\K::f expects 'json'|'xml', but 'a' provided",
            "Argument 1 of App\K::f expects '#', but '#' provided",
        ];

        yield 'templated classname' => [
            "Invalid templated classname 'string'",
            "Invalid templated classname 'string'",
        ];

        yield 'expected type without quotes' => [
            "Argument 1 of f cannot be mixed, expecting 'a'|'b'",
            "Argument 1 of f cannot be mixed, expecting '#'",
        ];

        yield 'keys quoted as they are' => [
            "Cannot access value on variable \$a using offset value of 'it's App\B', expecting 'can't', 1 or 'c\d'",
            "Cannot access value on variable \$a using offset value of '#', expecting '#'",
        ];

        yield 'key declared twice' => [
            "Key 'it's App\B' already exists on array",
            "Key '#' already exists on array",
        ];

        yield 'an empty literal, or one that ends like a type, before a type that starts with a literal' => [
            "The inferred type '', '' does not match the declared return type ''a'|'b'' for App\K::f",
            "The inferred type ''#' does not match the declared return type ''#' for App\K::f",
        ];

        yield 'a union of punctuation' => [
            "Argument 1 of f expects 'a'|'b', but ','|':' provided",
            "Argument 1 of f expects '#', but '#' provided",
        ];

        yield 'a union of nothing and punctuation' => [
            "Argument 1 of f expects 'a'|'b', but ''|':' provided",
            "Argument 1 of f expects '#', but '#' provided",
        ];

        yield 'a bar as the first literal of a type quoted after other words' => [
            "\$a->p with declared type ''a'|'b'' cannot be assigned type ''|'|5'",
            "\$a->p with declared type ''#' cannot be assigned type ''#'|#'",
        ];

        yield 'a quoted class is no literal' => [
            "Argument 1 of f has wrong type 'App\S1', expecting 'App\S2|null'",
            "Argument 1 of f has wrong type 'App\S1', expecting 'App\S2|null'",
        ];

        yield 'a class as an array key' => [
            "Argument 1 of f expects int, but array{'App\\\\Foo'::class: 1, 'b c': true} provided",
            "Argument 1 of f expects int, but array{'App\\\\Foo'::class: #, '#': bool} provided",
        ];
    }

    /**
     * @psalm-pure
     */
    private static function argument(string $literal): string
    {
        return "Argument 1 of App\\ti expects int, but '" . $literal . "' provided";
    }

    /**
     * @return IssueArray
     * @psalm-pure
     */
    private static function issue(
        string $type,
        string $message,
        int $from,
        string $selected_text = 'x',
        string $file_name = 'src/A.php',
    ): array {
        return [
            'severity' => 'error',
            'type' => $type,
            'message' => $message,
            'file_name' => $file_name,
            'file_path' => '/project/' . $file_name,
            'selected_text' => $selected_text,
            'from' => $from,
            'line_from' => 1,
        ];
    }
}
