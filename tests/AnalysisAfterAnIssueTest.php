<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;

use function array_map;

/**
 * An issue doesn't stop the analysis: the statements after it are analysed
 */
final class AnalysisAfterAnIssueTest extends TestCase
{
    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerCodeAfterAnIssue')]
    public function testTheCodeAfterAnIssueIsAnalysed(string $code, array $expected_issues): void
    {
        self::assertSame($expected_issues, $this->getIssues($code));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerCodeAfterAnIssue(): iterable
    {
        return [
            'staticPropertyOfAMissingClass' => [
                '<?php
                    function f(): void {
                        echo (string) Missing::$a;
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'InvalidArgument 4'],
            ],
            'staticPropertyOfAMissingClassSuppressed' => [
                '<?php
                    function f(): void {
                        /** @psalm-suppress UndefinedClass */
                        echo (string) Missing::$a;
                        echo strlen([]);
                    }',
                ['InvalidArgument 5'],
            ],
            'staticPropertyOfAMissingClassIsMixed' => [
                '<?php
                    function f(): int {
                        return Missing::$a;
                    }',
                ['UndefinedClass 3', 'MixedReturnStatement 3'],
            ],
            'staticPropertyOfAMissingClassInTheConditionOfALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): int {
                        $n = 0;
                        foreach ($l as $_) {
                            if (Missing::$debug) {
                                continue;
                            }
                            $n = 5;
                        }
                        if ($n === 5) {
                            return 1;
                        }
                        return 0;
                    }',
                ['UndefinedClass 6'],
            ],
            'staticPropertyOfAMissingClassInASwitch' => [
                '<?php
                    function f(int $i): int {
                        switch ($i) {
                            case 1:
                                echo (string) Missing::$a;
                                $b = 1;
                                break;
                            default:
                                $b = 2;
                        }
                        return $b;
                    }',
                ['UndefinedClass 5'],
            ],
            'nameOfAStaticPropertyOfAMissingClassIsRead' => [
                '<?php
                    function f(): void {
                        $name = "a";
                        echo (string) Missing::$$name;
                    }',
                ['UndefinedClass 4'],
            ],
            'writesOfAStaticPropertyOfAMissingClass' => [
                '<?php
                    function f(): void {
                        $value = 1;
                        Missing::$a = $value;
                        $key = "k";
                        Missing::$b[$key] = $value;
                        unset(Missing::$c["k"]);
                        echo strlen([]);
                    }',
                ['UndefinedClass 4', 'UndefinedClass 6', 'UndefinedClass 7', 'InvalidArgument 8'],
            ],
            'staticCallOfAMissingClass' => [
                '<?php
                    function f(): void {
                        Missing::a();
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'InvalidArgument 4'],
            ],
            'instanceofAMissingClass' => [
                '<?php
                    function f(object $o): bool {
                        $is_missing = $o instanceof Missing;
                        echo strlen([]);
                        return $is_missing;
                    }',
                ['UndefinedClass 3', 'InvalidArgument 4'],
            ],
            'foreachOverNull' => [
                '<?php
                    function f(): int {
                        $n = null;
                        $sum = 0;
                        foreach ($n as $i) {
                            $sum += $i;
                        }
                        echo strlen([]);
                        return $sum;
                    }',
                ['NullIterator 5', 'InvalidArgument 8'],
            ],
            'foreachOverNullSuppressed' => [
                '<?php
                    function f(): void {
                        $n = null;
                        /** @psalm-suppress NullIterator */
                        foreach ($n as $_) {
                        }
                        echo strlen([]);
                    }',
                ['InvalidArgument 7'],
            ],
            'foreachOverAMissingClass' => [
                '<?php
                    /**
                     * @return Missing
                     * @psalm-suppress UndefinedDocblockClass, InvalidReturnType
                     */
                    function get() {}
                    function f(): void {
                        foreach (get() as $item) {
                            echo (string) $item;
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 8', 'MixedAssignment 8', 'InvalidArgument 11'],
            ],
            'yieldFromNull' => [
                '<?php
                    function f(): Generator {
                        $n = null;
                        yield from $n;
                        echo strlen([]);
                    }',
                ['NullIterator 4', 'InvalidArgument 5'],
            ],
            'invalidThrowInABranch' => [
                '<?php
                    function f(bool $b): void {
                        if ($b) {
                            throw new stdClass();
                        }
                        echo strlen([]);
                    }',
                ['InvalidThrow 4', 'InvalidArgument 6'],
            ],
            'matchWithoutArmsInABranch' => [
                '<?php
                    function f(int $i): void {
                        if ($i > 3) {
                            match ($i) {};
                        }
                        echo strlen([]);
                    }',
                ['UnhandledMatchCondition 4', 'InvalidArgument 6'],
            ],
            'closureUseWithTheNameOfAParam' => [
                '<?php
                    function f(int $i): Closure {
                        $c = function (int $i) use ($i): int { return $i; };
                        echo strlen([]);
                        return $c;
                    }',
                ['DuplicateParam 3', 'UnusedVariable 3', 'InvalidArgument 4'],
            ],
            // $this outside an object still stops the analysis of the body of the loop
            'suppressionOfAStatementTheAnalysisStopsAt' => [
                '<?php
                    function f(): void {
                        while (rand(0, 1)) {
                            /** @psalm-suppress InvalidArgument */
                            $_a = $this;
                        }
                        echo strlen([]);
                    }',
                ['InvalidScope 5', 'InvalidArgument 7', 'UnusedPsalmSuppress 4'],
            ],
            'suppressionOfAStatementThatNeverRuns' => [
                '<?php
                    function f(bool $b): void {
                        if ($b) {
                            return;
                            /** @psalm-suppress InvalidArgument */
                            echo strlen([]);
                        }
                        echo strlen([]);
                    }',
                ['UnevaluatedCode 6', 'InvalidArgument 8', 'UnusedPsalmSuppress 5'],
            ],
        ];
    }

    public function testACallOfAMethodAPluginMakesVisibleIsAnalysed(): void
    {
        $this->project_analyzer->getCodebase()->methods->visibility_provider->registerClosure(
            'A',
            static fn(): bool => true,
        );

        self::assertSame(
            ['InvalidScalarArgument 7', 'InvalidScalarArgument 8', 'InvalidScalarArgument 9'],
            $this->getIssues(
                '<?php
                    final class A {
                        private function __construct(int $i) { echo $i; }
                        private static function s(int $i): void { echo $i; }
                        private function m(int $i): void { echo $i; }
                    }
                    $a = new A("a");
                    A::s("a");
                    $a->m("a");',
            ),
        );
    }

    /**
     * @return list<string> the type and the line of each issue
     */
    private function getIssues(string $code): array
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->project_analyzer->getCodebase()->reportUnusedVariables();
        $this->analyzeFile($file_path, new Context());

        return array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        );
    }
}
