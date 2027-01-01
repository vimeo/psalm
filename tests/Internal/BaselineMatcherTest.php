<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use PHPUnit\Framework\TestCase;
use Psalm\Internal\BaselineMatcher;
use Psalm\Tests\TestConfig;

use function array_keys;

final class BaselineMatcherTest extends TestCase
{
    public function testTheSnippetPicksTheEntry(): void
    {
        $baseline = ['src/A.php' => ['UndefinedFunction' => ['o' => 2, 's' => ['a()', 'b()']]]];
        $config = new TestConfig();

        self::assertTrue(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', " b()\r\n"));
        self::assertFalse(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'c()'));
        self::assertSame(['src/A.php' => ['UndefinedFunction' => ['o' => 1, 's' => ['a()']]]], $baseline);
    }

    public function testAnEntryWithACharacterXmlForbidsCoversTheIssueWithTheCharacter(): void
    {
        $baseline = ['src/A.php' => ['InvalidScalarArgument' => ['o' => 1, 's' => ["\"a\u{FFFD}\""]]]];
        $config = new TestConfig();

        self::assertTrue(
            BaselineMatcher::consume($config, $baseline, 'src/A.php', 'InvalidScalarArgument', "\"a\x1b\""),
        );
    }

    public function testAnEntryWithInvalidUtf8CoversTheIssue(): void
    {
        $baseline = ['src/A.php' => ['InvalidScalarArgument' => ['o' => 1, 's' => ["\"caf\u{FFFD}\""]]]];

        self::assertTrue(
            BaselineMatcher::consume(new TestConfig(), $baseline, 'src/A.php', 'InvalidScalarArgument', "\"caf\xe9\""),
        );
    }

    public function testACharacterXmlForbidsAtTheEdgeOfTheSnippetIsTrimmedBeforeItIsReplaced(): void
    {
        $baseline = ['src/A.php' => ['UndefinedFunction' => ['o' => 1, 's' => ['foo']]]];

        self::assertTrue(
            BaselineMatcher::consume(new TestConfig(), $baseline, 'src/A.php', 'UndefinedFunction', "\0foo\x0B"),
        );
    }

