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
 * analysis gets to it. What the code after a stop uses isn't reported unused.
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
            'variableOnlyReadAfterAStopInASwitchOrACatchIsNotUnused' => [
                '<?php
                    function f(int $i): void {
                        $a = random_int(1, 2);
                        switch ($i) {
                            case 1:
                                Missing::go();
                                echo $a;
                        }
                    }
                    function g(): void {
                        $a = random_int(1, 2);
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            Missing::go();
                            echo $a;
                        }
                    }',
                ['UndefinedClass 6', 'UndefinedClass 15'],
            ],
            'whatAReturnOfAMissingClassReadsIsNotUnused' => [
                '<?php
                    function f(int $p, bool $b): int {
                        $a = 2;
                        $c = 3;
                        if ($b) {
                            return Missing::run($a, $p, compact("c"));
                        }
                        return 1;
                    }',
                ['UndefinedClass 6'],
            ],
            'variableThatAReturnOfAMissingClassDoesNotReadIsUnused' => [
                '<?php
                    function f(int $p): int {
                        $a = 2;
                        return Missing::run();
                    }',
                ['UndefinedClass 4', 'UnusedVariable 3', 'UnusedParam 2'],
            ],
            'suppressionOfAFunctionWhoseAnalysisStoppedIsNotUnused' => [
                '<?php
                    /** @psalm-suppress InvalidArgument */
                    function f(): void {
                        Missing::go();
                        echo strlen([]);
                    }
                    /** @psalm-suppress InvalidArgument */
                    function g(): void {
                        echo 1;
                    }',
                ['UndefinedClass 4', 'UnusedPsalmSuppress 7'],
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

        self::assertSame(['InvalidThrow 8', 'InvalidThrow 16'], $this->getIssues('<?php
                    /**
                     * @param stdClass|RuntimeException $v
                     *
                     * @throws RuntimeException
                     */
                    function f($v): void {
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

    public function testWhatTheCodeNotAnalysedUsesIsNotUnused(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $issues = $this->getIssues(
            '<?php
                final class OnlyNew { public function __construct() {} }
                final class Other {
                    public function called(): void { $this->calledByCalled(); }
                    private function calledByCalled(): void {}
                    public static function calledStatically(): void {}
                    public function notCalled(): void {}
                }
                abstract class Base {
                    protected int $inherited = 1;
                    protected function inherited(): void {}
                }
                final class Service extends Base {
                    private int $p = 1;
                    private static int $s = 1;
                    private function m(): void {}
                    private static function s(): void {}
                    private function callback(): void {}
                    private static function staticCallback(): void {}
                    private function neverCalled(): void {}
                    public function run(): void {
                        $m = Missing::make();
                        $m->go();
                        $this->m();
                        self::s();
                        echo $this->p, self::$s;
                        new OnlyNew();
                        $this->inherited();
                        echo $this->inherited;
                        Other::calledStatically();
                        (new Other())->called();
                        usleep(...[$this, \'callback\']);
                        usleep(\'Service::staticCallback\');
                    }
                    public function inReturn(): int { return Missing::go($this->calledInReturn()); }
                    private function calledInReturn(): int { return 1; }
                }
                final class ByName {
                    private const NAME = \'inAConstant\';
                    private int $property = 1;
                    public function run(): void { Missing::make(); $this->{self::NAME}(); }
                    private function inAConstant(): void {}
                }
                final class NotByName {
                    public function run(): void {
                        echo \'neverCalled\';
                        Missing::make();
                        echo count([1, 2]), count([\'a\' => 1, \'b\' => 2]);
                    }
                    private function neverCalled(): void {}
                }
                final class ByAVariable {
                    public function run(object $o): void { $n = \'calledByName\'; Missing::make(); $o->$n(); }
                    private function calledByName(): void {}
                }
                final class OnItsOwnClass {
                    public function run(self $o, string $s): void { Missing::make(); $o->{\'get\' . $s}(); }
                    private function getName(): void {}
                }
                (new Service())->run();
                (new ByName())->run();
                (new NotByName())->run();
                (new ByAVariable())->run(new ByAVariable());
                (new OnItsOwnClass())->run(new OnItsOwnClass(), \'name\');
                echo (new Service())->inReturn();',
        );

        $stops = [
            'UndefinedClass 22',
            'UndefinedClass 35',
            'UndefinedClass 41',
            'UndefinedClass 47',
            'UndefinedClass 53',
            'UndefinedClass 57',
        ];

        self::assertSame($stops, $issues);

        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            [
                ...$stops,
                'PossiblyUnusedMethod 7',
                'UnusedMethod 20',
                'UnusedMethod 50',
            ],
            $this->getReportedIssues(),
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
