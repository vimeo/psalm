<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;

use function array_map;
use function array_merge;
use function array_values;

/**
 * Code naming a class with an empty string, which Psalm reports without reading a first character the name lacks
 */
final class EmptyClassNameTest extends TestCase
{
    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerEmptyClassNames')]
    public function testIssues(string $code, array $expected_issues): void
    {
        Config::getInstance()->throw_exception = false;

        $this->addFile('somefile.php', $code);

        // a PHP warning ends the analysis, as in the command line
        $this->withErrorsThrown(function (): void {
            $this->analyzeFile('somefile.php', new Context());
        });

        $this->assertSame($expected_issues, array_map(
            static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
            array_merge(...array_values(IssueBuffer::getIssuesData())),
        ));
    }

    /**
     * An array key turns the name into an int, which merging the queue of a scanning process renumbers
     */
    public function testNumericNameQueuedByAScanningProcess(): void
    {
        $scanner = $this->project_analyzer->getCodebase()->scanner;

        $this->addFile('somefile.php', '<?php
            function isChild(object $value): bool
            {
                return is_a($value, "123");
            }');

        $this->withErrorsThrown(function () use ($scanner): void {
            $scanner->addFileToDeepScan('somefile.php');
            $scanner->scanAPath('somefile.php');
            $scanner->addThreadData($scanner->getThreadData());
            $scanner->scanFiles($this->project_analyzer->getCodebase()->classlikes);
        });

        $this->assertNotContains(123, $scanner->getMissingClassNames());
    }

    /**
     * @return iterable<string, array{code: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerEmptyClassNames(): iterable
    {
        yield 'isSubclassOf' => [
            'code' => <<<'PHP'
                <?php
                function isChild(object $value): bool
                {
                    return is_subclass_of($value, '');
                }
                PHP,
            'expected_issues' => ['ArgumentTypeCoercion:4', 'UndefinedClass:4'],
        ];

        yield 'isA' => [
            'code' => <<<'PHP'
                <?php
                function isChild(string $class): bool
                {
                    return is_a($class, '', true);
                }
                PHP,
            'expected_issues' => ['ArgumentTypeCoercion:4', 'UndefinedClass:4'],
        ];

        yield 'isSubclassOfALoneBackslash' => [
            'code' => <<<'PHP'
                <?php
                function isChild(object $value): bool
                {
                    return is_subclass_of($value, '\\');
                }
                PHP,
            'expected_issues' => ['ArgumentTypeCoercion:4', 'UndefinedClass:4'],
        ];

        yield 'isAOfANumber' => [
            'code' => <<<'PHP'
                <?php
                function isChild(object $value): bool
                {
                    return is_a($value, '123');
                }
                PHP,
            'expected_issues' => ['ArgumentTypeCoercion:4', 'UndefinedClass:4'],
        ];

        yield 'isAInAConditionKeepsTheTypeOfTheValue' => [
            'code' => <<<'PHP'
                <?php
                final class A {
                    public function foo(): void {}
                }
                function f(A $a): void {
                    if (is_a($a, '')) {
                        $a->foo();
                    } else {
                        $a->foo();
                    }
                    $a->foo();
                }
                PHP,
            'expected_issues' => ['ArgumentTypeCoercion:6', 'UndefinedClass:6'],
        ];

        yield 'isAOfTwoBackslashesInACondition' => [
            'code' => <<<'PHP'
                <?php
                final class A {
                    public function foo(): void {}
                }
                function f(A $a): void {
                    if (is_a($a, '\\\\')) {
                        $a->foo();
                    }
                }
                PHP,
            'expected_issues' => ['ArgumentTypeCoercion:6', 'UndefinedClass:6'],
        ];

        yield 'arrayMapCallable' => [
            'code' => <<<'PHP'
                <?php
                $_a = array_map(['', 'foo'], [1]);
                $_b = array_map(['\\', 'foo'], [1]);
                PHP,
            'expected_issues' => ['InvalidArgument:2', 'InvalidArgument:3'],
        ];

        yield 'arrayFilterCallable' => [
            'code' => <<<'PHP'
                <?php
                $_a = array_filter([1], ['', 'foo']);
                PHP,
            'expected_issues' => ['InvalidArgument:2'],
        ];

        yield 'classAliasOfAnEmptyName' => [
            'code' => <<<'PHP'
                <?php
                class_alias('', 'B');
                PHP,
            'expected_issues' => [],
        ];

        yield 'classAliasToAnEmptyName' => [
            'code' => <<<'PHP'
                <?php
                final class A {}
                class_alias('A', '');
                PHP,
            'expected_issues' => [],
        ];

        yield 'classAliasOfALoneBackslash' => [
            'code' => <<<'PHP'
                <?php
                class_alias('\\', 'B');
                new B();
                PHP,
            'expected_issues' => ['UndefinedClass:3'],
        ];

        yield 'throwsALoneBackslash' => [
            'code' => <<<'PHP'
                <?php
                /** @throws \ */
                function f(): void {}
                PHP,
            'expected_issues' => ['InvalidDocblock:2'],
        ];
    }
}
