<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;

use function array_map;

/**
 * An issue that leaves no value unknown doesn't stop the analysis of the code after it. Each `strlen([])` tells whether the
 * analysis gets to it.
 */
final class AnalysisStopTest extends TestCase
{
    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerCode')]
    public function testWhereTheAnalysisStops(string $code, array $expected_issues): void
    {
        self::assertSame($expected_issues, $this->getIssues($code));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerCode(): iterable
    {
        return [
            'callOnNullDoesNotStop' => [
                '<?php
                    function f(): void {
                        $n = null;
                        $n->a();
                        $n->b;
                        echo strlen([]);
                    }',
                ['NullReference 4', 'NullPropertyFetch 5', 'InvalidArgument 6'],
            ],
            'argumentsOfACallOnNullAreAnalysed' => [
                '<?php
                    function f(): void {
                        $n = null;
                        $x = random_int(0, 5);
                        $n->a($x, $y = 1, strlen([]));
                        echo $y;
                        $n->a(preg_match("/a/", "a", $m));
                        echo count($m);
                        $n->a(...);
                        echo strlen([]);
                    }',
                [
                    'NullReference 5',
                    'InvalidArgument 5',
                    'NullReference 7',
                    'NullReference 9',
                    'InvalidArgument 10',
                ],
            ],
            'propertyOfNullIsNull' => [
                '<?php
                    function f(): ?int {
                        $n = null;
                        $x = $n->p;
                        $n->p->m();
                        return $x;
                    }',
                ['NullPropertyFetch 4', 'NullPropertyFetch 5', 'NullReference 5'],
            ],
            'yieldFromNullIsNull' => [
                '<?php
                    function f(): Generator {
                        $n = null;
                        $x = yield from $n;
                        echo strlen([]);
                        return $x;
                    }',
                ['NullIterator 4', 'InvalidArgument 5'],
            ],
            'foreachOverNullDoesNotStop' => [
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
            'yieldFromNullDoesNotStop' => [
                '<?php
                    function f(): Generator {
                        $n = null;
                        yield from $n;
                        echo strlen([]);
                    }',
                ['NullIterator 4', 'InvalidArgument 5'],
            ],
            'invalidThrowDoesNotStopTheCodeAfterItsBranch' => [
                '<?php
                    function f(bool $b): void {
                        if ($b) {
                            throw new stdClass();
                        }
                        echo strlen([]);
                    }',
                ['InvalidThrow 4', 'InvalidArgument 6'],
            ],
            'closureUseWithTheNameOfAParamDoesNotStop' => [
                '<?php
                    function f(int $i): Closure {
                        $c = function (int $i) use ($i): int { return $i; };
                        echo strlen([]);
                        return $c;
                    }',
                ['DuplicateParam 3', 'UnusedVariable 3', 'InvalidArgument 4'],
            ],
            'propertyOfAValueThatCannotExistDoesNotStop' => [
                '<?php
                    function f(int $i): void {
                        if (is_string($i)) {
                            $i->p;
                            echo strlen([]);
                        }
                    }',
                ['TypeDoesNotContainType 3', 'MixedPropertyFetch 4', 'InvalidArgument 5'],
            ],
        ];
    }

    public function testOnlyTheThrowablePartsOfAThrownUnionNeedAThrowsTag(): void
    {
        $this->testConfig->check_for_throws_docblock = true;

        self::assertSame(['InvalidThrow 9', 'InvalidThrow 17'], $this->getIssues('<?php
                    /**
                     * @param stdClass|RuntimeException $v
                     *
                     * @throws RuntimeException
                     */
                    function f($v): void {
                        echo 1;
                        throw $v;
                    }
                    /**
                     * @param RuntimeException|stdClass $v
                     *
                     * @throws RuntimeException
                     */
                    function g($v): void {
                        throw $v;
                    }'));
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

        return $this->getReportedIssues();
    }

    /**
     * @return list<string>
     */
    private function getReportedIssues(): array
    {
        return array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
            IssueBuffer::getIssuesDataForFile(self::$src_dir_path . 'somefile.php'),
        );
    }
}
