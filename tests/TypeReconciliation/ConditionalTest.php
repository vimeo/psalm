<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function implode;
use function range;
use function sort;
use function str_ends_with;
use function str_pad;
use function str_repeat;
use function strpos;

use const DIRECTORY_SEPARATOR;

final class ConditionalTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @return list<int>
     */
    private function getMixedAssignmentLines(string $code): array
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $lines = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MixedAssignment') {
                $lines[] = $issue->line_from;
            }
        }

        return $lines;
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerConditionKnownFromTheTypeOfAVariable')]
    public function testConditionKnownFromTheTypeOfAVariableIsReportedOnce(string $code, array $expected): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            /** @return DateTimeImmutable */
            function docblock() { return new DateTimeImmutable(); }
            final class Event {
                public DateTimeImmutable $date;
                public function __construct(DateTimeImmutable $date) { $this->date = $date; }
            }
            ' . $code);

        $this->analyzeFile($file_path, new Context(), false);

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ': ' . $issue->message;
        }

        self::assertSame($expected, $issues);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerConditionKnownFromTheTypeOfAVariable(): iterable
    {
        yield 'negatedVariable' => [
            'function f(DateTimeImmutable $x): void { if (!$x) { echo 1; } }',
            ['TypeDoesNotContainType: Type DateTimeImmutable for $x is never falsy'],
        ];
        yield 'negatedVariableOfADocblockType' => [
            'function f(): void { $x = docblock(); if (!$x) { echo 1; } }',
            ['DocblockTypeContradiction: Docblock-defined type DateTimeImmutable for $x is never falsy'],
        ];
        yield 'negatedVariableInAnElseif' => [
            'function f(DateTimeImmutable $x, bool $b): void { if ($b) { echo 1; } elseif (!$x) { echo 2; } }',
            ['TypeDoesNotContainType: Type DateTimeImmutable for $x is never falsy'],
        ];
        yield 'negatedVariableOnTheLeftOfAnAnd' => [
            'function f(DateTimeImmutable $x, bool $b): void { if (!$x && $b) { echo 1; } }',
            ['TypeDoesNotContainType: Type DateTimeImmutable for $x is never falsy'],
        ];
        yield 'negatedVariableOnTheLeftOfAnOr' => [
            'function f(DateTimeImmutable $x, bool $b): void { if (!$x || $b) { echo 1; } }',
            ['TypeDoesNotContainType: Type DateTimeImmutable for $x is never falsy'],
        ];
        yield 'negatedProperty' => [
            'function f(Event $e): void { if (!$e->date) { echo 1; } }',
            ['TypeDoesNotContainType: Type DateTimeImmutable for $e->date is never falsy'],
        ];
        yield 'variableNegatedTwice' => [
            'function f(DateTimeImmutable $x): void { if (!!$x) { echo 1; } }',
            ['RedundantCondition: Type DateTimeImmutable for $x is never falsy'],
        ];
        yield 'negatedNull' => [
            'function f(): void { $x = null; if (!$x) { echo 1; } }',
            ['RedundantCondition: Type null for $x is always falsy'],
        ];
        yield 'null' => [
            'function f(): void { $x = null; if ($x) { echo 1; } }',
            ['TypeDoesNotContainType: Operand of type null is always falsy'],
        ];
        yield 'negatedCall' => [
            'function g(): DateTimeImmutable { return new DateTimeImmutable(); }
            function f(): void { if (!g()) { echo 1; } }',
            ['TypeDoesNotContainType: Operand of type false is always falsy'],
        ];
        yield 'negatedAssignment' => [
            'function g(): DateTimeImmutable { return new DateTimeImmutable(); }
            function f(): void { if (!($x = g())) { echo 1; } }',
            ['TypeDoesNotContainType: Type DateTimeImmutable for $x is never falsy'],
        ];
        // the else is another place where the type of the variable is known
        yield 'negatedVariableInATernary' => [
            'function f(DateTimeImmutable $x): void { echo !$x ? 1 : 2; }',
            [
                'TypeDoesNotContainType: Type DateTimeImmutable for $x is never falsy',
                'RedundantCondition: Type DateTimeImmutable for $x is never falsy',
            ],
        ];
    }

    public function testMixedVarNarrowedByAnElseifIsNotReportedWhereItIsAssigned(): void
    {
        self::assertSame(
            [],
            $this->getMixedAssignmentLines('<?php
                function returnsArray(): array {
                    return ["foo" => 42];
                }

                foreach (returnsArray() as $key => $value) {
                    if ($key !== "foo") {
                        throw new Exception("Unexpected array key");
                    } elseif (!is_int($value)) {
                        throw new Exception("Unexpected array value");
                    }

                    echo $value * 3;
                }'),
        );
    }

    public function testMixedVarNarrowedByTheIfOfAnElseifChainIsNotReportedWhereItIsAssigned(): void
    {
        self::assertSame(
            [],
            $this->getMixedAssignmentLines('<?php
                function returnsArray(): array {
                    return ["foo" => 42];
                }

                foreach (returnsArray() as $key => $value) {
                    if (!is_int($value)) {
                        throw new Exception("Unexpected array value");
                    } elseif ($key !== "foo") {
                        throw new Exception("Unexpected array key");
                    }

                    echo $value * 3;
                }'),
        );
    }

    public function testMixedVarNarrowedByTheLastOfThreeLeavingBranchesIsNotReportedWhereItIsAssigned(): void
    {
        self::assertSame(
            [],
            $this->getMixedAssignmentLines('<?php
                function returnsArray(): array {
                    return ["foo" => 42];
                }

                foreach (returnsArray() as $key => $value) {
                    if ($key === "bar") {
                        continue;
                    } elseif ($key === "baz") {
                        break;
                    } elseif (!is_string($value)) {
                        throw new Exception("Unexpected array value");
                    }

                    echo strlen($value);
                }'),
        );
    }

    public function testMixedVarIsStillReportedWhenAnElseifBranchDoesNotLeave(): void
    {
        self::assertSame(
            [6],
            $this->getMixedAssignmentLines('<?php
                function returnsArray(): array {
                    return ["foo" => 42];
                }

                foreach (returnsArray() as $key => $value) {
                    if ($key !== "foo") {
                        throw new Exception("Unexpected array key");
                    } elseif (!is_int($value)) {
                        echo "not an int";
                    }

                    echo $value;
                }'),
        );
    }

    public function testMixedVarIsStillReportedWhenTheIfBranchDoesNotLeave(): void
    {
        self::assertSame(
            [6],
            $this->getMixedAssignmentLines('<?php
                function returnsArray(): array {
                    return ["foo" => 42];
                }

                foreach (returnsArray() as $key => $value) {
                    if ($key !== "foo") {
                        echo "other key";
                    } elseif (!is_int($value)) {
                        throw new Exception("Unexpected array value");
                    }

                    echo $value;
                }'),
        );
    }

    public function testMixedVarCheckedInTheOrThatAssignsItIsNotReportedWhereItIsAssigned(): void
    {
        self::assertSame(
            [],
            $this->getMixedAssignmentLines('<?php
                /** @return mixed */
                function anything() { return 1; }
                function inElse(bool $c): int {
                    if ($c || !is_int($a = anything())) {
                        return 0;
                    } else {
                        return $a;
                    }
                }
                function inElseOfAnElseif(bool $c, bool $d): int {
                    if ($d) {
                        return 1;
                    } elseif (!is_int($a = anything()) || $c) {
                        return 0;
                    } else {
                        return $a;
                    }
                }
                function inTernary(bool $c): int {
                    return (!is_int($a = anything()) || $c) ? 0 : $a;
                }
                function inOr(bool $c): bool {
                    return !is_int($a = anything()) || $c || $a > 3;
                }'),
        );
    }

    public function testMixedVarCheckedInAnAndIsStillReportedWhereItIsAssigned(): void
    {
        self::assertSame(
            [6, 13, 22, 33, 38],
            $this->getMixedAssignmentLines('<?php
                /** @return mixed */
                function anything() { return 1; }
                function ok(int $i): bool { return $i > 5; }
                function inTheBodyWithANegatedOr(bool $x, bool $y): mixed {
                    $a = anything();
                    if (is_int($a) && ok($b = $a) && !($x || $y)) {
                        return $b;
                    }
                    return $a;
                }
                function inElse(): mixed {
                    $a = anything();
                    if (!(is_int($a) && ok($b = $a))) {
                        echo "no";
                    } else {
                        echo $b;
                    }
                    return $a;
                }
                function inElseOfAnElseif(bool $c): mixed {
                    $a = anything();
                    if ($c) {
                        echo "c";
                    } elseif (!(is_int($a) && ok($b = $a))) {
                        echo "no";
                    } else {
                        echo $b;
                    }
                    return $a;
                }
                function inTernary(): mixed {
                    $a = anything();
                    echo !(is_int($a) && ok($b = $a)) ? 0 : $b;
                    return $a;
                }
                function inTheConditionThatAssignsIt(bool $c): bool {
                    if ($c && ($a = anything()) && is_int($a)) {
                        return true;
                    }
                    return false;
                }'),
        );
    }

    public function testMixedVarNarrowedInANestedForeachIsNotReportedWhereItIsAssigned(): void
    {
        self::assertSame(
            [],
            $this->getMixedAssignmentLines('<?php
                /** @param list<callable> $providers */
                function collect(array $providers): array {
                    $result = [];

                    foreach ($providers as $provider) {
                        $data = $provider();

                        if (!is_iterable($data)) {
                            throw new RuntimeException();
                        }

                        foreach ($data as $key => $value) {
                            if (!is_int($key) && !is_string($key)) {
                                throw new RuntimeException();
                            }

                            if (!is_array($value)) {
                                throw new RuntimeException();
                            }

                            $result[$key] = $value;
                        }
                    }

                    return $result;
                }'),
        );
    }

    public function testMixedVarIsStillReportedInANestedForeachWhenTheIfBranchDoesNotLeave(): void
    {
        self::assertSame(
            [5],
            $this->getMixedAssignmentLines('<?php
                /** @param list<iterable<mixed>> $lists */
                function collect(array $lists): void {
                    foreach ($lists as $list) {
                        foreach ($list as $value) {
                            if (!is_int($value)) {
                                echo "not an int";
                            }
                        }
                    }
                }'),
        );
    }

    #[DataProvider('providerChecksOfANestedForeachValue')]
    public function testMixedVarCheckedInANestedForeachIsNotReportedWhereItIsAssigned(string $check): void
    {
        self::assertSame(
            [],
            $this->getMixedAssignmentLines('<?php
                /** @psalm-assert array $value */
                function assertArray(mixed $value): void {
                    if (!is_array($value)) {
                        throw new RuntimeException();
                    }
                }

                /** @param list<iterable<mixed>> $lists */
                function collect(array $lists): void {
                    foreach ($lists as $list) {
                        foreach ($list as $value) {
                            ' . $check . '
                        }
                    }
                }'),
        );
    }

    /**
     * @return array<string, array{string}>
     * @psalm-pure
     */
    public static function providerChecksOfANestedForeachValue(): array
    {
        return [
            'typedFallback' => ['if (!is_int($value)) { $value = 0; }'],
            'assert' => ['assert(is_array($value));'],
            'psalmAssert' => ['assertArray($value);'],
            'leavingGuardAssigningInItsCondition' => [
                'if (!is_int($value) || ($seen = rand()) === 1) { continue; }',
            ],
            'everyBranchLeaves' => ['if (is_string($value)) { continue; } elseif (!is_int($value)) { continue; }'],
        ];
    }

    public function testMixedVarNarrowedInANestedForeachAfterAConditionWritingAPropertyIsNotReported(): void
    {
        self::assertSame(
            [],
            $this->getMixedAssignmentLines('<?php
                final class Writer {
                    private bool $used = false;

                    private function write(): bool {
                        $this->used = true;
                        return $this->used;
                    }

                    /** @param list<iterable<mixed>> $lists */
                    public function collect(array $lists): void {
                        if ($this->write()) {}

                        foreach ($lists as $list) {
                            foreach ($list as $value) {
                                if (!is_int($value)) {
                                    continue;
                                }
                            }
                        }
                    }
                }'),
        );
    }

    public function testCheckInAnIncludedFileKeepsTheMixedAssignmentOfItsIncluder(): void
    {
        $this->testConfig->throw_exception = false;
        $main = self::$src_dir_path . 'somefile.php';
        $included = self::$src_dir_path . 'included.php';

        $main_code = '<?php
            /** @param list<mixed> $list */
            function collect(array $list): void {
                $previous = 0;
                foreach ($list as $value) {
                    $item = $value;
                    require __DIR__ . "/included.php";
                    $copy = $previous;
                    $previous = 1;
                }
            }';
        // the variable of the included file is assigned at the offset of $item in the including one
        $offset = (int) strpos($main_code, '$item');

        $this->addFile(
            $included,
            str_pad('<?php', $offset) . '$other = $GLOBALS["other"]; if (!is_int($other)) { exit; }',
        );
        $this->addFile($main, $main_code);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFilesToShallowScan([$included => $included]);
        $codebase->addFilesToAnalyze([$main => $main]);
        $codebase->scanFiles();

        (new FileAnalyzer($this->project_analyzer, $main, $codebase->config->shortenFileName($main)))->analyze();

        $lines = [];

        foreach (IssueBuffer::getIssuesDataForFile($main) as $issue) {
            if ($issue->type === 'MixedAssignment') {
                $lines[] = $issue->line_from;
            }
        }

        sort($lines);

        self::assertSame([5, 6], $lines);
    }

    public function testConditionOfTheMostFormulaClausesKeepsTheirCorrelations(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $x, ?int $y, int $v): void {
                    if (($x === null || $y !== null) && ' . self::excludedInts(Algebra::MAX_FORMULA_CLAUSES - 1) . ') {
                        if ($x !== null) {
                            /** @psalm-check-type-exact $y = int */;
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testConditionOfMoreFormulaClausesIsAnalysed(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $x, ?int $y, int $v): void {
                    if (($x === null || $y !== null) && ' . self::excludedInts(Algebra::MAX_FORMULA_CLAUSES) . ') {
                        if ($x !== null) {
                            echo $y;
                        }
                    } elseif ($x !== null) {
                        /** @psalm-check-type-exact $x = int */;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @return non-empty-string a conjunction of $count clauses
     * @psalm-pure
     */
    private static function excludedInts(int $count): string
    {
        return implode(' && ', array_map(static fn(int $i): string => '$v !== ' . $i, range(1, $count)));
    }

    public function testRepeatedNullsafeFetchIdenticalToABoolLiteralIsStillRedundant(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Item {
                public bool $flag = true;
            }

            function andRepeat(?Item $item): string {
                if ($item?->flag === true && $item?->flag === true) {
                    return "y";
                }

                return "n";
            }');

        $this->analyzeFile($file_path, new Context());

        $redundant_conditions = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'RedundantCondition' && str_ends_with($issue->message, 'has already been asserted')) {
                $redundant_conditions[] = $issue->line_from . ': ' . $issue->message;
            }
        }

        sort($redundant_conditions);

        self::assertSame(
            [
                '7: $item is not null has already been asserted',
                '7: $item->flag has already been asserted',
            ],
            $redundant_conditions,
        );
    }

    public function testRepeatedNullCheckOfTheReceiverOfANullsafeCallIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Node {
                public ?Node $next = null;
                public ?int $value = null;
                public function next(): ?Node { return $this->next; }
            }

            function f(?Node $node): string {
                if ($node?->next()?->value !== null && $node !== null) {
                    return "y";
                }

                return "n";
            }');

        $this->analyzeFile($file_path, new Context());

        $repeated = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if (str_ends_with($issue->message, ' has already been asserted')) {
                $repeated[] = $issue->message;
            }
        }

        self::assertSame(['$node is not null has already been asserted'], $repeated);
    }

    public function testNarrowingUndefinedClassWithAnotherUndefinedClassOnlyReportsUndefinedClass(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Broadcaster
            {
                public function __construct(private MissingHubInterface $hub) {}

                public function viaIsA(): void
                {
                    if (is_a($this->hub, MissingFrankenHub::class)) {
                        echo "a";
                    }
                }

                public function viaInstanceOf(): void
                {
                    if ($this->hub instanceof MissingFrankenHub) {
                        echo "b";
                    }
                }
            }');

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . '@' . $issue->line_from;
        }

        self::assertSame(
            [
                'UndefinedClass@4',
                'UndefinedClass@8',
                'UndefinedClass@15',
            ],
            $issues,
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'emptyStringThatSkipsAnIfNarrowingToNonFalsyIsKept' => [
                'code' => '<?php
                    function withoutElse(string $m): string {
                        if ("" !== $m) {
                            if ($m === "0") {
                                throw new Exception("zero");
                            }
                        }
                        /** @psalm-check-type-exact $m = string */;

                        return $m ?: "default";
                    }

                    function withElse(string $m): string {
                        if ("" !== $m) {
                            if ($m === "0") {
                                throw new Exception("zero");
                            }
                        } else {
                            echo "empty";
                        }
                        /** @psalm-check-type-exact $m = string */;

                        return $m ?: "default";
                    }

                    function withElseif(string $m): string {
                        if ("" !== $m) {
                            if ($m === "0") {
                                throw new Exception("zero");
                            }
                        } elseif (rand(0, 1)) {
                            echo "empty";
                        }
                        /** @psalm-check-type-exact $m = string */;

                        return $m ?: "default";
                    }

                    function elseifConditionAssignsAnotherVariable(string $m, string $o): string {
                        if ("" !== $m) {
                            if ($m === "0") {
                                throw new Exception("zero");
                            }
                        } elseif ($o = (string) rand(0, 1)) {
                            echo $o;
                        }
                        /** @psalm-check-type-exact $m = string */;

                        return $m ?: "default";
                    }

                    function elseAssigns(string $m): string {
                        if ("" !== $m) {
                            if ($m === "0") {
                                throw new Exception("zero");
                            }
                        } else {
                            $m = "default";
                        }
                        /** @psalm-check-type-exact $m = non-falsy-string */;

                        return $m;
                    }

                    function elseLeaves(string $m): string {
                        if ("" !== $m) {
                            if ($m === "0") {
                                throw new Exception("zero");
                            }
                        } else {
                            return "default";
                        }
                        /** @psalm-check-type-exact $m = non-falsy-string */;

                        return $m;
                    }

                    function nestedIfReturns(string $m): string {
                        if ("" !== $m) {
                            if ($m === "0") {
                                return "zero";
                            }
                        }
                        /** @psalm-check-type-exact $m = string */;

                        return $m ?: "default";
                    }

                    function nullable(?string $m): string {
                        if ($m !== null && $m !== "") {
                            if ($m === "0") {
                                throw new Exception("zero");
                            }
                        }
                        /** @psalm-check-type-exact $m = null|string */;

                        return (string) $m;
                    }

                    function intRange(int $i): int {
                        if ($i > 0) {
                            if ($i === 5) {
                                throw new Exception("five");
                            }
                        }

                        return $i < 0 ? 0 : $i;
                    }',
            ],
            'classOfAnObjectOfAClassThatIsNotFinalMayBeAnotherOne' => [
                'code' => '<?php
                    class A {}

                    function f(A $a): void {
                        if (get_class($a) !== A::class) {
                            echo "a child";
                        }
                    }',
            ],
            'looseEqualityOfArraysOfDifferentValueTypesKeepsBoth' => [
                'code' => '<?php
                    /**
                     * @param list<int> $li
                     * @param list<string> $ls
                     * @param array<string, float> $af
                     */
                    function f(array $li, array $ls, array $af): void {
                        if ($li == $ls) {
                            /** @psalm-check-type-exact $li = list<int> */;
                            /** @psalm-check-type-exact $ls = list<string> */;
                        }

                        if ($af != $ls) {
                            /** @psalm-check-type-exact $af = array<string, float> */;
                        }
                    }

                    /**
                     * @param list<list<int>> $lli
                     * @param list<list<string>> $lls
                     */
                    function nested(array $lli, array $lls): void {
                        if ($lli == $lls) {
                            /** @psalm-check-type-exact $lli = list<list<int>> */;
                        }
                    }

                    /**
                     * @param list<int> $li
                     * @param list<bool> $lb
                     */
                    function boolValues(array $li, array $lb): void {
                        if ($li == $lb) {
                            /** @psalm-check-type-exact $li = list<int> */;
                        }
                    }',
            ],
            'looseEqualityOfArraysOfTheSameValueKindNarrowsLikeIdentity' => [
                'code' => '<?php
                    /** @param list<string> $ls */
                    function literalList(array $ls): void {
                        if ($ls == ["foo", "bar"]) {
                            /** @psalm-check-type-exact $ls = list{"foo", "bar"} */;
                        }
                    }

                    /** @param array<string, string> $as */
                    function literalShape(array $as): void {
                        if ($as == ["a" => "x"]) {
                            /** @psalm-check-type-exact $as = array{a: "x"} */;
                        }
                    }

                    /** @param list<int> $li */
                    function literalInts(array $li): void {
                        if ($li == [1, 2]) {
                            /** @psalm-check-type-exact $li = list{1, 2} */;
                        }
                    }

                    /**
                     * @param list<int> $li
                     * @param list<positive-int> $lp
                     */
                    function narrowerList(array $li, array $lp): void {
                        if ($li == $lp) {
                            /** @psalm-check-type-exact $li = list<int<1, max>> */;
                        }
                    }

                    /**
                     * @param list<int> $li
                     * @param non-empty-list<positive-int> $lp
                     */
                    function nonEmptyList(array $li, array $lp): void {
                        if ($li == $lp) {
                            /** @psalm-check-type-exact $li = non-empty-list<int<1, max>> */;
                        }
                    }',
            ],
            'identicalArraysOfUnrelatedInterfacesIntersectTheirValues' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    /**
                     * @param array<A> $x
                     * @param array<B> $y
                     */
                    function f(array $x, array $y): void {
                        if ($x === $y) {
                            /** @psalm-check-type-exact $x = array<array-key, A&B> */;
                            /** @psalm-check-type-exact $y = array<array-key, A&B> */;
                        }
                    }

                    /**
                     * @param list<A> $x
                     * @param array<int, B> $y
                     */
                    function g(array $x, array $y): void {
                        if ($x === $y) {
                            /** @psalm-check-type-exact $x = list<A&B> */;
                            /** @psalm-check-type-exact $y = list<A&B> */;
                        }
                    }',
            ],
            'identicalArraysOfAnInterfaceAndItsImplementationKeepTheNarrower' => [
                'code' => '<?php
                    interface A {}
                    final class C implements A {}

                    /**
                     * @param array<A> $x
                     * @param array<C> $y
                     */
                    function f(array $x, array $y): void {
                        if ($x === $y) {
                            /** @psalm-check-type-exact $x = array<array-key, C> */;
                            /** @psalm-check-type-exact $y = array<array-key, C> */;
                        }
                    }',
            ],
            'isScalarOfACallableKeepsItsCallableString' => [
                'code' => '<?php
                    /** @var callable|int $c */
                    $c = rand(0, 1) ? "strlen" : 5;

                    $scalar = null;
                    $other = null;

                    if (is_scalar($c)) {
                        $scalar = $c;
                    } else {
                        $other = $c;
                    }',
                'assertions' => [
                    '$scalar===' => 'callable-string|int|null',
                    '$other===' => 'callable-array{0: class-string|object, 1: non-empty-string}|callable-object|null',
                ],
            ],
            'isScalarOfATemplateBoundedByACallableIsPossible' => [
                'code' => '<?php
                    /**
                     * @template T of callable
                     * @param T $c
                     */
                    function takesTemplate($c): void {
                        if (is_scalar($c)) {
                            echo $c;
                        }
                    }

                    function negated(callable $c): void {
                        if (!is_scalar($c)) {
                            echo "not a string";
                        }
                    }',
            ],
            'isArrayOfATemplateBoundedByACallableIsPossible' => [
                'code' => '<?php
                    /**
                     * @template T of callable
                     * @param T $c
                     * @return non-empty-string|null
                     */
                    function methodName($c): ?string {
                        if (is_array($c)) {
                            return $c[1];
                        }

                        return null;
                    }',
            ],
            'isStringOfATemplateBoundedByACallableIsPossible' => [
                'code' => '<?php
                    /**
                     * @template T of callable
                     * @param T $c
                     * @return callable-string|null
                     */
                    function functionName($c): ?string {
                        if (is_string($c)) {
                            return $c;
                        }

                        return null;
                    }',
            ],
            'isObjectOfATemplateBoundedByACallableIsPossible' => [
                'code' => '<?php
                    /**
                     * @template T of callable
                     * @param T $c
                     * @return callable-object|null
                     */
                    function invokable($c): ?object {
                        if (is_object($c)) {
                            return $c;
                        }

                        return null;
                    }',
            ],
            'isObjectOfATemplateBoundedByACallableOrAnIntIsPossible' => [
                'code' => '<?php
                    /**
                     * @template T of callable|int
                     * @param T $c
                     * @return callable-object|null
                     */
                    function invokable($c): ?object {
                        if (is_object($c)) {
                            return $c;
                        }

                        return null;
                    }',
            ],
            'isArrayOfANestedTemplateBoundedByACallableIsPossible' => [
                'code' => '<?php
                    /**
                     * @template U of callable
                     * @template T of U
                     * @param T $c
                     */
                    function nested($c): void {
                        if (is_array($c)) {
                            echo "array";
                        }
                    }',
            ],
            'isObjectOfANestedTemplateBoundedByACallableIsPossible' => [
                'code' => '<?php
                    /**
                     * @template U of callable
                     * @template T of U
                     * @param T $c
                     */
                    function nested($c): void {
                        if (is_object($c)) {
                            echo "object";
                        }
                    }',
            ],
            'strictFalseComparisonOfACoalesceWithNullIsReachableAfterATruthyCoalesce' => [
                'code' => '<?php
                    /** @param array<string, mixed> $context */
                    function g(array $context): void {
                        if ($context["k"] ?? false) {
                            echo 0;
                        } elseif (false !== ($context["k"] ?? null)) {
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'truthyCoalesceWithFalseEstablishesTheKey' => [
                'code' => '<?php
                    /** @param array{k?: string} $a */
                    function both(array $a): string {
                        if (($a["k"] ?? false) && strlen($a["k"]) > 1) {
                            return $a["k"];
                        }

                        return "";
                    }

                    /** @param array{k?: string|null} $a */
                    function withNull(array $a): string {
                        if (!($a["k"] ?? null)) {
                            return "";
                        }

                        return $a["k"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'truthyCoalesceWithAnotherFalsyDefaultEstablishesTheKey' => [
                'code' => '<?php
                    /** @param array{k?: string} $a */
                    function emptyString(array $a): string {
                        if (($a["k"] ?? "") && strlen($a["k"]) > 1) {
                            return $a["k"];
                        }

                        return "";
                    }

                    /** @param array{k?: string} $a */
                    function zeroString(array $a): string {
                        if (($a["k"] ?? "0") && strlen($a["k"]) > 1) {
                            return $a["k"];
                        }

                        return "";
                    }

                    /** @param array{k?: int} $a */
                    function zero(array $a): int {
                        if (($a["k"] ?? 0) && $a["k"] > 1) {
                            return $a["k"];
                        }

                        return 0;
                    }

                    /** @param array{k?: float} $a */
                    function zeroFloat(array $a): float {
                        if (($a["k"] ?? 0.0) && $a["k"] > 1) {
                            return $a["k"];
                        }

                        return 0.0;
                    }

                    /** @param array{k?: list<int>} $a */
                    function emptyArray(array $a): int {
                        if (($a["k"] ?? []) && count($a["k"]) > 1) {
                            return count($a["k"]);
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'countComparedToAPositiveIntIsNotZero' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @param positive-int $p
                     * @param int<0, max> $z
                     * @param int<2, 5> $r
                     */
                    function f(array $l, int $p, int $z, int $r): void {
                        if (count($l) === $p) {
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        }

                        if ($p === count($l)) {
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        }

                        if (count($l) == $r) {
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        }

                        if (count($l) >= $p) {
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        }

                        if ($p <= count($l)) {
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        }

                        if (count($l) > $z) {
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        }

                        if ($z < count($l)) {
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        }
                    }',
            ],
            'countComparedToAnIntThatMayBeZeroDoesNotNarrowTheArray' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @param positive-int $p
                     * @param int<0, max> $z
                     */
                    function f(array $l, int $p, int $z, int $any): void {
                        if (count($l) === $z) {
                            /** @psalm-check-type-exact $l = list<int> */;
                        }

                        if (count($l) >= $z) {
                            /** @psalm-check-type-exact $l = list<int> */;
                        }

                        if (count($l) > $any) {
                            /** @psalm-check-type-exact $l = list<int> */;
                        }

                        if (count($l) === $p) {
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        } else {
                            /** @psalm-check-type-exact $l = list<int> */;
                        }

                        if (count($l) !== $p) {
                            /** @psalm-check-type-exact $l = list<int> */;
                        }

                        if (count($l) < $p) {
                            /** @psalm-check-type-exact $l = list<int> */;
                        }
                    }',
            ],
            'countComparedToAClassConstantNarrowsTheArray' => [
                'code' => '<?php
                    final class Terms {
                        private const LIMIT = 4;
                        private const ONE = 1;
                        private const ZERO = 0;

                        /** @param non-empty-list<int> $terms */
                        private static function widen(array $terms): int {
                            return 0;
                        }

                        /** @param list<int> $terms */
                        public static function greater(array $terms): int {
                            return count($terms) > self::LIMIT ? self::widen($terms) : 0;
                        }

                        /** @param list<int> $terms */
                        public static function greaterOrEqual(array $terms): int {
                            return count($terms) >= self::ONE ? self::widen($terms) : 0;
                        }

                        /** @param list<int> $terms */
                        public static function constantOnTheLeft(array $terms): int {
                            return self::ZERO < count($terms) ? self::widen($terms) : 0;
                        }

                        /** @param list<int> $terms */
                        public static function equal(array $terms): int {
                            return count($terms) === self::ONE ? self::widen($terms) : 0;
                        }

                        /** @param list<int> $terms */
                        public static function smaller(array $terms): int {
                            if (count($terms) < self::ONE) {
                                return 0;
                            }

                            return self::widen($terms);
                        }

                        /** @param list<int> $terms */
                        public static function smallerOrEqual(array $terms): int {
                            if (count($terms) <= self::ZERO) {
                                return 0;
                            }

                            return self::widen($terms);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'negativeCountComparisonsDoNotNarrowTheArray' => [
                'code' => '<?php
                    final class Counts {
                        private const NEG = -1;

                        /** @param list<int> $a */
                        public static function equalToMinusOne(array $a): int {
                            if (count($a) === -1) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }

                        /** @param list<int> $a */
                        public static function looselyEqualToMinusOne(array $a): int {
                            if (count($a) == -1) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }

                        /** @param list<int> $a */
                        public static function equalToANegativeConstant(array $a): int {
                            if (count($a) === self::NEG) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }

                        /** @param list<int> $a */
                        public static function minusOneOnTheLeft(array $a): int {
                            if (-1 === count($a)) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }

                        /** @param list<int> $a */
                        public static function smallerThanMinusOne(array $a): int {
                            if (count($a) < -1) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }

                        /** @param list<int> $a */
                        public static function smallerThanANegativeConstant(array $a): int {
                            if (count($a) < self::NEG) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }

                        /** @param list<int> $a */
                        public static function smallerThanZero(array $a): int {
                            if (count($a) < 0) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }

                        /** @param list<int> $a */
                        public static function smallerOrEqualToANegativeConstant(array $a): int {
                            if (count($a) <= self::NEG) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }

                        /** @param list<int> $a */
                        public static function greaterThanZeroOnTheLeft(array $a): int {
                            if (0 > count($a)) {
                                return 0;
                            }

                            /** @psalm-check-type-exact $a = list<int> */
                            return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType', 'RedundantCondition'],
                'php_version' => '8.3',
            ],
            'strlenComparedToAClassConstant' => [
                'code' => '<?php
                    final class Lengths {
                        private const ZERO = 0;
                        private const NEG = -1;

                        public static function greater(string $s): void {
                            if (strlen($s) > self::ZERO) {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            }
                        }

                        public static function equalToZero(string $s): void {
                            if (strlen($s) === self::ZERO) {
                                return;
                            }

                            /** @psalm-check-type-exact $s = non-empty-string */
                        }

                        public static function zeroOnTheLeft(string $s): void {
                            if (self::ZERO < strlen($s)) {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            }
                        }

                        public static function greaterThanANegativeConstant(string $s): void {
                            if (strlen($s) > self::NEG) {
                                /** @psalm-check-type-exact $s = string */
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
                'php_version' => '8.3',
            ],
            'strlenAsACondition' => [
                'code' => '<?php
                    final class Lengths {
                        public static function truthy(string $s): void {
                            if (strlen($s)) {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            } else {
                                /** @psalm-check-type-exact $s = \'\' */
                            }
                        }

                        public static function negated(string $s): void {
                            if (!strlen($s)) {
                                /** @psalm-check-type-exact $s = \'\' */
                                return;
                            }

                            /** @psalm-check-type-exact $s = non-empty-string */
                        }

                        public static function multibyte(string $s): void {
                            if (mb_strlen($s)) {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            }
                        }

                        public static function ternary(string $s): string {
                            return strlen($s) ? $s : "default";
                        }

                        public static function inAConjunction(string $s, bool $b): void {
                            if ($b && strlen($s)) {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            }
                        }

                        public static function inADisjunction(string $s, bool $b): void {
                            if ($b || strlen($s)) {
                                /** @psalm-check-type-exact $s = string */
                            } else {
                                /** @psalm-check-type-exact $s = \'\' */
                            }
                        }

                        public static function nullable(?string $s): void {
                            // strlen(null) is 0: a null isn\'t told apart from an empty string
                            if (strlen($s ?? "")) {
                                /** @psalm-check-type-exact $s = string|null */
                            }
                        }

                        /** @param non-empty-string $s */
                        public static function arguments(string $s): void {}

                        public static function call(string $s): void {
                            if (strlen($s)) {
                                self::arguments($s);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'falsyLowercaseString' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return ''|'0' */
                    function lower(string $s): string {
                        $lower = strtolower($s);
                        if (!$lower) {
                            return $lower;
                        }
                        return '';
                    }
                    PHP,
            ],
            'falsyLiteralString' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param literal-string $s */
                    function check(string $s): void {
                        if (!$s) {
                            /** @psalm-check-type-exact $s = ''|'0' */;
                        }
                    }
                    PHP,
            ],
            'multibyteLengthOfZeroIsNotAnEmptyString' => [
                'code' => '<?php
                    final class Lengths {
                        public static function falsy(string $s): void {
                            if (!mb_strlen($s, "ISO-2022-JP")) {
                                /** @psalm-check-type-exact $s = string */
                            } else {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            }
                        }

                        public static function equalToZero(string $s): void {
                            if (mb_strlen($s, "ISO-2022-JP") === 0) {
                                /** @psalm-check-type-exact $s = string */
                            } else {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            }
                        }

                        public static function greaterThanZero(string $s): void {
                            if (mb_strlen($s, "ISO-2022-JP") > 0) {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            } else {
                                /** @psalm-check-type-exact $s = string */
                            }
                        }

                        public static function singleByte(string $s): void {
                            if (!strlen($s)) {
                                /** @psalm-check-type-exact $s = "" */
                            } else {
                                /** @psalm-check-type-exact $s = non-empty-string */
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'instanceofParentNarrowsToTheParentClass' => [
                'code' => '<?php
                    interface Shape {}

                    class Box implements Shape {
                        public function getSize(): int {
                            return 1;
                        }
                    }

                    final class TaggedBox extends Box {
                        public function narrowed(Shape $shape): int {
                            if ($shape instanceof parent) {
                                /** @psalm-check-type-exact $shape = Box */
                                return $shape->getSize();
                            }

                            return 0;
                        }

                        public function negated(Shape $shape): int {
                            if (!$shape instanceof parent) {
                                return 0;
                            }

                            return $shape->getSize();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'parentOfTheClassUsingATraitNarrowsInTheTraitCode' => [
                'code' => '<?php
                    interface Shape {}

                    class Box implements Shape {
                        public function getSize(): int {
                            return 1;
                        }
                    }

                    trait T {
                        public function viaInstanceof(Shape $shape): int {
                            if ($shape instanceof parent) {
                                return $shape->getSize();
                            }

                            return 0;
                        }
                    }

                    final class UsesTrait extends Box {
                        use T;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'isAParentClassNarrowsToTheParentClass' => [
                'code' => '<?php
                    interface Shape {}

                    class Box implements Shape {
                        public function getSize(): int {
                            return 1;
                        }
                    }

                    final class TaggedBox extends Box {
                        public function narrowed(Shape $shape): int {
                            if (is_a($shape, parent::class)) {
                                /** @psalm-check-type-exact $shape = Box */
                                return $shape->getSize();
                            }

                            return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'getClassIdenticalToParentClassNarrowsToTheParentClass' => [
                'code' => '<?php
                    interface Shape {}

                    class Box implements Shape {
                        public function getSize(): int {
                            return 1;
                        }
                    }

                    final class TaggedBox extends Box {
                        public function narrowed(Shape $shape): int {
                            if (get_class($shape) === parent::class) {
                                return $shape->getSize();
                            }

                            return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'classConstantIdenticalToParentClassNarrowsToTheParentClass' => [
                'code' => '<?php
                    interface Shape {}

                    class Box implements Shape {
                        public function getSize(): int {
                            return 1;
                        }
                    }

                    final class TaggedBox extends Box {
                        public function narrowed(Shape $shape): int {
                            if ($shape::class === parent::class) {
                                return $shape->getSize();
                            }

                            return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'negatedIsFloatCombinesTheRemainingTypes' => [
                'code' => '<?php
                    /** @var numeric|"a" $x */
                    $x = $_GET["x"];
                    if (is_float($x)) {
                        exit;
                    }
                ',
                'assertions' => [
                    '$x===' => 'int|non-empty-string',
                ],
            ],
            'varAssignedUnderConditionIsDefinedUnderTheSameCondition' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 1;
                        }
                        if ($b) {
                            echo $x;
                        }
                    }',
            ],
            'varAssignedInTheRightOperandOfAnOrIsDefinedUnderTheSameOr' => [
                'code' => '<?php
                    final class Progress {
                        public function advance(): void {
                            echo ".";
                        }
                    }

                    $a = rand(0, 1) === 1;

                    $a || $p = new Progress;
                    $a || $p->advance();',
            ],
            'varAssignedUnderConditionIsDefinedUnderTheSameConditionWithAnElse' => [
                'code' => '<?php
                    function f(bool $b, bool $c): void {
                        if ($b) {
                            $x = 1;
                        } elseif ($c) {
                            echo "c";
                        } else {
                            echo "no";
                        }
                        if ($b) {
                            echo $x;
                        }
                    }',
            ],
            'variablePassedToAnUnresolvedMethodByAnElseIfConditionStaysNarrowedInTheElse' => [
                'code' => '<?php
                    function takes(string $s): void { echo $s; }

                    function f(?string $v, mixed $o): void {
                        if ($v === null) {
                            return;
                        } elseif ($o->foo($v)) {
                            echo 1;
                        } else {
                            takes($v);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'offsetOfAnArrayPassedToAnUnknownFunctionByAnElseIfConditionStaysNarrowed' => [
                'code' => '<?php
                    /** @param array<string, ?string> $x */
                    function f(array $x): int {
                        if (!isset($x["a"])) {
                            return 0;
                        } elseif (unknown_function($x)) {
                            return 1;
                        }
                        return strlen($x["a"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedFunction'],
                'php_version' => '8.0',
            ],
            'propertyAnElseIfConditionMayWriteThroughAnAliasStaysNarrowed' => [
                'code' => '<?php
                    final class P {
                        public ?string $v = null;
                    }

                    function f(P $p, P $q): int {
                        if ($p->v === null) {
                            return 0;
                        } elseif (($q->v = "x") === "y") {
                            return 1;
                        }
                        return strlen($p->v);
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'propertyWrittenByAnElseIfConditionIsNotRedundantlyCheckedAfterTheIf' => [
                'code' => '<?php
                    final class P {
                        public bool $f = false;

                        public function reset(): bool {
                            $this->f = !$this->f;
                            return (bool) rand(0, 1);
                        }

                        public function run(): void {
                            if ($this->f) {
                                $x = 1;
                            } elseif ($this->reset()) {
                                return;
                            }
                            if ($this->f && isset($x)) {
                                echo 1;
                            }
                        }
                    }',
            ],
            'staticPropertiesWrittenByAnElseIfConditionAreCheckedAgainAfterTheIf' => [
                'code' => '<?php
                    function g(): ?string { return rand(0, 1) ? "a" : null; }

                    final class S {
                        public static bool $f = false;
                        public static ?string $a = null;
                        public static ?string $b = null;

                        public static function reset(): bool {
                            self::$f = !self::$f;
                            self::$a = g();
                            self::$b = g();
                            return (bool) rand(0, 1);
                        }
                    }

                    function f(?string $z): void {
                        if ($z === null) {
                            return;
                        } elseif (S::$a === null && S::$b === null) {
                            return;
                        } elseif (S::reset()) {
                            return;
                        }
                        if (S::$a === null && S::$b === null) {
                            echo 1;
                        }
                    }',
            ],
            'conditionOfALeavingIfIsKeptAfterALeavingElseIf' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, bool $c): int {
                        if ($a === null && $b === null) {
                            return 1;
                        } elseif ($c) {
                            return 2;
                        }
                        return $a === null ? strlen($b) : 3;
                    }',
            ],
            'conditionOfALeavingIfIsKeptAfterAnElseIfAndAnElse' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, bool $c): int {
                        if ($a === null && $b === null) {
                            return 1;
                        } elseif ($c) {
                            echo "c";
                        } else {
                            echo "else";
                        }
                        return $a === null ? strlen($b) : 3;
                    }',
            ],
            'conditionOfTheOnlyElseIfThatGoesOnIsKept' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, bool $c): int {
                        if ($c) {
                            return 1;
                        } elseif ($a !== null || $b !== null) {
                            echo "elseif";
                        } else {
                            return 2;
                        }
                        return $a === null ? strlen($b) : 3;
                    }',
            ],
            'whatTheBodyOfTheOnlyBranchThatGoesOnChecksIsKept' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, bool $c): int {
                        if ($c) {
                            if ($a === null && $b === null) {
                                return 1;
                            }
                        } else {
                            return 2;
                        }
                        return $a === null ? strlen($b) : 3;
                    }',
            ],
            'clauseOfTheSkippedBranchIsKeptWhenTheBranchAssignmentMakesItTrue' => [
                'code' => '<?php
                    function findFoo(int $fooId): stdClass {
                        return new stdClass();
                    }

                    function processFoo(?stdClass $foo): void {
                        $fooId = rand(0, 1);

                        if (is_null($foo) && 0 !== $fooId) {
                            $foo = findFoo($fooId);
                        }

                        if (0 !== $fooId) {
                            /** @psalm-check-type-exact $foo = stdClass */;
                        }
                    }',
            ],
            'clauseOfTheSkippedBranchIsKeptInALoopWhenTheBranchAssignmentMakesItTrue' => [
                'code' => '<?php
                    $x = [
                        ["type" => "other"],
                        ["type" => "foo", "title" => "Foo!"],
                        ["type" => "bar"],
                    ];

                    $result = null;
                    foreach ($x as $item) {
                        if ($item["type"] === "foo" || $item["type"] === "bar" && $result === null) {
                            $result = [
                                "title" => $item["title"] ?? "",
                                "items" => [],
                            ];
                        }
                        if ($item["type"] === "bar") {
                            $result["items"][] = $item;
                        }
                    }',
            ],
            'clauseOfTheSkippedTernaryBranchIsKeptWhenTheBranchAssignmentMakesItTrue' => [
                'code' => '<?php
                    function processFoo(?stdClass $foo): void {
                        $fooId = rand(0, 1);

                        is_null($foo) && 0 !== $fooId ? ($foo = new stdClass()) : null;

                        if (0 !== $fooId) {
                            /** @psalm-check-type-exact $foo = stdClass */;
                        }
                    }',
            ],
            'clauseOfTheSkippedBranchIsKeptWhenEveryBranchAssignmentMakesItTrue' => [
                'code' => '<?php
                    function f(?string $s, bool $b, int $i): void {
                        if ($s === null && $i > 0) {
                            if ($b) {
                                $s = "a";
                            } else {
                                $s = "b";
                            }
                        }

                        if ($i > 0) {
                            /** @psalm-check-type-exact $s = string */;
                        }
                    }',
            ],
            'clauseOfTheSkippedBranchIsLostWhenTheBranchAssignmentMayNotMakeItTrue' => [
                'code' => '<?php
                    function maybeFoo(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    function processFoo(?stdClass $foo): void {
                        $fooId = rand(0, 1);

                        if (is_null($foo) && 0 !== $fooId) {
                            $foo = maybeFoo();
                        }

                        if (0 !== $fooId) {
                            /** @psalm-check-type-exact $foo = null|stdClass */;
                        }
                    }',
            ],
            'varAssignedUnderNotNullIsDefinedUnderTheSameCheck' => [
                'code' => '<?php
                    interface Span {
                        public function child(): Span;
                        public function finish(): void;
                    }

                    function process(?Span $parent): void {
                        if ($parent !== null) {
                            $span = $parent->child();
                        }
                        if ($parent !== null) {
                            $span->finish();
                        }
                    }',
            ],
            'varAssignedUnderConjunctionIsDefinedUnderTheSameConjunction' => [
                'code' => '<?php
                    function f(bool $b, bool $c): void {
                        if ($b && $c) {
                            $x = 1;
                        }
                        if ($b && $c) {
                            echo $x;
                        }
                    }',
            ],
            'varAssignedUnderNegatedConditionIsDefinedAfterLeavingOtherwise' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if (!$b) {
                            $x = 1;
                        }
                        if ($b) {
                            return;
                        }
                        echo $x;
                    }',
            ],
            'flagAssignedInEveryBranchTellsWhetherTheBranchDefiningAVarRan' => [
                'code' => '<?php
                    function f(bool $condition): void {
                        if ($condition) {
                            $success = false;
                            $var1 = true;
                        } else {
                            $success = true;
                        }

                        if ($success) {
                            $var1 = true;
                        }

                        print_r($var1);
                    }',
            ],
            'flagCheckedAgainDefinesWhatItsBranchDefined' => [
                'code' => '<?php
                    function f(bool $c): void {
                        if ($c) {
                            $s = false;
                            $v = 1;
                        } else {
                            $s = true;
                        }

                        if (!$s) {
                            echo $v;
                        }
                    }',
            ],
            'flagTheIfChangesDefinesWhatTheIfDefined' => [
                'code' => '<?php
                    function f(bool $c): void {
                        $s = true;
                        if ($c) {
                            $s = false;
                            $v = 1;
                        }

                        if (!$s) {
                            echo $v;
                        }
                    }',
            ],
            'stringAndNullFlagsDefineWhatTheirBranchDefined' => [
                'code' => '<?php
                    function f(bool $c): void {
                        if ($c) {
                            $mode = "a";
                            $v = 1;
                        } else {
                            $mode = "b";
                        }

                        if ($mode === "a") {
                            echo $v;
                        }
                    }

                    function g(bool $c): void {
                        if ($c) {
                            $error = null;
                            $v = 1;
                        } else {
                            $error = "failed";
                        }

                        if ($error === null) {
                            echo $v;
                        }
                    }',
            ],
            'flagOfTheElseSaysNothingWhenTheIfChangesTheCondition' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);
                    $d = (bool) rand(0, 1);

                    if ($c) {
                        $s = false;
                        $c = $d;
                    } else {
                        $s = true;
                    }

                    $r = !$c ? $s : null;',
                'assertions' => [
                    '$r===' => 'bool|null',
                ],
            ],
            'flagOfTheIfSaysNothingWhenTheElseChangesTheCondition' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);
                    $d = (bool) rand(0, 1);

                    if ($c) {
                        $s = false;
                    } else {
                        $s = true;
                        $c = $d;
                    }

                    $r = $c ? $s : null;',
                'assertions' => [
                    '$r===' => 'bool|null',
                ],
            ],
            'varABranchLeavesWithOneOfSeveralLiteralsSaysNothingOfWhichOne' => [
                'code' => '<?php
                    function f(?string $env, string $prefix): ?string {
                        if (null === $env) {
                            if (!in_array($prefix, ["int", "float"], true)) {
                                return null;
                            }
                        }

                        if ("int" === $prefix) {
                            if (null !== $env) {
                                return $env;
                            }
                        }

                        return null;
                    }',
            ],
            'flagABranchSetsFromADocblockMakesNoContradictionLater' => [
                'code' => '<?php
                    /** @return true */
                    function docTrue(): bool {
                        return true;
                    }

                    function f(bool $c): void {
                        $s = false;
                        if ($c) {
                            $s = docTrue();
                        }
                        if ($c && !$s) {
                            echo "x";
                        }
                    }',
            ],
            'varDefinedUnderAFlagCheckedThroughAnotherFlagIsDefined' => [
                'code' => '<?php
                    function f(?string $exposed, bool $locked, bool $two): void {
                        $which = "all";
                        if ($exposed) {
                            $identifier = "id" . $exposed;
                            if ($locked) {
                                $which = $two ? "minmax" : "value";
                            }
                        }
                        $available = $which === "all" || $which === "minmax";
                        if ($available) {
                            if ($exposed) {
                                echo $identifier;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'flagOfABranchNarrowsItsCondition' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);

                    if ($c) {
                        $s = false;
                    } else {
                        $s = true;
                    }

                    $r = $s ? $c : null;',
                'assertions' => [
                    '$r===' => 'false|null',
                ],
            ],
            'varAssignedUnderConditionIsDefinedUnderTheSameConditionAfterAnOrAssignment' => [
                'code' => '<?php
                    function f(bool $b, bool $c, int $i): void {
                        if ($b) {
                            $x = 1;
                        }
                        if (!$b && !$c) {
                            return;
                        }
                        $d = $c || $i > 0;
                        if ($d) {
                            if ($b) {
                                echo $x;
                            }
                        }
                    }',
            ],
            'varAssignedUnderConditionIsDefinedUnderTheSameConditionAfterAnIfWithAnOrCondition' => [
                'code' => '<?php
                    function f(bool $b, bool $c, int $i): void {
                        if ($b) {
                            $x = 1;
                        }
                        if (!$b && !$c) {
                            return;
                        }
                        if ($c || $i > 0) {
                            echo $i;
                        }
                        if ($i > 1) {
                            if ($b) {
                                echo $x;
                            }
                        }
                    }',
            ],
            'varAssignedUnderConditionIsDefinedUnderTheSameConditionInAnElseifAfterAnOrCondition' => [
                'code' => '<?php
                    function f(bool $b, bool $c, int $i, int $j): void {
                        if ($b) {
                            $x = 1;
                        }
                        if (!$b && !$c) {
                            return;
                        }
                        if (($c || $i > 0) && $j > 3) {
                            echo $i;
                        } elseif ($j > 1) {
                            if ($b) {
                                echo $x;
                            }
                        }
                    }',
            ],
            'varNarrowedUnderAConditionIsNarrowedAfterAnOrAssignment' => [
                'code' => '<?php
                    function g(?string $a, ?string $z, int $i): void {
                        if ($a === null && $z === null) {
                            return;
                        }
                        $d = $a === null || $i > 0;
                        if ($d) {
                            if ($a === null) {
                                echo strlen($z);
                            }
                        }
                    }',
            ],
            'getClassComparedToAClassStringConstantNarrowsToItsBound' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}
                    final class Bar {}

                    final class Holder {
                        /** @var class-string<Bar> */
                        public const TYPE = Bar::class;

                        public function check(Foo|Bar $x): void {
                            if (get_class($x) === static::TYPE) {
                                /** @psalm-check-type-exact $x = Bar */
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classComparedToAClassStringOfANonFinalClassNarrowsOnlyWhereItIsTrue' => [
                'code' => <<<'PHP'
                    <?php
                    class Bar {}
                    final class Sub extends Bar {}
                    final class Foo {}

                    /** @param class-string<Bar> $cs */
                    function f(Bar $x, string $cs): void {
                        if ($x::class === $cs) {
                            /** @psalm-check-type-exact $x = Bar */
                            echo 1;
                        }
                    }

                    /** @param class-string<Bar> $cs */
                    function g(Bar|Foo $x, string $cs): void {
                        if ($x::class === $cs) {
                            /** @psalm-check-type-exact $x = Bar */
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $x = Bar|Foo */
                            echo 2;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classNotEqualToALiteralClassStringConstantNarrowsAfterAnEarlyReturn' => [
                'code' => <<<'PHP'
                    <?php
                    final class Holder {
                        private const CLS = \stdClass::class;

                        public function check(object $o): void {
                            if ($o::class !== self::CLS) {
                                return;
                            }

                            /** @psalm-check-type-exact $o = stdClass */
                            echo 1;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'ifSkippedByAnotherOperandKeepsTheValuesThatSkipIt' => [
                'code' => '<?php
                    final class A {}

                    function f(?A $a, bool $b): void {
                        if ($b || $a === null) {
                            if ($a !== null) {
                                return;
                            }
                        }

                        /** @psalm-check-type-exact $a = A|null */
                    }

                    /** @param int|string|null $a */
                    function g($a, bool $b): void {
                        if ($a === null || (is_int($a) && $b)) {
                            if ($a !== null) {
                                return;
                            }
                        }

                        /** @psalm-check-type-exact $a = int|null|string */
                    }',
            ],
            'ifSkippedByAnotherOperandDoesNotNarrowTheValuesThatSkipIt' => [
                'code' => '<?php
                    /**
                     * @param 1|2|3 $a
                     * @param 1|2|3 $b
                     */
                    function test(int $a, int $b): string {
                        if ($a == 1 || $a == 2 || $b == 1 || $b == 2) {
                            if ($b == 3 || $a == 3) {
                                return "false1";
                            }
                        }

                        if ($a == 3) {
                            return "true";
                        }

                        return "false2";
                    }',
            ],
            'ifSkippedByAnotherOperandStillNarrowsWhatTheBodyAssigns' => [
                'code' => '<?php
                    final class A {}

                    function f(?A $a, bool $force): A {
                        if ($a === null || $force) {
                            $a = new A();
                        }

                        /** @psalm-check-type-exact $a = A */
                        return $a;
                    }

                    function g(?A $a, bool $b): A {
                        if ($b || $a === null) {
                            return new A();
                        }

                        /** @psalm-check-type-exact $a = A */
                        return $a;
                    }

                    function h(?string $s): string {
                        if ($s === null || $s === "") {
                            $s = "a";
                        }

                        /** @psalm-check-type-exact $s = non-empty-string */
                        return $s;
                    }',
            ],
            'andOutsideTheConjunctsOfTheConditionDoesNotNarrowTheBody' => [
                'code' => '<?php
                    function f(?int $a, bool $d): void {
                        if ($d xor ($a !== null && $a > 0)) {
                            /** @psalm-check-type-exact $a = int|null */
                        }
                    }

                    function g(?int $p, ?string $q, bool $r): void {
                        if (!($p === 0 && !($q !== null && $r))) {
                            /** @psalm-check-type-exact $p = int|null */
                        }
                    }',
            ],
            'andConjunctsOfTheConditionNarrowTheBody' => [
                'code' => '<?php
                    function takesBool(bool $b): bool {
                        return $b;
                    }

                    function f(?int $a, ?string $s, bool $c): void {
                        if ($a !== null && $a > 0) {
                            /** @psalm-check-type-exact $a = int<1, max> */
                        }

                        if ($c && ($a !== null && $a > 0)) {
                            /** @psalm-check-type-exact $a = int<1, max> */
                        }

                        if (($t = $s) !== null && $c) {
                            /** @psalm-check-type-exact $t = string */
                        }
                    }

                    function negatedOr(?string $s, bool $c): void {
                        if (!(($t = $s) === null || $c)) {
                            /** @psalm-check-type-exact $t = string */
                            echo $t;
                        }
                    }

                    function doubleNegatedAnd(?string $s, bool $c): void {
                        if (!!(($t = $s) !== null && $c)) {
                            /** @psalm-check-type-exact $t = string */
                            echo $t;
                        }
                    }

                    function comparedToTrue(bool $b, string $input): void {
                        if (($b && ($s = $input)) === true) {
                            /** @psalm-check-type-exact $s = non-falsy-string */
                            echo $s;
                        }

                        if (true == ($b && ($t = $input))) {
                            /** @psalm-check-type-exact $t = non-falsy-string */
                            echo $t;
                        }
                    }

                    function g(?int $a): void {
                        if (takesBool($a !== null && $a > 0)) {
                            /** @psalm-check-type-exact $a = int|null */
                        }
                    }',
            ],
            'callWithAParamOutComparedWithTrueInAnIfIsAnalysedOnce' => [
                'code' => '<?php
                    /** @param-out string $value */
                    function convert(int &$value): bool {
                        $value = "a";
                        return true;
                    }

                    /** @param resource $file */
                    function close($file): bool {
                        if (fclose($file) === true) {
                            return true;
                        }

                        return false;
                    }

                    function trueOnTheLeft(int $i): string {
                        if (true === convert($i)) {
                            return $i;
                        }

                        return "";
                    }

                    function loose(int $i): string {
                        if (convert($i) == true) {
                            return $i;
                        }

                        return "";
                    }

                    function inAnElseif(int $i, bool $b): string {
                        if ($b) {
                            return "";
                        } elseif (convert($i) === true) {
                            return $i;
                        }

                        return "";
                    }

                    function negated(int $i): string {
                        if (!(convert($i) === true)) {
                            return "";
                        }

                        return $i;
                    }

                    function conjunction(?string $a, ?string $b): string {
                        if (($a !== null && $b !== null) === true) {
                            return $a . $b;
                        }

                        return "";
                    }

                    function assigned(?string $a): string {
                        if ((($c = $a) !== null) === true) {
                            return $c;
                        }

                        return "";
                    }',
            ],
            'leavingIfKeepsWhatItsConditionChanged' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }

                        public function leftCall(bool $c): void {
                            if ($this->foo === null) {
                                return;
                            }

                            if (!$this->load() || $c) {
                                return;
                            }

                            /** @psalm-check-type-exact $this->foo = int|null */
                        }

                        public function rightCall(bool $c): void {
                            if ($this->foo === null) {
                                return;
                            }

                            if ($c || !$this->load()) {
                                return;
                            }

                            /** @psalm-check-type-exact $this->foo = int|null */
                        }

                        public function andCall(bool $c): void {
                            if ($this->foo === null) {
                                return;
                            }

                            if (!$this->load() && $c) {
                                return;
                            }

                            /** @psalm-check-type-exact $this->foo = int|null */
                        }
                    }',
            ],
            'leavingIfKeepsTheNarrowingsItsConditionLeaves' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;

                        /** @psalm-mutation-free */
                        public function check(): bool {
                            return true;
                        }

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }

                        public function pureCall(bool $c): void {
                            if ($this->foo === null) {
                                return;
                            }

                            if (!$this->check() || $c) {
                                return;
                            }

                            /** @psalm-check-type-exact $this->foo = int */
                        }

                        public function assignment(?string $s): void {
                            if ($this->foo === null) {
                                return;
                            }

                            if (($t = $s) === null || !$this->load()) {
                                return;
                            }

                            /** @psalm-check-type-exact $t = string */
                            echo $t;

                            /** @psalm-check-type-exact $this->foo = int|null */
                        }
                    }',
            ],
            'leavingIfKeepsTheOffsetsItsConditionCoalesces' => [
                'code' => '<?php
                    /** @param list<array<string, mixed>> $all_streams */
                    function f(array $all_streams): void {
                        $streams = array_values(array_filter($all_streams, fn(array $stream): bool => isset($stream["width"])));

                        if (!($streams[0]["width"] ?? false) || !($streams[0]["height"] ?? false)) {
                            return;
                        }

                        $width = $streams[0]["width"];
                        /** @psalm-check-type-exact $width = non-empty-mixed */
                    }

                    /** @param list<mixed> $l */
                    function g(array $l): void {
                        if (!($l[0]["w"] ?? false) || !($l[0]["h"] ?? false)) {
                            return;
                        }

                        $w = $l[0]["w"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'ifWithAMixedVariableKeepsWhatItsBranchesAssign' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    function f(mixed $a, int $id): void {
                        if (!is_null($a)) {
                            echo 1;
                        } else {
                            $a = $id;
                        }

                        takesInt($a);
                    }

                    interface Job {}

                    function make(): mixed {
                        return null;
                    }

                    function worker(): void {
                        if (!is_null($job = make())) {
                            echo 1;
                        }

                        /** @psalm-check-type-exact $job = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedArrayItemCheckedInIfDoesNotNarrowAfterIf' => [
                'code' => '<?php
                    /** @param array<string, mixed> $config */
                    function item(array $config): array {
                        if (is_string($config["items"])) {
                            echo $config["items"];
                        }

                        return $config["items"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedArrayItemNullCheckedInIfDoesNotKeepNull' => [
                'code' => '<?php
                    /** @param array<string, mixed> $options */
                    function f(array $options, ?string $as): string {
                        $options = ["as" => $options["as"] ?? $as];
                        if ($options["as"] === null) {
                            throw new RuntimeException("x");
                        }

                        return $options["as"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedItemOfListCheckedAgainstNullOrFalseIsNotPossiblyUndefinedOnTheNextRead' => [
                'code' => '<?php
                    /** @param list<mixed> $values */
                    function notNull(array $values, int $i): void {
                        if ($values[$i] !== null) {
                            strlen($values[$i]);
                        }
                    }

                    /** @param list<mixed> $values */
                    function inLoop(array $values): void {
                        foreach ([1, 2] as $i) {
                            if ($values[$i] !== null) {
                                strlen($values[$i]);
                            }
                        }
                    }

                    /** @param list<mixed> $values */
                    function earlyReturn(array $values, int $i): void {
                        if ($values[$i] === null) {
                            return;
                        }
                        strlen($values[$i]);
                    }

                    /** @param list<mixed> $values */
                    function notFalse(array $values, int $i): void {
                        if ($values[$i] !== false) {
                            strlen($values[$i]);
                        }
                    }

                    /** @param list<list<mixed>> $values */
                    function nested(array $values, int $i, int $j): void {
                        if ($values[$i][$j] !== null) {
                            strlen($values[$i][$j]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'optionalItemOfShapeThatIsNotNullIsNotPossiblyUndefinedOnTheNextRead' => [
                'code' => '<?php
                    /** @param array{a?: mixed} $shape */
                    function checked(array $shape): void {
                        /** @psalm-suppress PossiblyUndefinedArrayOffset */
                        if ($shape["a"] === null) {
                            return;
                        }

                        strlen($shape["a"]);
                    }

                    /**
                     * @param array{a?: ?string} $shape
                     * @psalm-assert-if-true !null $shape[\'a\']
                     */
                    function hasItem(array $shape): bool {
                        return isset($shape["a"]);
                    }

                    /** @param array{a?: ?string} $shape */
                    function asserted(array $shape): void {
                        if (hasItem($shape)) {
                            strlen($shape["a"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'falsyMixedItemKeepsTheShapeKeyOptional' => [
                'code' => '<?php
                    /** @return array{a?: mixed} */
                    function shape(): array {
                        return [];
                    }

                    $shape = shape();

                    if ($shape["a"]) {
                        exit;
                    }

                    $item = $shape["a"];',
                'assertions' => [
                    '$item===' => 'empty-mixed',
                    '$shape===' => 'array{a?: empty-mixed}',
                ],
                'ignored_issues' => ['MixedAssignment', 'PossiblyUndefinedArrayOffset'],
            ],
            'mixedArrayItemIssetInLoopDoesNotKeepNull' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $data
                     * @param list<string> $names
                     */
                    function f(array $data, array $names): void {
                        foreach ($names as $name) {
                            if (!isset($data[$name])) {
                                continue;
                            }

                            echo $data[$name]->class;
                            $data[$name] = rand(0, 1) ? new stdClass() : null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedPropertyFetch'],
            ],
            'mixedArrayItemIssetInIfDoesNotNarrowAfterIf' => [
                'code' => '<?php
                    /** @param array<string, mixed> $timers */
                    function running(array $timers, string $name): int {
                        if (isset($timers[$name]["start"])) {
                            echo "running";
                        }

                        return count($timers[$name]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'mixedArrayItemCheckedInElseifDoesNotNarrowAfterIf' => [
                'code' => '<?php
                    /** @param array<string, mixed> $c */
                    function f(array $c): array {
                        if (is_string($c["i"])) {
                            $c["i"] = 1;
                            return [];
                        } elseif (is_int($c["i"])) {
                            echo 1;
                        }

                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedArrayItemCheckedInSwitchDoesNotNarrowAfterSwitch' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        switch (true) {
                            case is_string($c["i"]):
                                echo 1;
                                break;
                            default:
                                echo 2;
                        }

                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedArrayItemAssignedInIfKeepsTheAssignedType' => [
                'code' => '<?php
                    /** @param array<string, mixed> $c */
                    function direct(array $c): void {
                        if (is_string($c["i"])) {
                            $c["i"] = 1;
                        }

                        $after = $c["i"];
                        /** @psalm-check-type-exact $after = 1|mixed */
                    }

                    /** @param array<string, mixed> $c */
                    function reference(array $c): void {
                        if (is_string($c["i"])) {
                            $r = &$c["i"];
                            $r = 1;
                        }

                        $after = $c["i"];
                        /** @psalm-check-type-exact $after = 1|mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedArrayAccessItemCheckedInIfDoesNotNarrowAfterIf' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, mixed> $c */
                    function f(ArrayAccess $c): array {
                        if (is_string($c["i"])) {
                            echo 1;
                        }

                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedArrayItemKnownNotEmptyInEveryBranchStaysNotEmpty' => [
                'code' => '<?php
                    /** @param non-empty-mixed $m */
                    function needs($m): void {
                        echo gettype($m);
                    }

                    /** @param array<string, mixed> $c */
                    function f(array $c, string $k): void {
                        if (is_array($c[$k]) && $c[$k]) {
                            echo 1;
                        } elseif (!$c[$k]) {
                            return;
                        }

                        needs($c[$k]);
                    }',
                'assertions' => [],
            ],
            'mixedArrayItemEmptyOrOfCheckedTypeKeepsTheCheckedType' => [
                'code' => '<?php
                    /** @param array<string, mixed> $config */
                    function f(array $config): void {
                        if (!empty($config["sql"]) && !is_string($config["sql"])) {
                            throw new InvalidArgumentException();
                        }

                        if (!empty($config["sql"])) {
                            echo trim($config["sql"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'mixedArrayItemEmptyOrOfCheckedTypeInElseif' => [
                'code' => '<?php
                    /** @param array<string, mixed> $c */
                    function f(array $c): void {
                        if (is_string($c["i"])) {
                            echo 1;
                        } elseif ($c["i"]) {
                            return;
                        }

                        if (!empty($c["i"])) {
                            echo trim($c["i"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'mixedArrayItemEmptyOrOfCheckedTypeInSwitch' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): void {
                        switch (true) {
                            case is_string($c["i"]):
                                echo 1;
                                break;
                            case !$c["i"]:
                                echo 2;
                                break;
                            default:
                                return;
                        }

                        if (!empty($c["i"])) {
                            echo trim($c["i"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'mixedArrayItemEmptyOrOfCheckedTypeBeforeTheIf' => [
                'code' => '<?php
                    /** @param array<string, mixed> $c */
                    function f(array $c): void {
                        if ($c["i"] && !is_string($c["i"])) {
                            return;
                        }

                        $d = ["i" => $c["i"]];
                        if ($d["i"] && $d["i"] !== "a") {
                            return;
                        }

                        if ($d["i"]) {
                            echo trim($d["i"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'mixedArrayItemNotEmptyOrOfCheckedTypeStaysMixed' => [
                'code' => '<?php
                    /** @param array<string, mixed> $c */
                    function orNull(array $c): array {
                        if ($c["i"] !== null && !$c["i"]) {
                            return [];
                        }

                        if ($c["i"] === null) {
                            return [];
                        }

                        return $c["i"];
                    }

                    /** @param array<string, mixed> $c */
                    function orString(array $c): array {
                        if (!is_string($c["i"]) && !$c["i"]) {
                            return [];
                        }

                        if ($c["i"] === "") {
                            return [];
                        }

                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedArrayItemNarrowedMixedCoversTheCheckedType' => [
                'code' => '<?php
                    /** @param array<string, mixed> $c */
                    function notEmpty(array $c): string {
                        if (is_array($c["i"]) && $c["i"]) {
                            echo 1;
                        } elseif (!$c["i"]) {
                            return "";
                        }

                        return $c["i"];
                    }

                    /** @param array<string, mixed> $c */
                    function isEmpty(array $c): array {
                        if ($c["i"] === null) {
                            echo 1;
                        } elseif ($c["i"]) {
                            return [];
                        }

                        return $c["i"];
                    }

                    /** @param array<string, mixed> $c */
                    function emptyBefore(array $c): array {
                        if ($c["i"]) {
                            return [];
                        }
                        if (is_string($c["i"])) {
                            echo 1;
                        }

                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedArrayItemKnownBeforeTheIfStaysMixedAfterIt' => [
                'code' => '<?php
                    /** @param array<string, mixed> $c */
                    function afterIsset(array $c): array {
                        if (!isset($c["i"])) {
                            return [];
                        }
                        if (is_string($c["i"])) {
                            echo 1;
                        }
                        return $c["i"];
                    }

                    /** @param array<string, mixed> $c */
                    function afterAssignment(array $c, mixed $m): array {
                        $c["i"] = $m;
                        if (is_string($c["i"])) {
                            echo 1;
                        }
                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedItemOfShapeCheckedInElseifStaysMixed' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (is_string($c["i"])) {
                            echo 1;
                        } elseif (is_int($c["i"])) {
                            echo 2;
                        } else {
                            echo 3;
                        }
                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'optionalMixedItemOfShapeCheckedInIfStaysMixed' => [
                'code' => '<?php
                    /** @param array{i?: mixed} $c */
                    function f(array $c): array {
                        if (isset($c["i"]) && is_string($c["i"])) {
                            echo 1;
                        }
                        return $c["i"] ?? [];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedItemOfNestedShapeCheckedInIfStaysMixed' => [
                'code' => '<?php
                    /** @param array{a: array{i: mixed}} $c */
                    function f(array $c): array {
                        if (is_string($c["a"]["i"])) {
                            echo 1;
                        }
                        return $c["a"]["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedItemOfListCheckedInIfStaysMixed' => [
                'code' => '<?php
                    /** @param list{mixed, int} $c */
                    function f(array $c): array {
                        if (is_string($c[0])) {
                            echo 1;
                        }
                        return $c[0];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedPropertyOfObjectShapeCheckedInIfStaysMixed' => [
                'code' => '<?php
                    /** @param object{i: mixed} $c */
                    function f(object $c): array {
                        if (is_string($c->i)) {
                            echo 1;
                        }
                        return $c->i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedItemUnderAnIntKeyOfShapeCheckedInIfStaysMixed' => [
                'code' => '<?php
                    /** @param array{5: mixed, 7: int} $c */
                    function f(array $c): array {
                        if (is_string($c[5])) {
                            echo $c[7];
                        }
                        return $c[5];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedItemOfShapeNoLongerReferencedCheckedInIfStaysMixed' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c, int $o): array {
                        $r = &$c["i"];
                        $r = &$o;
                        if (is_string($c["i"])) {
                            echo $r;
                        }
                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'shapeReplacedWhereItsMixedItemIsNotAnInstanceKeepsTheNarrowedItem' => [
                'code' => '<?php
                    interface A {
                        public function x(): int;
                    }
                    final class B implements A {
                        public function x(): int {
                            return 1;
                        }
                    }

                    /** @param array{i: mixed} $c */
                    function f(array $c): int {
                        if (!$c["i"] instanceof A) {
                            $c = ["i" => new B()];
                        }
                        return $c["i"]->x();
                    }',
            ],
            'itemOfOneOfTheShapesKeepsItsTypeAfterABranchCheckingTheShape' => [
                'code' => '<?php
                    /** @param array{tag: "a", i: mixed}|array{tag: "b", i: string} $c */
                    function f(array $c): string {
                        if (rand(0, 1)) {
                            assert($c["tag"] === "b");
                        }
                        return $c["tag"] === "b" ? $c["i"] : "";
                    }',
            ],
            'valueRuledOutOfTheOffsetOfShapesLeavesEachShapeWhatItsOffsetCanHold' => [
                'code' => '<?php
                    /** @param array{t: "b"|"c"}|array{t: "a", x: int} $item */
                    function tag(array $item): int {
                        if ($item["t"] === "b") {
                            return 0;
                        }
                        /** @psalm-check-type-exact $item = array{t: "a", x: int}|array{t: "c"} */;
                        if ($item["t"] === "a") {
                            return $item["x"];
                        }
                        return 1;
                    }

                    /** @param array{k: 1, n: int<0, 5>|string}|array{k: 2, n: int<3, 10>|bool} $r */
                    function overlappingRanges(array $r): void {
                        if (is_int($r["n"])) {
                            /** @psalm-check-type-exact $r = array{k: 1, n: int<0, 5>}|array{k: 2, n: int<3, 10>} */;
                        }
                    }',
            ],
            'falsyOffsetOfShapesKeepsTheShapeWithoutTheOffset' => [
                'code' => '<?php
                    /** @param array{a: string, x: 1}|array{b: string, x: 2} $row */
                    function falsy(array $row): void {
                        if ($row["a"]) {
                            /** @psalm-check-type-exact $row = array{a: non-falsy-string, x: 1} */;
                        } else {
                            /** @psalm-check-type-exact $row = array{a: ""|"0", x: 1}|array{b: string, x: 2} */;
                        }
                    }

                    /** @param array{a?: string, x: 1}|array{b: string, x: 2} $row */
                    function falsyOptional(array $row): void {
                        if ($row["a"]) {
                        } else {
                            /** @psalm-check-type-exact $row = array{a?: ""|"0", x: 1}|array{b: string, x: 2} */;
                        }
                    }

                    /** @param array{a?: non-falsy-string, x: 1}|array{a: string, x: 2} $row */
                    function neverFalsyOptional(array $row): void {
                        if ($row["a"]) {
                        } else {
                            /** @psalm-check-type-exact $row = array{a: ""|"0", x: 2}|array{x: 1} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedArrayOffset', 'RiskyTruthyFalsyComparison'],
            ],
            'issetOrKeyExistsOfAnOffsetKeepsOnlyTheArraysThatHaveIt' => [
                'code' => '<?php
                    /** @param array{a: int|null, x: 1}|array{b: string, x: 2} $r */
                    function shapes(array $r): void {
                        if (isset($r["a"]) || array_key_exists("a", $r)) {
                            /** @psalm-check-type-exact $r = array{a: int|null, x: 1} */;
                        }
                    }

                    /** @param array<string, int|null> $r */
                    function generic(array $r): void {
                        if (isset($r["a"]) || array_key_exists("a", $r)) {
                            /** @psalm-check-type-exact $r = array{a: int|null, ...<string, int|null>} */;
                        }
                    }',
            ],
            'checkOfAnOffsetOfAnArrayOrStringKeepsTheItemsOfTheArray' => [
                'code' => '<?php
                    /**
                     * @param list{int, string}|string $token
                     */
                    function f($token): void {
                        if ($token[0]) {
                            /** @psalm-check-type-exact $token = list{int, string}|string */;
                        } else {
                            /** @psalm-check-type-exact $token = list{0, string}|string */;
                        }

                        /** @psalm-check-type-exact $token = list{int, string}|string */;
                    }',
            ],
            'checkOfAnOffsetThatNoItemOfTheArrayPassesLeavesTheString' => [
                'code' => '<?php
                    /**
                     * @param list{int, string}|string $token
                     */
                    function f($token): void {
                        if (is_string($token[0])) {
                            /** @psalm-check-type-exact $token = string */;
                        }
                    }',
            ],
            'checkOfAnOffsetOfAGenericArrayOrStringKeepsTheItemsOfTheArray' => [
                'code' => '<?php
                    /**
                     * @param array<int, int>|string $a
                     */
                    function f($a): void {
                        if ($a[0]) {
                            /** @psalm-check-type-exact $a = array{0: int, ...<int, int>}|string */;
                        }
                    }',
            ],
            'failedCheckOfAnOffsetOfAGenericArrayOrStringKeepsAnArrayWithoutTheOffset' => [
                'code' => '<?php
                    /**
                     * @param array<int, int>|string $a
                     */
                    function f($a): void {
                        if (is_int($a[0])) {
                            /** @psalm-check-type-exact $a = array{0: int, ...<int, int>} */;
                        } else {
                            /** @psalm-check-type-exact $a = array<int, int>|string */;
                        }
                    }',
            ],
            'failedCheckOfAnOptionalOffsetOfAnArrayOrStringLeavesItUnset' => [
                'code' => '<?php
                    /**
                     * @param array{0?: int, 1: int}|string $a
                     */
                    function f($a): void {
                        if (is_string($a[0] ?? null)) {
                            /** @psalm-check-type-exact $a = non-empty-string */;
                        } else {
                            /** @psalm-check-type-exact $a = array{0?: int, 1: int}|string */;
                        }
                    }',
            ],
            'checkOfAnOffsetThatMayBeSeveralKeysOfAListOrStringKeepsTheItemsOfTheList' => [
                'code' => '<?php
                    /**
                     * @param list<int>|string $a
                     * @param 0|1 $i
                     */
                    function f($a, int $i): void {
                        if (is_string($a[$i])) {
                            /** @psalm-check-type-exact $a = list{0: int, 1?: int, ...<int>}|string */;
                        }
                    }',
            ],
            'checkOfAnOffsetOfAnArrayOrArrayAccessKeepsTheItemsOfTheArray' => [
                'code' => '<?php
                    /**
                     * @param array{a: int}|ArrayObject<string, string> $a
                     */
                    function f($a): void {
                        if ($a["a"]) {
                            /** @psalm-check-type-exact $a = array{a: int}|ArrayObject<string, string> */;
                        }
                    }',
            ],
            'checkOfAnOffsetOfATemplateBoundByAnArrayOrStringKeepsTheItemsOfTheArray' => [
                'code' => '<?php
                    /**
                     * @param T $token
                     * @template T as list{int, string}|string
                     */
                    function f($token): void {
                        if ($token[0]) {
                            g($token);
                        }
                    }

                    /** @param list{int, string}|string $_token */
                    function g($_token): void {}',
            ],
            'checkOfAnOffsetOfSeveralShapesOrStringKeepsTheItemsOfEachShape' => [
                'code' => '<?php
                    /**
                     * @param list{int, string}|list{string}|string $token
                     */
                    function f($token): void {
                        if ($token[0]) {
                            /** @psalm-check-type-exact $token = list{int, string}|list{non-falsy-string}|string */;
                        }
                    }',
            ],
            'checkOfAnOffsetOfDisjointShapesKeepsTheItemOfEachShape' => [
                'code' => '<?php
                    /** @param array{a: int, k: "x"}|array{a: string|null, k: "y"} $a */
                    function f(array $a): void {
                        if ($a["a"] == 5) {
                            /** @psalm-check-type-exact $a = array{a: 5, k: "x"}|array{a: string, k: "y"} */;
                        }
                    }',
            ],
            'checkOfAnItemOfATemplateTypeOfDisjointShapesKeepsItsTypeAfterTheIf' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     * @param array{type: "x", value: T}|array{type: "y", value: bool} $a
                     * @return T|null
                     */
                    function f(array $a) {
                        if (is_int($a["value"])) {
                            echo "int";
                        }

                        $b = $a;
                        if ($b["type"] === "x") {
                            if (is_string($b["value"])) {
                                return null;
                            }

                            return $b["value"];
                        }

                        return null;
                    }',
            ],
            'checkOfAnItemOfATemplateTypeNarrowsItInAnArrayOrString' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     * @param list{T, string}|string $token
                     */
                    function f($token): void {
                        if (is_int($token[0])) {
                            wantsInt($token);
                        } else {
                            wantsString($token);
                        }
                    }

                    /** @param list{int, string}|string $_token */
                    function wantsInt($_token): void {}

                    /** @param list{string, string}|string $_token */
                    function wantsString($_token): void {}',
            ],
            'checkOfAnItemOfATemplateTypeWithNullNarrowsItInAnArrayOrString' => [
                'code' => '<?php
                    /**
                     * @template T of int|null
                     * @param list{T, string}|string $token
                     */
                    function f($token): void {
                        if ($token[0] !== null) {
                            g($token);
                        }
                    }

                    /** @param list{int, string}|string $_token */
                    function g($_token): void {}',
            ],
            'checkOfAnOffsetOfAnArrayOrArrayAccessOfMixedNarrowsTheItemOfTheArray' => [
                'code' => '<?php
                    /** @param array{e: int|null}|ArrayObject<string, mixed> $a */
                    function f($a): void {
                        if ($a["e"] !== null) {
                            /** @psalm-check-type-exact $a = array{e: int}|ArrayObject<string, mixed> */;
                        } else {
                            /** @psalm-check-type-exact $a = array{e: null}|ArrayObject<string, mixed> */;
                        }
                    }

                    /** @param array{e: false}|ArrayObject<string, mixed> $a */
                    function g($a): void {
                        if ($a["e"]) {
                            /** @psalm-check-type-exact $a = ArrayObject<string, mixed> */;
                        }
                    }',
            ],
            'checkOfAPropertyOfAnObjectShapeOrClassKeepsThePropertyOfTheShape' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                    }

                    /** @param object{a: int}|A $o */
                    function f(object $o): void {
                        if ($o->a) {
                            /** @psalm-check-type-exact $o = A|object{a: int} */;
                        }

                        if (is_string($o->a)) {
                            /** @psalm-check-type-exact $o = A */;
                        }
                    }',
            ],
            'checkOfAPropertyOfATemplateTypeNarrowsItInAnObjectShapeOrClass' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                    }

                    /**
                     * @template T of int|string
                     * @param object{a: T}|A $o
                     */
                    function f(object $o): void {
                        if (is_int($o->a)) {
                            g($o);
                        }
                    }

                    /** @param object{a: int}|A $_o */
                    function g(object $_o): void {}',
            ],
            'checkThatAMissingPropertyPassesKeepsTheObjectShapeWhereItIsOptional' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                    }

                    /** @param object{a?: int}|A $o */
                    function f(object $o): void {
                        if (!is_int($o->a)) {
                            /** @psalm-check-type-exact $o = A|object{a?: int} */;
                        }
                    }',
            ],
            'checkOfAPropertyThatMayBeAStringableObjectNarrowsItInAnObjectShapeOrClass' => [
                'code' => '<?php
                    final class S {
                        public function __toString(): string {
                            return "";
                        }
                    }

                    final class A {
                        public string $a = "";
                    }

                    /** @param object{a: S|int}|A $o */
                    function f(object $o): void {
                        if (is_scalar($o->a)) {
                            /** @psalm-check-type-exact $o = A|object{a: int} */;
                        }
                    }',
            ],
            'mixedItemOfShapeCheckedInIfWithAClosureWritingItsOwnVariableStaysMixed' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (is_string($c["i"])) {
                            echo (function (): int {
                                $c = ["i" => 5];
                                return $c["i"];
                            })();
                        }
                        return $c["i"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'mixedArgumentTakesTheExpandedNativeParamType' => [
                'code' => '<?php
                    class A {
                        public function takesSelf(self $a): void {}
                    }

                    class B extends A {
                        public function takesParent(parent $a): void {}
                    }

                    function takesNullableInt(?int $i): void {}

                    function getMixed(): mixed {
                        return null;
                    }

                    $x = getMixed();
                    (new A())->takesSelf($x);
                    $y = getMixed();
                    (new B())->takesParent($y);
                    $z = getMixed();
                    takesNullableInt($z);',
                'assertions' => [
                    '$x===' => 'A',
                    '$y===' => 'A',
                    '$z===' => 'int|null',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
                'php_version' => '8.0',
            ],
            'ifThatLeavesTheTypeAsItIsKeepsIt' => [
                'code' => '<?php
                    /** @param array<string, int> $d */
                    function f(array $d): void {
                        $e = ["default" => 1];

                        foreach ($d as $k => $v) {
                            $e[$k] = $v;
                        }

                        if (count($e) > 0) {
                            echo 1;
                        }

                        /** @psalm-check-type-exact $e = array{default: int, ...<string, int>} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'notIterableDropsTheObjectsThatAreTraversable' => [
                'code' => '<?php
                    function f(Throwable $e): void {
                        if (rand(0, 1)) {
                            /** @var Throwable&Traversable $e */
                            $e = $e;
                        }

                        if (!is_iterable($e)) {
                            /** @psalm-check-type-exact $e = Throwable */
                        }
                    }

                    function g(Countable|Traversable $c): void {
                        if (!is_iterable($c)) {
                            /** @psalm-check-type-exact $c = Countable */
                        }
                    }

                    function h(object $o): void {
                        if (!is_iterable($o)) {
                            /** @psalm-check-type-exact $o = object */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'notIterableOfOtherTypesKeepsTheTraversableObjectsOfOtherTypes' => [
                'code' => '<?php
                    /** @psalm-assert-if-true iterable<int, string> $x */
                    function isStringIterable(mixed $x): bool {
                        return is_iterable($x);
                    }

                    /** @param Traversable<int, int>|int $v */
                    function f($v): void {
                        if (!isStringIterable($v)) {
                            /** @psalm-check-type-exact $v = Traversable<int, int>|int */
                        }
                    }

                    /** @param Generator<int, string>|int $v */
                    function g($v): void {
                        if (!isStringIterable($v)) {
                            /** @psalm-check-type-exact $v = int */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedAssertionOfANarrowerTypeKeepsTheOtherValues' => [
                'code' => '<?php
                    interface HasZone {}

                    enum Suit { case Hearts; case Spades; }

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @psalm-assert-if-true Suit::Hearts $x */
                    function isHearts(mixed $x): bool {
                        return $x === Suit::Hearts;
                    }

                    /** @psalm-assert-if-true Box<5> $x */
                    function isBoxOfFive(mixed $x): bool {
                        return $x instanceof Box && $x->value === 5;
                    }

                    /** @psalm-assert-if-true DateTime&HasZone $x */
                    function isDateWithZone(mixed $x): bool {
                        return $x instanceof DateTime && $x instanceof HasZone;
                    }

                    /** @psalm-assert-if-true Traversable<int, int> $x */
                    function isTraversableOfInts(mixed $x): bool {
                        return $x instanceof Traversable && rand(0, 1);
                    }

                    /** @psalm-assert-if-true int<1, max> $x */
                    function isPositive(int $x): bool {
                        return $x > 0;
                    }

                    /** @param Suit::Hearts|Suit::Spades $suit */
                    function suit(Suit $suit): void {
                        if (!isHearts($suit)) {
                            /** @psalm-check-type-exact $suit = Suit::Spades */;
                        }
                    }

                    /** @param Box<int> $box */
                    function box(Box $box): void {
                        if (!isBoxOfFive($box)) {
                            /** @psalm-check-type-exact $box = Box<int> */;
                        }
                    }

                    function dateOf(DateTimeInterface $date): void {
                        if (!isDateWithZone($date)) {
                            /** @psalm-check-type-exact $date = DateTimeInterface */;
                        }
                    }

                    /** @param iterable<int, int|string> $items */
                    function items(iterable $items): void {
                        if (!isTraversableOfInts($items)) {
                            /** @psalm-check-type-exact $items = Traversable<int, int|string>|array<int, int|string> */;
                        }
                    }

                    function sum(int $a, int $b): void {
                        $sum = $a + $b;

                        if (!isPositive($sum)) {
                            /** @psalm-check-type-exact $sum = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedAssertionOfARefinedStringKeepsTheOtherLiteralsAndClassStrings' => [
                'code' => '<?php
                    /** @psalm-assert-if-true lowercase-string $x */
                    function isLowercase(mixed $x): bool {
                        return is_string($x) && strtolower($x) === $x;
                    }

                    /** @psalm-assert-if-true literal-string $x */
                    function isKnown(mixed $x): bool {
                        return $x === "a" || $x === "b";
                    }

                    /** @param "A"|"b" $s */
                    function literals(string $s): void {
                        if (!isLowercase($s)) {
                            /** @psalm-check-type-exact $s = "A" */;
                        }
                    }

                    /** @param class-string|int $s */
                    function anyClass(string|int $s): void {
                        if (!isLowercase($s)) {
                            /** @psalm-check-type-exact $s = class-string|int */;
                        }
                    }

                    /** @param "a"|class-string<Exception>|int $s */
                    function typedClass(string|int $s): void {
                        if (!isKnown($s)) {
                            /** @psalm-check-type-exact $s = class-string<Exception>|int */;
                        }
                    }

                    /** @param "A"|class-string|class-string<Exception>|enum-string|numeric-string|int $s */
                    function noString(string|int $s): void {
                        if (!is_string($s)) {
                            /** @psalm-check-type-exact $s = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'identicalKeyedArraysWithAnOptionalKeyOfOverlappingTypes' => [
                'code' => '<?php
                    /** @param array{a?: int|string} $x */
                    function f(array $x, string|bool $s): bool {
                        return $x === ["a" => $s];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalKeyedArraysWithAFallbackOfOverlappingTypes' => [
                'code' => '<?php
                    /** @param array{a: int|string, ...<string, mixed>} $x */
                    function f(array $x, string|bool $s): bool {
                        return $x === ["a" => $s];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixedStaysMixedAfterAStackedTernaryOnItsType' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    $result = is_array($a) ? 1 : (is_int($a) ? 2 : (is_callable($a) ? 3 : 4));
                    $copy = $a;',
                'assertions' => [
                    '$copy' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'nonEmptyMixedStaysNonEmptyMixedAfterATernaryOnItsType' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;

                    if (!$a) {
                        throw new Exception("empty");
                    }

                    $result = is_int($a) ? 1 : 2;
                    $copy = $a;',
                'assertions' => [
                    '$copy===' => 'non-empty-mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedStaysMixedAfterAShortTernaryOnItsType' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    $result = is_int($a) ?: 2;
                    $copy = $a;',
                'assertions' => [
                    '$copy' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedAssignedInABranchOfATernaryIsTheAssignedTypeOrMixed' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    $result = is_int($a) ? ($a = "five") : 2;
                    $copy = $a;',
                'assertions' => [
                    '$copy' => 'mixed|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedStaysMixedAfterAnAssignedTernaryOnItsType' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    $result = is_int($a) ? "int" : "other";
                    $copy = $a;',
                'assertions' => [
                    '$copy' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedStaysMixedAfterATernaryOnItsTypeInAStatement' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    is_array($a) ? true : false;
                    $copy = $a;',
                'assertions' => [
                    '$copy' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedIsNarrowedAfterAMatchWithAThrowingDefault' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    match (true) {
                        is_numeric($a) => 1,
                        is_string($a) => 2,
                        default => throw new LogicException(),
                    };
                    $copy = $a;',
                'assertions' => [
                    '$copy===' => 'numeric|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedIsNarrowedAfterAMatchWithThreeArmsAndAThrowingDefault' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    match (true) {
                        is_int($a) => 1,
                        is_string($a) => 2,
                        is_bool($a) => 3,
                        default => throw new LogicException(),
                    };
                    $copy = $a;',
                'assertions' => [
                    '$copy===' => 'bool|int|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedIsNarrowedAfterAMatchWithoutDefault' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    match (true) {
                        is_int($a) => 1,
                        is_string($a) => 2,
                    };
                    $copy = $a;',
                'assertions' => [
                    '$copy===' => 'int|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedIsNarrowedAfterAStackedTernaryThatThrows' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    is_int($a) ? 1 : (is_string($a) ? 2 : throw new LogicException());
                    $copy = $a;',
                'assertions' => [
                    '$copy===' => 'int|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedStaysMixedAfterAMatchWithAnArmThatLeavesItMixed' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    match (true) {
                        !$a => 1,
                        is_int($a) => 2,
                        default => throw new LogicException(),
                    };
                    $copy = $a;',
                'assertions' => [
                    '$copy===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedStaysMixedAfterAMatchWithAThrowingArmAndADefaultThatCompletes' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    match (true) {
                        is_int($a) => 1,
                        is_null($a) => throw new LogicException(),
                        default => 2,
                    };
                    $copy = $a;',
                'assertions' => [
                    '$copy===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'identicalKeyedArraysWithTheSameKeysInAnotherOrder' => [
                'code' => '<?php
                    /**
                     * @param array{a: int|string, b: string} $x
                     * @param array{b: string|int, a: int} $y
                     */
                    function f(array $x, array $y): void {
                        if ($x === $y) {
                            echo "same";
                        }
                    }',
            ],
            'identicalKeyedArraysOfOverlappingTypesNarrowTheArray' => [
                'code' => '<?php
                    $x = rand(0, 1);
                    $b = (bool) rand(0, 1);
                    $w = [$x, true];

                    $narrowed = $w === [0, $b] ? $w : null;',
                'assertions' => [
                    '$narrowed===' => 'list{0, true}|null',
                ],
            ],
            'identicalArraysOfItemsOfOverlappingTypes' => [
                'code' => '<?php
                    function f(int|string $a, string|bool $b, int|string $c, string|bool $d): bool {
                        return [$a] === [$b] || [$a, 1] === [$d, 1] || ["a" => $c] === ["a" => $d];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalKeyedArrayAndArrayShapeOfItemsOfOverlappingTypes' => [
                'code' => '<?php
                    /** @param array{a: int|string} $x */
                    function f(array $x, string|bool $s): bool {
                        return $x === ["a" => $s];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOnAnArrayWithItemsOfOverlappingTypes' => [
                'code' => '<?php
                    function generateState(int $x, bool $breakOnZero = true): string {
                        return match ([$x, true]) {
                            [0, $breakOnZero] => "fail",
                            [0, !$breakOnZero] => "state_0",
                            default => "state_" . $x,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'chainedAssignmentOfAConditionIsFalseWhereTheConditionIsFalse' => [
                'code' => <<<'PHP'
                    <?php
                    function f(?stdClass $definition): void {
                        if ($isSimple = $isRoot = null === $definition) {
                            return;
                        }

                        /** @psalm-check-type-exact $isSimple = false */
                        /** @psalm-check-type-exact $isRoot = false */
                        /** @psalm-check-type-exact $definition = stdClass */
                    }

                    function g(?object $definition): void {
                        if ($isSimple = $isRoot = null === $definition) {
                            echo "root";
                        } elseif ($definition instanceof stdClass) {
                            echo "definition";
                        }

                        if (!$isRoot || $isSimple) {
                            echo "not the root, or simple";
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonFinalClassCanBeIdenticalToIterable' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {}

                    function f(Foo $x, iterable $i): bool {
                        return $x === $i;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'iterableTemplateInstanceOfGeneratorIsReturned' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template TK
                     * @template TV
                     * @param callable(): iterable<TK, TV> $callback
                     * @return Generator<TK, TV>
                     */
                    function asGenerator(callable $callback): Generator {
                        $iter = $callback();

                        if ($iter instanceof Generator) {
                            return $iter;
                        }

                        return (function () use ($iter): Generator {
                            foreach ($iter as $key => $value) {
                                yield $key => $value;
                            }
                        })();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pureIterableInstanceOfGeneratorKeepsItsPurity' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable[pure]<int, string> $t */
                    function f(iterable $t): void {
                        if (!$t instanceof Generator) {
                            return;
                        }

                        /** @psalm-check-type-exact $t = Generator[pure]<int, string, mixed, mixed> */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'iterableInstanceOfGeneratorKeepsTheTypeOfWhatIsIteratedOver' => [
                'code' => <<<'PHP'
                    <?php
                    final class RawMessage {
                        /** @param iterable<string>|string|resource $message */
                        public function __construct(private $message) {}

                        public function toIterable(): iterable {
                            if (\is_string($this->message)) {
                                yield $this->message;

                                return;
                            }

                            if (\is_resource($this->message)) {
                                return;
                            }

                            if ($this->message instanceof \Generator) {
                                $copy = fopen('php://temp', 'w+');
                                if ($copy === false) {
                                    return;
                                }

                                foreach ($this->message as $chunk) {
                                    fwrite($copy, $chunk);
                                    yield $chunk;
                                }
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pureIterableInstanceOfArrayIteratorKeepsTheStoragePurityOfTheClass' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable[pure]<int, string> $t */
                    function f(iterable $t): void {
                        if (!$t instanceof ArrayIterator) {
                            return;
                        }

                        /** @psalm-check-type-exact $t = ArrayIterator[write-props]<int, string> */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'iterableInstanceOfGeneratorKeepsItsParams' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return iterable<int, string> */
                    function getIterable(): iterable {
                        return [];
                    }

                    function narrow(): void {
                        $positive = getIterable();
                        $negative = getIterable();

                        if (!$positive instanceof Generator) {
                            return;
                        }

                        if ($negative instanceof Generator) {
                            return;
                        }

                        /** @psalm-check-type-exact $positive = Generator[impure]<int, string, mixed, mixed> */
                        /** @psalm-check-type-exact $negative = array<int, string>|Traversable<int, string> */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'comparisonOfANullsafeFetchWithNullAssertsTheReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public ?int $p = null;
                    }

                    function notNull(?A $a): int {
                        if ($a?->p !== null) {
                            return $a->p;
                        }

                        return 0;
                    }

                    function throwsOnNull(?A $a): int {
                        if (null === $a?->p) {
                            throw new Exception();
                        }

                        return $a->p;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'typeCheckOfANullsafeFetchAssertsTheReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public ?string $s = null;
                        public ?A $n = null;
                        public int $i = 1;
                        public function s(): ?string { return $this->s; }
                    }
                    final class B extends A {}

                    function notNull(?A $a): void {
                        if ($a?->s() !== null) {
                            echo $a->i;
                        }
                    }

                    function notLooselyNull(?A $a): void {
                        if (null != $a?->s()) {
                            echo $a->i;
                        }
                    }

                    function earlyReturn(?A $a): void {
                        if ($a?->s() === null) {
                            return;
                        }
                        echo $a->i;
                    }

                    function isInstanceof(?A $a): void {
                        if ($a?->n instanceof B) {
                            echo $a->i;
                        }
                    }

                    function notInstanceof(?A $a): void {
                        if (!$a?->n instanceof B) {
                            return;
                        }
                        echo $a->i;
                    }

                    function isString(?A $a): void {
                        if (is_string($a?->s()) && is_string($a->s)) {
                            echo $a->i;
                        }
                    }

                    function isNotNull(?A $a): void {
                        if (!is_null($a?->s())) {
                            echo $a->i;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'nullsafeChainCoalescedWithNullAssertsTheReceiver' => [
                'code' => '<?php
                    final class B {
                        public ?int $p = 1;
                        public ?B $n = null;
                        public function m(?B $_b = null): ?int { return rand(0, 1) ? 1 : null; }
                        public function run(): void {}
                    }
                    function make(): ?B { return rand(0, 1) ? new B : null; }
                    function notNull(?B $b): void {
                        if (($b?->m() ?? null) !== null) {
                            $b->run();
                        }
                    }
                    function leavingIfNull(?B $b): void {
                        if (($b?->m() ?? null) === null) {
                            return;
                        }
                        $b->run();
                    }
                    function identical(?B $b): void {
                        if (($b?->m() ?? null) === 1) {
                            $b->run();
                        }
                    }
                    function typeCheck(?B $b): void {
                        if (is_int($b?->m() ?? null)) {
                            $b->run();
                        }
                    }
                    function everyReceiver(?B $b): void {
                        if (($b?->n?->m() ?? null) !== null) {
                            $b->n->run();
                        }
                    }
                    function assigned(?B $b): void {
                        if (($x = $b?->m() ?? null) !== null) {
                            $b->run();
                            echo $x + 1;
                        }
                    }
                    function assignedReceiver(): void {
                        if ((($b = make())?->m() ?? null) !== null) {
                            $b->run();
                        }
                    }
                    function matched(?B $b): void {
                        match ($b?->m() ?? null) {
                            1 => $b->run(),
                            default => null,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeCheckOfANullsafeFetchSaysNothingOfTheReceiverWhereItIsFalse' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public ?string $s = null;
                        public ?A $n = null;
                        public function s(): ?string { return $this->s; }
                    }
                    final class B extends A {}

                    function notNull(?A $a): void {
                        if ($a?->s() !== null) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = A|null */
                        echo 1;
                    }

                    function isInstanceof(?A $a): void {
                        if ($a?->n instanceof B) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = A|null */
                        echo 1;
                    }

                    function isString(?A $a): void {
                        if (is_string($a?->s())) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = A|null */
                        echo 1;
                    }

                    function isNull(?A $a): void {
                        if (is_null($a?->s())) {
                            /** @psalm-check-type-exact $a = A|null */
                            echo 1;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'typeCheckOfANullsafeChainAssertsEveryReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public ?string $s = null;
                        public ?A $n = null;
                        public int $i = 1;
                        public function s(): ?string { return $this->s; }
                        public function n(): ?A { return $this->n; }
                        public function self(): A { return $this; }
                        /** @var array{k: ?A} */
                        public array $as = ['k' => null];
                        public function has(?A $a): bool { return $a === $this; }
                        /** @param callable(A): bool $f */
                        public function find(callable $f): ?string { return $f($this) ? 'x' : null; }
                    }
                    final class B extends A {}

                    function isNotNull(?A $a): void {
                        if (!is_null($a?->n?->s)) {
                            echo $a->i, $a->n->i;
                        }
                    }

                    function isString(?A $a): void {
                        if (!is_string($a?->n?->s())) {
                            return;
                        }
                        echo $a->i, $a->n->i;
                    }

                    function isInstanceof(?A $a): void {
                        if ($a?->n?->n instanceof B) {
                            echo $a->i, $a->n->i;
                        }
                    }

                    function identical(?A $a): void {
                        if ($a?->n?->s === 'x') {
                            echo $a->i, $a->n->i;
                        }
                    }

                    function calls(?A $a): void {
                        if ($a?->n()?->s() !== null) {
                            echo $a->i;
                        }
                    }

                    function throughAnItem(?A $a): void {
                        if ($a?->as['k']?->s() !== null) {
                            echo $a->i, $a->as['k']->i;
                        }
                    }

                    function assignedInTheReceiver(?A $b): void {
                        if (is_string(($a = $b)?->s())) {
                            echo $a->i;
                        }
                    }

                    function closures(?A $a): void {
                        if ($a?->find(fn(A $o): bool => $o->has($a)) === 'x') {
                            echo $a->i;
                        }
                        if (is_string($a?->find(function (A $o) use ($a): bool { return $o->has($a); }))) {
                            echo $a->i;
                        }
                    }

                    function shortCircuited(?A $a): void {
                        if ($a?->self()->s() === null) {
                            return;
                        }
                        echo $a->i;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'typeCheckOfANullsafeChainSaysNothingOfItsReceiversWhereItIsFalse' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public ?string $s = null;
                        public ?A $n = null;
                        public function s(): ?string { return $this->s; }
                    }
                    final class B extends A {}

                    function isString(?A $a): void {
                        if (is_string($a?->n?->s())) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = A|null */
                        if ($a) {
                            echo $a->n === null ? 1 : 2;
                        }
                    }

                    function isInstanceof(?A $a): void {
                        if ($a?->n?->n instanceof B) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = A|null */
                        if ($a) {
                            echo $a->n === null ? 1 : 2;
                        }
                    }

                    function identical(?A $a): void {
                        if ($a?->n?->s === 'x') {
                            return;
                        }
                        /** @psalm-check-type-exact $a = A|null */
                        if ($a) {
                            echo $a->n === null ? 1 : 2;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'typeCheckOfANullsafeCallOnANeverNullReceiverIsOnlyReportedAtTheOperator' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public ?string $s = null;
                        public function s(): ?string { return $this->s; }
                        public function i(): int { return 1; }
                    }

                    /** @param A $a */
                    function notNull($a): void {
                        if ($a?->s() !== null) {
                            echo 1;
                        }
                    }

                    /** @param A $a */
                    function isString($a): void {
                        if (is_string($a?->s())) {
                            echo 1;
                        }
                    }

                    /** @param A $a */
                    function identical($a): void {
                        if ($a?->i() === 3) {
                            echo 1;
                        }
                    }

                    /** @param A|null $a */
                    function alreadyChecked($a): void {
                        if ($a !== null && $a?->s() !== null) {
                            echo 1;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction', 'RedundantConditionGivenDocblockType'],
                'php_version' => '8.2',
            ],
            'identityOfANullsafeFetchWithAnotherVariableAssertsTheReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    final readonly class A {
                        public function __construct(public int $a, public int $b) {}
                    }

                    function left(A $a1, ?A $a2): bool {
                        return $a1->a === $a2?->a && $a1->b === $a2->b;
                    }

                    function right(A $a1, ?A $a2): bool {
                        return $a2?->a === $a1->a && $a1->b === $a2->b;
                    }

                    function scalar(int $x, ?A $a2): int {
                        if ($x === $a2?->a) {
                            return $a2->b;
                        }

                        return 0;
                    }

                    /**
                     * @template T of int
                     * @param T $x
                     */
                    function templateOfInt($x, ?A $a2): int {
                        if ($x === $a2?->a) {
                            return $a2->b;
                        }

                        return 0;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'identityOfANullsafeFetchSaysNothingOfTheReceiverWhereItIsFalse' => [
                'code' => <<<'PHP'
                    <?php
                    final readonly class A {
                        public function __construct(public int $a, public int $b) {}
                    }

                    function earlyReturn(A $a1, ?A $a2): void {
                        if ($a1->a === $a2?->a) {
                            return;
                        }

                        /** @psalm-check-type-exact $a2 = A|null */
                        echo 1;
                    }

                    function variable(int $x, ?A $a2): void {
                        if ($x === $a2?->a) {
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $a2 = A|null */
                            echo 2;
                        }
                    }

                    function literal(?A $a2): void {
                        if ($a2?->a === 1) {
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $a2 = A|null */
                            echo 2;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'nullsafeFetchIdenticalToABoolLiteralAssertsTheReceiverOnce' => [
                'code' => <<<'PHP'
                    <?php
                    final class Item {
                        public bool $flag = true;
                        public ?bool $maybe = null;
                        public function isFlag(): bool { return $this->flag; }
                    }

                    function ternary(?Item $item): string {
                        return $item?->flag === true ? 'y' : 'n';
                    }

                    function ifStatement(?Item $item): string {
                        if ($item?->flag === true) {
                            /** @psalm-check-type-exact $item = Item */
                            return 'y';
                        }

                        /** @psalm-check-type-exact $item = Item|null */
                        return 'n';
                    }

                    function reversed(?Item $item): string {
                        if (true === $item?->flag) {
                            return $item->isFlag() ? 'y' : 'n';
                        }

                        return 'n';
                    }

                    function nullableProperty(?Item $item): string {
                        if ($item?->maybe === true) {
                            return $item->isFlag() ? 'y' : 'n';
                        }

                        return 'n';
                    }

                    function looselyEqual(?Item $item): string {
                        if ($item?->flag == true) {
                            return $item->isFlag() ? 'y' : 'n';
                        }

                        return 'n';
                    }

                    function negated(?Item $item): string {
                        if ($item?->flag !== true) {
                            /** @psalm-check-type-exact $item = Item|null */
                            return 'n';
                        }

                        return 'y';
                    }

                    function method(?Item $item): string {
                        if ($item?->isFlag() === true) {
                            return $item->isFlag() ? 'y' : 'n';
                        }

                        return 'n';
                    }

                    function conjunction(?Item $item, bool $other): string {
                        if ($other && $item?->flag === true) {
                            return $item->isFlag() ? 'y' : 'n';
                        }

                        return 'n';
                    }

                    function disjunction(?Item $item, bool $other): string {
                        if ($other || $item?->flag === true) {
                            return 'y';
                        }

                        return 'n';
                    }

                    function loop(?Item $item): void {
                        while ($item?->flag === true) {
                            $item = null;
                        }
                    }

                    function literal(?Item $item): string {
                        if ($item?->maybe === false) {
                            return $item->isFlag() ? 'y' : 'n';
                        }

                        return 'n';
                    }

                    function elseifOther(?Item $item, bool $b): string {
                        if ($item?->flag === true) {
                            return 'a';
                        } elseif ($b) {
                            return 'b';
                        }

                        return 'n';
                    }

                    function elseifSame(?Item $item): string {
                        if ($item?->maybe === false) {
                            return 'a';
                        } elseif ($item?->flag === true) {
                            return 'b';
                        }

                        return 'n';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedInstanceofRemovesTheClassFromTheBoundOfATemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T of DateTimeInterface|string
                     * @param T $value
                     */
                    function takeString($value): string {
                        if ($value instanceof DateTimeInterface) {
                            return "";
                        }

                        return strtoupper($value);
                    }',
            ],
            'negatedInstanceofRemovesTheClassFromTheBoundOfAConditionalReturnTypeParam' => [
                'code' => '<?php
                    /**
                     * @return ($value is null ? null : DateTimeImmutable)
                     */
                    function convert(null|DateTimeInterface|string $value): ?DateTimeImmutable {
                        if (null === $value || $value instanceof DateTimeImmutable) {
                            return $value;
                        }

                        if ($value instanceof DateTimeInterface) {
                            return DateTimeImmutable::createFromInterface($value);
                        }

                        $result = DateTimeImmutable::createFromFormat(DATE_ATOM, $value);

                        if ($result === false) {
                            throw new InvalidArgumentException("not a date");
                        }

                        return $result;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalKeyedArraysWithStringKeysOfOverlappingTypes' => [
                'code' => '<?php
                    function f(int $x, string $s): int {
                        $a = ["id" => $x, "name" => $s];

                        if ($a === ["id" => 1, "name" => "a"]) {
                            return $a["id"];
                        }

                        return 0;
                    }',
            ],
            'orredClausesOfOneVariableAreAllKept' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}

                    /** @param mixed $d */
                    function f($d): string {
                        if (!is_array($d) && (!$d instanceof I1 || !$d instanceof I2)) {
                            throw new Exception("array or I1&I2");
                        }

                        return is_array($d) ? "array" : get_class($d);
                    }

                    /** @var mixed $x */
                    $x = null;

                    if (is_string($x) || ($x instanceof I1 && $x instanceof I2)) {
                        $result = $x;
                    } else {
                        $result = "";
                    }',
                'assertions' => [
                    '$result' => 'I1&I2|string',
                ],
            ],
            'narrowClassAndInterfaceIntersectionToSubclass' => [
                'code' => '<?php
                    abstract class A {}
                    class B extends A {}
                    interface I {}

                    function getA(): A {
                        throw new Exception();
                    }

                    $a = getA();

                    if ($a instanceof I && $a instanceof B) {
                        $result = $a;
                    } else {
                        $result = null;
                    }',
                'assertions' => [
                    '$result' => 'B&I|null',
                ],
            ],
            'narrowClassAndInterfaceIntersectionToSubclassInNestedIf' => [
                'code' => '<?php
                    abstract class A {}
                    class B extends A {}
                    interface I {}

                    function getA(): A {
                        throw new Exception();
                    }

                    $a = getA();
                    $result = null;

                    if ($a instanceof I) {
                        if ($a instanceof B) {
                            $result = $a;
                        }
                    }',
                'assertions' => [
                    '$result' => 'B&I|null',
                ],
            ],
            'narrowClassAndTwoInterfacesIntersectionToSubclass' => [
                'code' => '<?php
                    abstract class A {}
                    class B extends A {}
                    interface I {}
                    interface J {}

                    function getA(): A {
                        throw new Exception();
                    }

                    $a = getA();

                    if ($a instanceof I && $a instanceof J && $a instanceof B) {
                        $result = $a;
                    } else {
                        $result = null;
                    }',
                'assertions' => [
                    '$result' => 'B&I&J|null',
                ],
            ],
            'narrowClassAndInterfaceIntersectionToSubclassWithAssertion' => [
                'code' => '<?php
                    abstract class A {}
                    class B extends A {}
                    interface I {}

                    /** @psalm-assert B $x */
                    function assertB(object $x): void {
                        if (!$x instanceof B) {
                            throw new Exception();
                        }
                    }

                    function getA(): A {
                        throw new Exception();
                    }

                    $a = getA();
                    $result = null;

                    if ($a instanceof I) {
                        assertB($a);
                        $result = $a;
                    }',
                'assertions' => [
                    '$result' => 'B&I|null',
                ],
            ],
            'nonStrictConditionOnMixedOrNull' => [
                'code' => '<?php
                    /** @param array<string, mixed> $owners */
                    function f(array $owners): bool {
                        $owner = $owners["x"] ?? null;
                        return !empty($owner);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'decimalIntStringReconciliation' => [
                'code' => '<?php
                    /**
                     * @param decimal-int-string $d
                     * @param non-decimal-int-string $n
                     */
                    function f(string $d, string $n): void {
                        $numeric = null;
                        $digits = null;
                        $falsy_decimal = null;
                        $falsy_non_decimal = null;
                        $asserted = null;
                        if (is_numeric($n)) {
                            $numeric = $n;
                        }
                        if (ctype_digit($n)) {
                            $digits = $n;
                        }
                        if (!$d) {
                            $falsy_decimal = $d;
                        }
                        if (!$n) {
                            $falsy_non_decimal = $n;
                        }
                        if (assertNonEmpty($n)) {
                            $asserted = $n;
                        }
                        /** @psalm-check-type-exact $numeric = numeric-string|null */
                        /** @psalm-check-type-exact $digits = numeric-string|null */
                        /** @psalm-check-type-exact $falsy_decimal = "0"|null */
                        /** @psalm-check-type-exact $falsy_non_decimal = ""|null */
                        /** @psalm-check-type-exact $asserted = non-empty-string|null */
                    }

                    /** @psalm-assert-if-true non-empty-string $s */
                    function assertNonEmpty(string $s): bool {
                        return $s !== "";
                    }',
            ],
            'orWithACallAssertingNothingWhenFalseNarrowsWhatItsOtherSideTested' => [
                'code' => '<?php
                    /** @psalm-assert-if-true =non-empty-string $s */
                    function isFilled(string $s): bool {
                        return $s !== "";
                    }

                    function f(?string $id, ?string $name): string {
                        if ($id === null || !str_contains($id, "::")) {
                            return "";
                        }
                        /** @psalm-check-type-exact $id = non-falsy-string */;

                        if ($name === null || !isFilled($name)) {
                            return "";
                        }
                        /** @psalm-check-type-exact $name = non-empty-string */;

                        return $id . $name;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'orWithAnAssignmentOnTheSideAssertingNothingWhenFalseForgetsWhatTheOtherSideTested' => [
                'code' => '<?php
                    /** @psalm-assert-if-true =non-empty-string $s */
                    function isFilled(string $s, ?string $other): bool {
                        return $s !== "";
                    }

                    function nextId(): ?string {
                        return null;
                    }

                    function f(?string $id, string $name): ?string {
                        if ($id === null || !isFilled($name, $id = nextId())) {
                            return "";
                        }
                        /** @psalm-check-type-exact $id = null|string */;

                        return $id;
                    }',
            ],
            'elseIfConditionAssignmentReachesTheBranchesAfterIt' => [
                'code' => '<?php
                    function configured(): ?string {
                        return null;
                    }

                    function version(bool $cli, bool $env): string {
                        if ($cli) {
                            $version = "cli";
                        } elseif (($version = configured()) !== null && $env) {
                        } elseif ($env) {
                            /** @psalm-check-type-exact $version = null */;
                            return "";
                        } else {
                            /** @psalm-check-type-exact $version = null|string */;
                        }
                        return $version ?? "";
                    }',
            ],
            'elseIfConditionAssignmentReachesTheCodeAfterIt' => [
                'code' => '<?php
                    function configured(): ?string {
                        return null;
                    }

                    function version(array $options, bool $cli, bool $env): ?string {
                        if (isset($options["version"])) {
                            $version = (string) $options["version"];
                        } elseif (($version = configured()) !== null && $env) {
                        }
                        /** @psalm-check-type-exact $version = null|string */;

                        if ($cli) {
                            $source = "cli";
                        } elseif (($source = configured()) !== null && $env) {
                        }
                        /** @psalm-check-type-exact $source = null|string */;

                        return $version ?? $source;
                    }',
            ],
            'instanceofDoesNotTakeObjectsWithToStringFromStrings' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public $value) {}

                        public function __toString(): string {
                            return "";
                        }
                    }

                    /** @return Box<int>|string */
                    function getBoxOrString() {
                        return new Box(1);
                    }

                    $item = getBoxOrString();
                    $box = $item instanceof Box ? $item : null;',
                'assertions' => [
                    '$box' => 'Box<int>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayAssignmentPropagation' => [
                'code' => '<?php
                    $dummy = ["test" => 123];

                    /** @var array{test: ?int} */
                    $a = ["test" => null];

                    if ($a["test"] === null) {
                        $a = $dummy;
                    }
                    $var = $a["test"];',
                'assertions' => [
                    '$var' => 'int',
                ],
            ],
            'intIsMixed' => [
                'code' => '<?php
                    /** @param mixed $a */
                    function foo($a): void {
                        $b = 5;

                        if ($b === $a) { }
                    }',
            ],
            'nonStrictConditionTruthyFalsyNoOverlap' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array|null $arg
                     * @return void
                     */
                    function foo($arg) {
                        if ($arg) {
                        }

                        if (!$arg) {
                        }

                        if (bar($arg)) {
                        }

                        if (!bar($arg)) {
                        }
                    }

                    /**
                     * @param mixed $arg
                     * @return non-empty-array|null
                     */
                    function bar($arg) {}',
            ],
            'typeResolutionFromDocblock' => [
                'code' => '<?php
                    class A { }

                    /**
                     * @param  A $a
                     * @return void
                     */
                    function fooFoo($a) {
                        if ($a instanceof A) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'arrayTypeResolutionFromDocblock' => [
                'code' => '<?php
                    /**
                     * @param string[] $strs
                     * @return void
                     */
                    function foo(array $strs) {
                        foreach ($strs as $str) {
                            if (is_string($str)) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'redundantOperandDoesNotNarrowTheTypeAfterTheIf' => [
                'code' => '<?php
                    function int_(int $i): void {
                        if (is_int($i) && $i > 0) {
                            echo "positive";
                        }
                        if ($i === 0) {
                            echo "zero";
                        }
                    }

                    /** @param string $name */
                    function string_($name): void {
                        if (is_string($name) && $name !== "") {
                            echo $name;
                        } else {
                            /** @psalm-check-type-exact $name = "" */;
                            echo "empty";
                        }
                        /** @psalm-check-type-exact $name = string */;
                    }

                    /** @param "a"|"b"|"" $option */
                    function literal($option): void {
                        if (!is_string($option) || $option === "") {
                            echo "empty";
                        }
                        /** @psalm-check-type-exact $option = ""|"a"|"b" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'RedundantCondition',
                    'RedundantConditionGivenDocblockType',
                    'DocblockTypeContradiction',
                ],
            ],
            'redundantNotInArrayDoesNotDiscardTheBranchWhereItHolds' => [
                'code' => '<?php
                    /** @return list<string> */
                    function strings(): array {
                        return [];
                    }

                    function number(): int {
                        return 0;
                    }

                    $strings = strings();
                    $i = number();

                    $a = (in_array($i, $strings, true) || $i > 0) ? 1 : $i;
                    $b = ($i > 0 || in_array($i, $strings, true)) ? 1 : $i;

                    if (in_array($i, $strings, true) || $i > 0) {
                        $c = 1;
                    } else {
                        $c = $i;
                    }',
                'assertions' => [
                    '$a===' => 'int<min, 1>',
                    '$b===' => 'int<min, 1>',
                    '$c===' => 'int<min, 1>',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'typeResolutionFromDocblockInside' => [
                'code' => '<?php
                    /**
                     * @param int $length
                     * @return void
                     */
                    function foo($length) {
                        if (!is_int($length)) {
                            if (is_numeric($length)) {
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction', 'TypeDoesNotContainType'],
            ],
            'notInstanceof' => [
                'code' => '<?php
                    class A { }

                    class B extends A { }

                    $a = new A();

                    $out = null;

                    if ($a instanceof B) {
                        // do something
                    }
                    else {
                        $out = $a;
                    }',
                'assertions' => [
                    '$out' => 'A|null',
                ],
            ],
            'notInstanceOfProperty' => [
                'code' => '<?php
                    class B { }

                    class C extends B { }

                    class A {
                        /** @var B */
                        public $foo;

                        public function __construct() {
                            $this->foo = new B();
                        }
                    }

                    $a = new A();

                    $out = null;

                    if ($a->foo instanceof C) {
                        // do something
                    }
                    else {
                        $out = $a->foo;
                    }',
                'assertions' => [
                    '$out' => 'B|null',
                ],
                'ignored_issues' => [],
            ],
            'notInstanceOfPropertyElseif' => [
                'code' => '<?php
                    class B { }

                    class C extends B { }

                    class A {
                        /** @var string|B */
                        public $foo = "";
                    }

                    $a = new A();

                    $out = null;

                    if (is_string($a->foo)) {

                    }
                    elseif ($a->foo instanceof C) {
                        // do something
                    }
                    else {
                        $out = $a->foo;
                    }',
                'assertions' => [
                    '$out' => 'B|null',
                ],
                'ignored_issues' => [],
            ],
            'typeRefinementWithIsNumericOnIntOrFalse' => [
                'code' => '<?php
                    /** @return void */
                    function fooFoo(string $a) {
                        if (is_numeric($a)) { }

                        if (is_numeric($a) && $a === "1") { }
                    }

                    $b = rand(0, 1) ? 5 : false;
                    if (is_numeric($b)) { }',
            ],
            'typeRefinementWithIsNumericAndIsString' => [
                'code' => '<?php
                    /**
                     * @param mixed $a
                     * @return void
                     */
                    function foo ($a) {
                        if (is_numeric($a)) {
                            if (is_string($a)) {
                            }
                        }
                    }',
            ],
            'typeRefinementWithIsNumericOnIntOrString' => [
                'code' => '<?php
                    $a = rand(0, 5) > 4 ? "hello" : 5;

                    if (is_numeric($a)) {
                      exit;
                    }',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'typeRefinementonWithNegatedIsNumeric' => [
                'code' => '<?php
                    /**
                     * @param scalar $v
                     * @return bool|string
                     */
                    function toString($v)
                    {
                        if (is_numeric($v)) {
                            return false;
                        }
                        return $v;
                    }',
            ],
            'typeRefinementWithStringOrTrue' => [
                'code' => '<?php
                    $a = rand(0, 5) > 4 ? "hello" : true;

                    if (is_bool($a)) {
                      exit;
                    }',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'updateMultipleIssetVars' => [
                'code' => '<?php
                    /** @return void **/
                    function foo(string $s) {}

                    $a = rand(0, 1) ? ["hello"] : null;
                    if (isset($a[0])) {
                        foo($a[0]);
                    }',
            ],
            'updateMultipleIssetVarsWithVariableOffset' => [
                'code' => '<?php
                    /** @return void **/
                    function foo(string $s) {}

                    $a = rand(0, 1) ? ["hello"] : null;
                    $b = 0;
                    if (isset($a[$b])) {
                        foo($a[$b]);
                    }',
            ],
            'instanceOfSubtypes' => [
                'code' => '<?php
                    abstract class A {}
                    class B extends A {}

                    abstract class C {}
                    class D extends C {}

                    function makeA(): A {
                      return new B();
                    }

                    function makeC(): C {
                      return new D();
                    }

                    $a = rand(0, 1) ? makeA() : makeC();

                    if ($a instanceof B || $a instanceof D) { }',
            ],
            'typeReconciliationAfterIfAndReturn' => [
                'code' => '<?php
                    /**
                     * @param string|int $a
                     * @return string|int
                     */
                    function foo($a) {
                        if (is_string($a)) {
                            return $a;
                        } elseif (is_int($a)) {
                            return $a;
                        }

                        throw new \LogicException("Runtime error");
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'ignoreNullCheckAndMaintainNullValue' => [
                'code' => '<?php
                    $a = null;
                    if ($a !== null) { }
                    $b = $a;',
                'assertions' => [
                    '$b' => 'null',
                ],
                'ignored_issues' => ['TypeDoesNotContainType', 'RedundantCondition'],
            ],
            'ignoreNullCheckAndMaintainNullableValue' => [
                'code' => '<?php
                    $a = rand(0, 1) ? 5 : null;
                    if ($a !== null) { }
                    $b = $a;',
                'assertions' => [
                    '$b' => 'int|null',
                ],
            ],
            'ternaryByRefVar' => [
                'code' => '<?php
                    function foo(): void {
                        $b = null;
                        $c = rand(0, 1) ? bar($b) : null;
                        if (is_int($b)) { }
                    }
                    function bar(?int &$a): void {
                        $a = 5;
                    }',
            ],
            'ternaryByRefVarInConditional' => [
                'code' => '<?php
                    function foo(): void {
                        $b = null;
                        if (rand(0, 1) || bar($b)) {
                            if (is_int($b)) { }
                        }
                    }
                    function bar(?int &$a): void {
                        $a = 5;
                    }',
            ],
            'possibleInstanceof' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}

                    class A
                    {
                        public function foo(): void {
                            if ($this instanceof I1 || $this instanceof I2) {}
                        }
                    }',
            ],
            'intersection' => [
                'code' => '<?php
                    interface I {
                        public function bat(): void;
                    }

                    function takesI(I $i): void {}
                    function takesA(A $a): void {}
                    /** @param A&I $a */
                    function takesAandI($a): void {}
                    /** @param I&A $a */
                    function takesIandA($a): void {}

                    class A {
                        /**
                         * @return A&I|null
                         */
                        public function foo() {
                            if ($this instanceof I) {
                                $this->bar();
                                $this->bat();

                                takesA($this);
                                takesI($this);
                                takesAandI($this);
                                takesIandA($this);
                            }

                            return null;
                        }

                        protected function bar(): void {}
                    }

                    class B extends A implements I {
                        public function bat(): void {}
                    }',
            ],
            'createIntersectionOfInterfaceAndClass' => [
                'code' => '<?php
                    class A {
                      public function bat() : void {}
                    }
                    interface I {
                      public function baz() : void;
                    }

                    function foo(I $i) : void {
                      if ($i instanceof A) {
                        $i->bat();
                        $i->baz();
                      }
                    }

                    function bar(A $a) : void {
                      if ($a instanceof I) {
                        $a->bat();
                        $a->baz();
                      }
                    }

                    class B extends A implements I {
                      public function baz() : void {}
                    }

                    foo(new B);
                    bar(new B);',
            ],
            'unionOfArrayOrTraversable' => [
                'code' => '<?php
                    function foo(iterable $iterable) : void {
                        if (\is_array($iterable)) {}
                        if ($iterable instanceof \Traversable) {}
                    }',
            ],
            'isTruthy' => [
                'code' => '<?php
                    function f(string $s = null): string {
                      if ($s == true) {
                          return $s;
                      }

                      return "backup";
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'stringOrCallableArg' => [
                'code' => '<?php
                    /**
                     * @param string|callable $param
                     */
                    function f($param): void {}
                    f("is_array");',
            ],
            'stringOrCallableOrObjectArg' => [
                'code' => '<?php
                    /**
                     * @param string|callable|object $param
                     */
                    function f($param): void {}
                    f("is_array");',
            ],
            'intOrFloatArg' => [
                'code' => '<?php
                    /**
                     * @param int|float $param
                     */
                    function f($param): void {}
                    f(5.0);
                    f(5);',
            ],
            'nullReplacement' => [
                'code' => '<?php
                    /**
                     * @param string|null|false $a
                     * @return string|false $a
                     */
                    function foo($a) {
                      if ($a === null) {
                        if (rand(0, 4) > 2) {
                          $a = "hello";
                        } else {
                          $a = false;
                        }
                      }

                      return $a;
                    }',
            ],
            'nullableIntReplacement' => [
                'code' => '<?php
                    $a = rand(0, 1) ? 5 : null;

                    $b = (bool)rand(0, 1);

                    if ($b || $a !== null) {
                        $a = 3;
                    }',
                'assertions' => [
                    '$a' => 'int|null',
                ],
            ],
            'eraseNullAfterInequalityCheck' => [
                'code' => '<?php
                    $a = mt_rand(0, 1) ? mt_rand(-10, 10) : null;

                    if ($a > 0) {
                      echo $a + 3;
                    }

                    if (0 < $a) {
                      echo $a + 3;
                    }',
            ],
            'twoWrongsDontMakeARight' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $a = false;
                    } else {
                        $a = false;
                    }',
                'assertions' => [
                    '$a' => 'false',
                ],
            ],
            'instanceofStatic' => [
                'code' => '<?php
                    abstract class Foo {
                        /**
                         * @return static[]
                         */
                        abstract public static function getArr() : array;

                        /**
                         * @return static|null
                         */
                        public static function getOne() {
                            $one = current(static::getArr());
                            return $one instanceof static ? $one : null;
                        }
                    }',
            ],
            'negatedInstanceofStaticNarrowsAfterAnEarlyReturn' => [
                'code' => '<?php
                    interface Equatable {
                        public function equals(Equatable $other): bool;
                    }

                    final class Money implements Equatable {
                        public function __construct(private string $id) {}

                        public function equals(Equatable $other): bool {
                            if (!$other instanceof static) {
                                return false;
                            }

                            /** @psalm-check-type-exact $other = Money&static */
                            return $this->id === $other->id;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedInstanceofThisNarrowsInTheElseBranch' => [
                'code' => '<?php
                    interface Equatable {}

                    class Money implements Equatable {
                        public function check(Equatable $other): void {
                            if (!$other instanceof $this) {
                                /** @psalm-check-type-exact $other = Equatable */
                                return;
                            } else {
                                /** @psalm-check-type-exact $other = Money&static */
                                return;
                            }
                        }
                    }',
            ],
            'negatedInstanceofStaticKeepsTheTypeOfANonStaticValue' => [
                'code' => '<?php
                    class Money {
                        public function check(Money $other): void {
                            if (!$other instanceof static) {
                                /** @psalm-check-type-exact $other = Money */
                                return;
                            }

                            /** @psalm-check-type-exact $other = Money&static */
                        }
                    }',
            ],
            'isaStaticClass' => [
                'code' => '<?php
                    abstract class Foo {
                        /**
                         * @return static[]
                         */
                        abstract public static function getArr() : array;

                        /**
                         * @return static|null
                         */
                        public static function getOne() {
                            $one = current(static::getArr());
                            return is_a($one, static::class, false) ? $one : null;
                        }
                    }',
            ],
            'isAClass' => [
                'code' => '<?php
                    class A {}
                    $a_class = rand(0, 1) ? A::class : "blargle";
                    if (is_a($a_class, A::class, true)) {
                      echo "cool";
                    }',
            ],
            'isAAndInstanceofBetweenUndefinedClasses' => [
                'code' => '<?php
                    final class Broadcaster
                    {
                        public function __construct(private MissingHubInterface $hub) {}

                        public function viaIsA(): void
                        {
                            if (is_a($this->hub, MissingFrankenHub::class)) {
                                $h = $this->hub;
                                /** @psalm-check-type-exact $h = MissingFrankenHub&MissingHubInterface */
                                echo "a";
                            }
                        }

                        public function viaInstanceOf(): void
                        {
                            if ($this->hub instanceof MissingFrankenHub) {
                                $h = $this->hub;
                                /** @psalm-check-type-exact $h = MissingFrankenHub&MissingHubInterface */
                                echo "b";
                            }
                        }

                        /** @param MissingHubInterface|int $union */
                        public function viaUnion(mixed $union): void
                        {
                            if ($union instanceof MissingFrankenHub) {
                                /** @psalm-check-type-exact $union = MissingFrankenHub&MissingHubInterface */
                                echo "c";
                            }
                        }

                        /**
                         * @template T of MissingHubInterface
                         * @param T $value
                         */
                        public function viaTemplate(object $value): void
                        {
                            if ($value instanceof MissingFrankenHub) {
                                /** @psalm-check-type-exact $value = MissingFrankenHub&T */
                                echo "d";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
                'php_version' => '8.0',
            ],
            'isAAndInstanceofBetweenUndefinedAndOpenClass' => [
                'code' => '<?php
                    class KnownOpen {}

                    function checkOpenWithMissing(KnownOpen $o): void {
                        if (is_a($o, MissingFrankenHub::class)) {
                            /** @psalm-check-type-exact $o = KnownOpen&MissingFrankenHub */
                            echo "a";
                        }
                    }

                    function checkMissingWithOpen(MissingHubInterface $m): void {
                        if ($m instanceof KnownOpen) {
                            /** @psalm-check-type-exact $m = KnownOpen&MissingHubInterface */
                            echo "b";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'ClassMustBeFinal'],
            ],
            'isAWithClassStringOfUndefinedClasses' => [
                'code' => '<?php
                    /** @param class-string<MissingHubInterface> $hub_class */
                    function checkClassString(string $hub_class): void {
                        if (is_a($hub_class, MissingFrankenHub::class, true)) {
                            /** @psalm-check-type-exact $hub_class = class-string<MissingFrankenHub&MissingHubInterface> */
                            echo "a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
            ],
            'instanceofClassAlreadyInUnionWithUndefinedClassDropsIntersection' => [
                'code' => '<?php
                    class KnownOpen {}
                    final class FinalKnown {}

                    function getExceptionFirst(): RuntimeException|MissingDbalException {
                        return new RuntimeException();
                    }

                    function getUndefinedFirst(): MissingDbalException|RuntimeException {
                        return new RuntimeException();
                    }

                    function getMissingPair(): MissingA|MissingB {
                        /** @var MissingA */
                        return new KnownOpen();
                    }

                    function getMissingWithOpen(): MissingA|KnownOpen {
                        return new KnownOpen();
                    }

                    function getFinalWithOpen(): FinalKnown|KnownOpen {
                        return new KnownOpen();
                    }

                    $e1 = getExceptionFirst();
                    $narrowed1 = $e1 instanceof RuntimeException ? $e1 : null;

                    $e2 = getUndefinedFirst();
                    $narrowed2 = $e2 instanceof RuntimeException ? $e2 : null;

                    $m = getMissingPair();
                    $narrowed3 = $m instanceof MissingA ? $m : null;

                    $x = getMissingWithOpen();
                    $narrowed4 = $x instanceof MissingA ? $x : null;

                    $y = getFinalWithOpen();
                    $narrowed5 = $y instanceof MissingThing ? $y : null;',
                'assertions' => [
                    '$narrowed1===' => 'RuntimeException|null',
                    '$narrowed2===' => 'RuntimeException|null',
                    '$narrowed3===' => 'MissingA|null',
                    '$narrowed4===' => 'MissingA|null',
                    '$narrowed5===' => 'KnownOpen&MissingThing|null',
                ],
                'ignored_issues' => ['UndefinedClass', 'ClassMustBeFinal'],
                'php_version' => '8.0',
            ],
            'specificArrayFields' => [
                'code' => '<?php
                    /**
                     * @param array{field:string, ...} $array
                     */
                    function print_field($array) : void {
                        echo $array["field"];
                    }

                    /**
                     * @param array{field:string,otherField:string} $array
                     */
                    function has_mix_of_fields($array) : void {
                        print_field($array);
                    }',
            ],
            'falsyScalar' => [
                'code' => '<?php
                    /**
                     * @param scalar|null $value
                     */
                    function Foo($value = null) : bool {
                      if (!$value) {
                        return true;
                      }
                      return false;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'numericStringAssertion' => [
                'code' => '<?php
                    /**
                     * @param mixed $a
                     */
                    function foo($a, string $b) : void {
                        if (is_numeric($b) && $a === $b) {
                            echo $a;
                        }
                    }',
            ],
            'reconcileMultipleLiteralStrings' => [
                'code' => '<?php
                    /**
                     * @param string $param
                     * @param "a"|"b"|"c" $param2
                     * @return void
                     */
                    function foo($param, $param2) {
                        if ( $param === $param2 ) {
                            if ($param === "a") {
                                echo "x";
                            }

                            if ($param === "b") {
                                echo "y";
                            }

                            if ($param === "c") {
                                echo "z";
                            }
                        }
                    }',
            ],
            'reconcileMultipleUnionIntersection' => [
                'code' => '<?php
                    /**
                     * @param int|string $param
                     * @param float|string $param2
                     * @return void
                     */
                    function foo($param, $param2) {
                        if ($param === $param2) {
                            takesString($param);
                            takesString($param2);
                        }
                    }

                    function takesString(string $arg): void {}',
            ],
            'reconcileNullableStringWithWeakEquality' => [
                'code' => '<?php
                    function foo(?string $s) : void {
                        if ($s == "hello" || $s == "goodbye") {
                            if ($s == "hello") {
                                echo "cool";
                            }
                            echo "cooler";
                        }
                    }',
            ],
            'reconcileNullableStringWithStrictEqualityStrings' => [
                'code' => '<?php
                    function foo(?string $s, string $a, string $b) : void {
                        if ($s === $a || $s === $b) {
                            if ($s === $a) {
                                echo "cool";
                            }
                            echo "cooler";
                        }
                    }',
            ],
            'reconcileNullableStringWithWeakEqualityStrings' => [
                'code' => '<?php
                    function foo(?string $s, string $a, string $b) : void {
                        if ($s == $a || $s == $b) {
                            if ($s == $a) {
                                echo "cool";
                            }
                            echo "cooler";
                        }
                    }',
            ],
            'allowWeakEqualityScalarType' => [
                'code' => '<?php
                    function foo(int $i) : void {
                        if ($i == "5") {}
                        if ("5" == $i) {}
                        if ($i == 5.0) {}
                        if (5.0 == $i) {}
                        if ($i == 0) {}
                        if (0 == $i) {}
                        if ($i == 0.0) {}
                        if (0.0 == $i) {}
                    }
                    function bar(float $i) : void {
                        $i = $i / 100.0;
                        if ($i == "5") {}
                        if ("5" == $i) {}
                        if ($i == 5) {}
                        if (5 == $i) {}
                        if ($i == "0") {}
                        if ("0" == $i) {}
                        if ($i == 0) {}
                        if (0 == $i) {}
                    }
                    function bat(string $i) : void {
                        if ($i == 5) {}
                        if (5 == $i) {}
                        if ($i == 5.0) {}
                        if (5.0 == $i) {}
                        if ($i == 0) {}
                        if (0 == $i) {}
                        if ($i == 0.0) {}
                        if (0.0 == $i) {}
                    }',
            ],
            'filterSubclassBasedOnParentInstanceof' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                       public function foo() : void {}
                    }

                    class C {}
                    class D extends C {}

                    $b_or_d = rand(0, 1) ? new B : new D;

                    if ($b_or_d instanceof A) {
                        $b_or_d->foo();
                    }',
            ],
            'isArrayOnArrayKeyOffset' => [
                'code' => '<?php
                    /** @var array{s:array<mixed, array<int, string>|string>} */
                    $doc = [];

                    if (!is_array($doc["s"]["t"])) {
                        $doc["s"]["t"] = [$doc["s"]["t"]];
                    }',
                'assertions' => [
                    '$doc[\'s\'][\'t\']' => 'array<int, string>',
                ],
            ],
            'removeTrue' => [
                'code' => '<?php
                    $a = rand(0, 1) ? new stdClass : true;

                    if ($a === true) {
                      exit;
                    }

                    function takesStdClass(stdClass $s) : void {}
                    takesStdClass($a);',
            ],
            'noReconciliationInElseIf' => [
                'code' => '<?php
                    class A {}
                    $a = rand(0, 1) ? new A : null;

                    if (rand(0, 1)) {
                        // do nothing
                    } elseif (!$a) {
                        $a = new A();
                    }

                    if ($a) {}',
            ],
            'removeStringWithIsScalar' => [
                'code' => '<?php
                    $a = rand(0, 1) ? "hello" : null;

                    if (is_scalar($a)) {
                        exit;
                    }',
                'assertions' => [
                    '$a' => 'null',
                ],
            ],
            'removeNullWithIsScalar' => [
                'code' => '<?php
                    $a = rand(0, 1) ? "hello" : null;

                    if (!is_scalar($a)) {
                        exit;
                    }',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'scalarToNumeric' => [
                'code' => '<?php
                    /**
                     * @param scalar $thing
                     */
                    function Foo($thing) : void {
                        if (is_numeric($thing)) {}
                    }',
            ],
            'filterSubclassBasedOnParentNegativeInstanceof' => [
                'code' => '<?php
                    class Obj {}
                    class A extends Obj {}
                    class B extends A {}
                    class C extends Obj {}
                    class D extends C {}

                    function takesD(D $d) : void {}

                    /** @param B|D $bar */
                    function foo(Obj $bar) : void {
                        if (!$bar instanceof A) {
                            takesD($bar);
                        }
                    }',
            ],
            'dontEliminateAssignOp' => [
                'code' => '<?php
                    class Obj {}
                    class A extends Obj {}
                    class B extends A {}
                    class C extends Obj {}
                    class D extends C {}
                    class E extends C {}

                    function bar(Obj $node) : void {
                        if ($node instanceof B
                            || $node instanceof D
                            || $node instanceof E
                        ) {
                            if ($node instanceof C) {}
                            if ($node instanceof D) {}
                        }
                    }',
            ],
            'eliminateNonArrays' => [
                'code' => '<?php
                    interface I {}

                    function takesArray(array $_a): void {}

                    /** @param string|I|string[]|I[] $p */
                    function eliminatesNonArray($p): void {
                        if (is_array($p)) {
                            takesArray($p);
                        }
                    }',
            ],
            'eliminateNonIterable' => [
                'code' => '<?php
                    /**
                     * @param  iterable<string>|null $foo
                     */
                    function d(?iterable $foo): void {
                        if (is_iterable($foo)) {
                            foreach ($foo as $f) {}
                        }

                        if (!is_iterable($foo)) {

                        } else {
                            foreach ($foo as $f) {}
                        }
                    }',
            ],
            'isStringSessionVar' => [
                'code' => '<?php
                    if (is_string($_SESSION["abc"])) {
                        echo substr($_SESSION["abc"], 1, 2);
                    }',
            ],
            'notObject' => [
                'code' => '<?php
                  function f(): ?object {
                        return rand(0,1) ? new stdClass : null;
                  }

                  $data = f();
                  if (!$data) {}
                  if ($data) {}',
            ],
            'reconcileWithInstanceof' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        public function b() : bool {
                            return (bool) rand(0, 1);
                        }
                    }

                    function bar(?A $a) : void {
                        if (!$a || ($a instanceof B && $a->b())) {}
                    }',
            ],
            'reconcileFloatToEmpty' => [
                'code' => '<?php
                    function bar(float $f) : void {
                        if (!$f) {}
                    }',
            ],
            'scalarToBool' => [
                'code' => '<?php
                    /** @var scalar */
                    $s = 1;

                    if (is_bool($s)) {}
                    if (!is_bool($s)) {}',
                'assertions' => [
                    '$s' => 'scalar',
                ],
            ],
            'scalarToString' => [
                'code' => '<?php
                    /** @var scalar */
                    $s = 1;

                    if (is_string($s)) {}
                    if (!is_string($s)) {}',
                'assertions' => [
                    '$s' => 'scalar',
                ],
            ],
            'scalarToInt' => [
                'code' => '<?php
                    /** @var scalar */
                    $s = 1;

                    if (is_int($s)) {}
                    if (!is_int($s)) {}',
                'assertions' => [
                    '$s' => 'scalar',
                ],
            ],
            'scalarToFloat' => [
                'code' => '<?php
                    /** @var scalar */
                    $s = 1;

                    if (is_float($s)) {}
                    if (!is_float($s)) {}',
                'assertions' => [
                    '$s' => 'scalar',
                ],
            ],
            'removeFromArray' => [
                'code' => '<?php
                    /**
                     * @param array<string> $v
                     */
                    function foo(array $v) : void {
                        if (!isset($v[0])) {
                            return;
                        }

                        if ($v[0] === " ") {
                            array_shift($v);
                        }

                        if (!isset($v[0])) {}
                    }',
            ],
            'arrayEquality' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<array-key, string|int>> $haystack
                     * @param array<array-key, int|string> $needle
                     */
                    function foo(array $haystack, array $needle) : void {
                        foreach ($haystack as $arr) {
                            if ($arr === $needle) {}
                        }
                    }',
            ],
            'classResolvesBackToSelfAfterComparison' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    function getA() : A {
                      return new A();
                    }

                    $a = getA();
                    if ($a instanceof B) {
                        $a = new B;
                    }',
                'assertions' => [
                    '$a' => 'A',
                ],
            ],
            'isNumericCanBeScalar' => [
                'code' => '<?php
                    /** @param scalar $val */
                    function foo($val) : void {
                        if (!is_numeric($val)) {}
                    }',
            ],
            'classStringCanBeFalsy' => [
                'code' => '<?php
                    /** @param class-string<stdClass>|null $val */
                    function foo(?string $val) : void {
                        if (!$val) {}
                        if ($val) {}
                    }',
            ],
            'allowStringToObjectReconciliation' => [
                'code' => '<?php
                    /**
                     * @param string|object $maybe
                     *
                     * @throws InvalidArgumentException but it should not
                     */
                    function foo($maybe) : string {
                        /** @psalm-suppress DocblockTypeContradiction */
                        if ( ! is_string($maybe) && ! is_object($maybe)) {
                            throw new InvalidArgumentException("bad");
                        }

                        return is_string($maybe) ? $maybe : get_class($maybe);
                    }',
            ],
            'allowObjectToStringReconciliation' => [
                'code' => '<?php
                    /**
                     * @param string|object $maybe
                     *
                     * @throws InvalidArgumentException but it should not
                     */
                    function bar($maybe) : string {
                        /** @psalm-suppress DocblockTypeContradiction */
                        if ( ! is_string($maybe) && ! is_object($maybe)) {
                            throw new InvalidArgumentException("bad");
                        }

                        return is_object($maybe) ? get_class($maybe) : $maybe;
                    }',
            ],
            'removeArrayWithIterableCheck' => [
                'code' => '<?php
                    $s = rand(0,1) ? "foo" : [1];
                    if (!is_iterable($s)) {
                        strlen($s);
                    }',
            ],
            'removeIterableWithIterableCheck' => [
                'code' => '<?php
                    /** @var string|iterable */
                    $s = rand(0,1) ? "foo" : [1];
                    if (!is_iterable($s)) {
                        strlen($s);
                    }',
            ],
            'removeArrayWithIterableCheckWithExit' => [
                'code' => '<?php
                    $a = rand(0,1) ? "foo" : [1];
                    if (is_iterable($a)) {
                        return;
                    }
                    strlen($a);',
            ],
            'removeIterableWithIterableCheckWithExit' => [
                'code' => '<?php
                    /** @var string|iterable */
                    $a = rand(0,1) ? "foo" : [1];
                    if (is_iterable($a)) {
                        return;
                    }
                    strlen($a);',
            ],
            'removeCallableString' => [
                'code' => '<?php
                    $s = rand(0,1) ? "strlen" : [1];
                    if (!is_callable($s)) {
                        array_pop($s);
                    }',
            ],
            'removeCallableClosure' => [
                'code' => '<?php
                    $a = rand(0, 1) ? (function(): void {}) : 1;
                    if (!is_callable($a)) {
                        echo $a;
                    }',
            ],
            'removeCallableWithAssertion' => [
                'code' => '<?php
                    /**
                     * @param mixed $p
                     * @psalm-assert !callable $p
                     * @throws TypeError
                     */
                    function assertIsNotCallable($p): void { if (!is_callable($p)) throw new TypeError; }

                    /** @return callable|float */
                    function f() { return rand(0,1) ? "f" : 1.1; }

                    $a = f();
                    assert(!is_callable($a));

                    $b = f();
                    assertIsNotCallable($b);

                    atan($a);
                    atan($b);',
            ],
            'removeNonCallable' => [
                'code' => '<?php
                    $f = rand(0, 1) ? "strlen" : 1.1;
                    if (is_callable($f)) {
                        Closure::fromCallable($f);
                    }',
            ],
            'dontChangeScalar' => [
                'code' => '<?php
                    /**
                     * @param scalar|null $val
                     */
                    function foo($val) : ? bool {
                        if ("1" === $val || 1 === $val) {
                            return true;
                        } elseif ("0" === $val || 0 === $val) {
                            return false;
                        }

                        return null;
                    }',
            ],
            'emptyArrayCheck' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array $x
                     */
                    function example(array $x): void {}

                    /** @var array */
                    $x = [];
                    if ($x !== []) {
                        example($x);
                    }',
            ],
            'emptyArrayCheckInverse' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array $x
                     */
                    function example(array $x): void {}

                    /** @var array */
                    $x = [];
                    if ($x === []) {
                    } else {
                        example($x);
                    }',
            ],
            'allowNumericToFoldIntoType' => [
                'code' => '<?php
                    /**
                     * @param mixed $width
                     * @param mixed $height
                     *
                     * @throws RuntimeException
                     */
                    function Foo($width, $height) : void {
                        if (!is_numeric($width) || !is_numeric($height)) {
                            throw new RuntimeException("Width & Height were not numeric!");
                        }

                        echo sprintf("padding-top:%s%%;", 100 * ($height/$width));
                    }',
            ],
            'notEmptyCheckOnMixedInTernary' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidReturnType */
                    function foo(): array {}

                    $b = foo();
                    $a = !empty($b["hello"]) && $b["hello"] !== "off" ? true : false;',
            ],
            'notEmptyCheckOnMixedInIf' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidReturnType */
                    function foo(): array {}

                    $b = foo();
                    if (!empty($b["hello"]) && $b["hello"] !== "off") {
                        $a = true;
                    } else {
                        $a = false;
                    }',
            ],
            'dontRewriteNullableArrayAfterEmptyCheck' => [
                'code' => '<?php
                    /**
                     * @param array{x:int,y:int}|null $start_pos
                     * @return array{x:int,y:int}|null
                     */
                    function foo(?array $start_pos) : ?array {
                        if ($start_pos) {}

                        return $start_pos;
                    }',
            ],
            'falseEqualsBoolean' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        public function foo() : void {}
                    }
                    class C extends A {
                        public function foo() : void {}
                    }
                    function bar(A $a) : void {
                        if (false === ($a instanceof B || $a instanceof C)) {
                            return;
                        }
                        $a->foo();
                    }
                    function baz(A $a) : void {
                        if (($a instanceof B || $a instanceof C) === false) {
                            return;
                        }
                        $a->foo();
                    }',
            ],
            'selfInstanceofStatic' => [
                'code' => '<?php
                    class A {
                        public function foo(self $value): void {
                            if ($value instanceof static) {}
                        }
                    }',
            ],
            'thingInstanceOfThis' => [
                'code' => '<?php
                    abstract class A {
                        /** @psalm-param mixed $other */
                        public function equals($other): void {
                            if ($other instanceof $this) {
                                /** @psalm-check-type $other = A&static */
                                return;
                            }
                        }
                    }
                ',
            ],
            'thisNarrowedToAChildStaysLateStatic' => [
                'code' => '<?php
                    class Node {
                        public function fluent(): static {
                            return $this;
                        }

                        public function toChild(): static {
                            if ($this instanceof ChildNode) {
                                /** @psalm-check-type-exact $this = ChildNode&static */;
                                return $this->fluent();
                            }

                            return $this;
                        }

                        public function toSelf(): static {
                            if ($this instanceof Node) {
                                /** @psalm-check-type-exact $this = Node&static */;
                                return $this->fluent();
                            }

                            throw new LogicException();
                        }
                    }

                    class ChildNode extends Node {}

                    /** @template T */
                    class Bag {
                        public function toChild(): static {
                            if ($this instanceof StringBag) {
                                /** @psalm-check-type-exact $this = StringBag&static */;
                                return $this;
                            }

                            return $this;
                        }
                    }

                    /** @extends Bag<string> */
                    class StringBag extends Bag {}',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType', 'RedundantCondition'],
                'php_version' => '8.0',
            ],
            'lateStaticOfACovariantClassNarrowedToAChildWithOtherTypeArgumentsStaysLateStatic' => [
                'code' => '<?php
                    /** @template-covariant T */
                    abstract class Bag {
                        /** @psalm-if-this-is Bag<int> */
                        public function narrow(): static {
                            if ($this instanceof StringBag) {
                                return $this;
                            }

                            throw new Exception();
                        }
                    }

                    /** @extends Bag<string> */
                    class StringBag extends Bag {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'reconcileCallable' => [
                'code' => '<?php
                    function reflectCallable(callable $callable): ReflectionFunctionAbstract {
                        if (\is_array($callable)) {
                            return new \ReflectionMethod($callable[0], $callable[1]);
                        } elseif ($callable instanceof \Closure || \is_string($callable)) {
                            return new \ReflectionFunction($callable);
                        } else {
                            return new \ReflectionMethod($callable, "__invoke");
                        }
                    }',
            ],
            'callableOffsetIsset' => [
                'code' => '<?php
                    function a(callable $h): void {
                        if (isset($h[0])) {
                            $x = $h[0];
                            /** @psalm-check-type-exact $x = object|string */
                        }

                        if (isset($h[1])) {
                            $y = $h[1];
                            /** @psalm-check-type-exact $y = string */
                        }

                        if (!isset($h[0])) {
                            return;
                        }

                        $z = $h[0];
                        /** @psalm-check-type $z = non-empty-string|object */
                    }

                    function nullableCallable(?callable $h): void {
                        if (isset($h[0])) {
                            $x = $h[0];
                            /** @psalm-check-type-exact $x = object|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'callableOffsetCoalesce' => [
                'code' => '<?php
                    function b(callable $h): void {
                        $x = $h[0] ?? null;
                        /** @psalm-check-type-exact $x = null|object|string */

                        $y = $h[1] ?? null;
                        /** @psalm-check-type-exact $y = null|string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'callableOffsetAssertion' => [
                'code' => '<?php
                    function c(callable $h): void {
                        if (is_object($h[0])) {
                            $x = $h[0];
                            /** @psalm-check-type-exact $x = object */
                        } else {
                            $y = $h[0];
                            /** @psalm-check-type $y = non-empty-string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'callableTemplateOffsetIsset' => [
                'code' => '<?php
                    /**
                     * @template T of callable
                     * @param T $h
                     */
                    function d(callable $h): void {
                        if (isset($h[0])) {
                            $x = $h[0];
                            /** @psalm-check-type $x = non-empty-string|object */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'noLeakyClassType' => [
                'code' => '<?php
                    class A {
                        public array $foo = [];
                        public array $bar = [];

                        public function setter() : void {
                            if ($this->foo) {
                                $this->foo = [];
                            }
                        }

                        public function iffer() : bool {
                            return $this->foo || $this->bar;
                        }
                    }',
            ],
            'noLeakyForeachType' => [
                'code' => '<?php

                    class A {
                        /** @var mixed */
                        public $_array_value = null;

                        private function getArrayValue() : ?array {
                            return rand(0, 1) ? [] : null;
                        }

                        public function setValue(string $var) : void {
                            $this->_array_value = $this->getArrayValue();

                            if ($this->_array_value !== null && !count($this->_array_value)) {
                                return;
                            }

                            switch ($var) {
                                case "a":
                                    foreach ($this->_array_value ?: [] as $v) {}
                                    break;

                                case "b":
                                    foreach ($this->_array_value ?: [] as $v) {}
                                    break;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'shortTernaryToAnEmptyArrayIsNotRisky' => [
                'code' => '<?php
                    /** @param list<int>|null $ids */
                    function orEmpty(?array $ids): array {
                        return $ids ?: [];
                    }

                    /** @param array{a?: int}|false $shape */
                    function shapeOrEmpty(array|false $shape): array {
                        return $shape ?: [];
                    }

                    foreach (glob("*.php") ?: [] as $file) {
                        echo $file;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nonEmptyThing' => [
                'code' => '<?php
                    /** @param mixed $clips */
                    function foo($clips, bool $found, int $id) : void {
                        if ($found === false) {
                            $clips = [];
                        }

                        $i = array_search($id, $clips, false);

                        if ($i !== false) {
                            unset($clips[$i]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArrayAccess', 'MixedAssignment', 'MixedArrayOffset'],
            ],
            'looseComparisonWithAnEmptyArrayKeepsEmptyAndZeroStrings' => [
                'code' => '<?php
                    function describe2(string|array|null $value): string
                    {
                        if ($value == []) {
                            return "empty";
                        }

                        return $value === "0" ? "zero string" : "other";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseComparisonWithAnEmptyArrayIsOnlyRedundantWhenAlwaysTrue' => [
                'code' => '<?php
                    /**
                     * @param array{}|string $empty_or_string
                     * @param null|array{}|string $null_empty_or_string
                     * @param true|string $true_or_string
                     * @param array|true $array_or_true
                     */
                    function f($empty_or_string, $null_empty_or_string, $true_or_string, $array_or_true): void {
                        if ($empty_or_string == []) {}
                        if ($null_empty_or_string == []) {}
                        if ($true_or_string != []) {}
                        if ($array_or_true != []) {}
                    }',
            ],
            'looseComparisonOfATemplateBoundByAnArrayWithAnEmptyArrayIsNotRedundant' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $v
                     */
                    function array_bound($v): void {
                        if ($v != []) {}
                    }

                    /**
                     * @template T of list<int>
                     * @param T $v
                     */
                    function list_bound($v): void {
                        if ($v != []) {}
                    }

                    /**
                     * @template T of ?array
                     * @param T $v
                     */
                    function nullable_array_bound($v): void {
                        if ($v != []) {}
                    }

                    /**
                     * @template T of string|list<string>
                     * @param T $v
                     */
                    function string_or_list_bound($v): void {
                        if ($v != []) {}
                    }

                    final class Wrapper {
                        public function isEmpty(): bool {
                            return $this != [];
                        }
                    }',
            ],
            'looseComparisonOfTypesDerivedFromATemplateWithAnEmptyArrayIsNotRedundant' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, ?int>
                     * @param value-of<T> $v
                     */
                    function value_of($v): void {
                        if ($v == []) {}
                    }

                    /**
                     * @template T of array<string, ?int>
                     * @param key-of<T> $k
                     * @param T[string] $item
                     */
                    function indexed($k, $item): void {
                        if ($item == []) {}
                    }

                    /**
                     * @template U of array
                     * @template T of U
                     * @param T $v
                     */
                    function nested_bound($v): void {
                        if ($v != []) {
                            /** @psalm-check-type $v = non-empty-array<array-key, mixed> */;
                        }
                    }',
            ],
            'looseInequalityOfTypesDerivedFromATemplateWithAnEmptyArrayIsNotRedundant' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, ?int>
                     * @param value-of<T> $v
                     * @param key-of<T> $k
                     * @param T[string] $item
                     */
                    function f($v, $k, $item): void {
                        if ($v != []) {}
                        if ($k != []) {}
                        if ($item != []) {}
                    }

                    /**
                     * @template T of array<string, string|list<int>>
                     * @param value-of<T> $v
                     */
                    function g($v): void {
                        if ($v != []) {}
                    }',
            ],
            'looseComparisonWithAnEmptyArrayNarrowsToNullFalseOrTheEmptyArray' => [
                'code' => '<?php
                    /** @return string|list<string> */
                    function getValue(): string|array {
                        return "";
                    }

                    function getMixed(): mixed {
                        return null;
                    }

                    function getString(): ?string {
                        return null;
                    }

                    $value = getValue();
                    $not_empty = $value != [] ? $value : null;
                    $empty = $value == [] ? $value : null;
                    $mixed = getMixed();
                    $empty_mixed = $mixed == [] ? $mixed : 1;
                    $string = getString();
                    $not_null = $string != [] ? $string : 1;
                    $null = [] == $string ? $string : 1;',
                'assertions' => [
                    '$not_empty===' => 'non-empty-list<string>|null|string',
                    '$empty===' => 'array<never, never>|null',
                    '$empty_mixed===' => '1|array<never, never>|false|null',
                    '$not_null===' => '1|string',
                    '$null===' => '1|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'allowNonEmptyArrayComparison' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array $a
                     * @param array<string> $b
                     */
                    function foo(array $a, array $b) : void {
                        if ($a === $b) {}
                    }',
            ],
            'shapeCanBeIdenticalToAGenericArrayThatAllowsItsRequiredItems' => [
                'code' => '<?php
                    /** @param array<string, string> $expected */
                    function sameRow(string $name, ?int $age, array $expected): bool {
                        $row = ["name" => $name];
                        if ($age !== null) {
                            $row["age"] = $age;
                        }

                        return $row === $expected;
                    }

                    /** @param array<int, int> $expected */
                    function sameIds(int|string $id, array $expected): bool {
                        return [$id] === $expected;
                    }

                    /** @param array<string, string> $expected */
                    function sameName(?string $name, array $expected): bool {
                        return ["name" => $name] === $expected;
                    }

                    /**
                     * @param array{name: string, age?: int} $row
                     * @param array<string, string> $expected
                     */
                    function narrowed(array $row, array $expected): void {
                        if ($row === $expected) {
                            /** @psalm-check-type-exact $row = array{name: string} */;
                            /** @psalm-check-type-exact $expected = array{name: string} */;
                        }
                    }

                    /**
                     * @param array{age?: int} $row
                     * @param array<string, string> $expected
                     */
                    function narrowedToTheEmptyArray(array $row, array $expected): void {
                        if ($row === $expected) {
                            /** @psalm-check-type-exact $row = array<never, never> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'listShapeWithoutAFittingOptionalItemIsTheEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param list{0?: int, ...<string>} $row
                     * @param array<int, string> $expected
                     */
                    function narrowedToTheEmptyArray(array $row, array $expected): void {
                        if ($row === $expected) {
                            /** @psalm-check-type-exact $row = array<never, never> */;
                        }
                    }

                    /**
                     * @param list{0: string, 1?: stdClass, 2?: string} $row
                     * @param array<int, string> $expected
                     */
                    function narrowedBeforeTheFirstItemThatDoesNotFit(array $row, array $expected): void {
                        if ($row === $expected) {
                            /** @psalm-check-type-exact $row = list{string} */;
                        }
                    }',
            ],
            'genericListCanBeIdenticalToAGenericArrayOfIntKeys' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int|string> $ids
                     * @param array<int, int> $expected
                     */
                    function sameIds(array $ids, array $expected): void {
                        if ($ids === $expected) {
                            /** @psalm-check-type-exact $ids = non-empty-list<int> */;
                        }
                    }

                    /**
                     * @param list<int> $ids
                     * @param array<string, int> $expected
                     */
                    function bothEmpty(array $ids, array $expected): bool {
                        return $ids === $expected;
                    }',
            ],
            'nonEmptyGenericArraysCanBeIdenticalWhenTheirKeysAndValuesOverlap' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<string, string|null> $before
                     * @param non-empty-array<string, string|int> $after
                     */
                    function unchanged(array $before, array $after): bool {
                        return $before === $after;
                    }',
            ],
            'literalUnionsCanBeIdenticalWhenTheyShareALiteral' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b"|1|2 $a
                     * @param "b"|3 $b
                     */
                    function f($a, $b): void {
                        if ($a === $b) {}
                    }',
            ],
            'intRangesThatDoNotIntersectDoNotHideAnIdenticalPart' => [
                'code' => '<?php
                    /**
                     * @param int<0, 5>|float $a
                     * @param int<10, 20>|float $b
                     */
                    function f($a, $b): void {
                        if ($a === $b) {}
                    }',
            ],
            'literalCanBeIdenticalToANonLiteralOfTheOtherUnion' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b"|1 $a
                     * @param "c"|non-empty-string $b
                     */
                    function f($a, $b): void {
                        if ($a === $b) {}
                    }',
            ],
            'enumCaseUnionsCanBeIdenticalWhenTheyShareACase' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                        case Clubs;
                    }

                    /**
                     * @param Suit::Hearts|Suit::Spades $a
                     * @param Suit::Spades|Suit::Clubs $b
                     */
                    function f(Suit $a, Suit $b): void {
                        if ($a === $b) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseUnionIsNarrowedByIdentity' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                        case Clubs;
                        case Diamonds;
                    }

                    /** @return Suit::Hearts|Suit::Spades|Suit::Clubs */
                    function g(): Suit {
                        return Suit::Hearts;
                    }

                    $s = g();

                    if ($s === Suit::Hearts || $s === Suit::Clubs) {
                        $t = $s;
                    } else {
                        $t = null;
                    }',
                'assertions' => [
                    '$t===' => 'enum(Suit::Clubs)|enum(Suit::Hearts)|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'literalOfAUnionOfLiteralsIsNarrowedByIdentity' => [
                'code' => '<?php
                    /** @return "a"|"b"|"c"|1|2 */
                    function g() {
                        return 1;
                    }

                    $s = g();

                    if ($s === "a" || $s === 2) {
                        $t = $s;
                    } else {
                        $t = null;
                    }',
                'assertions' => [
                    '$t===' => "'a'|2|null",
                ],
            ],
            'preventCombinatorialExpansion' => [
                'code' => '<?php
                    function gameOver(
                        int $b0,
                        int $b1,
                        int $b2,
                        int $b3,
                        int $b4,
                        int $b5,
                        int $b6,
                        int $b7,
                        int $b8
                    ): bool {
                        if (($b0 === 1 && $b1 === 1 && $b2 === 1)
                            || ($b3 === 1 && $b4 === 1 && $b5 === 1)
                            || ($b6 === 1 && $b7 === 1 && $b8 === 1)
                        ) {
                            return true;
                        }

                        return false;
                    }',
            ],
            'checkIterableType' => [
                'code' => '<?php
                    /**
                     * @param array<int> $x
                     */
                    function takesArray (array $x): void {}

                    /** @var iterable<int> */
                    $x = null;
                    assert(is_array($x));
                    takesArray($x);

                    /**
                     * @param Traversable<int> $x
                     */
                    function takesTraversable (Traversable $x): void {}

                    /** @var iterable<int> */
                    $x = null;
                    assert($x instanceof Traversable);
                    takesTraversable($x);',
            ],
            'dontReconcileArrayOffset' => [
                'code' => '<?php
                    /** @psalm-suppress TypeDoesNotContainType */
                    function foo(array $a) : void {
                        if (!is_array($a)) {
                            return;
                        }

                        if ($a[0] === 5) {}
                    }',
            ],
            'nullCoalesceTypedArrayValue' => [
                'code' => '<?php
                    /** @param string[] $arr */
                    function foo(array $arr) : string {
                        return $arr["b"] ?? "bar";
                    }',
            ],
            'nullCoalesceTypedValue' => [
                'code' => '<?php
                    function foo(?string $s) : string {
                        return $s ?? "bar";
                    }',
            ],
            'looseEqualityShouldNotConvertMixedToLiteralString' => [
                'code' => '<?php
                    /** @var mixed */
                    $int = 0;
                    $string = "0";

                    function takes_string(string $string) : void {}
                    function takes_int(int $int) : void {}

                    if ($int == $string) {
                        /** @psalm-suppress MixedArgument */
                        takes_int($int);
                    }',
            ],
            'looseEqualityShouldNotConvertMixedToString' => [
                'code' => '<?php
                    /** @var mixed */
                    $int = 0;
                    /** @var string */
                    $string = "0";

                    function takes_string(string $string) : void {}
                    function takes_int(int $int) : void {}

                    if ($int == $string) {
                        /** @psalm-suppress MixedArgument */
                        takes_int($int);
                    }',
            ],
            'looseEqualityShouldNotConvertIntToString' => [
                'code' => '<?php
                    /** @var int */
                    $int = 0;
                    /** @var string */
                    $string = "0";

                    function takes_string(string $string) : void {}
                    function takes_int(int $int) : void {}

                    if ($int == $string) {
                        takes_int($int);
                    }',
            ],
            'removeAllObjects' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        public function foo() : void {}
                    }
                    class BChild extends B {}
                    class C extends A {}
                    class D extends A {}

                    /** @param B|C|D $a */
                    function foo(A $a) : B {
                        if ($a instanceof C) {
                            $a = new B();
                        } elseif ($a instanceof D) {
                            $a = new B();
                        } elseif (!$a instanceof BChild) {
                            // do something
                        }

                        return $a;
                    }',
            ],
            'nullCoalescePossibleMixed' => [
                'code' => '<?php
                    /**
                     * @return array<never, never>|false|string
                     */
                    function foo() {
                        return filter_input(INPUT_POST, "some_var") ?? [];
                    }',
            ],
            'noCrashOnWeirdArrayKeys' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedPropertyFetch
                     * @psalm-suppress MixedArrayOffset
                     */
                    function foo(array $a, array $b) : void {
                        if (isset($a[$b[0]->id])) {}
                    }',
            ],
            'assertArrayReturnTypeNarrowed' => [
                'code' => '<?php
                    /** @return array{0:Exception, ...} */
                    function f(array $a): array {
                        if ($a[0] instanceof Exception) {
                            return $a;
                        }

                        return [new Exception("bad")];
                    }',
            ],
            'assertTypeNarrowedByAssert' => [
                'code' => '<?php
                    /** @return array{0:Exception,1:Exception, ...} */
                    function f(array $ret): array {
                        assert($ret[0] instanceof Exception);
                        assert($ret[1] instanceof Exception);
                        return $ret;
                    }',
            ],
            'assertTypeNarrowedByButOtherFetchesAreMixed' => [
                'code' => '<?php
                    /**
                     * @return array{0:Exception, ...}
                     * @psalm-suppress MixedArgument
                     */
                    function f(array $ret): array {
                        assert($ret[0] instanceof Exception);
                        echo strlen($ret[1]);
                        return $ret;
                    }',
            ],
            'assertCheckOnNonZeroArrayOffset' => [
                'code' => '<?php
                    /**
                     * @param array{string,array|null} $a
                     * @return string
                     */
                    function f(array $a) {
                        assert(is_array($a[1]));
                        return $a[0];
                    }',
            ],
            'assertOnParseUrlOutput' => [
                'code' => '<?php
                    /**
                     * @param array<"a"|"b"|"c", mixed> $arr
                     */
                    function uriToPath(array $arr) : string {
                        if (!isset($arr["a"]) || $arr["b"] !== "foo") {
                            throw new \InvalidArgumentException("bad");
                        }

                        return (string) $arr["c"];
                    }',
            ],
            'combineAfterLoopAssert' => [
                'code' => '<?php
                    /** @param array<string, string> $array */
                    function foo(array $array) : void {
                        $c = 0;

                        if ($array["a"] === "a") {
                            foreach ([rand(0, 1), rand(0, 1)] as $i) {
                                if ($array["b"] === "c") {}
                                $c++;
                            }
                        }
                    }',
            ],
            'assertOnArrayTwice' => [
                'code' => '<?php
                    /** @param array<string, string> $array */
                    function f(array $array) : void {
                        if ($array["bar"] === "a") {}
                        if ($array["bar"] === "b") {}
                    }',
            ],
            'assertOnArrayThrice' => [
                'code' => '<?php
                    /** @param array<string, string> $array */
                    function f(array $array) : void {
                        if ($array["foo"] === "ok") {
                            if ($array["bar"] === "a") {}
                            if ($array["bar"] === "b") {}
                        }
                    }',
            ],
            'assertOnBacktrace' => [
                'code' => '<?php
                    function _validProperty(array $c, array $arr) : void {
                        if (empty($arr["a"])) {}

                        if ($c && $c["a"] !== "b") {}
                    }',
            ],
            'notEmptyCheck' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedAssignment
                     */
                    function load(string $objectName, array $config = []) : void {
                        if (isset($config["className"])) {
                            $name = $objectName;
                            $objectName = $config["className"];
                        }
                        if (!empty($config)) {}
                    }',
            ],
            'unsetAfterIssetCheck' => [
                'code' => '<?php
                    function checkbox(array $options = []) : void {
                        if ($options["a"]) {}

                        unset($options["a"], $options["b"]);
                    }',
            ],
            'dontCrashWhenGettingEmptyCountAssertions' => [
                'code' => '<?php
                    function foo() : bool {
                        /** @psalm-suppress TooFewArguments */
                        return count() > 0;
                    }',
            ],
            'assertHasArrayAccessSimple' => [
                'code' => '<?php
                    /**
                     * @return mixed
                     */
                    function getBar(array $array) {
                        if (isset($array[\'foo\'][\'bar\'])) {
                            return $array[\'foo\'][\'baz\'];
                        }

                        return [];
                    }',
            ],
            'assertHasArrayAccessWithType' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, string>> $array
                     * @return array<string, string>
                     */
                    function getBar(array $array) : array {
                        if (isset($array[\'foo\'][\'bar\'])) {
                            return $array[\'foo\'];
                        }

                        return [];
                    }',
            ],
            'assertHasArrayAccessOnSimpleXMLElement' => [
                'code' => '<?php
                    function getBar(SimpleXMLElement $e, string $s) : void {
                        if (isset($e[$s])) {
                            echo (string) $e[$s];
                        }

                        if (isset($e[\'foo\'])) {
                            echo (string) $e[\'foo\'];
                        }

                        if (isset($e->bar)) {}
                    }',
            ],
            'assertHasArrayAccessOnASubclassOfSimpleXMLElement' => [
                'code' => '<?php
                    class Xml extends SimpleXMLElement {
                        public function getName(): string {
                            return "a";
                        }
                    }

                    function byName(Xml $e): string {
                        return isset($e["foo"]) ? $e->getName() : "";
                    }

                    function byPosition(Xml $e): string {
                        return isset($e[0]) ? $e->getName() : "";
                    }

                    function iterator(SimpleXMLIterator $e): string {
                        return isset($e["foo"]) ? $e->getName() : "";
                    }

                    /** @param Xml|array<string, string> $e */
                    function union($e): string {
                        if (isset($e["foo"])) {
                            return $e instanceof Xml ? $e->getName() : "array";
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'assertArrayOffsetToTraversable' => [
                'code' => '<?php
                    function render(array $data): ?Traversable {
                        if ($data["o"] instanceof Traversable) {
                            return $data["o"];
                        }

                        return null;
                    }',
            ],
            'assertOnArrayShouldNotChangeType' => [
                'code' => '<?php
                    /** @return array|string|false */
                    function foo(string $a, string $b) {
                        $options = getopt($a, [$b]);

                        if (isset($options["config"])) {
                            $options["c"] = $options["config"];
                        }

                        if (isset($options["root"])) {
                            return $options["root"];
                        }

                        return false;
                    }',
            ],
            'assertOnArrayInTernary' => [
                'code' => '<?php
                    function foo(string $a, string $b) : void {
                        $o = getopt($a, [$b]);

                        $a = isset($o["a"]) && is_string($o["a"]) ? $o["a"] : "foo";
                        $a = isset($o["a"]) && is_string($o["a"]) ? $o["a"] : "foo";
                        echo $a;
                    }',
            ],
            'nonEmptyArrayAfterIsset' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $arr
                     * @return array<string, int>
                     */
                    function foo(array $arr) : array {
                        if (isset($arr["a"])) {
                            return $arr;
                        }

                        return ["b" => 1];
                    }',
            ],
            'setArrayConstantOffset' => [
                'code' => '<?php
                    class S {
                        const A = 0;
                        const B = 1;
                        const C = 2;
                    }

                    function foo(array $arr) : void {
                        switch ($arr[S::A]) {
                            case S::B:
                            case S::C:
                            break;
                        }
                    }',
            ],
            'assertArrayWithPropertyOffset' => [
                'code' => '<?php
                    class A {
                        public int $id = 0;
                    }
                    class B {
                        public function foo() : void {}
                    }

                    /**
                     * @param array<int, B> $arr
                     */
                    function foo(A $a, array $arr): void {
                        if (!isset($arr[$a->id])) {
                            $arr[$a->id] = new B();
                        }
                        $arr[$a->id]->foo();
                    }',
            ],
            'assertAfterNotEmptyArrayCheck' => [
                'code' => '<?php
                    function foo(array $c): void {
                        if (!empty($c["d"])) {}

                        foreach (["a", "b", "c"] as $k) {
                            /** @psalm-suppress MixedAssignment */
                            foreach ($c[$k] as $d) {}
                        }
                    }',
            ],
            'assertNotEmptyTwiceOnInstancePropertyArray' => [
                'code' => '<?php
                    class A {
                        private array $c = [];

                        public function bar(string $s, string $t): void {
                            if (empty($this->c[$s]) && empty($this->c[$t])) {}
                        }
                    }',
            ],
            'assertNotEmptyTwiceOnStaticPropertyArray' => [
                'code' => '<?php
                    class A {
                        private static array $c = [];

                        public static function bar(string $s, string $t): void {
                            if (empty(self::$c[$s]) && empty(self::$c[$t])) {}
                        }
                    }',
            ],
            'assertConstantArrayOffsetTwice' => [
                'code' => '<?php
                    class A {
                        const FOO = "foo";
                        const BAR = "bar";

                        /** @psalm-suppress MixedArgument */
                        public function bar(array $args) : void {
                            if ($args[self::FOO]) {
                                echo $args[self::FOO];
                            }
                            if ($args[self::BAR]) {
                                echo $args[self::BAR];
                            }
                        }
                    }',
            ],
            'assertNotEmptyOnArray' => [
                'code' => '<?php
                    function foo(bool $c, array $arr) : void {
                        if ($c && !empty($arr["b"])) {
                            return;
                        }

                        if ($c && rand(0, 1)) {}
                    }',
            ],
            'assertIssetOnArray' => [
                'code' => '<?php
                    function foo(bool $c, array $arr) : void {
                        if ($c && $arr && isset($arr["b"]) && $arr["b"]) {
                            return;
                        }

                        if ($c && rand(0, 1)) {}
                    }',
            ],
            'assertMixedOffsetExists' => [
                'code' => '<?php
                    class A {
                        /** @var mixed */
                        private $arr;

                        /**
                         * @psalm-suppress MixedArrayAccess
                         * @psalm-suppress MixedReturnStatement
                         * @psalm-suppress MixedArrayAssignment
                         */
                        public function foo() : stdClass {
                            if (isset($this->arr[0])) {
                                return $this->arr[0];
                            }

                            $this->arr[0] = new stdClass;
                            return $this->arr[0];
                        }
                    }',
            ],
            'assertPropertiesOfElseStatement' => [
                'code' => '<?php
                    class C {
                        public string $a = "";
                        public string $b = "";
                    }

                    function testElse(C $obj) : void {
                        if ($obj->a === "foo") {
                        } elseif ($obj->b === "bar") {
                        } else if ($obj->b === "baz") {}

                        if ($obj->b === "baz") {}
                    }',
            ],
            'assertPropertiesOfElseifStatement' => [
                'code' => '<?php
                    class C {
                        public string $a = "";
                        public string $b = "";
                    }

                    function testElseif(C $obj) : void {
                        if ($obj->a === "foo") {
                        } elseif ($obj->b === "bar") {
                        } elseif ($obj->b === "baz") {}

                        if ($obj->b === "baz") {}
                    }',
            ],
            'assertArrayWithOffset' => [
                'code' => '<?php
                    /**
                     * @param mixed $decoded
                     * @return array{icons:mixed, ...}
                     */
                    function assertArrayWithOffset($decoded): array {
                        if (!is_array($decoded)
                            || !isset($decoded["icons"])
                        ) {
                            throw new RuntimeException("Bad");
                        }

                        return $decoded;
                    }',
            ],
            'avoidOOM' => [
                'code' => '<?php
                    function gameOver(
                        int $b0,
                        int $b1,
                        int $b2,
                        int $b3,
                        int $b4,
                        int $b5,
                        int $b6,
                        int $b7,
                        int $b8
                    ): bool {
                        if (($b0 === 1 && $b4 === 1 && $b8 === 1)
                            || ($b0 === 1 && $b1 === 1 && $b2 === 1)
                            || ($b0 === 1 && $b3 === 1 && $b6 === 1)
                            || ($b1 === 1 && $b4 === 1 && $b7 === 1)
                            || ($b2 === 1 && $b5 === 1 && $b8 === 1)
                            || ($b2 === 1 && $b4 === 1 && $b6 === 1)
                            || ($b3 === 1 && $b4 === 1 && $b5 === 1)
                            || ($b6 === 1 && $b7 === 1 && $b8 === 1)
                        ) {
                            return true;
                        }
                        return false;
                    }',
            ],
            'assertVarAfterNakedBinaryOp' => [
                'code' => '<?php
                    class A {
                        public bool $b = false;
                    }

                    function foo(A $a, A $b): void {
                        $c = !$a->b && !$b->b;
                        echo $a->b ? 1 : 0;
                    }',
            ],
            'literalStringComparisonInIf' => [
                'code' => '<?php
                    function foo(string $t, bool $b) : void {
                        if ($t !== "a") {
                            if ($t === "b" && $b) {}
                        }
                    }

                    function bar(string $t, bool $b) : void {
                        if ($t !== "a") {
                            if ($t === "b" || $b) {}
                        }
                    }',
            ],
            'literalStringComparisonInElseif' => [
                'code' => '<?php
                    function foo(string $t, bool $b) : void {
                        if ($t === "a") {
                        } elseif ($t === "b" && $b) {}
                    }

                    function bar(string $t, bool $b) : void {
                        if ($t === "a") {
                        } elseif ($t === "b" || $b) {}
                    }',
            ],
            'literalStringComparisonInElse' => [
                'code' => '<?php
                    function foo(string $t, bool $b) : void {
                        if ($t === "a") {
                        } else {
                            if ($t === "b" && $b) {}
                        }
                    }

                    function bar(string $t, bool $b) : void {
                        if ($t === "a") {
                        } else {
                            if ($t === "b" || $b) {}
                        }
                    }',
            ],
            'assertOnArrayThings' => [
                'code' => '<?php
                    /** @var array<string, array<int, string>> */
                    $a = null;

                    if (isset($a["b"]) || isset($a["c"])) {
                        $all_params = ($a["b"] ?? []) + ($a["c"] ?? []);
                    }',
            ],
            'assertOnNestedLogic' => [
                'code' => '<?php
                    function foo(?string $a) : void {
                        if (($a && rand(0, 1)) || rand(0, 1)) {
                            if ($a && strlen($a) > 5) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'arrayUnionTypeSwitching' => [
                'code' => '<?php
                    /** @param array<string, int|string> $map */
                    function foo(array $map, string $o) : void {
                        if ($mapped_type = $map[$o] ?? null) {
                            if (is_int($mapped_type)) {
                                return;
                            }
                        }

                        if (($mapped_type = $map[""] ?? null) && is_string($mapped_type)) {

                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'propertySetOnElementInConditional' => [
                'code' => '<?php
                    class DiffElem {
                        /** @var scalar */
                        public $old = false;
                        /** @var scalar */
                        public $new = false;
                    }

                    function foo(DiffElem $diff_elem) : void {
                        if ((is_string($diff_elem->old) && is_string($diff_elem->new))
                            || (is_int($diff_elem->old) && is_int($diff_elem->new))
                        ) {
                        }
                    }',
            ],
            'manyNestedAsserts' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    function foo(A $left, A $right) : void {
                        if (($left instanceof B && rand(0, 1))
                            || ($right instanceof B && rand(0, 1))
                        ) {
                            if ($left instanceof B
                                && rand(0, 1)
                                && $right instanceof B
                                && rand(0, 1)
                            ) {}
                        }
                    }',
            ],
            'manyNestedWedgeAssertions' => [
                'code' => '<?php
                    if (rand(0, 1) && rand(0, 1)) {}',
            ],
            'assertionAfterAssertionInsideBooleanNot' => [
                'code' => '<?php
                    class A {}

                    function foo(?A $a) : void {
                        if (rand(0, 1) && !($a && rand(0, 1))) {
                            if ($a !== null) {}
                        }
                    }',
            ],
            'assertionAfterAssertionInsideExpandedBooleanNot' => [
                'code' => '<?php
                    class A {}

                    function bar(?A $a) : void {
                        if (rand(0, 1) && (!$a || rand(0, 1))) {
                            if ($a !== null) {}
                        }
                    }',
            ],
            'byrefChangeNested' => [
                'code' => '<?php
                    if (!preg_match("/hello/", "hello", $matches) || $matches[0] !== "hello") {}',
            ],
            'checkBeforeUse' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function takesA(A $a) : bool {
                        return true;
                    }

                    /**
                     * @param mixed $a
                     */
                    function takesMaybeA($a) : void {
                        /**
                         * @psalm-suppress MixedArgument
                         */
                        if ($a !== null && takesA($a)) {}
                    }',
            ],
            'nestedAssertInElse' => [
                'code' => '<?php
                    function foo(string $type, bool $and) : void {
                        if ($type === "a") {
                        } elseif ($type === "b" && $and) {
                        } else {
                            if ($type === "c" && $and) {}
                        }
                    }',
            ],
            'allowEmptyScalarAndNonEmptyScalarAssertions' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function foo($value) : void {
                        if (\is_scalar($value)) {
                            if ($value) {
                                echo $value;
                            } else {
                                echo $value;
                            }
                        }
                    }',
            ],
            'ignoreRedundantAssertion' => [
                'code' => '<?php
                    function gimmeAString(?string $v): string {
                        /** @psalm-suppress TypeDoesNotContainType */
                        assert(is_string($v) || is_object($v));

                        return $v;
                    }',
            ],
            'assertOnVarStaticClassKey' => [
                'code' => '<?php
                    abstract class Obj {
                        /**
                         * @param array<class-string, array<string, int>> $arr
                         * @return array<string, int>
                         */
                        public static function getArr(array $arr) : array {
                            if (!isset($arr[static::class])) {
                                $arr[static::class] = ["hello" => 5];
                            }

                            return $arr[static::class];
                        }
                    }',
            ],
            'assertOnVarVar' => [
                'code' => '<?php
                    abstract class Obj {
                        /**
                         * @param array<class-string, array<string, int>> $arr
                         * @return array<string, int>
                         */
                        function getArr(array $arr, string $s) : array {
                            if (!isset($arr[$s])) {
                                $arr[$s] = ["hello" => 5];
                            }

                            return $arr[$s];
                        }
                    }',
            ],
            'assertOnPropertyStaticClassKey' => [
                'code' => '<?php
                    abstract class Obj {
                        /** @var array<class-string, array<string, int>> */
                        private static $arr = [];

                        /** @return array<string, int> */
                        public static function getArr() : array {
                            $arr = self::$arr;
                            if (!isset($arr[static::class])) {
                                $arr[static::class] = ["hello" => 5];
                            }

                            return $arr[static::class];
                        }
                    }',
            ],
            'assertOnStaticPropertyOffset' => [
                'code' => '<?php
                    class C {
                        /** @var array<string, string>|null */
                        private static $map = [];

                        public static function foo(string $id) : ?string {
                            if (isset(self::$map[$id])) {
                                return self::$map[$id];
                            }

                            return null;
                        }
                    }',
            ],
            'issetTwice' => [
                'code' => '<?php
                    class B {
                        public function foo() : bool {
                            return true;
                        }
                    }

                    /** @param array<int, B> $p */
                    function foo(array $p, int $id) : void {
                        if ((isset($p[$id]) && rand(0, 1))
                            || (!isset($p[$id]) && rand(0, 1))
                        ) {
                            isset($p[$id]) ? $p[$id] : new B;
                            isset($p[$id]) ? $p[$id]->foo() : "bar";
                        }
                    }',
            ],
            'reconcileEmptinessBetter' => [
                'code' => '<?php
                    /**
                     * @param string|array $valuePath
                     */
                    function combine($valuePath) : void {
                        if (!empty($valuePath) && is_array($valuePath)) {

                        } elseif (!empty($valuePath)) {
                            echo $valuePath;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'issetAssertionOnStaticProperty' => [
                'code' => '<?php
                    class C {
                        protected static array $cache = [];

                        /**
                         * @psalm-suppress MixedReturnStatement
                         * @psalm-suppress MixedArrayAccess
                         */
                        public static function get(string $k1, string $k2) : ?string {
                            if (!isset(static::$cache[$k1][$k2])) {
                                return null;
                            }

                            return static::$cache[$k1][$k2];
                        }
                    }',
            ],
            'isNotTraversable' => [
                'code' => '<?php
                    /**
                     * @psalm-param iterable<string> $collection
                     * @psalm-return array<string>
                     */
                    function order(iterable $collection): array {
                        if ($collection instanceof \Traversable) {
                            $collection = iterator_to_array($collection, false);
                        }

                        return $collection;
                    }',
            ],
            'memoizeChainedImmutableCallsInside' => [
                'code' => '<?php
                    class Assessment {
                        private ?string $root = null;

                        /** @psalm-mutation-free */
                        public function getRoot(): ?string {
                            return $this->root;
                        }
                    }

                    class Project {
                        private ?Assessment $assessment = null;

                        /** @psalm-mutation-free */
                        public function getAssessment(): ?Assessment {
                            return $this->assessment;
                        }
                    }

                    function f(Project $project): int {
                        if (($project->getAssessment() !== null)
                            && ($project->getAssessment()->getRoot() !== null)
                        ) {
                            return strlen($project->getAssessment()->getRoot());
                        }

                        throw new RuntimeException();
                    }',
            ],
            'memoizeChainedImmutableCallsOutside' => [
                'code' => '<?php
                    class Assessment {
                        private ?string $root = null;

                        /** @psalm-mutation-free */
                        public function getRoot(): ?string {
                            return $this->root;
                        }
                    }

                    class Project {
                        private ?Assessment $assessment = null;

                        /** @psalm-mutation-free */
                        public function getAssessment(): ?Assessment {
                            return $this->assessment;
                        }
                    }

                    function f(Project $project): int {
                        if (($project->getAssessment() === null)
                            || ($project->getAssessment()->getRoot() === null)
                        ) {
                            throw new RuntimeException();
                        }

                        return strlen($project->getAssessment()->getRoot());
                    }',
            ],
            'propertyChainedOutside' => [
                'code' => '<?php
                    class Assessment {
                        public ?string $root = null;
                    }

                    class Project {
                        public ?Assessment $assessment = null;
                    }

                    function f(Project $project): int {
                        if (($project->assessment === null)
                            || ($project->assessment->root === null)
                        ) {
                            throw new RuntimeException();
                        }

                        return strlen($project->assessment->root);
                    }',
            ],
            'castIsType' => [
                'code' => '<?php
                    /**
                     * @param string|int $s
                     */
                    function foo($s, int $f = 1) : void {
                        if ($f === 1
                            && (string) $s === $s
                            && \strpos($s, "foo") !== false
                        ) {}
                    }',
            ],
            'assertNotFalseOnSameNamedVar' => [
                'code' => '<?php
                    function foo(): int {
                        $a = rand(0, 1) ? 3 : false;

                        if ($a !== false && rand(0, 1)) {
                            $a = rand(0, 1) ? 3 : false;
                            if ($a !== false) {
                                return $a;
                            }
                        }

                        return 0;
                    }',
            ],
            'nonEmptyStringFromConcat' => [
                'code' => '<?php
                    /**
                     * @psalm-param non-empty-string $name
                     */
                    function sayHello(string $name) : void {
                        echo "Hello " . $name;
                    }

                    function takeInput() : void {
                        if (isset($_GET["name"]) && is_string($_GET["name"])) {
                            $name = trim($_GET["name"]);
                            sayHello("a" . $name);
                        }
                    }',
            ],
            'noCrashOnCountUndefined' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedGlobalVariable
                     * @psalm-suppress MixedArgument
                     */
                    if(!(count($colonnes) == 37 || count($colonnes) == 40)) {}',
            ],
            'reconcilePropertyInTrait' => [
                'code' => '<?php
                    class A {}

                    trait T {
                        private static ?A $one = null;

                        private static function maybeSetOne(): A {
                            if (null === self::$one) {
                                self::$one = new A();
                            }

                            return self::$one;
                        }
                    }

                    class Implementer {
                        use T;
                    }',
            ],
            'smallConditional' => [
                'code' => '<?php
                    class A {
                        public array $parts = [];
                    }

                    class FuncCall {
                        /** @var ?A */
                        public $name;
                        /** @var array<string> */
                        public $args = [];
                    }

                    function barr(FuncCall $function) : void {
                        if (!$function->name instanceof A) {
                            return;
                        }

                        if ($function->name->parts === ["function_exists"]
                            && isset($function->args[0])
                        ) {
                            // do something
                        } elseif ($function->name->parts === ["class_exists"]
                            && isset($function->args[0])
                        ) {
                            // do something else
                        }
                    }',
            ],
            'largeConditional' => [
                'code' => '<?php
                    /**
                     * @param  string $return_block
                     *
                     * @return array<string>
                     */
                    function splitDocLine($return_block)
                    {
                        $brackets = \'\';

                        $type = \'\';

                        $expects_callable_return = false;

                        $return_block = str_replace("\t", \' \', $return_block);

                        $quote_char = null;
                        $escaped = false;

                        for ($i = 0, $l = strlen($return_block); $i < $l; ++$i) {
                            $char = $return_block[$i];
                            $next_char = $i < $l - 1 ? $return_block[$i + 1] : null;
                            $last_char = $i > 0 ? $return_block[$i - 1] : null;

                            if ($quote_char) {
                                if ($char === $quote_char && $i > 1 && !$escaped) {
                                    $quote_char = null;

                                    $type .= $char;

                                    continue;
                                }

                                if (rand(0, 1)) {
                                    $escaped = true;

                                    $type .= $char;

                                    continue;
                                }

                                $escaped = false;

                                $type .= $char;

                                continue;
                            }

                            if ($char === \'"\' || $char === \'\\\\\') {
                                $quote_char = $char;

                                $type .= $char;

                                continue;
                            }

                            if (rand(0, 1)) {
                                $expects_callable_return = true;

                                $type .= $char;

                                continue;
                            }

                            if ($char === \'[\' || $char === \'{\' || $char === \'(\' || $char === \'<\') {
                                $brackets .= $char;
                            } elseif ($char === \']\' || $char === \'}\' || $char === \')\' || $char === \'>\') {
                                $last_bracket = substr($brackets, -1);
                                $brackets = substr($brackets, 0, -1);

                                if (($char === \']\' && $last_bracket !== \'[\')
                                    || ($char === \'}\' && $last_bracket !== \'{\')
                                    || ($char === \')\' && $last_bracket !== \'(\')
                                    || ($char === \'>\' && $last_bracket !== \'<\')
                                ) {
                                    return [];
                                }
                            } elseif ($char === \' \') {
                                if ($brackets) {
                                    $expects_callable_return = false;
                                    $type .= \' \';
                                    continue;
                                }

                                if ($next_char === \'|\' || $next_char === \'&\') {
                                    $nexter_char = $i < $l - 2 ? $return_block[$i + 2] : null;

                                    if ($nexter_char === \' \') {
                                        ++$i;
                                        $type .= $next_char . \' \';
                                        continue;
                                    }
                                }

                                if ($last_char === \'|\' || $last_char === \'&\') {
                                    $type .= \' \';
                                    continue;
                                }

                                if ($next_char === \':\') {
                                    ++$i;
                                    $type .= \' :\';
                                    $expects_callable_return = true;
                                    continue;
                                }

                                if ($expects_callable_return) {
                                    $type .= \' \';
                                    $expects_callable_return = false;
                                    continue;
                                }

                                $remaining = trim((string) preg_replace(\'@^[ \t]*\* *@m\', \' \', substr($return_block, $i + 1)));

                                if ($remaining) {
                                    /** @var array<string> */
                                    return array_merge([rtrim($type)], preg_split(\'/\s+/\', $remaining));
                                }

                                return [$type];
                            }

                            $expects_callable_return = false;

                            $type .= $char;
                        }

                        return [$type];
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'nonEmptyStringAfterLiteralCheck' => [
                'code' => '<?php
                    /**
                     * @param non-empty-string $greeting
                     */
                    function sayHi(string $greeting): void {
                        echo $greeting;
                    }

                    /** @var string */
                    $hello = "foo";

                    if ($hello === "") {
                        throw new \Exception("an empty string is not a greeting");
                    }

                    sayHi($hello);',
            ],
            'equalsTrueInIf' => [
                'code' => '<?php
                    $a = rand(0,1) ? new DateTime() : null;

                    if (($a !== null && $a->format("Y") === "2020") == true) {
                        $a->format("d-m-Y");
                    }',
            ],
            'getClassIsStatic' => [
                'code' => '<?php
                    class A {}

                    class AChild extends A {
                        public static function compare(A $other_type) : AChild {
                            if (get_class($other_type) !== static::class) {
                                throw new \Exception();
                            }

                            return $other_type;
                        }
                    }',
            ],
            'getClassInterfaceCanBeClass' => [
                'code' => '<?php
                    interface Id {}

                    class A {
                        public function is(Id $other): bool {
                            return get_class($this) === get_class($other);
                        }
                    }',
            ],
            'nullsafePropertyAccess' => [
                'code' => '<?php
                    class IntLinkedList {
                        public function __construct(
                            public int $value,
                            public ?self $next
                        ) {}
                    }

                    function skipOne(IntLinkedList $l) : ?int {
                        return $l->next?->value;
                    }

                    function skipTwo(IntLinkedList $l) : ?int {
                        return $l->next?->next?->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMethodCall' => [
                'code' => '<?php
                    class IntLinkedList {
                        public function __construct(
                            public int $value,
                            private ?self $next
                        ) {}

                        public function getNext() : ?self {
                            return $this->next;
                        }
                    }

                    function skipOne(IntLinkedList $l) : ?int {
                        return $l->getNext()?->value;
                    }

                    function skipTwo(IntLinkedList $l) : ?int {
                        return $l->getNext()?->getNext()?->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'exhaustedInstanceofChecksOfFinalClassesLeaveNoValue' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    function f(A|B $o): int {
                        if ($o instanceof A) {
                            return 1;
                        }
                        if ($o instanceof B) {
                            return 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.0',
            ],
            'exhaustedInstanceofChecksOfOpenClassesAndInterfacesLeaveNoValue' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    interface I {}

                    function f(A|B $o): int {
                        if ($o instanceof A) {
                            return 1;
                        }
                        if ($o instanceof B) {
                            return 2;
                        }
                    }

                    function g(I $o): int {
                        if ($o instanceof I) {
                            return 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.0',
            ],
            'equalityAssertionOfANegatedCallHoldsWhereTheNegationIsFalse' => [
                'code' => '<?php
                    /** @psalm-assert-if-true =int $x */
                    function isFive(mixed $x): bool {
                        return $x === 5;
                    }

                    function returnIfNot(int|string $x): void {
                        if (!isFive($x)) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }

                    function elseOfNot(int|string $x): void {
                        if (!isFive($x)) {
                            /** @psalm-check-type-exact $x = int|string */;
                        } else {
                            /** @psalm-check-type-exact $x = int */;
                        }
                    }

                    function returnIfNotOr(int|string $x, bool $b): void {
                        if (!isFive($x) || $b) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }

                    function returnIfNotAnd(int|string $x, bool $b): void {
                        if (!(isFive($x) && $b)) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }

                    function ternaryOfNot(int|string $x): void {
                        $y = !isFive($x) ? 0 : $x;
                        /** @psalm-check-type-exact $y = int */;
                    }

                    function whileNot(int|string $x): void {
                        while (!isFive($x)) {
                            $x = rand(0, 1) ? 1 : "a";
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }

                    function returnIfFalse(int|string $x): void {
                        if (isFive($x) === false) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }

                    function returnIfFalseOnTheLeft(int|string $x): void {
                        if (false === isFive($x)) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }

                    function returnIfNotTrue(int|string $x, bool $b): void {
                        if (isFive($x) !== true || $b) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }

                    function returnIfLooselyFalse(int|string $x): void {
                        if (isFive($x) == false) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }

                    function matchTrue(int|string $x): int {
                        return match (true) {
                            !isFive($x) => 0,
                            default => $x,
                        };
                    }

                    function switchTrue(int|string $x): void {
                        switch (true) {
                            case !isFive($x):
                                return;
                            default:
                                /** @psalm-check-type-exact $x = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'equalityAssertionOfANegatedCallInAnElseIfOnlyHoldsAfterIt' => [
                'code' => '<?php
                    /** @psalm-assert-if-true =int $x */
                    function isFive(mixed $x): bool {
                        return $x === 5;
                    }

                    function f(int|string $x, bool $b): void {
                        if ($b) {
                        } elseif (!isFive($x)) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int|string */;
                    }

                    function g(int|string $x, bool $b): void {
                        if ($b) {
                            return;
                        } elseif (!isFive($x)) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedReflectionClassChecksKeepTheirTypes' => [
                'code' => '<?php
                    interface I {}
                    class P {}

                    /** @param ReflectionClass<object> $r */
                    function implementsI(ReflectionClass $r): void {
                        if (!$r->implementsInterface(I::class)) {
                            /** @psalm-check-type-exact $r = ReflectionClass<object> */;
                            throw new Exception();
                        }
                        /** @psalm-check-type-exact $r = ReflectionClass<I> */;
                    }

                    /** @param ReflectionClass<I> $r */
                    function alreadyImplementsI(ReflectionClass $r): void {
                        if (!$r->implementsInterface(I::class)) {
                            /** @psalm-check-type-exact $r = ReflectionClass<I> */;
                        }
                    }

                    /** @param ReflectionClass<P> $r */
                    function alreadySubclassOfP(ReflectionClass $r): void {
                        if (!$r->isSubclassOf(P::class)) {
                            /** @psalm-check-type-exact $r = ReflectionClass<P> */;
                        }
                    }

                    /** @param ReflectionClass<P> $r */
                    function alreadyInstanceOfP(ReflectionClass $r, P $p): void {
                        if (!$r->isInstance($p)) {
                            /** @psalm-check-type-exact $p = P */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedInstanceofOfThisInATraitKeepsThisForTheOtherClasses' => [
                'code' => '<?php
                    interface HasA {
                        public function a(): int;
                    }

                    trait T {
                        public int $calls = 0;

                        public function f(): int {
                            if (!$this instanceof HasA) {
                                $this->calls++;
                                return 0;
                            }
                            return $this->a();
                        }
                    }

                    class A implements HasA {
                        use T;

                        public function a(): int {
                            return 1;
                        }
                    }

                    class B {
                        use T;
                    }',
            ],
            'negatedLateStaticIsAKeepsTheClassItself' => [
                'code' => '<?php
                    class Open {
                        public function f(Open|int $o): void {
                            if (!is_a($o, static::class)) {
                                /** @psalm-check-type-exact $o = Open|int */;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'exhaustedNullChecksLeaveNoValue' => [
                'code' => '<?php
                    function f(?int $x): int {
                        if ($x === null) {
                            return 1;
                        }
                        if ($x !== null) {
                            return 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'nonNullableValueIdenticalToNullIsNever' => [
                'code' => '<?php
                    function f(int $x): void {
                        if ($x === null) {
                            /** @psalm-check-type-exact $x = never */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainNull'],
            ],
            'objectIdenticalToANullVariableIsNotNull' => [
                'code' => '<?php
                    function f(Throwable $e): void {
                        $failure = null;

                        if ($e === $failure) {
                            throw $e;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainNull', 'TypeDoesNotContainType'],
            ],
            'nullableTemplateIdenticalToNullIsNull' => [
                'code' => '<?php
                    /**
                     * @template T of int|null
                     * @param T $x
                     */
                    function f($x): void {
                        if ($x === null) {
                            /** @psalm-check-type-exact $x = null */;
                        }
                    }',
            ],
            'nullsafePropertyComparedToNullKeepsTheReceiverAndPropertyNotNull' => [
                'code' => '<?php
                    final class RangeInfo {
                        public function __construct(public ?string $titleIdentifier) {}
                    }

                    final class Isbn {
                        public function __construct(private ?RangeInfo $rangeInfo) {}

                        public function getTitleIdentifier(): string {
                            if ($this->rangeInfo?->titleIdentifier === null) {
                                throw new Exception();
                            }

                            return $this->rangeInfo->titleIdentifier;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyNotIdenticalToNull' => [
                'code' => '<?php
                    final class Box {
                        public function __construct(public ?string $value) {}
                    }

                    function f(?Box $box): string {
                        if ($box?->value !== null) {
                            /** @psalm-check-type-exact $box = Box */
                            return $box->value;
                        }

                        /** @psalm-check-type-exact $box = Box|null */
                        return "";
                    }

                    function reversed(?Box $box): string {
                        if (null !== $box?->value) {
                            return $box->value;
                        }

                        return "";
                    }

                    function loose(?Box $box): string {
                        if ($box?->value != null) {
                            return $box->value;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyOfAnAssignedVarNotIdenticalToNull' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function get(): ?A { return rand(0, 1) ? new A() : null; }

                    function f(): bool {
                        return (($a = get())?->s !== null) && $a->ok();
                    }

                    function reversed(): bool {
                        if (null !== ($a = get())?->s) {
                            /** @psalm-check-type-exact $a = A */
                            return $a->ok();
                        }

                        return false;
                    }

                    function nested(): bool {
                        if (($a = get())?->a?->s !== null) {
                            return $a->a->ok();
                        }

                        return false;
                    }

                    function destructured(): bool {
                        return ([$x] = [get()])[0]?->s !== null && $x !== null;
                    }

                    final class L { /** @var list<A> */ public array $l = []; }

                    function getList(): ?L { return rand(0, 1) ? new L() : null; }

                    function item(): bool {
                        if (($l = getList())?->l[0]?->s !== null) {
                            return $l->l[0]->ok();
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyOfACallComparedWithNull' => [
                'code' => '<?php
                    final class Node {
                        public ?Node $next = null;
                        public ?int $value = null;
                        public function next(): ?Node { return $this->next; }
                    }

                    function get(): ?Node { return rand(0, 1) ? new Node() : null; }

                    function notIdentical(): int {
                        if (get()?->value !== null) {
                            return 1;
                        }

                        return 0;
                    }

                    function reversed(): int {
                        if (null !== get()?->value) {
                            return 1;
                        }

                        return 0;
                    }

                    function loose(): int {
                        if (get()?->next != null) {
                            return 1;
                        }

                        return 0;
                    }

                    function identical(): int {
                        if (get()?->value === null) {
                            return 0;
                        } elseif (get()?->value === null) {
                            return 1;
                        }

                        return 2;
                    }

                    function negated(): int {
                        if (!(get()?->value === null)) {
                            return 1;
                        }

                        return 0;
                    }

                    function chain(): int {
                        if (get()?->next?->next?->value !== null) {
                            return 1;
                        }

                        return 0;
                    }

                    function chainOfCalls(?Node $node): ?Node {
                        if ($node?->next()?->next()?->value !== null) {
                            /** @psalm-check-type-exact $node = Node */
                            return $node->next();
                        }

                        /** @psalm-check-type-exact $node = Node|null */
                        return null;
                    }

                    function ternary(): int {
                        return get()?->value !== null ? 1 : 0;
                    }

                    function andCondition(bool $flag): bool {
                        return $flag && get()?->value !== null && get()?->value !== null;
                    }

                    function orCondition(bool $flag): bool {
                        return $flag || get()?->value !== null || get()?->value === null;
                    }

                    function comparedWithTrue(): int {
                        if ((get()?->value !== null) === true) {
                            return 1;
                        }

                        return 0;
                    }

                    function asserted(): void {
                        assert(get()?->value !== null);
                    }

                    function loop(): void {
                        while (get()?->value !== null) {
                            echo "again";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyIdenticalToNull' => [
                'code' => '<?php
                    final class Box {
                        public function __construct(public ?string $value) {}
                    }

                    function reversed(?Box $box): string {
                        if (null === $box?->value) {
                            return "";
                        }

                        return $box->value;
                    }

                    function loose(?Box $box): string {
                        if ($box?->value == null) {
                            return "";
                        }

                        return $box->value;
                    }

                    function elseBranch(?Box $box): string {
                        if ($box?->value === null) {
                            /** @psalm-check-type-exact $box = Box|null */
                            return "";
                        } else {
                            /** @psalm-check-type-exact $box = Box */
                            return $box->value;
                        }
                    }

                    function ternary(?Box $box): string {
                        return $box?->value === null ? "" : $box->value;
                    }

                    function andCondition(?Box $box, bool $flag): string {
                        if ($flag && $box?->value !== null) {
                            return $box->value;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainComparedWithAValueNullIsNotEqualTo' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function equal(?A $a): bool { return $a?->s == "ok" && $a->ok(); }
                    function notEmptyString(?A $a): bool { return $a?->s != "" && $a->ok(); }
                    function greater(?A $a): bool { return $a?->n > 0 && $a->ok(); }
                    function reversed(?A $a): bool { return 0 < $a?->n && $a->ok(); }
                    function negated(?A $a): bool { return !($a?->n <= 0) && $a->ok(); }
                    function greaterOrEqual(?A $a): bool { return $a?->n >= 1 && $a->ok(); }
                    function negatedSmaller(?A $a): bool { return !($a?->n < 1) && $a->ok(); }
                    function smallerThanZero(?A $a): bool { return $a?->n < 0 && $a->ok(); }',
                'assertions' => [],
                'ignored_issues' => ['LooseEqualityComparison'],
                'php_version' => '8.0',
            ],
            'shortTernaryNarrowsAsAnOr' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function needsScalar(string|int $x): void {}

                    function types(string|int|null $x): void {
                        if (is_string($x) ?: is_int($x)) {
                            needsScalar($x);
                        }
                    }

                    function falseElse(?A $a): bool {
                        return (($a !== null) ?: false) && $a->ok();
                    }

                    function negated(?A $a, ?A $b): bool {
                        if (!($a ?: $b)) {
                            return false;
                        }

                        return $a === null ? $b->ok() : $a->ok();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryOrComparisonIdenticalToABoolNarrowsAsItself' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function f(?A $a): bool {
                        return ($a !== null ? $a->ok : false) === true && $a->ok();
                    }

                    function negated(?A $a): bool {
                        return ($a === null ? true : $a->ok) === false && $a->ok();
                    }

                    function match_(?A $a): bool {
                        return (match (true) { $a === null => false, default => $a->ok }) === true && $a->ok();
                    }

                    function greater(?A $a): bool {
                        return ($a?->n > 5) === true && $a->ok();
                    }

                    function arm(?A $a): int {
                        return match (true) {
                            $a?->n > 5 => $a->n,
                            default => 0,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boolOfATernaryNarrowsWhatTheTernaryTested' => [
                'code' => '<?php
                    final class A { public bool $ok = true; public function run(): void {} }

                    function comparedWithNull(?A $a): void {
                        $ok = $a !== null ? $a->ok : false;
                        if ($ok) {
                            $a->run();
                        }
                    }

                    function negated(?A $a): void {
                        $missing = $a === null ? true : !$a->ok;
                        if ($missing) {
                            return;
                        }
                        $a->run();
                    }

                    function negatedTernary(?A $a): void {
                        $ok = !($a === null ? true : $a->ok);
                        if ($ok) {
                            $a->run();
                        }
                    }

                    function otherCondition(?A $a, bool $check): void {
                        $ok = $check ? $a !== null : false;
                        if ($ok) {
                            $a->run();
                        }
                    }

                    function matchTrue(?A $a): void {
                        $ok = match (true) {
                            $a === null => false,
                            default => $a->ok,
                        };
                        if ($ok) {
                            $a->run();
                        }
                    }

                    function string(string|int $s): int {
                        $long = is_string($s) ? $s !== "" : false;
                        return $long ? strlen($s) : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryBetweenTrueAndFalseNarrowsAsItsCondition' => [
                'code' => '<?php
                    final class A {
                        public ?A $next = null;

                        public function reset(): bool { $this->next = null; return true; }
                        public function run(): void {}
                    }

                    function trueFalse(?A $a): void {
                        if ($a !== null ? true : false) {
                            $a->run();
                        }
                    }

                    function falseTrue(?A $a): void {
                        $ok = $a === null ? false : true;
                        if ($ok) {
                            $a->run();
                        }
                    }

                    function matchArms(?A $a, ?A $b): void {
                        $ok = match (true) {
                            $a === null => false,
                            $b === null => false,
                            default => true,
                        };
                        if ($ok) {
                            $a->run();
                            $b->run();
                        }
                    }

                    function lastArmClearsAnotherProperty(?A $a, A $b): void {
                        if (match (true) {
                            $a === null => false,
                            $b->next === null => false,
                            default => $b->reset(),
                        }) {
                            $a->run();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchArmConditionThatClearsAPropertyKeepsWhatIsTestedAfterIt' => [
                'code' => '<?php
                    final class A { public function run(): void {} }

                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return $this->error !== null;
                        }

                        public function testedAgainInTheBody(): void {
                            if (match (true) {
                                $this->error === null => false,
                                $this->retry() => $this->error !== null,
                                default => false,
                            }) {
                                echo strlen($this->error);
                            }
                        }

                        public function testedAgainInTheCondition(bool $log): void {
                            if (match (true) {
                                $this->error === null => false,
                                $this->retry() && $this->error !== null => $log,
                                default => false,
                            }) {
                                echo strlen($this->error);
                            }
                        }

                        public function testedAgainByALaterArm(): void {
                            $failed = match (true) {
                                $this->error === null => false,
                                $this->retry() => false,
                                $this->error === null => false,
                                default => true,
                            };
                            if ($failed) {
                                echo strlen($this->error);
                            }
                        }

                        public function anotherVariable(?A $a): void {
                            if (match (true) {
                                $this->error === null => false,
                                $this->retry() => $a !== null,
                                default => false,
                            }) {
                                $a->run();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyACallInATernaryBranchDoesNotWriteIsStillNarrowed' => [
                'code' => '<?php
                    final class A { public bool $ok = true; public function run(): void {} }

                    final class Job {
                        private ?A $a = null;

                        public function set(): void { $this->a = new A(); }

                        /** @psalm-mutation-free */
                        private function ready(): bool { return $this->a !== null && $this->a->ok; }

                        public function inTheBody(): void {
                            if ($this->a !== null ? $this->ready() : false) {
                                $this->a->run();
                            }
                        }

                        public function stored(): void {
                            $ok = $this->a !== null ? $this->ready() : false;
                            if ($ok) {
                                $this->a->run();
                            }
                        }

                        public function storedOr(): void {
                            $done = $this->a === null || $this->ready();
                            if (!$done) {
                                $this->a->run();
                            }
                        }
                    }',
            ],
            'nullsafeMethodChainWithAFalsyDefault' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function f(?A $a): bool {
                        return ($a?->me()->ok() ?? false) && $a->ok();
                    }

                    function property(?A $a): bool {
                        return ($a?->me()->ok ?? false) && $a->ok();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedComparisonWithAPropertyBoundsTheVar' => [
                'code' => '<?php
                    final class R {
                        /** @var int<0, 10> */
                        public int $max = 5;

                        /** @var int<0, 10> */
                        public static int $static_max = 5;

                        /** @return int<min, 9> */
                        public function staticProperty(int $a): int {
                            return $a >= self::$static_max ? 0 : $a;
                        }

                        /** @return int<min, 10> */
                        public function f(int $a): int {
                            if ($a > $this->max) {
                                return 0;
                            }

                            return $a;
                        }

                        /**
                         * @param array{max: int<0, 10>} $options
                         * @return int<min, 10>
                         */
                        public function item(int $a, array $options): int {
                            return $options["max"] < $a ? 0 : $a;
                        }
                    }',
            ],
            'looseNullComparisonKeepsZeroString' => [
                'code' => '<?php
                    function notEqual(?string $s): void {
                        if ($s != null) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = ""|null */
                        }
                    }

                    function equal(?string $s): void {
                        if ($s == null) {
                            /** @psalm-check-type-exact $s = ""|null */
                        } else {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        }
                    }

                    function reversed(?string $s): void {
                        if (null != $s) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        }
                    }

                    function notNullable(string $s): void {
                        if ($s != null) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = "" */
                        }
                    }

                    function union(int|string|null $s): void {
                        if ($s != null) {
                            /** @psalm-check-type-exact $s = int|non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = ""|0|null */
                        }
                    }

                    function earlyExit(?string $s): string {
                        if ($s == null) {
                            return "";
                        }

                        /** @psalm-check-type-exact $s = non-empty-string */
                        return $s;
                    }

                    function assignment(?string $s): void {
                        if (($t = $s) != null) {
                            /** @psalm-check-type-exact $t = non-empty-string */
                        }
                    }

                    function negated(?string $s): void {
                        if (!($s != null)) {
                            /** @psalm-check-type-exact $s = ""|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'orderComparisonWithNullNarrowsLikeALooseComparison' => [
                'code' => '<?php
                    function greater(?string $s): void {
                        if ($s > null) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = ""|null */
                        }
                    }

                    function lessOrEqual(int|string|null $v): void {
                        if ($v <= null) {
                            /** @psalm-check-type-exact $v = ""|0|null */
                        } else {
                            /** @psalm-check-type-exact $v = int|non-empty-string */
                        }
                    }

                    function reversed(?stdClass $o): void {
                        if (null < $o) {
                            /** @psalm-check-type-exact $o = stdClass */
                        } else {
                            /** @psalm-check-type-exact $o = null */
                        }
                    }

                    function alwaysHolds(?string $s): void {
                        if ($s >= null) {
                            /** @psalm-check-type-exact $s = null|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalToNullAssertIfTrueIsNotNegated' => [
                'code' => '<?php
                    final class Token {}

                    final class Lexer {
                        public ?Token $lookahead = null;

                        /** @psalm-assert-if-true !=null $this->lookahead */
                        public function isNextToken(int $type): bool {
                            return $this->lookahead !== null && $type === 1;
                        }
                    }

                    function f(Lexer $lexer): void {
                        switch (true) {
                            case $lexer->isNextToken(1):
                                break;
                            case $lexer->isNextToken(2):
                                /** @psalm-check-type-exact $lexer->lookahead = Token */
                                break;
                        }
                    }',
            ],
            'looseNullComparisonKeepsZeroStringInLoopsAndSwitch' => [
                'code' => '<?php
                    function loop(?string $s): void {
                        while ($s != null) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                            break;
                        }
                    }

                    function switchCase(?string $s): void {
                        switch ($s) {
                            case null:
                                /** @psalm-check-type-exact $s = ""|null */
                                break;
                            default:
                                /** @psalm-check-type-exact $s = non-empty-string */
                        }
                    }',
            ],
            'looseComparisonWithNullTypedValueKeepsZeroString' => [
                'code' => '<?php
                    function f(?string $s, null $n): void {
                        if ($s != $n) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = ""|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'looseNullComparisonOfNumericString' => [
                'code' => '<?php
                    /** @param numeric-string|null $s */
                    function f(?string $s): void {
                        if ($s != null) {
                            /** @psalm-check-type-exact $s = numeric-string */
                        } else {
                            /** @psalm-check-type-exact $s = null */
                        }
                    }',
            ],
            'looseNullComparisonKeepsTemplates' => [
                'code' => '<?php
                    /**
                     * @template T of ?string
                     * @param T $t
                     * @return T
                     */
                    function notEqual($t) {
                        if ($t != null) {
                            return $t;
                        }

                        return $t;
                    }

                    /**
                     * @template T of string
                     * @param T $t
                     * @return T
                     */
                    function equal($t) {
                        if ($t == null) {
                            return $t;
                        }

                        return $t;
                    }',
            ],
            'looseNullComparisonWithZeroString' => [
                'code' => '<?php
                    /** @param "0"|null $s */
                    function f(?string $s): void {
                        if ($s != null) {
                            /** @psalm-check-type-exact $s = "0" */
                        } else {
                            /** @psalm-check-type-exact $s = null */
                        }
                    }',
            ],
            'looseNullComparisonOfMixedIsTruthiness' => [
                'code' => '<?php
                    function f(mixed $m): void {
                        if ($m != null) {
                            /** @psalm-check-type-exact $m = non-empty-mixed */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseNullComparisonOfNonStringsIsTruthiness' => [
                'code' => '<?php
                    function integer(?int $i): void {
                        if ($i != null) {
                            /** @psalm-check-type-exact $i = int */
                        } else {
                            /** @psalm-check-type-exact $i = 0|null */
                        }
                    }

                    function boolean(?bool $b): void {
                        if ($b != null) {
                            /** @psalm-check-type-exact $b = true */
                        } else {
                            /** @psalm-check-type-exact $b = false|null */
                        }
                    }

                    function arr(?array $a): void {
                        if ($a == null) {
                            /** @psalm-check-type-exact $a = array<never, never>|null */
                        } else {
                            /** @psalm-check-type-exact $a = non-empty-array<array-key, mixed> */
                        }
                    }

                    function obj(?stdClass $o): void {
                        if ($o != null) {
                            /** @psalm-check-type-exact $o = stdClass */
                        } else {
                            /** @psalm-check-type-exact $o = null */
                        }
                    }

                    /** @param non-falsy-string|null $s */
                    function nonFalsy(?string $s): void {
                        if ($s != null) {
                            /** @psalm-check-type-exact $s = non-falsy-string */
                        } else {
                            /** @psalm-check-type-exact $s = null */
                        }
                    }',
            ],
            'onlySingleErrorForEarlyExit' => [
                'code' => '<?php
                    class App {
                        public function bar(int $i) : bool {
                            return $i === 5;
                        }
                    }

                    /** @psalm-suppress MixedArgument, MissingParamType */
                    function bar(App $foo, $arr) : void {
                        /** @psalm-suppress TypeDoesNotContainNull */
                        if ($foo === null || $foo->bar($arr)) {
                            return;
                        }
                    }',
            ],
            'nonRedundantConditionAfterThing' => [
                'code' => '<?php
                    class U {
                        public function takes(self $u) : bool {
                            return true;
                        }
                    }

                    function bar(?U $a, ?U $b) : void {
                        if ($a === null
                            || ($b !== null && $a->takes($b))
                            || $b === null
                        ) {}
                    }',
            ],
            'usedAssertedVarButNotWithStrongerTypeGuarantee' => [
                'code' => '<?php
                    function broken(bool $b, ?User $u) : void {
                        if ($b || (rand(0, 1) && (!$u || takesUser($u)))) {
                            return;
                        }

                        if ($u) {}
                    }

                    class User {}

                    function takesUser(User $a) : bool {
                        return true;
                    }',
            ],
            'negateIsNull' => [
                'code' => '<?php
                    function scope(?string $str): string{
                        if (is_null($str) === false){
                            return $str;
                        }

                        return "";
                    }',
            ],
            'strictIntFloatComparison' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     * @psalm-suppress MismatchingDocblockReturnType
                     * @return ($bar is int ? list<int> : list<float>)
                     */
                    function foo($bar): string {}

                    /** @var int */
                    $baz = 1;
                    $a = foo($baz);

                    /** @var float */
                    $baz = 1.;
                    $b = foo($baz);

                    /** @var int|float */
                    $baz = 1;
                    $c = foo($baz);
                ',
                'assertions' => [
                    '$a' => 'list<int>',
                    '$b' => 'list<float>',
                    '$c' => 'list<float|int>',
                ],
            ],
            'negateTypeInGenericContext' => [
                'code' => '<?php

                 /**
                  * @template T
                  */
                 final class Valid {}
                 final class Invalid {}

                 /**
                  * @template T
                  *
                  * @param Valid<T>|Invalid $val
                  * @psalm-assert-if-true Valid<T> $val
                  */
                 function isValid($val): bool
                 {
                     return $val instanceof Valid;
                 }

                 /**
                  * @template T
                  * @param Valid<T>|Invalid $val
                  */
                 function genericContext($val): void
                 {
                     $takesValid =
                         /** @param Valid<T> $_valid */
                         function ($_valid): void {};

                     $takesInvalid =
                         /** @param Invalid $_invalid */
                         function ($_invalid): void {};

                     isValid($val) ? $takesValid($val) : $takesInvalid($val);
                 }',
            ],
            'reconcileMoreThanOneGenericObject' => [
                'code' => '<?php

                 final class Invalid {}

                 /**
                  * @template T
                  */
                 final class Valid {}

                 /**
                  * @template T
                  *
                  * @param Invalid|Valid<T> $val
                  * @psalm-assert-if-true Valid<T> $val
                  */
                 function isValid($val): bool
                 {
                     return $val instanceof Valid;
                 }

                 /**
                  * @template T
                  * @param Valid<T>|Invalid $val1
                  * @param Valid<T>|Invalid $val2
                  * @param Valid<T>|Invalid $val3
                  */
                 function inGenericContext($val1, $val2, $val3): void
                 {
                     $takesValid =
                          /** @param Valid<T> $_valid */
                          function ($_valid): void {};

                     if (isValid($val1) && isValid($val2) && isValid($val3)) {
                         $takesValid($val1);
                         $takesValid($val2);
                         $takesValid($val3);
                     }
                 }',
            ],
            'ternaryRedefineAllVars' => [
                'code' => '<?php
                    $_a = null;
                    $b = rand(0,1) ? "" : "a";
                    $b === "a" ? $_a = "Y" : $_a = "N";',
                'assertions' => [
                    '$_a===' => "'N'|'Y'",
                ],
            ],
            'assertionsWorksBothWays' => [
                'code' => '<?php
                    $a = 2;
                    $b = getPositiveInt();

                    assert($a === $b);

                    /** @return positive-int */
                    function getPositiveInt(): int{
                        return 2;
                    }',
                'assertions' => [
                    '$a===' => '2',
                    '$b===' => '2',
                ],
            ],
            'nullErasureWithSmallerAndGreater' => [
                'code' => '<?php
                    function getIntOrNull(): ?int{return null;}
                    $a = getIntOrNull();

                    if ($a < 0) {
                        echo $a + 3;
                    }

                    if ($a <= 0) {
                        /** @psalm-suppress PossiblyNullOperand */
                        echo $a + 3;
                    }

                    if ($a > 0) {
                        echo $a + 3;
                    }

                    if ($a >= 0) {
                        /** @psalm-suppress PossiblyNullOperand */
                        echo $a + 3;
                    }

                    if (0 < $a) {
                        echo $a + 3;
                    }

                    if (0 <= $a) {
                        /** @psalm-suppress PossiblyNullOperand */
                        echo $a + 3;
                    }

                    if (0 > $a) {
                        echo $a + 3;
                    }

                    if (0 >= $a) {
                        /** @psalm-suppress PossiblyNullOperand */
                        echo $a + 3;
                    }
                    ',
            ],
            'falseErasureWithSmallerAndGreater' => [
                'code' => '<?php
                    /** @return int|false */
                    function getIntOrFalse() {return false;}
                    $a = getIntOrFalse();

                    if ($a < 0) {
                        echo $a + 3;
                    }

                    if ($a <= 0) {
                        /** @psalm-suppress PossiblyFalseOperand */
                        echo $a + 3;
                    }

                    if ($a > 0) {
                        echo $a + 3;
                    }

                    if ($a >= 0) {
                        /** @psalm-suppress PossiblyFalseOperand */
                        echo $a + 3;
                    }

                    if (0 < $a) {
                        echo $a + 3;
                    }

                    if (0 <= $a) {
                        /** @psalm-suppress PossiblyFalseOperand */
                        echo $a + 3;
                    }

                    if (0 > $a) {
                        echo $a + 3;
                    }

                    if (0 >= $a) {
                        /** @psalm-suppress PossiblyFalseOperand */
                        echo $a + 3;
                    }
                    ',
            ],
            'intersectionWithAnObjectIsTruthyUnlessTheObjectMayBeFalsy' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param (T&Countable)|null $value
                     */
                    function object(mixed $value): void {
                        if (!$value) {
                            /** @psalm-check-type-exact $value = null */
                            echo "null";
                        }
                    }

                    /**
                     * @template T of SimpleXMLElement
                     * @param T&Countable $value
                     */
                    function boundedByXml($value): int {
                        if (!$value) {
                            return 0;
                        }

                        return 1;
                    }

                    /**
                     * @template T
                     * @param T&SimpleXMLElement&Countable $value
                     */
                    function intersectedWithXml($value): int {
                        if (!$value) {
                            return 0;
                        }

                        return 1;
                    }

                    /** @param Countable&SimpleXMLElement $value */
                    function countableXml($value): int {
                        if (!$value) {
                            return 0;
                        }

                        return 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'falsyObjectIntersectionWithTruthyTemplateBound' => [
                'code' => '<?php
                    /**
                     * @template T of Countable
                     * @param T&SimpleXMLElement $value
                     */
                    function xmlCount($value): int {
                        if (!$value) {
                            return 0;
                        }

                        return count($value);
                    }

                    /**
                     * @template T of object
                     * @param T&SimpleXMLIterator $value
                     */
                    function emptyIterator($value): bool {
                        return empty($value);
                    }

                    /**
                     * @template T of non-empty-mixed
                     * @param T&SimpleXMLElement $value
                     * @return true
                     */
                    function truthyXml($value): bool {
                        return (bool) $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'SimpleXMLElementNotAlwaysTruthy' => [
                'code' => '<?php
                    $lilstring = "";

                    $n = new SimpleXMLElement($lilstring);
                    $n = $n->b;

                    if (!$n instanceof SimpleXMLElement) {
                        return;
                    }

                    if (!$n) {
                        echo "false";
                    }',
            ],
            'nullIsFalsyEvenInTemplate' => [
                'code' => '<?php

                    abstract class Animal {
                        public function foo(): void {}
                    }

                    class Dog extends Animal {}
                    class Cat extends Animal {}

                    /**
                     * @template T
                     */
                    interface RepositoryInterface
                    {
                        /**
                        * @return ?T
                        */
                        public function find(int $id);
                    }

                    /**
                     * @template T
                     * @implements RepositoryInterface<T>
                     */
                    class AbstarctRepository  implements RepositoryInterface
                    {
                        public function find(int $id) {
                            return null;
                        }
                    }

                    /**
                     * @template T as Animal
                     * @extends AbstarctRepository<T>
                     */
                    class AnimalRepository extends AbstarctRepository {}

                    /**
                     * @extends AnimalRepository<Cat>
                     */
                    class CatRepository extends AnimalRepository {}

                    /**
                     * @extends AnimalRepository<Dog>
                     */
                    class DogRepository extends AnimalRepository {}

                    function doSomething(AnimalRepository $repository) : void {
                        $foo = $repository->find(1);

                        if (!$foo) {
                            return;
                        }

                        $foo->foo();
                    }',
            ],
            'variable::classAssertion' => [
                'code' => '<?php
                    abstract class A {}
                    class B extends A {}

                    function a(A $a): void {
                        if($a::class == B::class) {
                            b($a);
                        }
                    }

                    function b(B $_b): void {
                    }',
            ],
            'SimpleXMLIteratorNotAlwaysTruthy' => [
                'code' => '<?php
                    $lilstring = "";

                    $n = new SimpleXMLElement($lilstring);
                    $n = $n->b;

                    if (!$n instanceof SimpleXMLIterator) {
                        return;
                    }

                    if (!$n) {
                        echo "false";
                    }',
            ],
            '#7771: non-UTF8 binary data is passed' => [
                'code' => '<?php
                    function matches(string $value): bool {
                        if ("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" !== $value) {
                            return false;
                        }
                        return true;
                    }',
            ],
            'ctypeDigitMakesStringNumeric' => [
                'code' => '<?php
                    /** @param numeric-string $num */
                    function foo(string $num): void {}

                    /** @param mixed $m */
                    function bar(mixed $m): void
                    {
                        if (is_string($m) && ctype_digit($m)) {
                            foo($m);
                        }
                    }
                    ',
            ],
            'ctypeDigitMakesStringNumericButDoesntProveOtherwise' => [
                'code' => '<?php
                    function bar(string $m): void
                    {
                        if (is_numeric($m)) {
                            if (ctype_digit($m)) {
                                echo "I\'m an all-digit numeric-string";
                            } else {
                                echo "I\'m not an all-digit numeric-string";
                            }
                        }
                    }
                    ',
            ],
            'ctypeDigitNarrowsIntToARange' => [
                'code' => '<?php
                    $int = rand(-1000, 1000);

                    if (!ctype_digit($int)) {
                        die;
                    }
                    ',
                'assertions' => [
                    '$int' => 'int<256, 1000>|int<48, 57>',
                ],
            ],
            'ctypeDigitKeepsTheIntsOfAUnion' => [
                'code' => '<?php
                    /**
                     * @param int|string $id
                     * @return int<48, max>|numeric-string
                     */
                    function ofIntOrString($id) {
                        if (ctype_digit($id)) {
                            return $id;
                        }

                        return 256;
                    }

                    /**
                     * @param array-key $key
                     * @return int<48, max>|numeric-string
                     */
                    function ofArrayKey($key) {
                        if (ctype_digit($key)) {
                            return $key;
                        }

                        return 256;
                    }

                    /**
                     * @template T of int|string
                     * @param T $id
                     * @return T|null
                     */
                    function ofTemplate($id) {
                        if (ctype_digit($id)) {
                            return $id;
                        }

                        return null;
                    }

                    /** @return int<48, max> */
                    function ofNullableInt(?int $id): int {
                        if ($id !== null && ctype_digit($id)) {
                            return $id;
                        }

                        return 256;
                    }

                    /** @return int<300, 1000> */
                    function ofProperty(stdClass $o): int {
                        /** @var int<-1000, 1000> */
                        $o->id = 0;

                        if (ctype_digit($o->id) && !ctype_lower($o->id) && $o->id >= 300) {
                            return $o->id;
                        }

                        return 300;
                    }
                    ',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'ctypeChecksOfACharacterReadFromAStringNarrowIt' => [
                'code' => '<?php
                    /** @var string */
                    $s = "a1";
                    /** @var numeric-string */
                    $numeric = "1";
                    /** @var non-falsy-string */
                    $nonFalsy = "b";

                    $c = $s[1];
                    $digit = ctype_digit($c) ? $c : null;
                    $lower = ctype_lower($c) ? $c : null;
                    $sameNumeric = $c === $numeric ? $c : null;
                    $sameNonFalsy = $c === $nonFalsy ? $c : null;
                    $literal = $c === "a" ? $c : null;',
                'assertions' => [
                    '$digit===' => 'null|numeric-string',
                    '$lower===' => 'non-empty-lowercase-string|null',
                    '$sameNumeric===' => 'null|numeric-string',
                    '$sameNonFalsy===' => 'non-falsy-string|null',
                    '$literal===' => "'a'|null",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ctypeDigitNarrowsLiteralIntsToTheCharacterCodesAndTheDecimalDigits' => [
                'code' => '<?php
                    /** @var -5|5|48|57|58|255|256 */
                    $int = 48;

                    if (!ctype_digit($int)) {
                        die;
                    }

                    /** @var int<-200, 300> */
                    $range = 50;

                    if (!ctype_digit($range)) {
                        die;
                    }
                    ',
                'assertions' => [
                    '$int===' => '48|57|256',
                    '$range===' => 'int<256, 300>|int<48, 57>',
                ],
            ],
            'ctypeDigitOfAnIntDoesNotNarrowWhereItFails' => [
                'code' => '<?php
                    $int = rand(-1000, 1000);
                    $digit = null;

                    if (ctype_digit($int)) {
                        $digit = $int;
                    } elseif (ctype_lower($int)) {
                        $digit = $int;
                    } else {
                        $int = $int + 1;
                    }
                    ',
                'assertions' => [
                    '$int' => 'int<-999, 1001>',
                    '$digit' => 'int<256, 1000>|int<48, 57>|int<97, 122>|null',
                ],
            ],
            'ctypeLowerMakesStringLowercase' => [
                'code' => '<?php
                    /** @param non-empty-lowercase-string $num */
                    function foo(string $num): void {}

                    /** @param mixed $m */
                    function bar($m): void
                    {
                        if (is_string($m) && ctype_lower($m)) {
                            foo($m);
                        }
                    }
                    ',
            ],
            'hypotheticalElseDoesNotLeak' => [
                'code' => <<<'PHP'
                    <?php
                    $a = 1;
                    /** @psalm-suppress RedundantCondition */
                    if ($a !== null) {}
                    PHP,
                'assertions' => [
                    '$a===' => '1',
                ],
            ],
            'ifDoesNotLeak' => [
                'code' => <<<'PHP'
                    <?php
                    $a = 1;
                    /** @psalm-suppress TypeDoesNotContainNull */
                    if ($a === null) {}
                    PHP,
                'assertions' => [
                    '$a===' => '1',
                ],
            ],
            'ifElseDoesNotLeak' => [
                'code' => <<<'PHP'
                    <?php
                    $a = 1;
                    /** @psalm-suppress TypeDoesNotContainNull */
                    if ($a === null) {
                    } else {
                    }
                    PHP,
                'assertions' => [
                    '$a===' => '1',
                ],
            ],
            'ifElseInvertedDoesNotLeak' => [
                'code' => <<<'PHP'
                    <?php
                    $a = 1;
                    /** @psalm-suppress RedundantCondition */
                    if ($a !== null) {
                    } else {
                    }
                    PHP,
                'assertions' => [
                    '$a===' => '1',
                ],
            ],
            'ifNotIssetDoesNotLeakArrayAssertions' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @param array{x?: int, y?: int, z?: int} $a
                     * @param 'x'|'y'|'z' $b
                     * @return void
                     */
                    function foo( $a, $b ) {
                        if ( !isset( $a[ $b ] ) ) {
                            return;
                        }

                        echo $a[ $b ];
                    }
                    PHP,
            ],
            'ctypeLowerNarrowsIntToARange' => [
                'code' => '<?php
                    $int = rand(-1000, 1000);

                    if (!ctype_lower($int)) {
                        die;
                    }
                    ',
                'assertions' => [
                    '$int' => 'int<97, 122>',
                ],
            ],
            'short_circuited_conditional_test' => [
                'code' => '<?php
                    /** @var ?stdClass $existing */
                    $existing = null;

                    /** @var bool $foo */
                    $foo = true;

                    if ($foo) {
                    } elseif ($existing === null) {
                        throw new \RuntimeException();
                    }
                    ',
                'assertions' => [
                    '$existing' => 'null|stdClass',
                ],
            ],
            'nonStrictConditionWithoutExclusiveTruthyFalsyFuncCallNegated' => [
                'code' => '<?php
                    /**
                     * @param array|null $arg
                     * @return void
                     */
                    function foo($arg) {
                        if (!bar($arg)) {
                        }
                    }

                    /**
                     * @param mixed $arg
                     * @return float|int
                     */
                    function bar($arg) {}',
                'assertions' => [],
                'ignored_issues' => ['InvalidReturnType'],
            ],
            'mixedVarNotNarrowedAfterAndConditionWithInstanceof' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if ($u instanceof \Countable && !$u->count()) {
                        $inside = $u;
                    } else {
                        $inside = null;
                    }

                    $after = $u;',
                'assertions' => [
                    '$inside' => 'Countable|null',
                    '$after' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarNotNarrowedAfterAndConditionWithComparison' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if ($u instanceof \Countable && $u->count() > 0) {
                        echo 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenByReferenceInIfStaysUnioned' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (rand(0, 1)) {
                        preg_match("/a/", "a", $u);
                    }

                    $after = $u;',
                'assertions' => [
                    '$after' => 'array<array-key, string>|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarAssignedInAndConditionStaysUnioned' => [
                'code' => '<?php
                    function accept(array $a): bool {
                        return (bool) $a;
                    }

                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (rand(0, 1) && accept($u = [])) {
                        echo 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after' => 'array<never, never>|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarNotNarrowedAfterAndConditionInElseif' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (rand(0, 1)) {
                        echo 0;
                    } elseif ($u instanceof \Countable && $u->count() > 0) {
                        echo 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarAssignedInElseifBodyStaysUnioned' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (rand(0, 1)) {
                        echo 0;
                    } elseif ($u instanceof \Countable && rand(0, 1)) {
                        $u = 5;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after' => 'int|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtANestedOffsetAfterIssetInAndConditionStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $schema */
                    $schema = $_GET["s"];

                    if (isset($schema["primary key"]) && rand(0, 1)) {
                        $schema["primary key"][rand(0, 5)] = 1;
                    }

                    $after = $schema;
                    $checked = null;

                    if (!empty($schema["primary key"])) {
                        $checked = $schema;
                    }',
                'assertions' => [
                    '$after===' => 'mixed',
                    '$checked===' => 'mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess', 'MixedArrayAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetInIfStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (is_array($u)) {
                        $u["a"] = 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarAppendedToInIfStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (is_array($u)) {
                        $u[] = 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetInElseifStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (rand(0, 1)) {
                        echo 0;
                    } elseif (is_array($u) && rand(0, 1)) {
                        $u["a"] = 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetInElseStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (!is_array($u) || rand(0, 1)) {
                        echo 0;
                    } else {
                        $u["a"] = 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetInSwitchCaseStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    switch (true) {
                        case is_array($u) && rand(0, 1):
                            $u["a"] = 1;
                            break;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetInLastSwitchCaseStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    switch (true) {
                        case is_array($u) && rand(0, 1):
                            $u["a"] = 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetInSwitchWithDefaultStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    switch (true) {
                        case is_array($u) && rand(0, 1):
                            $u["a"] = 1;
                            break;
                        default:
                            echo 0;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarAssignedInASwitchCaseStaysUnioned' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    switch (true) {
                        case is_array($u) && rand(0, 1):
                            $u["a"] = 1;
                            break;
                        case rand(0, 1):
                            $u = 5;
                            break;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => '5|array{a: 1, ...<array-key, mixed>}|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'onlyTheMixedVarASwitchCaseAssignsIsUnioned' => [
                'code' => '<?php
                    /** @var mixed $assigned */
                    $assigned = $_GET["a"];
                    /** @var mixed $written */
                    $written = $_GET["b"];
                    /** @var mixed $untouched */
                    $untouched = $_GET["c"];

                    switch (rand(0, 2)) {
                        case 0:
                            $assigned = 5;
                            break;
                        case 1:
                            if (!is_array($written)) {
                                exit;
                            }
                            $written["a"] = 1;
                            break;
                    }',
                'assertions' => [
                    '$assigned===' => '5|mixed',
                    '$written===' => 'mixed',
                    '$untouched===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarNarrowedOnTheRightOfAnOrStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (!is_array($u) || rand(0, 1)) {
                        $in_if = $u;
                    }

                    $after = $u;',
                'assertions' => [
                    '$in_if===' => 'mixed',
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarNarrowedInALongOrConditionStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (!is_array($u) || rand(0, 1) || rand(0, 1) || rand(0, 1) || rand(0, 1)) {
                        $in_if = $u;
                    }

                    $after = $u;',
                'assertions' => [
                    '$in_if===' => 'mixed',
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarAssignedOnTheRightOfAnOrStaysUnioned' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (rand(0, 1) || ($u = 5)) {
                        $in_if = $u;
                    }

                    $after = $u;',
                'assertions' => [
                    '$in_if===' => '5|mixed',
                    '$after===' => '5|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetInATernaryBranchStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    is_array($u) && rand(0, 1) ? ($u["a"] = 1) : null;

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetInAMatchArmStaysMixed' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    match (true) {
                        is_array($u) && rand(0, 1) => $u["a"] = 1,
                        default => null,
                    };

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedVarWrittenAtAnOffsetInEveryCompletingMatchArmIsNarrowed' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 1;
                    match (true) {
                        is_array($a) => $a["k"] = 1,
                        $a instanceof ArrayObject => $a["k"] = 2,
                        default => throw new LogicException(),
                    };
                    $copy = $a;',
                'assertions' => [
                    '$copy===' => 'ArrayObject|array{k: 1, ...<array-key, mixed>}',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedVarAssignedInATernaryBranchStaysUnioned' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    is_array($u) ? ($u = 5) : null;

                    $after = $u;',
                'assertions' => [
                    '$after===' => '5|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedPropertyWrittenAtANestedOffsetAfterIssetInAndConditionStaysMixed' => [
                'code' => '<?php
                    final class K {
                        /** @var mixed */
                        public $p;
                    }

                    $k = new K();

                    if (isset($k->p["pk"]) && rand(0, 1)) {
                        $k->p["pk"][rand(0, 5)] = 1;
                    }

                    $after = $k->p;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedArrayAssignment', 'MixedAssignment'],
            ],
            'partlyMixedVarWrittenAtAnOffsetInIfKeepsItsOtherPart' => [
                'code' => '<?php
                    /** @var int|mixed $u */
                    $u = $_GET["u"];

                    if (is_array($u)) {
                        $u["a"] = 1;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'int|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarAssignedInABlockNestedInTheBranchStaysUnioned' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (is_array($u)) {
                        if (rand(0, 1)) {
                            $u = 5;
                        }
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => '5|array<array-key, mixed>|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarPassedByValueInTheBranchStaysMixed' => [
                'code' => '<?php
                    function takes(array $a): void {}

                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (is_array($u)) {
                        $u["a"] = count($u);

                        if (rand(0, 1)) {
                            takes($u);
                        }
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarPassedByValueToAMethodInTheBranchStaysMixed' => [
                'code' => '<?php
                    final class Service {
                        public function take(array $a): void {}
                    }

                    $service = new Service();

                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (is_array($u)) {
                        $u["a"] = 1;
                        $service->take($u);
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarPassedToACallInTheBranchStaysUnioned' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (is_array($u)) {
                        $u["a"] = 1;
                        preg_match("/a/", "a", $u);
                    }

                    $after = $u;',
                'assertions' => [
                    '$after===' => 'array<array-key, string>|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedVarWrittenAtAnOffsetThenAssignedStaysUnioned' => [
                'code' => '<?php
                    /** @var mixed $u */
                    $u = $_GET["u"];

                    if (is_array($u)) {
                        $u["a"] = 1;
                        $u = 5;
                    }

                    $after = $u;',
                'assertions' => [
                    '$after' => 'int|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'unionVarStillNarrowedAfterAndConditionWithInstanceof' => [
                'code' => '<?php
                    /** @var \Countable|string $u */
                    $u = $_GET["u"];

                    if ($u instanceof \Countable && !$u->count()) {
                        $inside = $u;
                    } else {
                        $inside = null;
                    }

                    $after = $u;',
                'assertions' => [
                    '$inside' => 'Countable|null',
                    '$after' => 'Countable|string',
                ],
            ],
            'isArrayOrNegatedIssetGuardNarrowsAfterReturn' => [
                'code' => '<?php
                    function f(string|int|array $t, array $map): string {
                        if (is_array($t) || !isset($map[(string) $t])) {
                            return "";
                        }

                        return (string) $t;
                    }

                    /** @var string|int|array $t */
                    $t = $_GET["t"];
                    /** @var array $map */
                    $map = [];
                    if (is_array($t) || !isset($map[(string) $t])) {
                        return;
                    }
                    $s = $t;',
                'assertions' => [
                    '$s' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallableInCountComparison' => [
                'code' => '<?php
                    while (count(...) > 1) {}
                    while (sizeof(...) <= 1) {}
                    if (count(...) === 1) {}
                    if (1 !== sizeof(...)) {}
                    if (2 <= count(...)) {}
                    if (3 > count(...)) {}
                    if (count(...) == 1) {}
                    if (1 != sizeof(...)) {}',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
                'php_version' => '8.1',
            ],
            'firstClassCallableInGettypeComparison' => [
                'code' => '<?php
                    if (gettype(...) === "x") {}
                    if ("x" !== gettype(...)) {}
                    if (get_debug_type(...) === "x") {}
                    if ("x" != get_debug_type(...)) {}',
                'assertions' => [],
                'ignored_issues' => [
                    'TypeDoesNotContainType',
                    'RedundantCondition',
                ],
                'php_version' => '8.1',
            ],
            'firstClassCallableInGetClassComparison' => [
                'code' => '<?php
                    class A {
                        public function f(): void {
                            if (get_class(...) === A::class) {}
                            if (A::class !== get_class(...)) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'TypeDoesNotContainType',
                    'RedundantCondition',
                ],
                'php_version' => '8.1',
            ],
            'countWithModeArgumentNarrowsToNonEmpty' => [
                'code' => '<?php
                    /** @var array<int, string> $xs */
                    $xs = [];
                    $a = null;
                    if (count($xs, COUNT_NORMAL) > 0) {
                        $a = $xs;
                    }',
                'assertions' => [
                    '$a===' => 'non-empty-array<int, string>|null',
                ],
            ],
            'classConstOnNonNameClassExprNarrows' => [
                'code' => '<?php
                    final class T {}
                    final class Holder {
                        public object $value;
                        public function __construct() {
                            $this->value = new T();
                        }
                    }
                    $holder = new Holder();
                    if ($holder->value::class === T::class) {
                        $fromProp = $holder->value;
                    } else {
                        $fromProp = new T();
                    }

                    /** @var array{value: object} $box */
                    $box = ["value" => new T()];
                    if ($box["value"]::class === T::class) {
                        $fromBox = $box["value"];
                    } else {
                        $fromBox = new T();
                    }',
                'assertions' => [
                    '$fromProp===' => 'T',
                    '$fromBox===' => 'T',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'getClassWithoutArgumentsNarrowsThis' => [
                'code' => '<?php
                    class A {
                        public function f(): void {
                            if (get_class() === B::class) {
                                $this->onlyB();
                            }
                        }
                    }
                    final class B extends A {
                        public function onlyB(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'getClassInequalityWithoutArgumentsNarrowsThis' => [
                'code' => '<?php
                    class A {
                        public function f(): void {
                            if (get_class() !== B::class) {
                                return;
                            }
                            $this->onlyB();
                        }
                    }
                    final class B extends A {
                        public function onlyB(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'privateMethodAnalysedFromTheConstructorIgnoresTheConditionsOfItsCaller' => [
                'code' => '<?php
                    declare(strict_types=1);

                    class Test {
                        private string $pattern;

                        public function __construct(string $pattern) {
                            $this->captureErrors(fn(): bool => random_int(0, 1) ? true : false);
                            $this->pattern = $pattern;
                        }

                        private function captureErrors(\\Closure $function): void {
                            if ($function() === false) {
                                throw new \\RuntimeException($this->formatPcreError(random_int(0, 1)));
                            }

                            $errorCode = preg_last_error();

                            if ($errorCode !== 0) {
                                throw new \\RuntimeException($this->formatPcreError($errorCode));
                            }
                        }

                        private function formatPcreError(int $errorCode): string {
                            if ($errorCode === 0) {
                                return "Is Zero";
                            }

                            return "Not Zero";
                        }
                    }',
            ],
            'privateMethodOfATraitFollowedFromTheConstructorKeepsTheConditionsOfItsCaller' => [
                'code' => '<?php
                    final class Y {
                        public function foo(): int {
                            return 1;
                        }
                    }

                    trait T {
                        private function init(): void {
                            $this->n = 1;
                        }
                    }

                    final class C {
                        use T;

                        public int $n;
                        public int $m;

                        public function __construct(?Y $x, ?Y $y) {
                            if ($x === null && $y === null) {
                                throw new Exception();
                            }

                            $this->init();

                            if ($x === null) {
                                $this->m = $y->foo();
                            } else {
                                $this->m = $x->foo();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateMethodFollowedFromTheConstructorKeepsTheConditionsOfItsCaller' => [
                'code' => '<?php
                    final class Y {
                        public function foo(): int {
                            return 1;
                        }
                    }

                    final class C {
                        public int $n;
                        public int $m;

                        private function init(): void {
                            $this->n = 1;
                        }

                        public function __construct(?Y $x, ?Y $y) {
                            if ($x === null && $y === null) {
                                throw new Exception();
                            }

                            $this->init();

                            if ($x === null) {
                                $this->m = $y->foo();
                            } else {
                                $this->m = $x->foo();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'finalMethodAnalysedFromTheConstructorIgnoresTheConditionsOfItsCaller' => [
                'code' => '<?php
                    declare(strict_types=1);

                    class Test {
                        private string $pattern;

                        public function __construct(string $pattern) {
                            $this->captureErrors(fn(): bool => random_int(0, 1) ? true : false);
                            $this->pattern = $pattern;
                        }

                        final public function captureErrors(\\Closure $function): void {
                            if ($function() === false) {
                                throw new \\RuntimeException($this->formatPcreError(random_int(0, 1)));
                            }

                            $errorCode = preg_last_error();

                            if ($errorCode !== 0) {
                                throw new \\RuntimeException($this->formatPcreError($errorCode));
                            }
                        }

                        final public function formatPcreError(int $errorCode): string {
                            if ($errorCode === 0) {
                                return "Is Zero";
                            }

                            return "Not Zero";
                        }
                    }',
            ],
            'andWhoseRightSideReassignsWhatTheLeftOneTestedUsesTheAssignedValue' => [
                'code' => '<?php
                    function getDefaultName(): ?string {
                        return null;
                    }

                    function test(?string $name): int {
                        if (null === $name && null !== $name = getDefaultName()) {
                            return strlen($name);
                        }

                        return 0;
                    }',
            ],
            'logicalAndWhoseRightSideReassignsWhatTheLeftOneTestedUsesTheAssignedValue' => [
                'code' => '<?php
                    function getDefaultName(): ?string {
                        return null;
                    }

                    function test(?string $name): int {
                        if (null === $name and null !== $name = getDefaultName()) {
                            return strlen($name);
                        }

                        return 0;
                    }',
            ],
            'andWhoseRightSideAssignsAnotherVariableKeepsWhatTheLeftOneTested' => [
                'code' => '<?php
                    function test(?string $s): int {
                        if ($s !== null && ($n = strlen($s)) > 5) {
                            return strlen($s) + $n;
                        }

                        return 0;
                    }',
            ],
            'negatedAndWhoseRightSideAssignsAnotherOffsetKeepsWhatTheLeftOneTestedOfAnOffset' => [
                'code' => '<?php
                    /** @param array{x?: int, y?: string} $a */
                    function test(array $a): int {
                        if (!(isset($a["y"]) && ($a["x"] = 5) > 0)) {
                            return 0;
                        }

                        return strlen($a["y"]);
                    }',
            ],
            'andWhoseRightSideAssignsAnotherOffsetKeepsWhatTheLeftOneTestedOfAnOffsetAfterTheIf' => [
                'code' => '<?php
                    /** @param array{x?: int, y?: string} $a */
                    function test(array $a): int {
                        if (isset($a["y"]) && ($a["x"] = 5) > 0) {
                        } else {
                            return 0;
                        }

                        return strlen($a["y"]);
                    }',
            ],
            'andWhoseRightSideAssignsAnotherOffsetKeepsAnOrredClauseOfTheLeftOneOnAnOffset' => [
                'code' => '<?php
                    /** @param array{x?: int, y?: string} $a */
                    function test(array $a, bool $b): int {
                        if ((isset($a["y"]) || $b) && ($a["x"] = 5) > 0) {
                            if (!$b) {
                                return strlen($a["y"]);
                            }
                        }

                        return 0;
                    }',
            ],
            'andWhoseRightSideAssignsAnotherPropertyKeepsAnOrredClauseOfTheLeftOneOnAProperty' => [
                'code' => '<?php
                    final class A {
                        public ?string $q = null;
                        public int $p = 0;
                    }

                    function test(A $o, bool $b): int {
                        if (($o->q !== null || $b) && ($o->p = 5) > 0) {
                            if (!$b) {
                                return strlen($o->q);
                            }
                        }

                        return 0;
                    }',
            ],
            'classEqualToAClassConstantIsNotTheClassOfTheConstantFetch' => [
                'code' => '<?php
                    class Bar {}

                    class Foo {
                        /** @var class-string<Bar> */
                        protected const TYPE = Bar::class;

                        public function check(object $bar): void {
                            assert($bar::class === static::TYPE);
                            /** @psalm-check-type-exact $bar = Bar */
                        }

                        public function checkSelf(object $bar): void {
                            if (self::TYPE === $bar::class) {
                                /** @psalm-check-type-exact $bar = Bar */
                            }
                        }
                    }',
            ],
            'typeNameFunctionsComparedToAClassConstant' => [
                'code' => '<?php
                    class A {
                        private const TYPE = "int";
                        private const GETTYPE = "integer";

                        public function f(mixed $x): void {
                            if (get_debug_type($x) === self::TYPE) {
                                /** @psalm-check-type-exact $x = mixed */
                                echo 1;
                            }

                            if (get_debug_type($x) !== self::TYPE) {
                                /** @psalm-check-type-exact $x = mixed */
                                echo 2;
                            }

                            if (gettype($x) === self::GETTYPE) {
                                /** @psalm-check-type-exact $x = mixed */
                                echo 3;
                            }

                            if (gettype($x) !== self::GETTYPE) {
                                /** @psalm-check-type-exact $x = mixed */
                                echo 4;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'gettypeIntegerNarrowsBothWays' => [
                'code' => '<?php
                    function f(int|string $x): void {
                        if (gettype($x) === "integer") {
                            /** @psalm-check-type-exact $x = int */
                        } else {
                            /** @psalm-check-type-exact $x = string */
                        }

                        if (gettype($x) !== "integer") {
                            /** @psalm-check-type-exact $x = string */
                        } else {
                            /** @psalm-check-type-exact $x = int */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeDoubleNarrowsBothWays' => [
                'code' => '<?php
                    function f(float|string $x): void {
                        if (gettype($x) === "double") {
                            /** @psalm-check-type-exact $x = float */
                        } else {
                            /** @psalm-check-type-exact $x = string */
                        }

                        if (gettype($x) !== "double") {
                            /** @psalm-check-type-exact $x = string */
                        } else {
                            /** @psalm-check-type-exact $x = float */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeBooleanNarrowsBothWays' => [
                'code' => '<?php
                    function f(bool|string $x): void {
                        if (gettype($x) === "boolean") {
                            /** @psalm-check-type-exact $x = bool */
                        } else {
                            /** @psalm-check-type-exact $x = string */
                        }

                        if (gettype($x) !== "boolean") {
                            /** @psalm-check-type-exact $x = string */
                        } else {
                            /** @psalm-check-type-exact $x = bool */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeNullNarrowsBothWays' => [
                'code' => '<?php
                    function f(?string $x): void {
                        if (gettype($x) === "NULL") {
                            /** @psalm-check-type-exact $x = null */
                        } else {
                            /** @psalm-check-type-exact $x = string */
                        }

                        if (gettype($x) !== "NULL") {
                            /** @psalm-check-type-exact $x = string */
                        } else {
                            /** @psalm-check-type-exact $x = null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeUnknownTypeDoesNotNarrow' => [
                'code' => '<?php
                    function f(int|string $x): void {
                        if (gettype($x) === "unknown type") {
                            /** @psalm-check-type-exact $x = int|string */
                        } else {
                            /** @psalm-check-type-exact $x = int|string */
                        }

                        if (gettype($x) !== "unknown type") {
                            /** @psalm-check-type-exact $x = int|string */
                        } else {
                            /** @psalm-check-type-exact $x = int|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeOtherNamesNarrowBothWays' => [
                'code' => '<?php
                    /** @param array<int>|int $x */
                    function arr($x): void {
                        if (gettype($x) === "array") {
                            /** @psalm-check-type-exact $x = array<array-key, int> */
                        } else {
                            /** @psalm-check-type-exact $x = int */
                        }

                        if (gettype($x) !== "array") {
                            /** @psalm-check-type-exact $x = int */
                        } else {
                            /** @psalm-check-type-exact $x = array<array-key, int> */
                        }
                    }

                    function str(int|string $x): void {
                        if (gettype($x) === "string") {
                            /** @psalm-check-type-exact $x = string */
                        } else {
                            /** @psalm-check-type-exact $x = int */
                        }

                        if (gettype($x) !== "string") {
                            /** @psalm-check-type-exact $x = int */
                        } else {
                            /** @psalm-check-type-exact $x = string */
                        }
                    }

                    function obj(stdClass|int $x): void {
                        if (gettype($x) === "object") {
                            /** @psalm-check-type-exact $x = stdClass */
                        } else {
                            /** @psalm-check-type-exact $x = int */
                        }

                        if (gettype($x) !== "object") {
                            /** @psalm-check-type-exact $x = int */
                        } else {
                            /** @psalm-check-type-exact $x = stdClass */
                        }
                    }

                    /** @param resource|int $x */
                    function res($x): void {
                        if (gettype($x) === "resource") {
                            /** @psalm-check-type-exact $x = resource */
                        } else {
                            /** @psalm-check-type-exact $x = int */
                        }

                        if (gettype($x) !== "resource") {
                            /** @psalm-check-type-exact $x = int */
                        } else {
                            /** @psalm-check-type-exact $x = resource */
                        }
                    }

                    /** @param closed-resource|int $x */
                    function closedRes($x): void {
                        if (gettype($x) === "resource (closed)") {
                            /** @psalm-check-type-exact $x = closed-resource */
                        } else {
                            /** @psalm-check-type-exact $x = int */
                        }

                        if (gettype($x) !== "resource (closed)") {
                            /** @psalm-check-type-exact $x = int */
                        } else {
                            /** @psalm-check-type-exact $x = closed-resource */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getDebugTypeIntegerIsAClassName' => [
                'code' => '<?php
                    class integer {
                        public function foo(): void {}
                    }

                    function f(int|integer $x): void {
                        if (get_debug_type($x) === "integer") {
                            $x->foo();
                        }

                        if (get_debug_type($x) === "int") {
                            /** @psalm-check-type-exact $x = int */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getDebugTypeOfAClassWhoseNameALaterPhpVersionReserves' => [
                'code' => '<?php
                    namespace A;

                    final class never {
                        public function foo(): void {}
                    }

                    function f(int|never $x): void {
                        if (get_debug_type($x) === "A\\\\never") {
                            $x->foo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeSwitchDefaultIsNarrowed' => [
                'code' => '<?php
                    function f(int|string|null $x): void {
                        switch (gettype($x)) {
                            case "integer":
                                /** @psalm-check-type-exact $x = int */
                                break;
                            case "NULL":
                                /** @psalm-check-type-exact $x = null */
                                break;
                            default:
                                /** @psalm-check-type-exact $x = string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classNotEqualToAFinalClassExcludesIt' => [
                'code' => '<?php
                    final class A {}
                    class B {}

                    /** @var A|stdClass $final */;
                    if ($final::class === A::class) {
                        $final_if = $final;
                    } else {
                        $final_else = $final;
                    }

                    /** @var A|stdClass $by_get_class */;
                    if (get_class($by_get_class) !== A::class) {
                        $get_class_if = $by_get_class;
                    }

                    /** @var B|stdClass $not_final */;
                    if ($not_final::class === B::class) {
                        $not_final_if = $not_final;
                    } else {
                        $not_final_else = $not_final;
                    }',
                'assertions' => [
                    '$final_else===' => 'stdClass',
                    '$get_class_if===' => 'stdClass',
                    '$not_final_else===' => 'B|stdClass',
                ],
            ],
            'classNotEqualToAFinalClassUsingATraitDoesNotExcludeItInTheTrait' => [
                'code' => '<?php
                    final class Other {}

                    trait T {
                        public function compare(self|Other $o): bool {
                            if (get_class($o) !== self::class && !$o instanceof Other) {
                                return false;
                            }

                            return true;
                        }

                        public function viaClosure(self|Other $o): bool {
                            $f = function () use ($o): bool {
                                if (get_class($o) !== self::class && !$o instanceof Other) {
                                    return false;
                                }

                                return true;
                            };

                            return $f();
                        }

                        public function selfOnly(): int {
                            return 1;
                        }

                        public function callSelf(self|Other $o): int {
                            if (get_class($o) !== Other::class) {
                                return $o->selfOnly();
                            }

                            return 0;
                        }
                    }

                    /** @api */
                    final class UsesTFinal {
                        use T;
                    }

                    /** @api */
                    class UsesTOpen {
                        use T;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classEqualToTheClassOfAnotherClassStillNarrows' => [
                'code' => '<?php
                    class Bar {}

                    class Foo {
                        public function check(object $bar): void {
                            assert($bar::class === static::class);
                            /** @psalm-check-type-exact $bar = Foo */
                        }

                        public function checkOther(object $bar): void {
                            assert($bar::class === Bar::class);
                            /** @psalm-check-type-exact $bar = Bar */
                        }
                    }',
            ],
            'sideEffectInTheOrConditionRunsOnceInTheElse' => [
                'code' => '<?php
                    /** @return list<string> */
                    function getData(): array {
                        return [];
                    }

                    function plain(): void {
                        $i = 0;

                        if ($i++ > 5 || !($d = getData())) {
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $i = 1 */;
                            echo count($d);
                        }
                    }

                    function chained(bool $flag): void {
                        $i = 0;

                        if ($flag) {
                            echo 0;
                        } elseif ($i++ > 5 || !($d = getData())) {
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $i = 1 */;
                            echo count($d);
                        }
                    }

                    /** @psalm-return 1 */
                    function ternary(): int {
                        $i = 0;

                        return $i++ > 5 || !($d = getData()) ? 1 : $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'elseifElseKnowsVarAssignedInOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    if (check() || !($data = getData())) {
                        $r = 1;
                    } elseif (check()) {
                        $r = $data;
                    } else {
                        $r = $data;
                    }',
                'assertions' => [
                    '$r===' => '1|non-empty-array<array-key, string>',
                ],
            ],
            'elseifWithoutElseKnowsVarAssignedInOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    $r = 1;
                    if (check() || !($data = getData())) {
                        $r = 2;
                    } elseif (check()) {
                        $r = $data;
                    }',
                'assertions' => [
                    '$r===' => '1|2|non-empty-array<array-key, string>',
                ],
            ],
            'implicitElseNarrowsAVarTheIfAssigns' => [
                'code' => '<?php
                    /** @param int|string|null $v */
                    function f($v): void {
                        if (is_int($v)) {
                            $v = (string) $v;
                        }
                        /** @psalm-check-type-exact $v = null|string */
                        echo "a";
                    }',
            ],
            'implicitElseOfALeavingIfNarrows' => [
                'code' => '<?php
                    function f(?string $s, bool $b): string {
                        if ($b) {
                            $s = null;
                        }
                        if ($s === null) {
                            return "a";
                        }
                        /** @psalm-check-type-exact $s = string */
                        return $s;
                    }',
            ],
            'implicitElseDefinesAnOffsetTheIfAssigns' => [
                'code' => '<?php
                    /** @param array{a?: int} $arr */
                    function f(array $arr): void {
                        if (!isset($arr["a"])) {
                            $arr["a"] = 0;
                        }
                        /** @psalm-check-type-exact $arr = array{a: int} */
                        echo "a";
                    }',
            ],
            'elseAfterElseifNarrowsByEveryCondition' => [
                'code' => '<?php
                    /** @param int|string|null $v */
                    function f($v): void {
                        if (is_int($v)) {
                            echo "int";
                        } elseif (is_string($v)) {
                            echo "string";
                        } else {
                            /** @psalm-check-type-exact $v = null */
                            echo "null";
                        }
                    }',
            ],
            'elseifConditionIsNarrowedByEveryEarlierCondition' => [
                'code' => '<?php
                    function twoVars(?string $a, ?string $b): int {
                        if ($a === null && $b === null) {
                            return 1;
                        } elseif ($a === null) {
                            return strlen($b);
                        } elseif ($b === null) {
                            return strlen($a);
                        } elseif (strlen($a) > strlen($b)) {
                            return 2;
                        }
                        return 3;
                    }

                    function knownBeforeTheIf(?string $a, bool $b, bool $c): int {
                        if ($a === null && $b) {
                            return 1;
                        }
                        if ($c) {
                            return 2;
                        } elseif (!$b) {
                            return 3;
                        } elseif (strlen($a) > 1) {
                            return 4;
                        }
                        return 5;
                    }',
            ],
            'earlierConditionsHoldAfterAnElseifTooComplicatedToNegate' => [
                'code' => '<?php
                    final class A {
                        public ?A $n = null;
                        public function foo(): void {}
                    }

                    function f(
                        ?A $a, ?A $b, ?A $c, ?A $d, ?A $e, ?A $f, ?A $g, ?A $h, ?A $i, ?A $j, ?A $k, ?A $l, ?A $z
                    ): void {
                        if ($z === null) {
                            echo 1;
                        } elseif (($a === $b || $c === $d || $e === $f || $g === $h)
                            && ($a === $c || $b === $d || $e === $g || $f === $h)
                            && ($a === $i || $b === $j || $c === $k || $d === $l)
                            && ($e === $i || $f === $j || $g === $k || $h === $l)
                            && ($a === $j || $b === $k || $c === $l || $d === $i)
                            && ($e === $j || $f === $k || $g === $l || $h === $i)
                            && ($a === $l || $b === $i || $c === $j || $d === $k)
                            && ($e === $l || $f === $i || $g === $j || $h === $k)
                            && $i !== null
                        ) {
                            $i->foo();
                        } elseif ($z->n === null) {
                            $z->foo();
                        } else {
                            $z->foo();
                        }
                    }',
            ],
            'implicitElseAfterLeavingElseifNarrowsByEveryCondition' => [
                'code' => '<?php
                    /** @param int|string|null $v */
                    function f($v): void {
                        if (is_int($v)) {
                            return;
                        } elseif (is_string($v)) {
                            return;
                        }
                        /** @psalm-check-type-exact $v = null */
                        echo "null";
                    }',
            ],
            'ifElseKnowsVarAssignedInOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    if (check() || !($data = getData())) {
                        $r = 1;
                    } else {
                        $r = $data;
                    }',
                'assertions' => [
                    '$r===' => '1|non-empty-array<array-key, string>',
                ],
            ],
            'ternaryElseKnowsVarAssignedInNonNegatedOrCondition' => [
                'code' => '<?php
                    function getN(): ?int { return null; }
                    function check(): bool { return true; }
                    $r = (check() || ($d = getN())) ? 1 : $d;',
                'assertions' => [
                    '$r===' => '0|1|null',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'elseKnowsVarAssignedInNegatedAndCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): void {
                        if (!($a !== null && ok($b = next_id($a)))) {
                            echo "no";
                        } else {
                            /** @psalm-check-type-exact $b = int */
                            echo $b;
                        }
                    }',
            ],
            'codeAfterAnIfThatLeavesKnowsVarAssignedInNegatedAndCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        if (!($a !== null && $a !== 3 and ok($b = next_id($a)))) {
                            return 0;
                        }
                        return $b;
                    }',
            ],
            'elseifOwnElseKnowsVarAssignedInNegatedAndCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a, bool $c): int {
                        if ($c) {
                            return 1;
                        } elseif (!($a !== null && ok($b = next_id($a)))) {
                            return 2;
                        } else {
                            return $b;
                        }
                    }',
            ],
            'ternaryElseKnowsVarAssignedInNegatedAndCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        return !($a !== null && ok($b = next_id($a))) ? 0 : $b;
                    }',
            ],
            'rightOfAnOrKnowsVarAssignedInTheNegatedAndOnItsLeft' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): bool {
                        return !($a !== null && ok($b = next_id($a))) || $b === 9;
                    }',
            ],
            'elseKnowsVarAssignedInANegatedAndInsideAnOr' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        if (!($a !== null && ok($b = next_id($a))) || $a === 9) {
                            return 0;
                        } else {
                            return $b;
                        }
                    }',
            ],
            'ifBodyKnowsVarAssignedInNegatedOrCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        if (!($a === null || !ok($b = next_id($a)))) {
                            return $b;
                        }
                        return 0;
                    }',
            ],
            'ifBodyKnowsVarAssignedInANegatedOrInsideAnAnd' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        if (!($a === null || !ok($b = next_id($a))) && $a !== 9) {
                            return $b;
                        }
                        return 0;
                    }',
            ],
            'elseKnowsVarAssignedInAnOrComparedWithABool' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function comparedWithTrue(?int $a): int {
                        if (true === ($a === null || !ok($b = next_id($a)))) {
                            return 0;
                        }
                        return $b;
                    }
                    function comparedWithFalse(?int $a): int {
                        if (($a === null || !ok($b = next_id($a))) === false) {
                            return $b;
                        }
                        return 0;
                    }
                    function differentFromTrue(?int $a): int {
                        return ($a === null || !ok($b = next_id($a))) !== true ? $b : 0;
                    }',
            ],
            'laterMatchArmKnowsVarAssignedInTheConditionOfAnEarlierOne' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function negatedAnd(?int $a): int {
                        return match (true) {
                            !($a !== null && ok($b = next_id($a))) => 0,
                            default => $b,
                        };
                    }
                    function matchFalse(?int $a): int {
                        return match (false) {
                            $a !== null && ok($b = next_id($a)) => 0,
                            default => $b,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'rightOfAndKnowsVarAssignedInNegatedOrOnItsLeft' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function negatedOr(?int $a): bool {
                        return !($a === null || !ok($b = next_id($a))) && ok($b);
                    }
                    function negatedOrInTheMiddle(?int $a, bool $c): bool {
                        return $c && !($a === null || !ok($b = next_id($a))) && $a > 3 && ok($b);
                    }',
            ],
            'varAssignedInDeeplyNestedNegatedOrsIsAnalysedInReasonableTime' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a, int $b, bool ' . implode(', bool ', array_map(
                    static fn(int $i): string => '$c' . $i,
                    range(1, 20),
                )) . '): bool {
                        return ' . implode('', array_map(
                    static fn(int $i): string => '!($c' . $i . ' || (',
                    range(1, 20),
                )) . '!($a === null || !ok($b = next_id($a)))' . str_repeat(' && ok($b)))', 20) . ' && ok($b);
                    }',
            ],
            'varAssignedInNegatedOrsNestedInCallsIsAnalysedInReasonableTime' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function same(bool $b): bool { return $b; }
                    function run(?int $a, int $b, bool ' . implode(', bool ', array_map(
                    static fn(int $i): string => '$c' . $i,
                    range(1, 20),
                )) . '): bool {
                        return ' . implode('', array_map(
                    static fn(int $i): string => '!($c' . $i . ' || same(',
                    range(1, 20),
                )) . '!($a === null || !ok($b = next_id($a)))' . str_repeat(' && ok($b)))', 20) . ' && ok($b);
                    }',
            ],
            'loopBodyKnowsVarAssignedInNegatedOrCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function whileLoop(?int $a): int {
                        $sum = 0;
                        while (!($a === null || !ok($b = next_id($a)))) {
                            $sum += $b;
                            $a = $b > 9 ? null : $b;
                        }
                        return $sum;
                    }
                    function forLoop(?int $a): int {
                        $sum = 0;
                        for (; !($a === null || !ok($b = next_id($a))); $a = $b > 9 ? null : $b) {
                            $sum += $b;
                        }
                        return $sum;
                    }',
            ],
            'loopConditionOnAVarItAssignsIsNotRedundant' => [
                'code' => '<?php
                    final class Node {
                        public int $v = 1;
                        public function next(): ?Node { return rand(0, 1) ? $this : null; }
                    }
                    /** @param list<?Node> $nodes */
                    function run(array $nodes): int {
                        $sum = 0;
                        while (!(($a = array_shift($nodes)) === null || ($b = $a->next()) === null)) {
                            $sum += $a->v + $b->v;
                        }
                        return $sum;
                    }',
            ],
            'varAssignedOnTheRightOfAnAndIsNotNullWhereTheAndIsFalse' => [
                'code' => '<?php
                    final class A { public int $v = 1; }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function rightOfOr(bool $c): bool {
                        $a = new A;
                        return ($c && ($a = find()) === null) || $a->v === 1;
                    }
                    function afterIf(bool $c): int {
                        $a = new A;
                        if ($c && ($a = find()) === null) {
                            return 0;
                        }
                        return $a->v;
                    }
                    function inElseif(bool $c, bool $d): int {
                        $a = new A;
                        if ($d) {
                            return 1;
                        } elseif ($c && !($a = find())) {
                            return 0;
                        } else {
                            return $a->v;
                        }
                    }
                    function inTernary(bool $c): int {
                        $a = new A;
                        return $c && ($a = find()) === null ? 0 : $a->v;
                    }',
            ],
            'elseifBodyKnowsVarAssignedInNegatedOrCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a, bool $c): int {
                        if ($c) {
                            return 1;
                        } elseif (!($a === null || !ok($b = next_id($a)))) {
                            return $b;
                        }
                        return 0;
                    }',
            ],
            'ternaryIfKnowsVarAssignedInNegatedOrCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        return !($a === null || !ok($b = next_id($a))) ? $b : 0;
                    }',
            ],
            'ifBodyKnowsTheNewValueOfAVarReassignedInNegatedOrCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): void {
                        $b = "old";
                        if (!($a === null || !ok($b = next_id($a)))) {
                            /** @psalm-check-type-exact $b = int */
                            echo $b;
                        }
                        /** @psalm-check-type-exact $b = int|"old" */
                        echo $b;
                    }',
            ],
            'ifBodyKnowsAVarReassignedInNegatedAndConditionMayHaveBeen' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): void {
                        $b = null;
                        if (!($a !== null && ok($b = next_id($a)))) {
                            /** @psalm-check-type-exact $b = int|null */
                            echo $b === null ? "skipped" : "too small";
                        } else {
                            /** @psalm-check-type-exact $b = int */
                            echo $b;
                        }
                    }',
            ],
            'ifBodyKnowsAVarAssignedInATernaryOfANegatedAndCondition' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function run(bool $w, bool $x, bool $y): void {
                        $tag = null;
                        if (!($w && ($x ? ($tag = get()) !== null : false) && $y)) {
                            /** @psalm-check-type-exact $tag = null|string */
                            echo $tag === null ? "skipped" : $tag;
                        }
                    }',
            ],
            'ifBodyKnowsAVarAssignedInAMatchOfANegatedAndCondition' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function run(bool $w, bool $x, bool $y): void {
                        $tag = null;
                        if (!($w && match ($x) { true => ($tag = get()) !== null, false => false } && $y)) {
                            /** @psalm-check-type-exact $tag = null|string */
                            echo $tag === null ? "skipped" : $tag;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ifBodyKnowsAVarAssignedInACoalesceOfANegatedAndCondition' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function run(bool $w, bool $y): void {
                        $tag = null;
                        if (!($w && (get() ?? ($tag = get())) !== null && $y)) {
                            /** @psalm-check-type-exact $tag = null|string */
                            echo $tag === null ? "skipped" : $tag;
                        }
                    }',
            ],
            'ifBodyKnowsAVarDefinedByTheLeftOfANegatedAndCondition' => [
                'code' => '<?php
                    function takesString(string $s): void { echo $s; }
                    function run(?string $tag, bool $y): void {
                        if (!(($has = $tag !== null) && $y)) {
                            if ($has) {
                                takesString($tag);
                            }
                        }
                    }',
            ],
            'ifBodyKnowsAVarDefinedInANegatedLowPrecedenceAndCondition' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function run(bool $y): void {
                        if (!(($tag = get()) !== null and $y)) {
                            /** @psalm-check-type-exact $tag = null|string */
                            echo $tag === null ? "none" : $tag;
                        }
                    }',
            ],
            'ifBodyKnowsAVarDefinedByReferenceInANegatedAndCondition' => [
                'code' => '<?php
                    function run(string $s, bool $y): int {
                        if (!(preg_match("/a/", $s, $matches) && $y)) {
                            return count($matches);
                        }
                        return 0;
                    }',
            ],
            'ifBodyKnowsAnItemWrittenInANegatedAndCondition' => [
                'code' => '<?php
                    function run(bool $c): int {
                        $row = [];
                        if (!(($row["id"] = rand(1, 100)) > 5 && $c)) {
                            return $row["id"];
                        }
                        return 1;
                    }',
            ],
            'ifBodyKnowsAVarAssignedInANegatedAndComparedWithTrue' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function run(bool $w, bool $x, bool $y): void {
                        $tag = null;
                        if ((!($w && ($x ? ($tag = get()) !== null : false) && $y)) === true) {
                            /** @psalm-check-type-exact $tag = null|string */
                            echo $tag === null ? "skipped" : $tag;
                        }
                    }',
            ],
            'ternaryIfKnowsAVarDefinedInANegatedAndCondition' => [
                'code' => '<?php
                    function run(string $s, bool $y): int {
                        return !(preg_match("/a/", $s, $matches) && $y) ? count($matches) : 0;
                    }',
            ],
            'elseifBodyKnowsAVarDefinedInANegatedAndCondition' => [
                'code' => '<?php
                    function run(string $s, bool $x, bool $y): int {
                        if ($x) {
                            return 1;
                        } elseif (!(preg_match("/a/", $s, $matches) && $y)) {
                            return count($matches);
                        }
                        return 0;
                    }',
            ],
            'codeAfterAnIfThatLeavesKnowsAVarAssignedInATernaryOfANegatedAndCondition' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function run(bool $w, bool $x, bool $y): void {
                        $tag = null;
                        if (!($w && ($x ? ($tag = get()) !== null : false) && $y)) {
                            return;
                        }
                        /** @psalm-check-type-exact $tag = string */
                        echo $tag;
                    }',
            ],
            'codeAfterAnIfThatLeavesKnowsAVarAssignedInATernaryOfItsConditionMayHaveBeen' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function run(bool $w, bool $x, bool $y): void {
                        $tag = null;
                        if ($w && ($x ? ($tag = get()) !== null : false) && $y) {
                            return;
                        }
                        /** @psalm-check-type-exact $tag = null|string */
                        echo $tag === null ? "skipped" : $tag;
                    }',
            ],
            'codeAfterAnAndKnowsWhatItsLeftAssigned' => [
                'code' => '<?php
                    function takesString(string $s): void { echo $s; }
                    function run(?string $tag, bool $y): void {
                        $both = ($has = $tag !== null) && $y;
                        if ($has) {
                            takesString($tag);
                        }
                        echo $both ? "both" : "not both";
                    }',
            ],
            'ifBodyKnowsAVarReassignedInNegatedAndConditionMayBeWrittenByReference' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    /**
                     * @param mixed $x
                     * @param-out string $x
                     */
                    function blank(&$x): bool { $x = ""; return true; }
                    function run(bool $c): void {
                        $b = null;
                        if (!($c && ok($b = next_id(1)) && blank($b))) {
                            if (is_string($b)) {
                                echo "blank";
                            }
                        }
                    }',
            ],
            'ifBodyKnowsACallMayWriteAVarAfterTheConditionAssignsIt' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    /**
                     * @param mixed $x
                     * @param-out int|string $x
                     */
                    function change(&$x): bool { $x = rand(0, 1) ? 1 : "z"; return true; }
                    function name(): ?string { return rand(0, 1) ? "a" : null; }
                    function run(bool $c): void {
                        $a = null;
                        if ($c || (($a = name()) !== null && change($a))) {
                            if (is_int($a)) {
                                echo "int";
                            }
                        }
                    }',
            ],
            'ifBodyKnowsNegatedAndConditionMayHaveWrittenAVarByReference' => [
                'code' => '<?php
                    /**
                     * @param mixed $x
                     * @param-out int $x
                     */
                    function init(&$x): bool { $x = 3; return true; }
                    function run(bool $c): void {
                        $b = null;
                        if (!($c && init($b))) {
                            /** @psalm-check-type-exact $b = int|null */
                            echo $b === null ? "skipped" : "written";
                        }
                    }',
            ],
            'ifBodyKnowsAVarAssignedAndComparedWithNullInAnOrIsNull' => [
                'code' => '<?php
                    function find(int $id): ?string { return $id > 5 ? "x" : null; }
                    function run(?int $a): ?int {
                        $b = null;
                        if ($a === null || ($b = find($a)) === null) {
                            return $b;
                        }
                        return 1;
                    }',
            ],
            'ifBodyKnowsAVarAssignedAndComparedWithNullInANegatedAndIsNull' => [
                'code' => '<?php
                    function find(int $id): ?string { return $id > 5 ? "x" : null; }
                    function run(?int $a): ?int {
                        $b = null;
                        if (!($a !== null && ($b = find($a)) !== null)) {
                            return $b;
                        }
                        return 1;
                    }',
            ],
            'ternaryElseKnowsPropertyAssignedInOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    final class Holder { public mixed $p = null; }
                    function run(Holder $o): void {
                        $r = (check() || !($o->p = getData())) ? 1 : $o->p;
                        /** @psalm-check-type-exact $r = 1|non-empty-array<array-key, string> */;
                    }',
            ],
            'elseifOwnElseKnowsVarAssignedInOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    function run(bool $x): void {
                        if ($x) {
                            $r = 1;
                        } elseif (check() || !($d = getData())) {
                            $r = 2;
                        } else {
                            $r = $d;
                        }
                        /** @psalm-check-type-exact $r = 1|2|non-empty-array<array-key, string> */;
                    }',
            ],
            'elseifOwnElseKnowsVarAssignedInNonNegatedOrCondition' => [
                'code' => '<?php
                    function getN(): ?int { return null; }
                    function check(): bool { return true; }
                    function run(bool $x): void {
                        $r = 0;
                        if ($x) {
                            $r = 1;
                        } elseif (check() || ($d = getN())) {
                            $r = 2;
                        } else {
                            $r = $d;
                        }
                        /** @psalm-check-type-exact $r = 0|1|2|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'elseifOwnElseKnowsPropertyAssignedInOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    final class Holder { public mixed $p = null; }
                    function run(Holder $o, bool $x): void {
                        if ($x) {
                            $r = 1;
                        } elseif (check() || !($o->p = getData())) {
                            $r = 2;
                        } else {
                            $r = $o->p;
                        }
                        /** @psalm-check-type-exact $r = 1|2|non-empty-array<array-key, string> */;
                    }',
            ],
            'ternaryElseKnowsVarAssignedInLongOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    $r = (check() || check() || !($data = getData())) ? 1 : $data;',
                'assertions' => [
                    '$r===' => '1|non-empty-array<array-key, string>',
                ],
            ],
            'ternaryElseKnowsVarAssignedInLogicalOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    $r = (check() or !($data = getData())) ? 1 : $data;',
                'assertions' => [
                    '$r===' => '1|non-empty-array<array-key, string>',
                ],
            ],
            'ternaryElseKnowsVarAssignedInOrCondition' => [
                'code' => '<?php
                    /** @return string[] */
                    function getData(): array { return []; }
                    function check(): bool { return true; }
                    $r = (check() || !($data = getData())) ? 1 : $data;',
                'assertions' => [
                    '$r===' => '1|non-empty-array<array-key, string>',
                ],
            ],
            'sideEffectOfTheRightSideOfAnOrRunsOnceInTheElse' => [
                'code' => '<?php
                    function plain(bool $flag): void {
                        $i = 0;

                        if ($flag || ($i = $i + 1) > rand()) {
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $i = 1 */;
                        }
                    }

                    /** @psalm-return 1 */
                    function ternary(bool $flag): int {
                        $i = 0;

                        return $flag || ($i = $i + 1) > rand() ? 1 : $i;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'orWhoseRightSideReassignsWhatTheLeftOneTestedInATernaryElse' => [
                'code' => '<?php
                    function viaTernary(?string $s): string {
                        return $s === null || ($s = trim($s)) === "" ? "default" : $s;
                    }

                    /** @var string $value */
                    $value = "5";
                    $result = !ctype_digit($value) || ($value = intval($value)) < 1 ? 0 : $value;',
                'assertions' => ['$result' => 'int<0, max>'],
                'ignored_issues' => [],
            ],
            'orWhoseRightSideReassignsWhatTheLeftOneTestedInAnElseBranch' => [
                'code' => '<?php
                    function early(?string $s): string {
                        if ($s === null || ($s = trim($s)) === "") {
                            return "";
                        } else {
                            return $s;
                        }
                    }

                    function falling(string $value): int {
                        if (!ctype_digit($value) || ($value = intval($value)) < 1) {
                            echo "bad";
                        } else {
                            return $value;
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'andWhoseRightSideReassignsWhatTheLeftOneTestedKeepsTheAssignedType' => [
                'code' => '<?php
                    function decode(string $body): string {
                        if (!str_ends_with($body, "}") && false === $body = base64_decode($body, true)) {
                            return "";
                        }

                        return stripslashes($body);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'orWhoseLeftSideIsTrueKeepsWhatItTestedInTheIfBranch' => [
                'code' => '<?php
                    function narrow(int|string|null $x): void {
                        if ($x === null || ($x = (rand() ? 0 : "a")) === 0) {
                            /** @psalm-check-type-exact $x = 0|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'orWhoseLeftSideIsAConjunctionAndRightSideReassignsAVariableDoesNotParadoxicallyNarrow' => [
                'code' => '<?php
                    function fetch(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    function check(?int $x, int $y): void {
                        if (($x === null && $y === 1) || ($x = fetch())) {
                            return;
                        }

                        if ($y === 1) {
                            echo "reachable";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'orWhoseRightSideHasAClosureThatAssignsTheVariableKeepsWhatTheLeftOneTested' => [
                'code' => '<?php
                    function call(callable $c): bool {
                        return $c() > 0;
                    }

                    function arrow(?int $x): int {
                        if ($x === null || call(fn() => $x = 1)) {
                            throw new Exception();
                        }

                        return $x;
                    }

                    function closure(?int $x): int {
                        if ($x === null || call(function () { $x = 1; return $x; })) {
                            throw new Exception();
                        }

                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'orWhoseRightSideReassignsWhatTheLeftOneTestedTheSameWayKeepsTruthiness' => [
                'code' => '<?php
                    class A {}

                    function getA(): ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    /** @var A|null $handler */
                    $handler = rand(0, 1) ? new A() : null;

                    if ($handler || $handler = getA()) {
                        $result = $handler;
                    } else {
                        $result = new A();
                    }',
                'assertions' => [
                    '$result' => 'A',
                ],
            ],
            'orWhoseRightSideAssignsAnotherVariableKeepsWhatTheLeftOneTested' => [
                'code' => '<?php
                    /** @var string|null $s */
                    $s = null;

                    if ($s === null || ($n = strlen($s)) > 5) {
                        throw new Exception();
                    }',
                'assertions' => [
                    '$s' => 'string',
                    '$n' => 'int<0, 5>',
                ],
            ],
            'orWhoseRightSideReassignsAnArrayTheLeftOneTestedAKeyOfKeepsTheAssignedType' => [
                'code' => '<?php
                    /** @var array{k?: int} $arr */
                    $arr = [];

                    if (!isset($arr["k"]) || count($arr = ["z" => "q"]) > 1) {
                        throw new Exception();
                    }',
                'assertions' => [
                    '$arr' => 'array{z: string}',
                ],
            ],
            'logicalOrWhoseRightSideReassignsWhatTheLeftOneTestedKeepsTheAssignedType' => [
                'code' => '<?php
                    /** @var string $value */
                    $value = "5";

                    if (!ctype_digit($value) or ($value = intval($value)) < 1) {
                        throw new Exception();
                    }',
                'assertions' => [
                    '$value' => 'int<1, max>',
                ],
            ],
            'orWhoseRightSideReassignsWhatTheLeftOneTestedKeepsTheAssignedType' => [
                'code' => '<?php
                    /** @var string $value */
                    $value = "5";

                    if (!ctype_digit($value) || ($value = intval($value)) < 1) {
                        throw new Exception();
                    }',
                'assertions' => [
                    '$value' => 'int<1, max>',
                ],
            ],
            'intRangeNotIdenticalToMaxIntLiteralExcludesIt' => [
                'code' => '<?php
                    /** @param positive-int $x */
                    function f(int $x): void {
                        if ($x !== 9223372036854775807) {
                            /** @psalm-check-type-exact $x = int<1, 9223372036854775806> */;
                        } else {
                            /** @psalm-check-type-exact $x = 9223372036854775807 */;
                        }
                    }',
                'assertions' => [],
            ],
            'intRangeNotIdenticalToMinIntLiteralExcludesIt' => [
                'code' => '<?php
                    /** @param int<min, 0> $x */
                    function f(int $x): void {
                        if ($x !== -9223372036854775807 - 1) {
                            /** @psalm-check-type-exact $x = int<-9223372036854775807, 0> */;
                        }
                    }',
                'assertions' => [],
            ],
            'intRangeBoundedBelowNotIdenticalToMaxIntLiteral' => [
                'code' => '<?php
                    /** @param int<-5, max> $x */
                    function f(int $x): void {
                        if ($x !== 9223372036854775807) {
                            /** @psalm-check-type-exact $x = int<-5, 9223372036854775806> */;
                        }
                    }',
                'assertions' => [],
            ],
            'variableAssignedByAnOperandOfFiveOredOnesIsDefinedWhereTheyAreFalse' => [
                'code' => '<?php
                    /** @return int|false */
                    function strPos2() {
                        return rand(0, 1) ? 1 : false;
                    }

                    if (rand(0, 1)
                        || false === ($ns = strPos2())
                        || rand(0, 1)
                        || rand(0, 1)
                        || rand(0, 1)
                    ) {
                        throw new Exception();
                    }',
                'assertions' => [
                    '$ns===' => 'int',
                ],
            ],
            'mixedAssignmentInTheRightSideOfAnOrInALoopIsNotReportedWhenTheElseNarrowsIt' => [
                'code' => '<?php
                    /** @param list<array<mixed>> $calls */
                    function f(array $calls): void {
                        foreach ($calls as $arguments) {
                            if (rand(0, 1) || !is_string($name = $arguments[0] ?? null)) {
                                continue;
                            }

                            echo $name;
                        }
                    }',
            ],
            'orWhoseBothSidesAssignTheSameVariableKeepsWhatTheLeftOneTested' => [
                'code' => '<?php
                    class A {}

                    function getA(): ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    $a = null;

                    if (($a = getA()) || ($a = getA())) {
                        $b = $a;
                    } else {
                        $b = new A();
                    }',
                'assertions' => [
                    '$b' => 'A',
                ],
            ],
            'andWhoseBothSidesAssignTheSameVariableKnowsOnlyTheRightValue' => [
                'code' => '<?php
                    interface A {}
                    final class C {}

                    function f1(): ?object {
                        return null;
                    }

                    function f2(): ?C {
                        return null;
                    }

                    function test(): void {
                        if (($x = f1()) instanceof A && ($x = f2())) {
                            /** @psalm-check-type-exact $x = C */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'orderComparisonWithCountOnEitherSide' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        if (0 < count($a)) {
                            /** @psalm-check-type-exact $a = non-empty-list<int> */
                        } else {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        }
                        if (1 <= count($a)) {
                            /** @psalm-check-type-exact $a = non-empty-list<int> */
                        } else {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        }
                        if (count($a) > 0) {
                            /** @psalm-check-type-exact $a = non-empty-list<int> */
                        } else {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        }
                        if (2 < count($a)) {
                            /** @psalm-check-type-exact $a = list{int, int, int, ...<int>} */
                        } else {
                            /** @psalm-check-type-exact $a = list{0?: int, 1?: int} */
                        }
                        if (3 <= sizeof($a)) {
                            /** @psalm-check-type-exact $a = list{int, int, int, ...<int>} */
                        } else {
                            /** @psalm-check-type-exact $a = list{0?: int, 1?: int} */
                        }
                        if (count($a) >= 3) {
                            /** @psalm-check-type-exact $a = list{int, int, int, ...<int>} */
                        } else {
                            /** @psalm-check-type-exact $a = list{0?: int, 1?: int} */
                        }
                        if (count($a) < 3) {
                            /** @psalm-check-type-exact $a = list{0?: int, 1?: int} */
                        } else {
                            /** @psalm-check-type-exact $a = list{int, int, int, ...<int>} */
                        }
                        if (count($a) <= 3) {
                            /** @psalm-check-type-exact $a = list{0?: int, 1?: int, 2?: int} */
                        } else {
                            /** @psalm-check-type-exact $a = list{int, int, int, int, ...<int>} */
                        }
                        if (3 > count($a)) {
                            /** @psalm-check-type-exact $a = list{0?: int, 1?: int} */
                        } else {
                            /** @psalm-check-type-exact $a = list{0: int, 1: int, 2: int, 3?: int, ...<int>} */
                        }
                        if (3 >= count($a)) {
                            /** @psalm-check-type-exact $a = list{0?: int, 1?: int, 2?: int} */
                        } else {
                            /** @psalm-check-type-exact $a = list{int, int, int, int, ...<int>} */
                        }
                        if (1 > count($a)) {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        } else {
                            /** @psalm-check-type-exact $a = list{0: int, 1?: int, 2?: int, 3?: int, ...<int>} */
                        }
                    }',
            ],
            'orderComparisonOfTheCountOfAGenericArrayOnEitherSide' => [
                'code' => '<?php
                    use function count as c;

                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        if (count($a) > 0) {
                            /** @psalm-check-type-exact $a = non-empty-array<string, int> */
                        } else {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        }
                        if (0 < count($a)) {
                            /** @psalm-check-type-exact $a = non-empty-array<string, int> */
                        } else {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        }
                        if (1 <= c($a)) {
                            /** @psalm-check-type-exact $a = non-empty-array<string, int> */
                        } else {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        }
                        if (0 >= count($a, COUNT_RECURSIVE)) {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        } else {
                            /** @psalm-check-type-exact $a = non-empty-array<string, int> */
                        }
                        if (2 < count($a, COUNT_RECURSIVE)) {
                            /** @psalm-check-type-exact $a = array<string, int> */
                        }
                        if (count($a) > 9223372036854775807) {
                            /** @psalm-check-type-exact $a = array<string, int> */
                        }
                    }',
            ],
            'countEqualToThatOfANonEmptyArrayOnEitherSide' => [
                'code' => '<?php
                    /**
                     * @param list<string> $a
                     * @param non-empty-list<int> $b
                     */
                    function f(array $a, array $b): void {
                        if (count($a) === count($b)) {
                            /** @psalm-check-type-exact $a = non-empty-list<string> */
                        } else {
                            /** @psalm-check-type-exact $a = list<string> */
                        }
                        if (count($b) === count($a)) {
                            /** @psalm-check-type-exact $a = non-empty-list<string> */
                        } else {
                            /** @psalm-check-type-exact $a = list<string> */
                        }
                    }',
            ],
            'checkOfAnUnpackedArgumentSaysNothingOfTheArrayUnpacked' => [
                'code' => '<?php
                    /**
                     * @param array{0: list<int>, 1?: 0} $c
                     * @param list{mixed} $a
                     * @param list{object} $o
                     */
                    function f(array $c, array $a, array $o): void {
                        if (count(...$c) === 2) {
                            /** @psalm-check-type-exact $c = array{0: list<int>, 1?: 0} */
                        }
                        if (count(...$c) > 1) {
                            /** @psalm-check-type-exact $c = array{0: list<int>, 1?: 0} */
                        }
                        if (gettype(...$a) === "string") {
                            /** @psalm-check-type-exact $a = list{mixed} */
                        }
                        if (get_debug_type(...$a) === "string") {
                            /** @psalm-check-type-exact $a = list{mixed} */
                        }
                        if (get_class(...$o) === Exception::class) {
                            /** @psalm-check-type-exact $o = list{object} */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classOfAnObjectOnEitherSide' => [
                'code' => '<?php
                    class A {
                        public function f(object $o): void {
                            if (get_class($o) === self::class) {
                                /** @psalm-check-type-exact $o = A */
                            }
                            if (self::class === get_class($o)) {
                                /** @psalm-check-type-exact $o = A */
                            }
                            if ($o::class === A::class) {
                                /** @psalm-check-type-exact $o = A */
                            }
                            if (A::class === $o::class) {
                                /** @psalm-check-type-exact $o = A */
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'orderComparisonWithStringLengthOnEitherSide' => [
                'code' => '<?php
                    function f(string $s): void {
                        if (0 < strlen($s)) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = "" */
                        }
                        if (1 <= mb_strlen($s)) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = string */
                        }
                        if (strlen($s) < 1) {
                            /** @psalm-check-type-exact $s = "" */
                        } else {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        }
                        if (mb_strlen($s) <= 0) {
                            /** @psalm-check-type-exact $s = string */
                        } else {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        }
                        if (1 > strlen($s)) {
                            /** @psalm-check-type-exact $s = "" */
                        } else {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        }
                        if (3 < strlen($s)) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = string */
                        }
                    }',
            ],
            'lengthOfNamedArgumentsInAnotherOrder' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(string $s, array $a): void {
                        if (mb_strlen(encoding: "UTF-8", string: $s) === 2) {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        }
                        if (count(mode: COUNT_NORMAL, value: $a) === 2) {
                            /** @psalm-check-type-exact $a = list{int, int} */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'orderComparisonWithIntLiteralOnEitherSide' => [
                'code' => '<?php
                    function f(int $x, int $y): void {
                        if ($x < 5) {
                            /** @psalm-check-type-exact $x = int<min, 4> */
                        } else {
                            /** @psalm-check-type-exact $x = int<5, max> */
                        }
                        if ($x <= 5) {
                            /** @psalm-check-type-exact $x = int<min, 5> */
                        } else {
                            /** @psalm-check-type-exact $x = int<6, max> */
                        }
                        if ($x > 5) {
                            /** @psalm-check-type-exact $x = int<6, max> */
                        } else {
                            /** @psalm-check-type-exact $x = int<min, 5> */
                        }
                        if ($x >= 5) {
                            /** @psalm-check-type-exact $x = int<5, max> */
                        } else {
                            /** @psalm-check-type-exact $x = int<min, 4> */
                        }
                        if (5 < $x) {
                            /** @psalm-check-type-exact $x = int<6, max> */
                        } else {
                            /** @psalm-check-type-exact $x = int<min, 5> */
                        }
                        if (5 <= $x) {
                            /** @psalm-check-type-exact $x = int<5, max> */
                        } else {
                            /** @psalm-check-type-exact $x = int<min, 4> */
                        }
                        if (5 > $x) {
                            /** @psalm-check-type-exact $x = int<min, 4> */
                        } else {
                            /** @psalm-check-type-exact $x = int<5, max> */
                        }
                        if (5 >= $x) {
                            /** @psalm-check-type-exact $x = int<min, 5> */
                        } else {
                            /** @psalm-check-type-exact $x = int<6, max> */
                        }
                        if (-5 < $x) {
                            /** @psalm-check-type-exact $x = int<-4, max> */
                        } else {
                            /** @psalm-check-type-exact $x = int<min, -5> */
                        }
                        $z = 7;
                        if ($y < $z) {
                            /** @psalm-check-type-exact $y = int<min, 6> */
                        } else {
                            /** @psalm-check-type-exact $y = int<7, max> */
                        }
                        if ($z <= $y) {
                            /** @psalm-check-type-exact $y = int<7, max> */
                        } else {
                            /** @psalm-check-type-exact $y = int<min, 6> */
                        }
                    }',
            ],
            'orderComparisonWithIntLiteralAndAWritingOperand' => [
                'code' => '<?php
                    function f(int $x, int $y): void {
                        if ($x++ < 5) {
                            /** @psalm-check-type-exact $x = int<min, 5> */
                        } else {
                            /** @psalm-check-type-exact $x = int<6, max> */
                        }
                        if (5 <= $x--) {
                            /** @psalm-check-type-exact $x = int<4, max> */
                        } else {
                            /** @psalm-check-type-exact $x = int<min, 3> */
                        }
                        if ($y < ($y = 10)) {
                            /** @psalm-check-type-exact $y = 10 */
                        }
                        if (($y = 3) <= $y) {
                            /** @psalm-check-type-exact $y = 3 */
                        }
                    }',
            ],
            'postStepComparedWithAnIntLiteralAssertsTheShiftedValue' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        public function drain(): void {
                            if ($this->n-- === 2) {
                                /** @psalm-check-type-exact $this->n = 1 */
                            } else {
                                /** @psalm-check-type-exact $this->n = int */
                            }
                        }
                    }

                    function up(int $x): void {
                        if ($x++ == 0) {
                            /** @psalm-check-type-exact $x = 1 */
                        }
                    }

                    function notFinished(int $x): void {
                        if ($x-- !== 0) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = -1 */
                    }

                    function float(float $f): void {
                        if ($f-- === 0.0) {
                            /** @psalm-check-type-exact $f = float */
                        }
                    }

                    function atTheLimit(int $x): void {
                        if ($x++ === 9223372036854775807) {
                            /** @psalm-check-type-exact $x = int */
                        }
                    }

                    function writtenByTheOtherOperand(int $i): void {
                        if ($i++ !== ($i = 0)) {
                            return;
                        }
                        /** @psalm-check-type-exact $i = 0 */
                    }',
            ],
            'typeChecksOfAnEmptyOrNonEmptyScalarGiveTheExactPartsOfEachKind' => [
                'code' => '<?php
                    /** @param non-empty-scalar $v */
                    function nonEmptyInt($v): void {
                        if (!is_int($v)) {
                            /** @psalm-check-type-exact $v = float|non-falsy-string|true */;
                        }
                    }

                    /** @param non-empty-scalar $v */
                    function nonEmptyString($v): void {
                        if (is_string($v)) {
                            /** @psalm-check-type-exact $v = non-falsy-string */;
                        }
                    }

                    /** @param non-empty-scalar $v */
                    function nonEmptyBool($v): void {
                        if (is_bool($v)) {
                            /** @psalm-check-type-exact $v = true */;
                        }
                    }

                    /** @param non-empty-scalar $v */
                    function nonEmptyFloat($v): void {
                        if (is_float($v)) {
                            /** @psalm-check-type-exact $v = float */;
                        }
                    }

                    /** @param non-empty-scalar $v */
                    function nonEmptyNumeric($v): void {
                        if (is_numeric($v)) {
                            if (is_string($v)) {
                                /** @psalm-check-type-exact $v = non-falsy-string&numeric-string */;
                            }

                            if (is_float($v)) {
                                /** @psalm-check-type-exact $v = float */;
                            }
                        } else {
                            /** @psalm-check-type-exact $v = non-falsy-string|true */;
                        }
                    }

                    /** @param empty-scalar $v */
                    function emptyInt($v): void {
                        if (is_int($v)) {
                            /** @psalm-check-type-exact $v = 0 */;
                        } else {
                            /** @psalm-check-type-exact $v = \'\'|\'0\'|false|0.0 */;
                        }
                    }

                    /** @param empty-scalar $v */
                    function emptyString($v): void {
                        if (is_string($v)) {
                            /** @psalm-check-type-exact $v = \'\'|\'0\' */;
                        } else {
                            /** @psalm-check-type-exact $v = 0|false|0.0 */;
                        }
                    }

                    /** @param empty-scalar $v */
                    function emptyBool($v): void {
                        if (is_bool($v)) {
                            /** @psalm-check-type-exact $v = false */;
                        } else {
                            /** @psalm-check-type-exact $v = \'\'|\'0\'|0|0.0 */;
                        }
                    }

                    /** @param empty-scalar $v */
                    function emptyFloat($v): void {
                        if (is_float($v)) {
                            /** @psalm-check-type-exact $v = 0.0 */;
                        } else {
                            /** @psalm-check-type-exact $v = \'\'|\'0\'|0|false */;
                        }
                    }

                    /** @param empty-scalar $v */
                    function emptyNumeric($v): void {
                        if (is_numeric($v)) {
                            /** @psalm-check-type-exact $v = \'0\'|0|0.0 */;
                        } else {
                            /** @psalm-check-type-exact $v = \'\'|false */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'typeChecksOfAnEmptyOrNonEmptyScalarKeepItsEmptiness' => [
                'code' => '<?php
                    /** @param int<1, max>|int<min, -1> $i */
                    function takesNonZero(int $i): void {}
                    function takesTrue(true $b): void {}
                    /** @param non-falsy-string $s */
                    function takesNonFalsy(string $s): void {}
                    /** @param float|non-falsy-string|true $x */
                    function takesNonEmptyNonInt($x): void {}
                    /** @param 0 $i */
                    function takesZero(int $i): void {}
                    function takesFalse(false $b): void {}
                    /** @param \'\'|\'0\' $s */
                    function takesEmptyString(string $s): void {}

                    /** @param non-empty-scalar $n */
                    function nonEmpty($n): void {
                        if (is_int($n)) {
                            takesNonZero($n);
                        }
                        if (is_bool($n)) {
                            takesTrue($n);
                        }
                        if (is_string($n)) {
                            takesNonFalsy($n);
                        }
                        if (!is_int($n)) {
                            takesNonEmptyNonInt($n);
                        }
                    }

                    /** @param empty-scalar $e */
                    function emptyScalar($e): void {
                        if (is_int($e)) {
                            takesZero($e);
                        }
                        if (is_bool($e)) {
                            takesFalse($e);
                        }
                        if (is_string($e)) {
                            takesEmptyString($e);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'looseEqualityWithAStringKeepsTheOtherScalars' => [
                'code' => '<?php
                    /** @param numeric $n */
                    function f($n, string $s): void {
                        if ($n == $s) {
                            /** @psalm-check-type-exact $n = numeric */;
                        }
                    }

                    function g(int|float|bool|null $x, string $s): void {
                        if ($x == $s) {
                            /** @psalm-check-type-exact $x = bool|float|int|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityOfAnIntWithANonNumericStringIsPossibleBeforePhp8' => [
                'code' => '<?php
                    function f(int $i, ?int $nullable): void {
                        if ($i == "a") {}
                        if ($i != "a") {}
                        if ($nullable == "a") {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'looseEqualityOfNullWithTheEmptyStringIsPossible' => [
                'code' => '<?php
                    function f(?int $nullable, null $null): void {
                        if ($nullable == "") {}
                        if ($null == "") {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.0',
            ],
            'looseEqualityWithAnIntFloatOrBoolKeepsTheOtherScalars' => [
                'code' => '<?php
                    /** @param numeric $n */
                    function numericVsInt($n, int $i): void {
                        if ($n == $i) {
                            /** @psalm-check-type-exact $n = numeric */;
                        }
                    }

                    /** @param numeric $n */
                    function numericVsFloat($n, float $f): void {
                        if ($n == $f) {
                            /** @psalm-check-type-exact $n = numeric */;
                        }
                    }

                    function intVsFloat(int $i, float $f): void {
                        if ($i == $f) {
                            /** @psalm-check-type-exact $i = int */;
                        }
                    }

                    function nullableBoolVsFloat(?bool $b, float $f): void {
                        if ($b == $f) {
                            /** @psalm-check-type-exact $b = bool|null */;
                        }
                    }

                    function calculatedIntVsFloat(int $i, float $f): void {
                        $x = $i * 2;
                        if ($x == $f) {
                            /** @psalm-check-type-exact $x = int */;
                        }
                    }

                    function scalarsVsBool(int|float|string|null $x, bool $b): void {
                        if ($x == $b) {
                            /** @psalm-check-type-exact $x = float|int|null|string */;
                        }
                    }

                    /** @param positive-int $p */
                    function scalarsVsPositiveInt(float|string|bool|null $x, int $p): void {
                        if ($x == $p) {
                            /** @psalm-check-type-exact $x = bool|float|numeric-string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityWithAStringSubtypeKeepsTheOtherScalars' => [
                'code' => '<?php
                    /** @param non-empty-string $s */
                    function floatVsNonEmptyString(float $f, string $s): void {
                        if ($f == $s) {
                            /** @psalm-check-type-exact $f = float */;
                        }
                    }

                    /** @param lowercase-string $s */
                    function floatVsLowercaseString(float $f, string $s): void {
                        if ($f == $s) {
                            /** @psalm-check-type-exact $f = float */;
                        }
                    }

                    /** @param numeric-string $s */
                    function floatVsNumericString(float $f, string $s): void {
                        if ($f == $s) {
                            /** @psalm-check-type-exact $f = float */;
                        }
                    }

                    /**
                     * @param numeric $n
                     * @param non-empty-string $s
                     */
                    function numericVsNonEmptyString($n, string $s): void {
                        if ($n == $s) {
                            /** @psalm-check-type-exact $n = numeric */;
                        }
                    }

                    /** @param non-empty-string $s */
                    function nullableIntOrStringVsNonEmptyString(int|string|null $x, string $s): void {
                        if ($x == $s) {
                            /** @psalm-check-type-exact $x = int|non-empty-string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityKeepsTheTemplatesWhoseBoundCanBeEqual' => [
                'code' => '<?php
                    /**
                     * @template T of float|null
                     * @param T $x
                     */
                    function floatTemplateVsString($x, string $s): void {
                        if ($x == $s) {
                            /** @psalm-check-type-exact $x = T */;
                        }
                    }

                    /**
                     * @template T of float
                     * @param T $x
                     */
                    function floatTemplateVsInt($x, int $i): void {
                        if ($x == $i) {
                            /** @psalm-check-type-exact $x = T */;
                        }
                    }

                    /**
                     * @template T of int|null
                     * @param T $x
                     */
                    function intTemplateVsFloat($x, float $f): void {
                        if ($x == $f) {
                            /** @psalm-check-type-exact $x = T */;
                        }
                    }

                    /**
                     * @template T of float
                     * @param T $x
                     * @param non-empty-string $s
                     */
                    function floatTemplateVsNonEmptyString($x, string $s): void {
                        if ($x == $s) {
                            /** @psalm-check-type-exact $x = T */;
                        }
                    }

                    /**
                     * @template T of int|bool
                     * @param T $x
                     */
                    function templateVsBool($x, bool $b): void {
                        if ($x == $b) {
                            /** @psalm-check-type-exact $x = T */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityWithTrueOrFalseIsTruthiness' => [
                'code' => '<?php
                    function intVsTrue(int $x, bool $flag): void {
                        if ($flag && $x == $flag) {
                            /** @psalm-check-type-exact $x = int */;
                        }
                    }

                    function scalarsVsFalse(string|int|null $x, bool $flag): void {
                        if (!$flag && $x == $flag) {
                            /** @psalm-check-type-exact $x = ""|"0"|0|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityWithANonScalarKeepsBool' => [
                'code' => '<?php
                    function boolVsArray(bool $b, array $a): void {
                        if ($b == $a) {
                            /** @psalm-check-type-exact $b = bool */;
                        }
                    }

                    function boolVsObject(bool $b, object $o): void {
                        if ($b == $o) {
                            /** @psalm-check-type-exact $b = bool */;
                        }
                    }

                    function boolVsCallable(bool $b, callable $c): void {
                        if ($b == $c) {
                            /** @psalm-check-type-exact $b = bool */;
                        }
                    }

                    function boolVsIterable(bool $b, iterable $i): void {
                        if ($b == $i) {
                            /** @psalm-check-type-exact $b = bool */;
                        }
                    }

                    function boolOrIntVsArray(bool|int $b, array $a): void {
                        if ($b == $a) {
                            /** @psalm-check-type-exact $b = bool */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityWithAStringKeepsStringableObjects' => [
                'code' => '<?php
                    function stringableVsString(Stringable $o, string $s): void {
                        if ($o == $s) {
                            /** @psalm-check-type-exact $o = Stringable */;
                        }
                    }

                    function stringableOrScalarVsString(Stringable|int|array $o, string $s): void {
                        if ($o == $s) {
                            /** @psalm-check-type-exact $o = Stringable|int */;
                        }
                    }

                    function nullableStringableVsLiteral(?Stringable $o): void {
                        if ($o == "abc") {
                            /** @psalm-check-type-exact $o = Stringable */;
                        }
                    }

                    /** @param Countable&Stringable $o */
                    function stringableIntersectionVsString(object $o, string $s): void {
                        if ($o == $s) {
                            /** @psalm-check-type-exact $o = Countable&Stringable */;
                        }
                    }

                    function objectVsString(object $o, string $s): void {
                        if ($o == $s) {
                            /** @psalm-check-type-exact $o = object */;
                        }
                    }

                    /**
                     * @template T of Stringable
                     * @param T $o
                     */
                    function stringableTemplateVsString($o, string $s): void {
                        if ($o == $s) {
                            /** @psalm-check-type-exact $o = T */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseInequalityWithAnArrayOrObjectIsNotRedundantForBoolOrNull' => [
                'code' => '<?php
                    function boolVsArray(bool $b, array $a): void {
                        if ($b != $a) {}
                    }

                    function nullableIntVsArray(?int $i, array $a): void {
                        if ($i != $a) {}
                    }

                    function boolVsObject(bool $b, object $o): void {
                        if ($b != $o) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseInequalityWithAStringOperandIsNotRedundantForOtherScalars' => [
                'code' => '<?php
                    function intVsString(int $id, string $input): void {
                        if ($id != $input) {}
                    }

                    function boolVsString(bool $flag, string $input): void {
                        if ($flag != $input) {}
                    }

                    function nullableFloatVsString(?float $n, string $input): void {
                        if ($n != $input) {}
                    }

                    function stringableVsString(Stringable $o, string $input): void {
                        if ($o != $input) {}
                    }

                    function literalsVsNumericString(string $s): void {
                        $x = $s === "a" || $s === "b" ? $s : (int) $s;
                        if ($x != "7") {}
                    }

                    function literalIntVsString(string|int $x): void {
                        if ($x === "a" || $x === "b") {
                            return;
                        }
                        if ($x != 7) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseInequalityWithAScalarOperandIsNotRedundantForObjectsAndNull' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param scalar $value */
                    function objectVsScalar(Foo $o, $value): void {
                        if ($o != $value) {}
                    }

                    /** @param scalar $value */
                    function nullVsScalar(?int $n, $value): void {
                        if ($n != $value) {}
                    }

                    function stringVsObject(string $s, object $o): void {
                        if ($s != $o) {}
                    }

                    function intVsObject(int $i, object $o): void {
                        if ($i != $o) {}
                    }

                    function objectVsString(object $o, string $s): void {
                        if ($o != $s) {}
                    }

                    class WithToString { public function __toString(): string { return "a"; } }

                    function toStringVsLiteral(WithToString|string $x): void {
                        if ($x === "b") {
                            return;
                        }
                        if ($x != "a") {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityWithAnObjectKeepsBool' => [
                'code' => '<?php
                    function boolVsObject(bool $b, stdClass $o): void {
                        if ($b == $o) {
                            /** @psalm-check-type-exact $b = bool */;
                        }
                    }

                    function nullableBoolVsObject(?bool $b, stdClass $o): void {
                        if ($b == $o) {
                            /** @psalm-check-type-exact $b = bool */;
                        }
                    }

                    /** @param non-empty-string $s */
                    function floatOrArrayVsNonEmptyString(float|array $x, string $s): void {
                        if ($x == $s) {
                            /** @psalm-check-type-exact $x = float */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAnOffsetStoredInAVariableSetsAPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function f(string $s): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        $has = isset($data["a"]);
                        if ($has) {
                            echo $data["a"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'emptyOfAnOffsetStoredInAVariableSetsAPossiblyUndefinedMixedVariableWhereFalsy' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function f(string $s): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        $empty = empty($data["a"]);
                        if (!$empty) {
                            echo $data["a"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'issetOfAnOffsetStoredInAVariableNarrowsAnArray' => [
                'code' => '<?php
                    /** @param array{a?: int} $p */
                    function f(array $p): void {
                        $has = isset($p["a"]);
                        if ($has) {
                            /** @psalm-check-type-exact $p = array{a: int} */;
                        }
                    }',
            ],
            'issetOfAnOffsetStoredInAVariableNarrowsAMixedVariableCheckedAsArray' => [
                'code' => '<?php
                    /** @param mixed $p */
                    function f($p): void {
                        $has = is_array($p) && isset($p["a"]);
                        if ($has) {
                            /** @psalm-check-type-exact $p = array{a: mixed, ...<array-key, mixed>} */;
                        }
                    }',
            ],
            'issetOfAnOffsetStoredInAVariableNarrowsAMixedVariableCheckedAsArrayAfterwards' => [
                'code' => '<?php
                    /** @param mixed $p */
                    function f($p): void {
                        $has = isset($p["a"]) && is_array($p);
                        if ($has) {
                            /** @psalm-check-type-exact $p = array{a: mixed, ...<array-key, mixed>} */;
                        }
                    }',
            ],
            'comparisonWithAConstantThatIsTrueOrFalseNarrowsLikeTheLiteral' => [
                'code' => '<?php
                    const YES = true;

                    final class Flag {
                        public const OFF = false;
                    }

                    /** @param int<1, max> $times */
                    function sayHi(int $times): void {
                        echo str_repeat("hi", $times);
                    }

                    function viaGlobalConstant(int $times): void {
                        if (($times > 0) === YES) {
                            sayHi($times);
                        }
                    }

                    function viaClassConstant(?string $s): string {
                        if (Flag::OFF !== is_string($s)) {
                            return $s;
                        }

                        return "";
                    }

                    function viaLooseComparison(?string $s): string {
                        return ($s === null) == Flag::OFF ? $s : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'listShapeWithOptionalItemsThatDoNotFitCannotBeIdenticalToANonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param list{0?: stdClass, 1?: string} $row
                     * @param non-empty-array<int, string> $expected
                     */
                    function same(array $row, array $expected): bool {
                        return $row === $expected;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'listShapeWithAFirstItemThatDoesNotFitCannotBeIdenticalToANonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param list{0?: int, ...<string>} $row
                     * @param non-empty-array<int, string> $expected
                     */
                    function same(array $row, array $expected): bool {
                        return $row === $expected;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'nonEmptyShapeWithOptionalItemsThatDoNotFitCannotBeIdenticalToAnArray' => [
                'code' => '<?php
                    /**
                     * @param array{a?: stdClass, b?: stdClass} $row
                     * @param array<string, string> $expected
                     */
                    function same(array $row, array $expected): bool {
                        if (!$row) {
                            return false;
                        }

                        return $row === $expected;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
            ],
            'restOfAShapeDoesNotCoverItsDeclaredKey' => [
                'code' => '<?php
                    /**
                     * @param array{tag?: stdClass, ...<string, string>} $row
                     * @param non-empty-array<"tag", string> $expected
                     */
                    function same(array $row, array $expected): bool {
                        return $row === $expected;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'disjointShapesCannotBeIdenticalToAnArrayThatNoneOfThemFits' => [
                'code' => '<?php
                    /**
                     * @param array{x: string, y: stdClass}|array{x: stdClass, y: string} $row
                     * @param array<string, string> $expected
                     */
                    function same(array $row, array $expected): bool {
                        return $row === $expected;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'genericListCannotBeIdenticalToANonEmptyArrayOfStringKeys' => [
                'code' => '<?php
                    /**
                     * @param list<int> $ids
                     * @param non-empty-array<string, int> $expected
                     */
                    function sameIds(array $ids, array $expected): bool {
                        return $ids === $expected;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'nonEmptyGenericArraysCannotBeIdenticalWithoutACommonKey' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<string, int> $a
                     * @param non-empty-array<int, int> $b
                     */
                    function same(array $a, array $b): bool {
                        return $a === $b;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'shortTernaryOfAStringToAnEmptyArrayIsRisky' => [
                'code' => '<?php
                    function f(?string $s): string|array {
                        return $s ?: [];
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'shortTernaryToAnArrayWithItemsIsRisky' => [
                'code' => '<?php
                    function f(?array $a): array {
                        return $a ?: [1];
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'shortTernaryOfNegatedArrayToAnEmptyArrayIsRisky' => [
                'code' => '<?php
                    function f(?array $a): array|bool {
                        return !$a ?: [];
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'shortTernaryOfEmptyArrayToAnEmptyArrayIsRisky' => [
                'code' => '<?php
                    function f(?array $a): array|bool {
                        return empty($a) ?: [];
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ternaryToAnEmptyArrayIsRisky' => [
                'code' => '<?php
                    function f(?array $a): array {
                        return $a ? [1] : [];
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyEmptyLiteralStringAfterFalsyBranch' => [
                'code' => '<?php
                    /**
                     * @param literal-string $s
                     * @return non-empty-string
                     */
                    function f(string $s): string {
                        if (!$s) {
                            echo "empty";
                        }
                        return $s;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'classOfAFinalClassObjectIsNeverAnotherOne' => [
                'code' => '<?php
                    final class A {}

                    function f(A $a): void {
                        if (get_class($a) !== A::class) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'staticClassOfAFinalClassObjectIsNeverAnotherOne' => [
                'code' => '<?php
                    final class A {}

                    function f(A $a): void {
                        if ($a::class !== A::class) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'isArrayOfATemplateBoundedByAClosureIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of Closure
                     * @param T $c
                     */
                    function f($c): void {
                        if (is_array($c)) {
                            echo "array";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'isScalarOfAClosureIsNeverTrue' => [
                'code' => '<?php
                    function f(Closure $c): void {
                        if (is_scalar($c)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'looseInequalityOfAnArrayWithAStringIsRedundant' => [
                'code' => '<?php
                    function f(array $a, string $s): void {
                        if ($a != $s) {}
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseInequalityOfNullWithAnObjectIsRedundant' => [
                'code' => '<?php
                    function f(null $n, object $o): void {
                        if ($n != $o) {}
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'greaterComparisonOfAnObjectWithNullIsRedundant' => [
                'code' => '<?php
                    function f(stdClass $o): void {
                        if ($o > null) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'lessOrEqualComparisonOfAnObjectWithNullIsImpossible' => [
                'code' => '<?php
                    function f(stdClass $o): void {
                        if ($o <= null) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'looseInequalityOfAFinalClassWithoutToStringWithAStringIsRedundant' => [
                'code' => '<?php
                    final class Foo {}

                    function f(Foo $o, string $s): void {
                        if ($o != $s) {}
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseInequalityOfLiteralsOfAnotherKindThatCannotBeEqualIsRedundant' => [
                'code' => '<?php
                    function f(bool $flag): void {
                        $x = $flag ? 2 : "3";
                        if ($x != 1) {}
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ctypeDigitDoesNotMakeAnIntAString' => [
                'code' => '<?php
                    /** @param int|string $id */
                    function f($id): string {
                        if (ctype_digit($id)) {
                            return $id;
                        }

                        return "";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'ctypeDigitOfAnIntThatIsNoDigitIsNeverTrue' => [
                'code' => '<?php
                    /** @param int<0, 9> $digit */
                    function f(int $digit): void {
                        if (ctype_digit($digit)) {
                            echo "digit";
                        }
                    }',
                'error_message' => 'is never int<48, 57>|int<256, max>|numeric-string',
            ],
            'isStringOfACallableThatIsNotAScalarIsNeverTrue' => [
                'code' => '<?php
                    function f(callable $c): void {
                        if (!is_scalar($c)) {
                            if (is_string($c)) {
                                echo "never";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'coalesceWithFalseInADisjunctionDoesNotEstablishTheKey' => [
                'code' => '<?php
                    /** @param array{k?: string} $a */
                    function f(array $a, bool $other): string {
                        if (($a["k"] ?? false) || $other) {
                            return $a["k"];
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'itemOfShapeAssertedNotToBeFalseMayBeMissing' => [
                'code' => '<?php
                    /**
                     * @param array{a?: mixed} $shape
                     * @psalm-assert-if-true !false $shape[\'a\']
                     */
                    function notFalse(array $shape): bool {
                        return ($shape["a"] ?? null) !== false;
                    }

                    /** @param array{a?: mixed} $shape */
                    function f(array $shape): void {
                        if (notFalse($shape)) {
                            strlen($shape["a"]);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36',
                'error_levels' => ['MixedArgument', 'PossiblyNullArgument'],
            ],
            'mixedItemOfListComparedThroughACoalesceMayBeMissing' => [
                'code' => '<?php
                    /** @param list<mixed> $values */
                    function f(array $values, int $i): void {
                        if (($values[$i] ?? null) !== false) {
                            strlen($values[$i]);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
                'error_levels' => ['MixedArgument', 'PossiblyNullArgument'],
            ],
            'mixedItemOfListThatIsNotSetOrHasAnotherValueMayBeMissing' => [
                'code' => '<?php
                    /** @param list<mixed> $values */
                    function f(array $values, int $i): void {
                        if (!isset($values[$i]) || $values[$i] !== false) {
                            strlen($values[$i]);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
                'error_levels' => ['MixedArgument', 'PossiblyNullArgument'],
            ],
            'mixedItemOfListThatIsSetOrHasAnotherValueMayBeMissing' => [
                'code' => '<?php
                    /** @param list<mixed> $values */
                    function f(array $values, int $i): void {
                        /** @psalm-suppress PossiblyUndefinedArrayOffset */
                        if (!isset($values[$i]) && $values[$i] === false) {
                            return;
                        }
                        strlen($values[$i]);
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
                'error_levels' => ['MixedArgument', 'PossiblyNullArgument', 'TypeDoesNotContainType'],
            ],
            'mixedItemOfListWhoseKeyDoesNotExistOrHasAnotherValueMayBeMissing' => [
                'code' => '<?php
                    /** @param list<mixed> $values */
                    function f(array $values, int $i): void {
                        if (!array_key_exists($i, $values) || $values[$i] !== false) {
                            strlen($values[$i]);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
                'error_levels' => ['MixedArgument', 'PossiblyNullArgument'],
            ],
            'emptyMixedItemOfShapeMayBeMissing' => [
                'code' => '<?php
                    /** @param array{a?: mixed} $shape */
                    function f(array $shape): void {
                        if (empty($shape["a"])) {
                            strlen($shape["a"]);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
                'error_levels' => ['MixedArgument', 'PossiblyNullArgument'],
            ],
            'possiblyUndefinedMixedVariableCheckedByItsValueMayStillBeUndefined' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f(bool $b, $m): void {
                        if ($b) {
                            $x = $m;
                        }
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        if ($x === false) {
                            return;
                        }
                        strlen($x);
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
                'error_levels' => ['MixedAssignment', 'MixedArgument', 'PossiblyNullArgument'],
            ],
            'typeLeftByNegatedTypeChecksStaysFromDocblock' => [
                'code' => '<?php
                    /** @param string|float|int|bool|null $x */
                    function f($x): void {
                        if ($x === null) {
                        } elseif (is_int($x) || is_float($x)) {
                        } elseif (is_bool($x)) {
                        } elseif (is_array($x)) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'narrowClassAndInterfaceIntersectionToFinalSubclassWithoutInterface' => [
                'code' => '<?php
                    abstract class A {}
                    final class D extends A {}
                    interface I {}

                    function f(A $a): void {
                        if ($a instanceof I && $a instanceof D) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'narrowClassAndInterfaceIntersectionToUnrelatedClass' => [
                'code' => '<?php
                    abstract class A {}
                    class C {}
                    interface I {}

                    function f(A $a): void {
                        if ($a instanceof I && $a instanceof C) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'scalarInstanceofUndefinedClassDoesNotContainType' => [
                'code' => '<?php
                    function f(int|string $x): void {
                        if ($x instanceof MissingFrankenHub) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UndefinedClass'],
                'php_version' => '8.0',
            ],
            'classInstanceofTraitDoesNotContainType' => [
                'code' => '<?php
                    trait SomeTrait {}
                    class SomeClass {}

                    function f(SomeClass $c): void {
                        if ($c instanceof SomeTrait) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['ClassMustBeFinal', 'UndefinedClass'],
            ],
            'finalClassInstanceofUndefinedClassDoesNotContainType' => [
                'code' => '<?php
                    final class FinalKnown {}

                    function a(FinalKnown $f): void {
                        if ($f instanceof MissingThing) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UndefinedClass'],
            ],
            'undefinedClassInstanceofFinalClassDoesNotContainType' => [
                'code' => '<?php
                    final class FinalKnown {}

                    function b(MissingThing $m): void {
                        if ($m instanceof FinalKnown) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UndefinedClass'],
            ],
            'undefinedClassInstanceofEnumDoesNotContainType' => [
                'code' => '<?php
                    enum E {
                        case A;
                    }

                    function c(MissingThing $m): void {
                        if ($m instanceof E) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UndefinedClass'],
                'php_version' => '8.1',
            ],
            'enumInstanceofUndefinedClassDoesNotContainType' => [
                'code' => '<?php
                    enum E {
                        case A;
                    }

                    function d(E $e): void {
                        if ($e instanceof MissingThing) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UndefinedClass'],
                'php_version' => '8.1',
            ],
            'redundantInstanceofSameUndefinedClass' => [
                'code' => '<?php
                    function f(MissingHubInterface $hub): void {
                        if ($hub instanceof MissingHubInterface) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => ['UndefinedClass'],
            ],
            'negatedInstanceofSameUndefinedClassDoesNotContainType' => [
                'code' => '<?php
                    function f(MissingHubInterface $hub): void {
                        if (!$hub instanceof MissingHubInterface) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UndefinedClass'],
            ],
            'varAssignedUnderConditionIsPossiblyUndefinedAfterTheConditionChanges' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 1;
                        }
                        $b = !$b;
                        if ($b) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedUnderConditionIsPossiblyUndefinedAfterTheElseChangesTheCondition' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 1;
                        } else {
                            $b = (bool) rand(0, 1);
                        }
                        if ($b) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'conditionTheFlagsOfTheBranchesContradictIsReported' => [
                'code' => '<?php
                    function f(bool $c): void {
                        if ($c) {
                            $s = false;
                        } else {
                            $s = true;
                        }

                        if ($c && $s) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'flagOfTheOtherBranchDoesNotDefineTheVar' => [
                'code' => '<?php
                    function f(bool $c): void {
                        if ($c) {
                            $s = false;
                            $v = 1;
                        } else {
                            $s = true;
                        }

                        if ($s) {
                            echo $v;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedUnderConditionIsPossiblyUndefinedAfterAnElseIfConditionChangesIt' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 1;
                        } elseif ($b = (bool) rand(0, 1)) {
                            echo "elseif";
                        }
                        if ($b) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedUnderTheConditionOfAnElseIfIsPossiblyUndefinedUnderTheFirstCondition' => [
                'code' => '<?php
                    function f(bool $b, bool $c): void {
                        if ($b) {
                            echo "if";
                        } elseif ($c) {
                            $x = 1;
                        }
                        if ($b) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedUnderAPropertyIsPossiblyUndefinedAfterAnElseIfConditionWritesTheProperty' => [
                'code' => '<?php
                    final class P {
                        public bool $f = false;

                        public function reset(): bool {
                            $this->f = !$this->f;
                            return (bool) rand(0, 1);
                        }

                        public function run(): void {
                            if ($this->f) {
                                $x = 1;
                            } elseif ($this->reset()) {
                                return;
                            }
                            if ($this->f) {
                                echo $x;
                            }
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedUnderAStaticPropertyIsPossiblyUndefinedAfterAnElseIfConditionWritesTheProperty' => [
                'code' => '<?php
                    function g(): ?string { return rand(0, 1) ? "a" : null; }

                    final class S {
                        public static bool $f = false;
                        public static ?string $a = null;
                        public static ?string $b = null;

                        public static function reset(): bool {
                            self::$f = !self::$f;
                            self::$a = g();
                            self::$b = g();
                            return (bool) rand(0, 1);
                        }
                    }

                    function f(bool $c): void {
                        if (S::$f) {
                            $x = 1;
                        } elseif ($c && S::reset()) {
                            return;
                        } else {
                            echo 1;
                        }
                        if (S::$f) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'conditionBeforeAnIfIsForgottenWhenTheConditionOfTheIfWritesItsProperties' => [
                'code' => '<?php
                    function g(): ?string { return rand(0, 1) ? "a" : null; }

                    final class S {
                        public static bool $f = false;
                        public static ?string $a = null;
                        public static ?string $b = null;

                        public static function reset(): bool {
                            self::$f = !self::$f;
                            self::$a = g();
                            self::$b = g();
                            return (bool) rand(0, 1);
                        }
                    }

                    function f(bool $c): int {
                        if (S::$a === null && S::$b === null) {
                            return 1;
                        }
                        if ($c && S::reset()) {
                            echo 1;
                        }
                        return S::$a === null ? strlen(S::$b) : 3;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'conditionBeforeAnIfIsForgottenWhenAnElseIfConditionWritesAReferenceToItsVariable' => [
                'code' => '<?php
                    function mut(?string &$x): bool {
                        $x = rand(0, 1) ? "a" : null;
                        return (bool) rand(0, 1);
                    }

                    function f(?string $z, ?string $a, ?string $b, bool $c): int {
                        $r = &$b;
                        if ($a === null && $b === null) {
                            return 1;
                        }
                        if ($z === null) {
                            echo 1;
                        } elseif ($c && mut($r)) {
                            echo 2;
                        }
                        return $a === null ? strlen($b) : 3;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'offsetKnownBeforeAnElseIfConditionReassignsTheArrayIsForgottenInTheElse' => [
                'code' => '<?php
                    /** @return array<string, ?int> */
                    function make(): array { return ["k" => null]; }

                    /** @param array<string, ?int> $x */
                    function ok(array $x): bool { return count($x) > 5; }

                    /** @param array<string, ?int> $arr */
                    function f(array $arr, bool $c): int {
                        if (!isset($arr["k"])) {
                            return 0;
                        }
                        if ($c) {
                            return 1;
                        } elseif (ok($arr = make())) {
                            return 2;
                        } else {
                            return $arr["k"];
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'conditionOfALeavingIfIsForgottenWhenAnElseIfAssignsItsVariable' => [
                'code' => '<?php
                    function g(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(?string $a, ?string $b, bool $c): int {
                        if ($a === null && $b === null) {
                            return 1;
                        } elseif ($c) {
                            $b = g();
                        }
                        return $a === null ? strlen($b) : 3;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'whatTheEarlierConditionsSayIsForgottenWhenAnElseIfAssignsTheVariable' => [
                'code' => '<?php
                    function g(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(?string $a, bool $b): int {
                        if ($a === null && $b) {
                            return 1;
                        } elseif (!$b) {
                            return 2;
                        } elseif (($a = g()) === "a") {
                            return 3;
                        } elseif (strlen($a) > 1) {
                            return 4;
                        }
                        return 5;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'conditionOfTheOnlyElseIfThatGoesOnIsForgottenWhenItsBodyAssignsItsVariable' => [
                'code' => '<?php
                    function g(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(?string $a, ?string $b, bool $c): int {
                        if ($c) {
                            return 1;
                        } elseif ($a !== null || $b !== null) {
                            $b = g();
                        } else {
                            return 2;
                        }
                        return $a === null ? strlen($b) : 3;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'conditionOfOneBranchThatGoesOnIsNotKept' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, bool $c): int {
                        if ($c) {
                            echo "if";
                        } elseif ($a !== null || $b !== null) {
                            echo "elseif";
                        } else {
                            return 2;
                        }
                        return $a === null ? strlen($b) : 3;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'varAssignedUnderConditionIsPossiblyUndefinedUnderAnotherCondition' => [
                'code' => '<?php
                    function f(bool $b, bool $c): void {
                        if ($b) {
                            $x = 1;
                        }
                        if ($c) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedUnderConditionIsPossiblyUndefinedUnderAnotherConditionAfterAnOrAssignment' => [
                'code' => '<?php
                    function f(bool $b, bool $c, int $i): void {
                        if ($b) {
                            $x = 1;
                        }
                        if (!$b && !$c) {
                            return;
                        }
                        $d = $c || $i > 0;
                        if ($d) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedUnderConjunctionIsPossiblyUndefinedUnderOneOperand' => [
                'code' => '<?php
                    function f(bool $b, bool $c): void {
                        if ($b && $c) {
                            $x = 1;
                        }
                        if ($b) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedInNestedIfIsPossiblyUndefinedUnderTheOuterCondition' => [
                'code' => '<?php
                    function f(bool $b, bool $c): void {
                        if ($b) {
                            if ($c) {
                                $x = 1;
                            }
                        }
                        if ($b) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedUnderConditionIsPossiblyUndefinedAfterUnset' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 1;
                        }
                        if ($b) {
                            unset($x);
                        }
                        if ($b) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'gettypeNotIdenticalToTheOnlyPossibleType' => [
                'code' => '<?php
                    function f(int $x): void {
                        if (gettype($x) !== "integer") {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedOffsetReadAfterATernaryWritingAnOffsetOfAMixedVar' => [
                'code' => '<?php
                    /** @param mixed $u */
                    function f($u): void {
                        is_array($u) && rand(0, 1) ? ($u["a"] = 1) : null;

                        if (!empty($u["a"])) {
                            echo (string) $u["a"];
                        }
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedOffsetReadAfterTheElseOfATernaryWritingAnOffsetOfAMixedVar' => [
                'code' => '<?php
                    /** @param mixed $u */
                    function f($u): void {
                        !is_array($u) ? null : ($u["a"] = 1);

                        if (!empty($u["a"])) {
                            echo (string) $u["a"];
                        }
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedOffsetReadAfterAMatchArmWritingAnOffsetOfAMixedVar' => [
                'code' => '<?php
                    /** @param mixed $u */
                    function f($u): void {
                        match (true) {
                            is_array($u) && rand(0, 1) => $u["a"] = 1,
                            default => null,
                        };

                        if (!empty($u["a"])) {
                            echo (string) $u["a"];
                        }
                    }',
                'error_message' => 'MixedArrayAccess',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedOffsetReadAfterAnElseWritingAnOffsetOfAMixedVar' => [
                'code' => '<?php
                    /** @param mixed $u */
                    function f($u, bool $b): void {
                        if (!is_array($u) || $b) {
                            echo 1;
                        } else {
                            $u["a"] = 1;
                        }

                        if (!empty($u["a"])) {
                            echo (string) $u["a"];
                        }
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedOffsetReadAfterASwitchCaseWritingAnOffsetOfAMixedVar' => [
                'code' => '<?php
                    /** @param mixed $u */
                    function f($u): void {
                        switch (true) {
                            case is_array($u) && rand(0, 1):
                                $u["a"] = 1;
                                break;
                        }

                        if (!empty($u["a"])) {
                            echo (string) $u["a"];
                        }
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedOffsetReadWhereNotEmptyOfAnOffsetStoredInAVariableIsTrue' => [
                'code' => '<?php
                    /** @param mixed $x */
                    function g($x): void {}

                    /** @param mixed $p */
                    function f($p): void {
                        $has = !empty($p["a"]);
                        if ($has) {
                            g($p["b"]);
                        }
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedOffsetReadWhereIssetOfAnOffsetStoredInAVariableIsTrue' => [
                'code' => '<?php
                    /** @param mixed $x */
                    function g($x): void {}

                    /** @param mixed $p */
                    function f($p): void {
                        $has = isset($p["a"]);
                        if ($has) {
                            g($p["b"]);
                        }
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedOffsetReadWhereEmptyOfAnOffsetStoredInAVariableIsFalse' => [
                'code' => '<?php
                    /** @param mixed $x */
                    function g($x): void {}

                    /** @param mixed $p */
                    function f($p): void {
                        $empty = empty($p["a"]);
                        if (!$empty) {
                            g($p["b"]);
                        }
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedOffsetReadWhereIssetOfAnOffsetStoredInAVariableIsFalse' => [
                'code' => '<?php
                    /** @param mixed $x */
                    function g($x): void {}

                    /** @param mixed $p */
                    function f($p, bool $b): void {
                        $missing = !isset($p["a"]) || $b;
                        if ($missing) {
                            return;
                        }
                        g($p["b"]);
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedVarWrittenByReferenceInTheConditionOfANestedIfStaysUnioned' => [
                'code' => '<?php
                    /** @param-out string|false $s */
                    function readIt(mixed &$s): bool {
                        $s = rand(0, 1) ? "a" : false;
                        return true;
                    }

                    function f(mixed $s, bool $c): void {
                        if ($c) {
                            if (!readIt($s)) {
                                throw new RuntimeException();
                            }
                        }

                        echo strlen($s);
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'mixedVarWrittenThroughAnAliasInTheBranchStaysUnioned' => [
                'code' => '<?php
                    function f(mixed $s, bool $c): void {
                        if ($c) {
                            assert(is_array($s));
                            $s["a"] = 1;
                            $r = &$s;
                            $r = false;
                        }

                        echo strlen($s);
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => ['MixedArgument', 'UnusedVariable'],
                'php_version' => '8.0',
            ],
            'mixedVarWrittenThroughAnAliasInANestedBlockStaysUnioned' => [
                'code' => '<?php
                    function f(mixed $s, bool $c): void {
                        if ($c) {
                            assert(is_array($s));
                            $s["a"] = 1;

                            if (rand(0, 1)) {
                                $r = &$s;
                                $r = false;
                            }
                        }

                        echo strlen($s);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['MixedArgument', 'UnusedVariable'],
                'php_version' => '8.0',
            ],
            'mixedVarWrittenByReferenceInANestedExpressionStaysUnioned' => [
                'code' => '<?php
                    /** @param-out string|false $s */
                    function readIt(mixed &$s): bool {
                        $s = rand(0, 1) ? "a" : false;
                        return true;
                    }

                    function f(mixed $s, bool $c): void {
                        if ($c) {
                            echo readIt($s) ? "ok" : "ko";
                        }

                        echo strlen($s);
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'partlyMixedArrayItemCheckedInIfKeepsItsOtherPart' => [
                'code' => '<?php
                    /** @param array<string, int|mixed> $c */
                    function f(array $c): void {
                        if (isset($c["i"]["start"])) {
                            echo "set";
                        }

                        count($c["i"]);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['MixedArgument'],
            ],
            'mixedArrayItemAssignedInSwitchCaseStaysUnioned' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        switch (true) {
                            case is_string($c["i"]):
                                $c["i"] = 5;
                                break;
                            default:
                                echo 2;
                        }

                        /** @psalm-suppress MixedReturnStatement */
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedNestedArrayItemAssignedInIfConditionStaysUnioned' => [
                'code' => '<?php
                    /** @param array<string, mixed> $c */
                    function f(array $c, string $k): string {
                        /** @psalm-suppress MixedArrayAssignment */
                        if (!isset($c[$k][$k]) && ($c[$k][$k] = 5)) {
                            echo "set";
                        }

                        /**
                         * @psalm-suppress MixedArrayAccess
                         * @psalm-suppress MixedReturnStatement
                         */
                        return $c[$k][$k];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedItemOfShapeWrittenInIfKeepsTheWrittenType' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (is_string($c["i"])) {
                            $c["i"] = 5;
                        }
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedReturnStatement'],
            ],
            'shapeWithMixedItemAssignedAsAWholeInIfKeepsTheWrittenType' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (is_string($c["i"])) {
                            $c = ["i" => 5];
                        }
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedReturnStatement'],
            ],
            'mixedItemOfShapeWrittenInIfConditionKeepsTheWrittenType' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (rand(0, 1) && ($c["i"] = 5)) {
                            echo 1;
                        }
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedReturnStatement', 'MixedAssignment'],
            ],
            'mixedItemOfShapeWrittenInElseifConditionKeepsTheWrittenType' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (rand(0, 1)) {
                            echo 1;
                        } elseif (rand(0, 1) && ($c["i"] = 5)) {
                            echo 2;
                        }
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedReturnStatement', 'MixedAssignment'],
            ],
            'mixedItemOfShapeWrittenUnderAVariableKeyInIfKeepsTheWrittenType' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        $k = "i";
                        if (rand(0, 1)) {
                            $c[$k] = 5;
                        }
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedReturnStatement', 'MixedAssignment'],
            ],
            'mixedItemOfShapeWrittenByAForeachByReferenceInIfKeepsTheWrittenType' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (rand(0, 1)) {
                            foreach ($c as &$v) {
                                $v = 5;
                            }
                        }
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedReturnStatement', 'MixedAssignment'],
            ],
            'mixedItemOfShapeWrittenThroughAReferenceToItInIfKeepsTheWrittenType' => [
                'code' => '<?php
                    /**
                     * @param array{i: mixed} $c
                     * @return array{i: array}
                     */
                    function f(array $c): array {
                        $r = &$c["i"];
                        if (rand(0, 1)) {
                            $r = 5;
                        }
                        return $c;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => ['MoreSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'mixedItemOfShapeBoundToAVariableWrittenInIfKeepsTheWrittenType' => [
                'code' => '<?php
                    /**
                     * @param array{i: mixed} $c
                     * @return array{i: array}
                     */
                    function f(array $c, mixed $r): array {
                        $c["i"] = &$r;
                        if (rand(0, 1)) {
                            $r = 5;
                        }
                        return $c;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => ['MoreSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'shapeWithMixedItemBoundToAGlobalInIfKeepsTheTypeOfTheGlobal' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (is_string($c["i"])) {
                            /** @var array{i: int} $c */
                            global $c;
                        }
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedReturnStatement'],
            ],
            'shapeWithMixedItemBoundToAStaticVariableInIfKeepsTheTypeOfTheStaticVariable' => [
                'code' => '<?php
                    /** @param array{i: mixed} $c */
                    function f(array $c): array {
                        if (is_string($c["i"])) {
                            /** @var array{i: int} */
                            static $c = ["i" => 5];
                        }
                        return $c["i"];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedReturnStatement'],
            ],
            'mixedOffsetAssignedAsAWholeInIfStaysUnioned' => [
                'code' => '<?php
                    /** @return mixed */
                    function cast(mixed $v) {
                        return $v;
                    }

                    /** @return array<string, string> */
                    function casts(): array {
                        return [];
                    }

                    /** @param array<string, mixed> $attributes */
                    function f(array $attributes): void {
                        foreach (casts() as $key => $value) {
                            $attributes[$key] = cast($attributes[$key]);

                            if (isset($attributes[$key]) && $value === "date") {
                                $attributes[$key] = "s";
                            }

                            if (isset($attributes[$key]) && $value === "custom") {
                                echo $attributes[$key]->format("x");
                            }
                        }
                    }',
                'error_message' => 'PossiblyInvalidMethodCall',
                'error_levels' => ['MixedAssignment', 'MixedMethodCall', 'MixedArgument'],
                'php_version' => '8.0',
            ],
            'mixedVarUnsetInIfAndAssignedInANestedBlockIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(mixed $u): void {
                        if (is_array($u)) {
                            unset($u);

                            if (rand(0, 1)) {
                                $u = 1;
                            }
                        }

                        echo $u;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'mixedVarUnsetInElseifAndAssignedInANestedBlockIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(mixed $u): void {
                        if (rand(0, 1)) {
                            echo 0;
                        } elseif (is_array($u)) {
                            unset($u);

                            if (rand(0, 1)) {
                                $u = 1;
                            }
                        }

                        echo $u;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'looseNullInequalityOfNonFalsyStringIsRedundant' => [
                'code' => '<?php
                    /** @param non-falsy-string $s */
                    function f(string $s): void {
                        if ($s != null) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'looseNullEqualityOfNonFalsyStringIsImpossible' => [
                'code' => '<?php
                    /** @param non-falsy-string $s */
                    function f(string $s): void {
                        if ($s == null) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'looseNullEqualityOfNonEmptyStringIsImpossible' => [
                'code' => '<?php
                    /** @param non-empty-string $s */
                    function f(string $s): void {
                        if ($s == null) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'looseEqualityOfNegativeIntOrNullWithPositiveIntIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param int<min, -1>|null $x
                     * @param positive-int $p
                     */
                    function f(?int $x, int $p): void {
                        if ($x == $p) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityOfNonNumericStringsWithAFloatIsImpossible' => [
                'code' => '<?php
                    /** @param "a"|"b" $s */
                    function f(string $s, float $f): void {
                        if ($s == $f) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityOfNonNumericStringsWithAnIntIsImpossible' => [
                'code' => '<?php
                    /** @param "a"|"b" $s */
                    function f(string $s, int $i): void {
                        if ($s == $i) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityOfAnIntWithANonNumericStringIsImpossible' => [
                'code' => '<?php
                    function f(int $i): bool {
                        return $i == "a";
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseInequalityOfAnIntWithANonNumericStringIsRedundant' => [
                'code' => '<?php
                    function f(int $i): void {
                        if ($i != "a") {}
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityOfATemplatedIntWithANonNumericStringIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T as int
                     * @param T $i
                     */
                    function f(int $i): void {
                        if ("a" == $i) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseEqualityOfANullableIntWithANonNumericStringIsImpossible' => [
                'code' => '<?php
                    function f(?int $i): void {
                        if ($i == "a") {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'looseNullInequalityOfZeroOrOneIsRedundant' => [
                'code' => '<?php
                    /** @param "0"|"1" $s */
                    function f(string $s): void {
                        if ($s != null) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'repeatedLooseNullInequalityIsRedundant' => [
                'code' => '<?php
                    function f(?string $s): void {
                        if ($s != null) {
                            if ($s != null) {}
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33',
            ],
            'looseNullInequalityOfEmptyStringIsImpossible' => [
                'code' => '<?php
                    /** @param "" $s */
                    function f(string $s): void {
                        if ($s != null) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'notIterableOfATraversableObjectIsImpossible' => [
                'code' => '<?php
                    function f(ArrayObject $a): void {
                        if (!is_iterable($a)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'mixedAssignmentInTheRightSideOfAnOrInALoopIsReportedWhenTheElseDoesNotNarrowIt' => [
                'code' => '<?php
                    /** @param list<array<mixed>> $calls */
                    function f(array $calls): void {
                        foreach ($calls as $arguments) {
                            if (rand(0, 1) || null === ($name = $arguments[0] ?? null)) {
                                continue;
                            }

                            echo 1;
                        }
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:57',
            ],
            'negatedInstanceofOfAnEnumOfItself' => [
                'code' => '<?php
                    enum Code: int {
                        case Ok = 0;
                        case Fatal = 1;
                    }

                    function f(Code $code): void {
                        if (!$code instanceof Code) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:30 - Type Code for $code',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedInstanceofOfAnOpenClassOfItself' => [
                'code' => '<?php
                    class Open {}

                    function f(Open $o): void {
                        if (!$o instanceof Open) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Type Open for $o',
            ],
            'negatedInstanceofOfADocblockClassOfItself' => [
                'code' => '<?php
                    final class Fin {}

                    /** @param Fin $o */
                    function f($o): void {
                        if (!$o instanceof Fin) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:30 - Docblock-defined type Fin for $o',
            ],
            'identicalKeyedArraysOfDisjointTypes' => [
                'code' => '<?php
                    function f(int $x): void {
                        $a = [$x, "a"];

                        if ($a === [0, "b"]) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'identicalKeyedArraysOfDifferentKeys' => [
                'code' => '<?php
                    function f(int $x): void {
                        $a = ["a" => $x];

                        if ($a === ["b" => 1]) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'iterableIsNotInstanceOfAnEnum' => [
                'code' => <<<'PHP'
                    <?php
                    enum Suit {
                        case Hearts;
                    }

                    /** @param iterable<int, string> $t */
                    function f(iterable $t): void {
                        if ($t instanceof Suit) {
                            echo "never a Traversable";
                        }
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'iterableIsNotInstanceOfFinalClassThatIsNotTraversable' => [
                'code' => <<<'PHP'
                    <?php
                    final class Fin {}

                    /** @param iterable<int, string> $i */
                    function f(iterable $i): void {
                        if ($i instanceof Fin) {
                            echo "never";
                        }
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'finalClassCannotBeIdenticalToIterable' => [
                'code' => <<<'PHP'
                    <?php
                    final class Fin {}

                    function f(Fin $x, iterable $i): bool {
                        return $x === $i;
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'differentLiteralUnionsCannotBeIdentical' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b"|"1" $a
                     * @param "c"|1|2 $b
                     */
                    function f($a, $b): void {
                        if ($a === $b) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'literalUnionCannotBeIdenticalToANumericString' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b" $a
                     * @param numeric-string $b
                     */
                    function f($a, string $b): void {
                        if ($a === $b) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'differentEnumCasesCannotBeIdentical' => [
                'code' => <<<'PHP'
                    <?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                        case Clubs;
                    }

                    /**
                     * @param Suit::Hearts|Suit::Spades $a
                     * @param Suit::Clubs $b
                     */
                    function f(Suit $a, Suit $b): bool {
                        return $a === $b;
                    }
                    PHP,
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumCaseUnionCannotBeIdenticalToAnotherCase' => [
                'code' => <<<'PHP'
                    <?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                        case Clubs;
                    }

                    /** @param Suit::Hearts|Suit::Spades $s */
                    function f(Suit $s): void {
                        if ($s === Suit::Clubs) {}
                    }
                    PHP,
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'identityOfANullsafeFetchWithANullableDoesNotAssertTheReceiver' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public ?int $a, public int $b) {}
                    }

                    function f(?int $x, ?A $a2): int {
                        if ($x === $a2?->a) {
                            return $a2->b;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'nullsafeChainCoalescedWithNullKeepsTheReceiverNullableWhereItIsNull' => [
                'code' => '<?php
                    final class B {
                        public function m(): ?int { return rand(0, 1) ? 1 : null; }
                        public function run(): void {}
                    }
                    function f(?B $b): void {
                        if (($b?->m() ?? null) === null) {
                            $b->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainCoalescedWithNullKeepsTheReceiverNullableWhereItDiffersFromAValue' => [
                'code' => '<?php
                    final class B {
                        public function m(): ?int { return rand(0, 1) ? 1 : null; }
                        public function run(): void {}
                    }
                    function f(?B $b): void {
                        if (($b?->m() ?? null) !== 1) {
                            $b->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainCoalescedWithANullableKeepsTheReceiverNullable' => [
                'code' => '<?php
                    final class B {
                        public function m(): ?int { return rand(0, 1) ? 1 : null; }
                        public function run(): void {}
                    }
                    function f(?B $b, ?int $o): void {
                        if (($b?->m() ?? $o) !== null) {
                            $b->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeCheckOfANullsafeChainCoalescedWithANullableKeepsTheReceiverNullable' => [
                'code' => '<?php
                    final class B {
                        public function m(): ?int { return rand(0, 1) ? 1 : null; }
                        public function run(): void {}
                    }
                    function f(?B $b, ?int $o): void {
                        if (is_int($b?->m() ?? $o)) {
                            $b->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainCoalescedWithNullThatReassignsItsReceiverDoesNotAssertIt' => [
                'code' => '<?php
                    final class B {
                        public function m(?B $_b = null): ?int { return rand(0, 1) ? 1 : null; }
                        public function run(): void {}
                    }
                    function make(): ?B { return rand(0, 1) ? new B : null; }
                    function f(?B $b): void {
                        if (($b?->m($b = make()) ?? null) !== null) {
                            $b->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeCheckOfANullsafeCallReassigningItsReceiverDoesNotAssertIt' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;
                        public function s(?A $a): ?string { return $a ? "a" : null; }
                    }

                    function f(?A $a): void {
                        if (is_string($a?->s($a = rand(0, 1) ? new A() : null))) {
                            echo $a->i;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'typeCheckOfANullsafeChainWithACallReassigningItsFirstReceiverDoesNotAssertIt' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;
                        public function n(?A $a): ?A { return $a; }
                        public function s(): ?string { return "a"; }
                    }

                    function f(?A $a): void {
                        if (is_string($a?->n($a = rand(0, 1) ? new A() : null)?->s())) {
                            echo $a->i;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'typeCheckOfANullsafeChainWithAnOffsetReassigningItsReceiverDoesNotAssertIt' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;
                        /** @var array<int, string> */
                        public array $l = [];
                    }

                    function f(?A $a): void {
                        if ($a?->l[($a = rand(0, 1) ? new A() : null) ? 0 : 1] !== null) {
                            echo $a->i;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'typeCheckOfANullsafeChainWithAnOffsetWritingItsReceiverByReferenceDoesNotAssertIt' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;
                        /** @var array<int, string> */
                        public array $l = [];
                    }

                    function byRef(?A &$a): int {
                        $a = null;
                        return 0;
                    }

                    function f(?A $a): void {
                        if (is_string($a?->l[byRef($a)])) {
                            echo $a->i;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'instanceofOfANullsafeFetchWithAClassReassigningItsReceiverDoesNotAssertIt' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;
                        public ?A $n = null;
                    }

                    /** @return class-string<A> */
                    function className(?A &$a): string {
                        $a = null;
                        return A::class;
                    }

                    function f(?A $a): void {
                        if ($a?->n instanceof (className($a))) {
                            echo $a->i;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'nullCheckOfANullsafeFetchDoesNotAssertTheReceiverWhereItHolds' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;
                        public ?string $s = null;
                    }

                    function f(?A $a): void {
                        if (is_null($a?->s)) {
                            echo $a->i;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'identityOfANullsafeFetchWithATemplateDoesNotAssertTheReceiver' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public int $a, public int $b) {}
                    }

                    /**
                     * @template T
                     * @param T $x
                     */
                    function f($x, ?A $a2): int {
                        if ($x === $a2?->a) {
                            return $a2->b;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'identityOfANullsafeFetchWithAUnionContainingMixedDoesNotAssertTheReceiver' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public int $a, public int $b) {}
                    }

                    /**
                     * @param int|mixed $x
                     */
                    function f($x, ?A $a2): int {
                        if ($x === $a2?->a) {
                            return $a2->b;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'negatedInstanceofOfTheWholeBoundOfATemplateParamLeavesNoType' => [
                'code' => '<?php
                    interface Foo {}

                    /**
                     * @template T of Foo
                     * @param T $value
                     */
                    function takeFoo($value): void {
                        if (!$value instanceof Foo) {
                            echo "impossible";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'negatedInstanceofKeepsAnUnrelatedClassInTheBoundOfATemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T of DateTimeInterface|string
                     * @param T $value
                     */
                    function takeString($value): string {
                        if ($value instanceof Countable) {
                            return "";
                        }

                        return strtoupper($value);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'nullsafePropertyIdenticalToNullKeepsTheReceiverNullable' => [
                'code' => '<?php
                    final class Box {
                        public function __construct(public ?string $value) {}
                    }

                    function f(?Box $box): string {
                        if ($box?->value === null) {
                            return (string) $box->value;
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainLooselyEqualToZeroKeepsTheReceiverNullable' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function f(?A $a): bool {
                        return ($a?->n == 0) && $a->ok();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['LooseEqualityComparison'],
                'php_version' => '8.0',
            ],
            'nullsafeChainNotLooselyEqualToZeroStringKeepsTheReceiverNullable' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function f(?A $a): bool {
                        return ($a?->s != "0") && $a->ok();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['LooseEqualityComparison'],
                'php_version' => '8.0',
            ],
            'nullsafeChainGreaterOrEqualToZeroKeepsTheReceiverNullable' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function f(?A $a): bool {
                        return ($a?->n >= 0) && $a->ok();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainSmallerThanOneKeepsTheReceiverNullable' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function f(?A $a): bool {
                        return ($a?->n < 1) && $a->ok();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'negatedNullsafeChainGreaterThanZeroKeepsTheReceiverNullable' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function f(?A $a): bool {
                        return (!($a?->n > 0)) && $a->ok();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'repeatedNullsafeOnMixedIsRedundantAndNoParadox' => [
                'code' => '<?php
                    function isMiddle(mixed $row): bool {
                        return $row->rank?->level >= 50 && $row->rank?->level < 80;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:60 - $row->rank is not null has already been asserted',
                'error_levels' => ['MixedPropertyFetch'],
                'php_version' => '8.0',
            ],
            'nullsafeOnMixedAfterItsNullCheckIsRedundantAndNoParadox' => [
                'code' => '<?php
                    function f(mixed $row): void {
                        if ($row === null) {
                            return;
                        }

                        $row?->m();
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - $row is not null has already been asserted',
                'error_levels' => ['MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'shortTernaryWithAnotherConditionKeepsTheVarNullable' => [
                'code' => '<?php
                    final class A {
                        public bool $ok = true;
                        public int $n = 0;
                        public ?string $s = null;
                        public ?A $a = null;
                        public function ok(): bool { return $this->ok; }
                        public function me(): A { return $this; }
                    }

                    function f(?A $a): bool {
                        return (($a !== null) ?: rand(0, 1) === 1) && $a->ok();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'shortTernaryWhoseElseAssignsTheVarKeepsItNullable' => [
                'code' => '<?php
                    final class A { public function ok(): bool { return true; } }

                    /** @psalm-assert-if-true !null $x */
                    function check(?A $x): bool { return $x !== null; }

                    function f(?A $a): bool {
                        return (check($a) ?: ($a = rand(0, 1) ? new A() : null) === null) && $a->ok();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'falsyBoolOfATernaryKeepsTheVarNullable' => [
                'code' => '<?php
                    final class A { public bool $ok = true; public function run(): void {} }

                    function f(?A $a): void {
                        $ok = $a !== null ? $a->ok : false;
                        if (!$ok) {
                            $a->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolOfATernaryWhoseElseMayBeTrueKeepsTheVarNullable' => [
                'code' => '<?php
                    final class A { public bool $ok = true; public function run(): void {} }

                    function f(?A $a, bool $force): void {
                        $ok = $a !== null ? $a->ok : $force;
                        if ($ok) {
                            $a->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolOfATernarySaysNothingOfAVarReassignedAfterwards' => [
                'code' => '<?php
                    final class A { public bool $ok = true; public function run(): void {} }

                    function f(?A $a, ?A $b): void {
                        $ok = $a !== null ? $a->ok : false;
                        $a = $b;
                        if ($ok) {
                            $a->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolOfATernarySaysNothingOfAVarItsBranchReassigns' => [
                'code' => '<?php
                    final class A { public bool $ok = true; public function run(): void {} }

                    function f(?A $a, ?A $b): void {
                        $ok = $a !== null ? ($a = $b) !== null || random_int(0, 1) === 1 : false;
                        if ($ok) {
                            $a->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolOfATernarySaysNothingOfAVarChangedThroughAReference' => [
                'code' => '<?php
                    final class A { public bool $ok = true; public function run(): void {} }

                    function f(?A $a, ?A $b): void {
                        $ref = &$a;
                        $ok = $a !== null ? $a->ok : false;
                        $ref = $b;
                        if ($ok) {
                            $a->run();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolOfATernarySaysNothingOfAVarTheLoopReassigns' => [
                'code' => '<?php
                    final class A { public bool $ok = true; public function run(): void {} }

                    function f(?A $a, ?A $b): void {
                        $ok = $a !== null ? $a->ok : false;
                        foreach ([1, 2] as $_) {
                            if ($ok) {
                                $a->run();
                            }
                            $a = $b;
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolOfATernarySaysNothingOfAPropertyACallClearsAfterwards' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(): void {
                            $failed = $this->error !== null ? $this->error !== "" : false;
                            $this->retry();
                            if ($failed) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'boolOfATernarySaysNothingOfAPropertyItsBranchClears' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(): void {
                            $failed = $this->error !== null ? $this->retry() : false;
                            if ($failed) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyClearedByACallInATernaryBranchMayBeNullInTheBody' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(): void {
                            if ($this->error !== null ? $this->retry() : false) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyClearedByACallInTheElseOfATernaryMayBeNullInTheBody' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(): void {
                            if ($this->error === null ? false : $this->retry()) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyClearedByACallOnTheRightOfAnOrMayBeNullWhereTheStoredResultIsFalsy' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(): void {
                            $ok = $this->error === null || !$this->retry();
                            if (!$ok) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'boolOfAMatchSaysNothingOfAPropertyTheConditionOfALaterArmClears' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(): void {
                            $failed = match (true) {
                                $this->error === null => false,
                                $this->retry() => true,
                                default => false,
                            };
                            if ($failed) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falsyBoolOfAMatchSaysNothingOfAPropertyTheConditionOfALaterArmClears' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function length(): int {
                            $done = match (true) {
                                $this->error === null => true,
                                $this->retry() => false,
                                default => true,
                            };
                            if ($done) {
                                return 0;
                            }

                            return strlen($this->error);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyClearedByTheConditionOfALaterMatchArmMayBeNullInTheBody' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(): void {
                            if (match (true) {
                                $this->error === null => false,
                                $this->retry() => true,
                                default => false,
                            }) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyClearedByTheSecondConditionOfAMatchArmMayBeNullInTheBody' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(bool $log): void {
                            if (match (true) {
                                $this->error === null, $this->retry() => false,
                                default => $log,
                            }) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'lateStaticNarrowedToAChildWithOtherTypeArgumentsIsAContradiction' => [
                'code' => '<?php
                    /** @template T */
                    class Bag {
                        /** @param static<int> $other */
                        public function test($other): void {
                            if ($other instanceof Child) {}
                        }
                    }

                    /** @extends Bag<string> */
                    class Child extends Bag {}',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'makeNonNullableNull' => [
                'code' => '<?php
                    class A { }
                    $a = new A();
                    if ($a === null) {
                    }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'makeInstanceOfThingInElseif' => [
                'code' => '<?php
                    class A { }
                    class B { }
                    class C { }
                    $a = rand(0, 10) > 5 ? new A() : new B();
                    if ($a instanceof A) {
                    } elseif ($a instanceof C) {
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'functionValueIsNotType' => [
                'code' => '<?php
                    if (json_last_error() === "5") { }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'stringIsNotTnt' => [
                'code' => '<?php
                    if (5 === "5") { }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'stringIsNotNull' => [
                'code' => '<?php
                    if (5 === null) { }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'stringIsNotFalse' => [
                'code' => '<?php
                    if (5 === false) { }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'typeTransformation' => [
                'code' => '<?php
                    $a = "5";

                    if (is_numeric($a)) {
                        if (is_int($a)) {
                            echo $a;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'nonRedundantConditionGivenDocblockType' => [
                'code' => '<?php
                    /** @param array[] $arr */
                    function foo(array $arr) : void {
                       if ($arr === "hello") {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'lessSpecificArrayFields' => [
                'code' => '<?php
                    /**
                     * @param array{field:string, otherField:string} $array
                     */
                    function print_field($array) : void {
                        echo $array["field"] . " " . $array["otherField"];
                    }

                    print_field(["field" => "name"]);',
                'error_message' => 'InvalidArgument',
            ],
            'intersectionIncorrect' => [
                'code' => '<?php
                    interface I {
                        public function bat(): void;
                    }

                    interface C {}

                    /** @param I&C $a */
                    function takesIandC($a): void {}

                    class A {
                        public function foo(): void {
                            if ($this instanceof I) {
                                takesIandC($this);
                            }
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'catchTypeMismatchInBinaryOp' => [
                'code' => '<?php
                    /** @return array<int, string|int> */
                    function getStrings(): array {
                        return ["hello", "world", 50];
                    }

                    $a = getStrings();

                    if (is_bool($a[0]) && $a[0]) {}',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventWeakEqualityToObject' => [
                'code' => '<?php
                    function foo(int $i, stdClass $s) : void {
                        if ($i == $s) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'properReconciliationInElseIf' => [
                'code' => '<?php
                    class A {}
                    $a = rand(0, 1) ? new A : null;

                    if (rand(0, 1)) {
                        $a = new A();
                    } elseif (!$a) {
                        $a = new A();
                    }

                    if ($a) {}',
                'error_message' => 'RedundantCondition',
            ],
            'allRemovalOfStringWithIsScalar' => [
                'code' => '<?php
                    $a = rand(0, 1) ? "hello" : "goodbye";

                    if (is_scalar($a)) {
                        exit;
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'noRemovalOfStringWithIsScalar' => [
                'code' => '<?php
                    $a = rand(0, 1) ? "hello" : "goodbye";

                    if (!is_scalar($a)) {
                        exit;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'impossibleNullEquality' => [
                'code' => '<?php
                    $i = 5;
                    echo $i === null;',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'impossibleTrueEquality' => [
                'code' => '<?php
                    $i = 5;
                    echo $i === true;',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'impossibleFalseEquality' => [
                'code' => '<?php
                    $i = 5;
                    echo $i === false;',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'impossibleNumberEquality' => [
                'code' => '<?php
                    $i = 5;
                    echo $i === 3;',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'noIntersectionOfArrayOrTraversable' => [
                'code' => '<?php
                    function foo(iterable $iterable) : void {
                        if (\is_array($iterable) && $iterable instanceof \Traversable) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'scalarToBoolContradiction' => [
                'code' => '<?php
                    /** @param mixed $s */
                    function foo($s) : void {
                        if (!is_scalar($s)) {
                            return;
                        }

                        if (!is_bool($s)) {
                            if (is_bool($s)) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'noCrashWhenCastingArray' => [
                'code' => '<?php
                    function foo() : string {
                        return (object) ["a" => 1, "b" => 2];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventStrongEqualityScalarType' => [
                'code' => '<?php
                    function bar(float $f) : void {
                        if ($f === 0) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'preventYodaStrongEqualityScalarType' => [
                'code' => '<?php
                    function bar(float $f) : void {
                        if (0 === $f) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'classCannotNotBeSelf' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    function getA() : A {
                      return new A();
                    }

                    $a = getA();
                    if ($a instanceof B) {
                        $a = new B;
                    }

                    if ($a instanceof A) {}',
                'error_message' => 'RedundantCondition',
            ],
            'preventImpossibleComparisonToTrue' => [
                'code' => '<?php
                    /** @return false|string */
                    function firstChar(string $s) {
                      return empty($s) ? false : $s[0];
                    }

                    if (true === firstChar("sdf")) {}',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventAlwaysPossibleComparisonToTrue' => [
                'code' => '<?php
                    /** @return false|string */
                    function firstChar(string $s) {
                      return empty($s) ? false : $s[0];
                    }

                    if (true !== firstChar("sdf")) {}',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'preventAlwaysImpossibleComparisonToFalse' => [
                'code' => '<?php
                    function firstChar(string $s) : string { return $s; }

                    if (false === firstChar("sdf")) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'preventAlwaysPossibleComparisonToFalse' => [
                'code' => '<?php
                    function firstChar(string $s) : string { return $s; }

                    if (false !== firstChar("sdf")) {}',
                'error_message' => 'RedundantCondition',
            ],
            'nullCoalesceImpossible' => [
                'code' => '<?php
                    function foo(?string $s) : string {
                        return ((string) $s) ?? "bar";
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'allowEmptyScalarAndNonEmptyScalarAssertions1' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function foo($value) : void {
                        if (\is_scalar($value)) {
                            if ($value) {
                                if (\is_scalar($value)) {}
                            } else {
                                echo $value;
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'allowEmptyScalarAndNonEmptyScalarAssertions2' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function foo($value) : void {
                        if (\is_scalar($value)) {
                            if ($value) {
                                echo $value;
                            } else {
                                if (\is_scalar($value)) {}
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'allowEmptyScalarAndNonEmptyScalarAssertions3' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function foo($value) : void {
                        if (\is_scalar($value)) {
                            if ($value) {
                                if ($value) {}
                            } else {
                                echo $value;
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'allowEmptyScalarAndNonEmptyScalarAssertions4' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function foo($value) : void {
                        if (\is_scalar($value)) {
                            if ($value) {
                                echo $value;
                            } else {
                                if (!$value) {}
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'catchRedundantConditionOnBinaryOpForwards' => [
                'code' => '<?php
                    class App {}

                    function test(App $app) : void {
                        if ($app || rand(0, 1)) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'nonEmptyString' => [
                'code' => '<?php
                    /**
                     * @psalm-param non-empty-string $name
                     */
                    function sayHello(string $name) : void {
                        echo "Hello " . $name;
                    }

                    function takeInput() : void {
                        if (isset($_GET["name"]) && is_string($_GET["name"])) {
                            $name = trim($_GET["name"]);
                            sayHello($name);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'getClassCannotBeStringEquals' => [
                'code' => '<?php
                    function foo(Exception $e) : void {
                        if (get_class($e) == "InvalidArgumentException") {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'falsyValuesInIf' => [
                'code' => '<?php
                    if (0) {
                        echo 123;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'BooleanNotOfAlwaysTruthyisFalse' => [
                'code' => '<?php
                    class a
                    {
                        public function fluent(): self
                        {
                            return $this;
                        }
                    }

                    $a = new a();
                    if (!$a->fluent()) {
                        echo "always";
                    }
                    ',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'nonStrictConditionTruthyFalsy' => [
                'code' => '<?php
                    /**
                     * @param array|null $arg
                     * @return void
                     */
                    function foo($arg) {
                        if ($arg) {
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'nonStrictConditionTruthyFalsyNegated' => [
                'code' => '<?php
                    /**
                     * @param array|null $arg
                     * @return void
                     */
                    function foo($arg) {
                        if (!$arg) {
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'nonStrictConditionTruthyFalsyFuncCall' => [
                'code' => '<?php
                    /**
                     * @param array|null $arg
                     * @return void
                     */
                    function foo($arg) {
                        if (bar($arg)) {
                        }
                    }

                    /**
                     * @param mixed $arg
                     * @return array|null
                     */
                    function bar($arg) {}',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'nonStrictConditionTruthyFalsyFuncCallNegated' => [
                'code' => '<?php
                    /**
                     * @param array|null $arg
                     * @return void
                     */
                    function foo($arg) {
                        if (!bar($arg)) {
                        }
                    }

                    /**
                     * @param mixed $arg
                     * @return array|null
                     */
                    function bar($arg) {}',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'redundantConditionForNonEmptyString' => [
                'code' => '<?php

                    /**
                     * @param non-empty-string $c
                     */
                    function c(string $c): void {
                        if ($c) {
                          if ($c) {
                              echo "hello";
                          }
                      }
                    }
                    ',
                'error_message' => 'RedundantCondition',
            ],
            'impossibleConditionWithReference' => [
                'code' => '<?php
                    /** @param mixed $foo */
                    function foobar($foo): bool
                    {
                        $bar = &$foo;
                        return is_string($foo) && $bar === true;
                    }
                ',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'redundantConditionWithReference' => [
                'code' => '<?php
                    function foobar(string $foo): bool
                    {
                        $bar = &$foo;
                        return is_string($foo) && is_string($bar);
                    }
                ',
                'error_message' => 'RedundantCondition',
            ],
            'looseComparisonOfACallableWithAnEmptyArrayIsImpossible' => [
                'code' => '<?php
                    function f(callable $c): void {
                        if ($c == []) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29',
            ],
            'looseComparisonOfAnObjectWithAnEmptyArrayIsAlwaysTruthy' => [
                'code' => '<?php
                    final class A {}

                    function f(A $a): void {
                        if ($a != []) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29 - Type A for $a is never falsy',
            ],
            'looseComparisonOfNonEmptyMixedWithAnEmptyArrayIsImpossible' => [
                'code' => '<?php
                    /** @param non-empty-mixed $m */
                    function f($m): void {
                        if ($m == []) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'looseComparisonOfNullWithAnEmptyArrayIsRedundant' => [
                'code' => '<?php
                    $n = null;
                    if ($n == []) {}',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'looseComparisonOfAStringWithAnEmptyArrayIsImpossible' => [
                'code' => '<?php
                    function f(string $s): void {
                        if ($s == []) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Type string for $s is never array',
            ],
            'literalIntGreaterThanComparisonIsImpossible' => [
                'code' => '<?php
                    $i = 0;
                    if ($i > 1) {
                        echo $i;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'andWhoseRightSideReassignsAnObjectForgetsAnOrredClauseOfTheLeftOneOnItsProperty' => [
                'code' => '<?php
                    final class P {
                        public ?string $r = null;
                    }

                    final class A {
                        public P $p;

                        public function __construct() {
                            $this->p = new P();
                        }
                    }

                    function test(A $o, bool $b): int {
                        if (($o->p->r !== null || $b) && ($o->p = new P()) instanceof P) {
                            if (!$b) {
                                return strlen($o->p->r);
                            }
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ternaryElseOfAndDoesNotKnowVarAssignedInCondition' => [
                'code' => '<?php
                    function getData(): ?array { return null; }
                    function check(): bool { return true; }
                    $r = (check() && ($data = getData()) !== null) ? 1 : $data;',
                // assigned only when check() is true, so possibly undefined
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'ifBodyOfNegatedAndDoesNotKnowVarAssignedInCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        if (!($a !== null && ok($b = next_id($a)))) {
                            return $b;
                        }
                        return 0;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'ifBodyOfNegatedAndForgetsWhatItsLeftTestedOfAVarItsRightReassigns' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function takesString(string $s): void { echo $s; }
                    function run(?string $tag): void {
                        if (!(($has = $tag !== null) && ($tag = get()) !== null)) {
                            if ($has) {
                                takesString($tag);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ifBodyOfNegatedAndForgetsWhatItsLeftTestedOfAVarATernaryMayReassign' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }
                    function takesString(string $s): void { echo $s; }
                    function run(?string $tag, bool $x): void {
                        if (!(($has = $tag !== null) && ($x ? ($tag = get()) !== null : false))) {
                            if ($has) {
                                takesString($tag);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ifBodyOfNegatedAndDoesNotKnowTheFunctionItChecked' => [
                'code' => '<?php
                    function run(bool $y): void {
                        if (!(function_exists("missing_function") && $y)) {
                            missing_function();
                        }
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'ifBodyOfNegatedAndDoesNotKnowTheFunctionsADynamicCheckMayFind' => [
                'code' => '<?php
                    function run(string $name, bool $y): void {
                        if (!(function_exists($name) && $y)) {
                            missing_function();
                        }
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'ifBodyOfNegatedAndDoesNotKnowTheConstantItChecked' => [
                'code' => '<?php
                    function run(bool $y): void {
                        if (!(defined("MISSING_CONSTANT") && $y)) {
                            var_dump(MISSING_CONSTANT);
                        }
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'ifBodyOfNegatedAndDoesNotKnowTheInterfaceItChecked' => [
                'code' => '<?php
                    function run(bool $y): void {
                        if (!(interface_exists("MissingInterface") && $y)) {
                            echo MissingInterface::class;
                        }
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'ifBodyOfNegatedAndDoesNotKnowTheFileItChecked' => [
                'code' => '<?php
                    function run(bool $y): void {
                        if (!(!file_exists("missing_file.php") && $y)) {
                            require "missing_file.php";
                        }
                    }',
                'error_message' => 'MissingFile',
            ],
            'mixedVarTestedByAConditionThatMayAssignAnotherVarIsReported' => [
                'code' => '<?php
                    function run(array $row): void {
                        $file = $row["file"];
                        $n = null;
                        if (!$file || ($row === [] ? ($n = rand(0, 1)) === 0 : false)) {
                            return;
                        }
                        echo $n === null ? "skipped" : $n;
                    }',
                'error_message' => 'MixedAssignment',
            ],
            'elseOfNegatedOrDoesNotKnowVarAssignedInCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        if (!($a === null || !ok($b = next_id($a)))) {
                            return 0;
                        } else {
                            return $b;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'bodyOfAnOrComparedWithTrueDoesNotKnowVarAssignedInIt' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): int {
                        if (true === ($a === null || !ok($b = next_id($a)))) {
                            return $b;
                        }
                        return 0;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'elseOfAnOrOfAnIntComparedWithTrueDoesNotKnowVarAssignedInIt' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(int $m, ?int $a): int {
                        if (true === ($m ?: ($a === null || !ok($b = next_id($a))))) {
                            return 0;
                        }
                        return $b;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'rightOfAndDoesNotKnowVarAssignedInTheOrOnItsLeft' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): bool {
                        return ($a === null || !ok($b = next_id($a))) && ok($b);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'rightOfAndDoesNotKnowVarAssignedInTheNegatedAndOnItsLeft' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): bool {
                        return !($a !== null && ok($b = next_id($a))) && ok($b);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'nativeTypeOfVarAssignedInTheNegatedOrOnTheLeftOfAnAndIsNotADocblockType' => [
                'code' => '<?php
                    final class A { public function next(): ?A { return rand(0, 1) ? new A : null; } }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(?A $a): bool {
                        return !($a === null || ($b = $a->next()) === null) && $b === null;
                    }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'nativeTypeOfVarAssignedInTheNegatedOrOfALoopConditionIsNotADocblockType' => [
                'code' => '<?php
                    final class A { public function next(): ?A { return rand(0, 1) ? new A : null; } }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(?A $a): void {
                        while (!($a === null || ($b = $a->next()) === null)) {
                            if ($b === null) {
                                echo "null";
                            }
                            $a = find();
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'nativeTypeOfVarAssignedInTheNegatedOrOfAnIfIsNotADocblockType' => [
                'code' => '<?php
                    final class A { public function next(): ?A { return rand(0, 1) ? new A : null; } }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(?A $a): void {
                        if (!($a === null || ($b = $a->next()) === null)) {
                            if ($b === null) {
                                echo "null";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'loopBodyDoesNotKnowVarAssignedInTheOrOfItsCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): void {
                        while ($a === null || ok($b = next_id($a))) {
                            echo $b;
                            $a = null;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'codeAfterALoopDoesNotKnowVarAssignedInNegatedOrCondition' => [
                'code' => '<?php
                    function next_id(int $id): int { return $id + 1; }
                    function ok(int $id): bool { return $id > 5; }
                    function run(?int $a): void {
                        while (!($a === null || ok($b = next_id($a)))) {
                            $a = null;
                        }
                        echo $b;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedOnTheRightOfAnAndMayBeNullWhereAnotherOperandIsFalse' => [
                'code' => '<?php
                    final class A { public int $v = 1; }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(bool $c, bool $d): bool {
                        $a = new A;
                        return ($c && ($a = find()) === null && $d) || $a->v === 1;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'varAssignedOnTheRightOfAnAndMayBeNullWhereTheAndIsFalse' => [
                'code' => '<?php
                    final class A { public int $v = 1; }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(bool $c): bool {
                        $a = new A;
                        return ($c && ($a = find()) !== null) || $a->v === 1;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'varAssignedOnTheRightOfAnAndKeepsItsEarlierNullWhereTheAndIsFalse' => [
                'code' => '<?php
                    final class A { public int $v = 1; }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(bool $c, ?A $a): bool {
                        return ($c && ($a = find()) === null) || $a->v === 1;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'varAssignedOnTheRightOfAnAndMayBeUndefinedWhereTheAndIsFalse' => [
                'code' => '<?php
                    final class A { public int $v = 1; }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(bool $c): bool {
                        return ($c && ($a = find()) === null) || $a->v === 1;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedOnTheRightOfAnAndMayBeNullAfterAnIfThatGoesOn' => [
                'code' => '<?php
                    final class A { public int $v = 1; }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(bool $c): int {
                        $a = new A;
                        if ($c && ($a = find()) === null) {
                            echo "none";
                        }
                        return $a->v;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'varAssignedOnTheRightOfAnAndMayBeNullThroughAReference' => [
                'code' => '<?php
                    final class A { public int $v = 1; }
                    function find(): ?A { return rand(0, 1) ? new A : null; }
                    function run(bool $c): int {
                        $a = new A;
                        $r = &$a;
                        if ($c && ($a = find()) !== null && ($r = find()) !== null) {
                            return 1;
                        }
                        return $a->v;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'orWhoseLeftSideIsAConjunctionAndRightSideReassignsAVariableKeepsTheLeftNullable' => [
                'code' => '<?php
                    function fetch(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    function check(?int $a, ?int $b): int {
                        if (($b === null && $a === null) || ($a = fetch()) !== null) {
                            return 0;
                        }

                        return $b;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'orWhoseRightSideHasAClosureThatAssignsTheVariableByReference' => [
                'code' => '<?php
                    function call(callable $c): bool {
                        return $c() > 0;
                    }

                    function check(?int $x): int {
                        if ($x === null || call(function () use (&$x) { $x = null; return 1; })) {
                            throw new Exception();
                        }

                        return $x;
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'smallerComparisonWithCountOnTheRightIsRedundant' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $a */
                    function f(array $a): void {
                        if (0 < count($a)) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Type non-empty-list<int> for $a is always non-empty-countable',
            ],
            'smallerOrEqualComparisonWithCountOnTheRightNeverHolds' => [
                'code' => '<?php
                    /** @param array<never, never> $a */
                    function f(array $a): void {
                        if (2 <= count($a)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Type array<never, never> for $a is never has-at-least-2',
            ],
            'smallerComparisonOfTwoKnownCountsNeverHolds' => [
                'code' => '<?php
                    /**
                     * @param array{int, int} $pair
                     * @param array{} $none
                     */
                    function f(array $pair, array $none): void {
                        if (count($pair) < count($none)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'greaterComparisonOfAKnownStringLengthWithCountOnTheRightIsRedundant' => [
                'code' => '<?php
                    /**
                     * @param array{int, int} $pair
                     * @param array{} $none
                     */
                    function f(array $pair, array $none): void {
                        if (strlen("abc") > count($pair)) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'smallerOrEqualComparisonOfAKnownStringLengthWithCountOnTheRightNeverHolds' => [
                'code' => '<?php
                    /**
                     * @param array{int, int} $pair
                     * @param array{} $none
                     */
                    function f(array $pair, array $none): void {
                        if (strlen("abc") <= count($pair)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'greaterComparisonWithIntOnTheLeftIsRedundant' => [
                'code' => '<?php
                    $x = rand(0, 3);
                    if (5 > $x) {}',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Type int<0, 3> for $x is always < 5',
            ],
            'smallerOrEqualComparisonWithIntOnTheLeftNeverHolds' => [
                'code' => '<?php
                    $x = rand(0, 3);
                    if (10 <= $x) {}',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Type int<0, 3> for $x is never >= 10',
            ],
            'isStringOfADocblockScalarTwiceIsARedundantCondition' => [
                'code' => '<?php
                    /** @param scalar $x */
                    function f($x): void {
                        if (is_string($x)) {
                            if (is_string($x)) {}
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'isIntOfADocblockNonEmptyScalarTwiceIsARedundantCondition' => [
                'code' => '<?php
                    /** @param non-empty-scalar $x */
                    function f($x): void {
                        if (is_int($x)) {
                            if (is_int($x)) {}
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'isBoolOfADocblockEmptyScalarTwiceIsARedundantCondition' => [
                'code' => '<?php
                    /** @param empty-scalar $x */
                    function f($x): void {
                        if (is_bool($x)) {
                            if (is_bool($x)) {}
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'isBoolAfterIsNumericOfADocblockEmptyScalarDoesNotContainTheType' => [
                'code' => '<?php
                    /** @param empty-scalar $x */
                    function f($x): void {
                        if (is_numeric($x)) {
                            if (is_bool($x)) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'comparisonWithAConstantThatIsFalseNarrowsTheElseBranch' => [
                'code' => '<?php
                    const NO = false;

                    function f(?string $s): string {
                        if (is_string($s) === NO) {
                            return "";
                        }

                        return $s ?? "";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32',
            ],
            'comparisonOfABoolConstantWithTheLiteralKeepsTheConstantAsTheSubject' => [
                'code' => '<?php
                    const NO = false;

                    if (NO === true) {}',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25'
                    . ' - false does not contain true',
            ],
        ];
    }
}
