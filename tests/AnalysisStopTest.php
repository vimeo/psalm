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
            'referenceOnlyWrittenAfterAStopIsNotUnused' => [
                '<?php
                    function f(int &$p): void {
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            Missing::go();
                            $p = 5;
                        }
                    }
                    /** @param array<string, int> $p */
                    function g(array &$p): void {
                        $x = &$p["k"];
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            Missing::go();
                            $x = 5;
                        }
                    }
                    function h(): void {
                        global $g;
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            Missing::go();
                            $g = 5;
                        }
                    }',
                ['UndefinedClass 6', 'UndefinedClass 16', 'UndefinedClass 25'],
            ],
            'codeAfterAStopThatReadsEveryVariable' => [
                '<?php
                    function f(int $i): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                Missing::go();
                                include "a.php";
                        }
                    }
                    function g(int $i): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                Missing::go();
                                var_dump(get_defined_vars());
                        }
                    }
                    function h(int $i): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                Missing::go();
                                eval("echo \$a;");
                        }
                    }
                    function j(int $i): void {
                        $a = 1;
                        $n = "a";
                        switch ($i) {
                            case 1:
                                Missing::go();
                                echo $$n;
                        }
                    }',
                ['UndefinedClass 6', 'UndefinedClass 14', 'UndefinedClass 22', 'UndefinedClass 31'],
            ],
            'variableReadAfterTheBlockThatStoppedIsNotUnused' => [
                '<?php
                    function f(int $i): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                $a = 2;
                                Missing::go();
                            case 2:
                                echo $a;
                        }
                    }
                    function g(int $i, bool $q): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                if ($q) {
                                    $a = 2;
                                    Missing::go();
                                }
                        }
                        echo $a;
                    }
                    function h(bool $q): void {
                        $a = 1;
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            if ($q) {
                                $a = 2;
                                Missing::go();
                            }
                        }
                        echo $a;
                    }',
                ['UndefinedClass 7', 'UndefinedClass 18', 'UndefinedClass 30'],
            ],
            'whatAReturnOfAMissingClassReadsIsNotUnused' => [
                '<?php
                    function f(int $p, bool $b): array {
                        $a = 2;
                        $c = 3;
                        if ($b) {
                            return Missing::run(compact("c")) + $a + $p;
                        }
                        return [];
                    }',
                ['UndefinedClass 6'],
            ],
            'variableThatTheCodeAfterAStopDoesNotReadIsUnused' => [
                '<?php
                    function f(int $i, int $unused): void {
                        $never = 1;
                        $written = 2;
                        switch ($i) {
                            case 1:
                                Missing::go();
                                $written = 3;
                        }
                        $alsoNever = 4;
                        [$destructured] = [5];
                    }',
                [
                    'UndefinedClass 7',
                    'UnusedVariable 3',
                    'UnusedVariable 4',
                    'UnusedVariable 10',
                    'UnusedVariable 11',
                    'UnusedParam 2',
                ],
            ],
            'variableThatOnlyAnotherScopeReadsIsUnused' => [
                '<?php
                    $outside = 1;
                    switch (random_int(0, 1)) {
                        case 1:
                            Missing::go();
                    }
                    function f(int $outside): void {
                        $a = 1;
                        $b = 2;
                        $c = 3;
                        switch ($outside) {
                            case 1:
                                Missing::go();
                        }
                        $f = function (int $b) use ($c): void {
                            $a = 2;
                            echo $a, $b, $c;
                        };
                        $f(1);
                    }',
                [
                    'UndefinedClass 5',
                    'UndefinedClass 13',
                    'UnusedVariable 8',
                    'UnusedVariable 9',
                    'UnusedVariable 2',
                ],
            ],
            'variableReadInAClosureWhoseAnalysisStoppedIsNotUnused' => [
                '<?php
                    function f(int $i): void {
                        $a = 1;
                        $g = function () use ($a, $i): void {
                            $b = 2;
                            switch ($i) {
                                case 1:
                                    Missing::go();
                                    echo $a, $b;
                            }
                        };
                        $g();
                    }
                    function h(): void {
                        $c = 1;
                        $g = fn(): int => Missing::go() + $c;
                        echo $g();
                    }',
                ['UndefinedClass 8', 'UndefinedClass 16'],
            ],
            'variableOnlyModifiedIsUnused' => [
                '<?php
                    function f(int $i): void {
                        $a = 1;
                        $a++;
                        $b = "";
                        $b .= "x";
                        switch ($i) {
                            case 1:
                                Missing::go();
                        }
                    }',
                [
                    'UndefinedClass 9',
                    'UnusedVariable 3',
                    'UnusedVariable 4',
                    'UnusedVariable 5',
                    'UnusedVariable 6',
                ],
            ],
            'variableThatAReturnOfAMissingClassDoesNotReadIsUnused' => [
                '<?php
                    function f(int $p): int {
                        $a = 2;
                        return Missing::run("a");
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

    public function testWhatTheCodeNotAnalysedDoesNotUseIsUnused(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $issues = $this->getIssues(
            '<?php
                final class Caller {
                    private int $written = 1;
                    public function run(object $o, string $n): void {
                        Missing::go();
                        $o->load();
                        echo $o->title;
                        $this->written = 2;
                    }
                    private function recursive(): void {
                        Missing::go();
                        $this->recursive();
                    }
                }
                final class Unrelated {
                    private int $title = 1;
                    private function load(): int { return 1; }
                    public function run(): void {}
                }
                final class ReturnValue {
                    private function load(): int { return 1; }
                    public function run(): void { $this->load(); }
                }
                final class DynamicMethod {
                    private int $name = 1;
                    private function method(): void {}
                    public function run(string $n): void { Missing::go(); $this->{"me" . $n}(); }
                }
                final class DynamicProperty {
                    private int $property = 1;
                    private function method(): void {}
                    public function run(string $n): void { Missing::go(); echo $this->{"pr" . $n}; }
                }
                (new Caller())->run(new stdClass(), "a");
                (new Unrelated())->run();
                (new ReturnValue())->run();
                (new DynamicMethod())->run("a");
                (new DynamicProperty())->run("a");',
        );

        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            [
                ...$issues,
                'UnusedMethod 10',
                'UnusedProperty 3',
                'UnusedMethod 17',
                'UnusedProperty 16',
                'UnusedReturnValue 21',
                'UnusedProperty 25',
                'UnusedMethod 31',
            ],
            $this->getReportedIssues(),
        );
    }

    public function testWhatTheCodeOfAFileNotAnalysedUsesIsNotUnused(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $issues = $this->getIssues(
            '<?php
                final class A { public static function a(): void {} }
                final class B { public function __construct() {} public function b(): void {} }
                final class C { public static function c(): void {} }
                final class D {}
                Missing::go();
                A::a();
                (new B())->b();
                function f(): void { C::c(); }
                f();',
        );

        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame([...$issues, 'UnusedClass 5'], $this->getReportedIssues());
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
                'UnusedProperty 40',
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