    public function testEachEntryCoversOneIssue(): void
    {
        $baseline = ['src/A.php' => ['UndefinedFunction' => ['o' => 1, 's' => ['a()']]]];
        $config = new TestConfig();

        self::assertTrue(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'a()'));
        self::assertFalse(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'a()'));
    }

    public function testAnEntryWithoutAllItsSnippetsCoversAnyIssueOfItsTypeUntilItsCountIsUsedUp(): void
    {
        $baseline = ['src/A.php' => ['UndefinedFunction' => ['o' => 2, 's' => ['a()']]]];
        $config = new TestConfig();

        self::assertTrue(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'x()'));
        self::assertTrue(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'y()'));
        self::assertFalse(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'a()'));
        self::assertSame(['src/A.php' => ['UndefinedFunction' => ['o' => 0, 's' => []]]], $baseline);
    }

    public function testAnEntryCoversTheIssuesItsTypeWasSplitInto(): void
    {
        $baseline = ['src/A.php' => [
            'InvalidReturnStatement' => ['o' => 1, 's' => ['$a']],
            'PossiblyInvalidReturnStatement' => ['o' => 1, 's' => ['$a']],
        ]];
        $config = new TestConfig();
        $type = 'PossiblyInvalidReturnStatement';

        self::assertFalse(BaselineMatcher::consume($config, $baseline, 'src/A.php', $type, '$b'));
        self::assertTrue(BaselineMatcher::consume($config, $baseline, 'src/A.php', $type, '$a'));
        self::assertSame(1, $baseline['src/A.php']['InvalidReturnStatement']['o']);
        self::assertTrue(BaselineMatcher::consume($config, $baseline, 'src/A.php', $type, '$a'));
        self::assertSame(0, $baseline['src/A.php']['InvalidReturnStatement']['o']);
        self::assertFalse(BaselineMatcher::consume($config, $baseline, 'src/A.php', $type, '$a'));
    }

    public function testAnEntryOfAReturnTypeCoversThePossibleIssue(): void
    {
        $baseline = ['src/A.php' => ['InvalidReturnType' => ['o' => 1, 's' => ['int']]]];

        self::assertTrue(
            BaselineMatcher::consume(new TestConfig(), $baseline, 'src/A.php', 'PossiblyInvalidReturnType', 'int'),
        );
    }

    public function testAnEntryOfAPossibleIssueDoesNotCoverTheCertainOne(): void
    {
        $baseline = ['src/A.php' => ['PossiblyInvalidReturnType' => ['o' => 1, 's' => ['int']]]];

        self::assertFalse(
            BaselineMatcher::consume(new TestConfig(), $baseline, 'src/A.php', 'InvalidReturnType', 'int'),
        );
    }

    public function testAFileNameWithBackslashesMatchesTheBaseline(): void
    {
        $baseline = ['src/Sub/A.php' => ['UndefinedFunction' => ['o' => 1, 's' => ['a()']]]];

        self::assertTrue(
            BaselineMatcher::consume(new TestConfig(), $baseline, 'src\\Sub\\A.php', 'UndefinedFunction', 'a()'),
        );
    }

    public function testAnUnsuppressibleTypeIsNeverConsumed(): void
    {
        $baseline = ['src/A.php' => ['UndefinedFunction' => ['o' => 1, 's' => ['a()']]]];
        $config = new TestConfig();
        $config->addUnsuppressibleIssue('UndefinedFunction');

        self::assertFalse(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'a()'));
        self::assertSame(['src/A.php' => ['UndefinedFunction' => ['o' => 1, 's' => ['a()']]]], $baseline);
    }

    public function testAnUnsuppressibleTypeTheBaselineCanHoldIsConsumed(): void
    {
        $baseline = ['src/A.php' => ['UndefinedFunction' => ['o' => 1, 's' => ['a()']]]];
        $config = new TestConfig();
        $config->addUnsuppressibleIssue('UndefinedFunction', allow_baseline: true);

        self::assertTrue(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'a()'));
    }

    public function testAnUnsuppressibleTypeAllowingSuppressionsIsNeverConsumed(): void
    {
        $baseline = ['src/A.php' => ['UndefinedFunction' => ['o' => 1, 's' => ['a()']]]];
        $config = new TestConfig();
        $config->addUnsuppressibleIssue('UndefinedFunction', allow_suppressions: true);

        self::assertFalse(BaselineMatcher::consume($config, $baseline, 'src/A.php', 'UndefinedFunction', 'a()'));
    }

    public function testARunOfSomePathsKeepsTheEntriesOfTheFilesItChecks(): void
    {
        $entries = ['UndefinedClass' => ['o' => 1, 's' => ['Gone']]];
        $baseline = [
            'src/A.php' => $entries,
            'src/AB.php' => $entries,
            'src/Sub/C.php' => $entries,
            'tests/T.php' => $entries,
        ];

        self::assertSame(
            ['src/A.php'],
            array_keys(BaselineMatcher::getEntriesOfPaths($baseline, '/project', ['/project/src/A.php'])),
        );
        self::assertSame(
            ['src/Sub/C.php', 'tests/T.php'],
            array_keys(BaselineMatcher::getEntriesOfPaths($baseline, '/project/', ['/project/src/Sub', '/project/tests'])),
        );
        self::assertSame(
            ['src/A.php', 'src/AB.php'],
            array_keys(BaselineMatcher::getEntriesOfPaths(
                $baseline,
                'C:\\project',
                ['C:\\project\\src\\A.php', 'C:\\project\\src\\AB.php'],
            )),
        );
        self::assertSame(
            array_keys($baseline),
            array_keys(BaselineMatcher::getEntriesOfPaths($baseline, '/project', ['/project'])),
        );
        self::assertSame([], BaselineMatcher::getEntriesOfPaths($baseline, '/project', ['/elsewhere/src/A.php']));
    }
}
