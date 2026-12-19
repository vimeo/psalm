<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;

use function array_map;

/**
 * The analysis stops where the rest of the scope depends on a value Psalm knows nothing about, as that of a class that
 * is missing. Other issues don't stop it. Each `strlen([])` tells whether the analysis gets to it.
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
            'newOfAMissingClassStops' => [
                '<?php
                    function f(): void {
                        $m = new Missing();
                        $m->run();
                        echo strlen([]);
                    }',
                ['UndefinedClass 3'],
            ],
            'newOfAMissingClassStopsInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        foreach ($l as $_) {
                            $m = new Missing();
                            $m->run();
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 5'],
            ],
            'newOfAMissingClassSuppressedDoesNotStop' => [
                '<?php
                    function f(): void {
                        /** @psalm-suppress UndefinedClass */
                        new Missing();
                        echo strlen([]);
                    }',
                ['InvalidArgument 5'],
            ],
            'newOfAClassCheckedToExistDoesNotStop' => [
                '<?php
                    function f(): void {
                        if (class_exists(Missing::class)) {
                            new Missing();
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 5'],
            ],
            'argumentsOfNewOfAMissingClassAreAnalysed' => [
                '<?php
                    function f(): void {
                        new Missing(strlen([]));
                    }',
                ['UndefinedClass 3', 'InvalidArgument 3'],
            ],
            'constantOfAMissingClassStops' => [
                '<?php
                    function f(): void {
                        $a = Missing::A;
                        echo $a;
                        echo strlen([]);
                    }',
                ['UndefinedClass 3'],
            ],
            'staticCallOfAMissingClassStopsInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        foreach ($l as $_) {
                            $a = Missing::a();
                            echo $a;
                        }
                    }',
                ['UndefinedClass 5'],
            ],
            'staticPropertyOfAMissingClassStops' => [
                '<?php
                    function f(): void {
                        $a = Missing::$a;
                        echo $a;
                        echo strlen([]);
                    }',
                ['UndefinedClass 3'],
            ],
            'staticPropertyOfAMissingClassSuppressedDoesNotStop' => [
                '<?php
                    function f(): void {
                        $name = "a";
                        /** @psalm-suppress UndefinedClass */
                        $_a = Missing::$$name;
                        echo strlen([]);
                    }',
                ['InvalidArgument 6'],
            ],
            'nameOfAMissingClassDoesNotStop' => [
                '<?php
                    function f(): void {
                        echo Missing::class;
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'InvalidArgument 4'],
            ],
            'instanceofAMissingClassDoesNotStop' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            echo 1;
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'InvalidArgument 6'],
            ],
            'callOfAnObjectOfAMissingClassStopsItsBranch' => [
                '<?php
                    function f(object $o): int {
                        if ($o instanceof Missing) {
                            $a = $o->a();
                            return $a->b();
                        }
                        return strlen([]);
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'InvalidArgument 7'],
            ],
            'callOfAnObjectThatMayBeOfAMissingClassDoesNotStop' => [
                '<?php
                    final class A { public function a(): int { return 1; } }
                    /** @psalm-suppress UndefinedDocblockClass */
                    final class B {
                        /** @var A|Missing */
                        private object $o;
                        public function __construct(A $o) { $this->o = $o; }
                        public function f(): void {
                            echo $this->o->a();
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 10'],
            ],
            'branchThatLeavesDoesNotStopTheCodeAfterIt' => [
                '<?php
                    function f(int $i): int {
                        if ($i === 1) {
                            $m = new Missing();
                            return $m->run();
                        } elseif ($i === 2) {
                            $m = new Missing();
                            throw $m->getException();
                        } else {
                            $i = 4;
                        }
                        echo $i;
                        return strlen([]);
                    }',
                ['UndefinedClass 4', 'UndefinedClass 7', 'InvalidArgument 13'],
            ],
            'elseThatLeavesDoesNotStopTheCodeAfterIt' => [
                '<?php
                    function f(int $i): int {
                        if ($i === 1) {
                            $i = 4;
                        } else {
                            $m = new Missing();
                            return $m->run();
                        }
                        echo $i;
                        return strlen([]);
                    }',
                ['UndefinedClass 6', 'InvalidArgument 10'],
            ],
            'branchThatGoesOnStopsTheCodeAfterIt' => [
                '<?php
                    function f(bool $b): void {
                        $m = null;
                        if ($b) {
                            $m = new Missing();
                        }
                        if ($m !== null) {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 5'],
            ],
            'throwOfAMissingClassDoesNotStopTheCodeAfterItsBranch' => [
                '<?php
                    function f(bool $b): void {
                        if ($b) {
                            throw new Missing();
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 4', 'InvalidArgument 6'],
            ],
            'loopTheAnalysisStopsInStopsTheCodeAfterIt' => [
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
            'switchTheAnalysisStopsInStopsTheCodeAfterIt' => [
                '<?php
                    function f(int $i): int {
                        switch ($i) {
                            case 1:
                                $a = new Missing();
                                $b = 1;
                                break;
                            default:
                                $b = 2;
                        }
                        return $b;
                    }',
                ['UndefinedClass 5'],
            ],
            'caseThatLeavesDoesNotStopTheCodeAfterTheSwitch' => [
                '<?php
                    function f(int $i): int {
                        switch ($i) {
                            case 1:
                                $m = new Missing();
                                return $m->run();
                            default:
                                $b = 2;
                        }
                        echo $b;
                        return strlen([]);
                    }',
                ['UndefinedClass 5', 'InvalidArgument 11'],
            ],
            'catchTheAnalysisStopsInStopsTheCodeAfterIt' => [
                '<?php
                    function f(): int {
                        try {
                            $a = random_int(1, 2);
                        } catch (Exception $_) {
                            $m = new Missing();
                            $a = 3;
                        }
                        return $a;
                    }',
                ['UndefinedClass 6'],
            ],
            'catchThatLeavesDoesNotStopTheCodeAfterIt' => [
                '<?php
                    function f(): int {
                        try {
                            $a = random_int(1, 2);
                        } catch (Exception $_) {
                            $m = new Missing();
                            return $m->run();
                        }
                        echo $a;
                        return strlen([]);
                    }',
                ['UndefinedClass 6', 'InvalidArgument 10'],
            ],
            'variableOnlyReadAfterTheAnalysisStoppedIsNotUnused' => [
                '<?php
                    function f(bool $b): int {
                        $a = random_int(1, 2);
                        $c = 5;
                        if ($b) {
                            $m = new Missing($a);
                            return $m->run($c);
                        }
                        return 1;
                    }',
                ['UndefinedClass 6'],
            ],
            'propertySetAfterTheAnalysisStoppedIsNotUninitialized' => [
                '<?php
                    final class A {
                        private int $a;
                        private int $b;
                        private object $m;
                        public function __construct() {
                            $this->m = new Missing();
                            $this->a = 1;
                            $this->setB();
                        }
                        private function setB(): void { $this->b = 2; }
                        public function get(): array { return [$this->a, $this->b, $this->m]; }
                    }',
                ['UndefinedClass 7'],
            ],
            'propertySetInAMethodTheAnalysisStoppedInIsNotUninitialized' => [
                '<?php
                    final class A {
                        private int $a;
                        public function __construct() {
                            $this->setA();
                        }
                        private function setA(): void {
                            new Missing();
                            $this->a = 2;
                        }
                        public function get(): int { return $this->a; }
                    }',
                ['UndefinedClass 8'],
            ],
            'propertyNeverSetIsReported' => [
                '<?php
                    final class A {
                        private int $a;
                        public function __construct() {
                            echo 1;
                        }
                        public function get(): int { return $this->a; }
                    }',
                ['PropertyNotSetInConstructor 3'],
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
            'suppressionOfAStatementTheAnalysisStopsAtEndsWithIt' => [
                '<?php
                    function f(bool $b): int {
                        if ($b) {
                            /** @psalm-suppress InvalidArgument */
                            $m = new Missing(strlen([]));
                            return $m->run();
                        }
                        return strlen([]);
                    }',
                ['UndefinedClass 5', 'InvalidArgument 8'],
            ],
            'suppressionOfAStatementThatNeverRunsEndsWithIt' => [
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
