<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function array_map;
use function hrtime;
use function implode;
use function range;

use const DIRECTORY_SEPARATOR;

final class SwitchTypeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testRepeatedEmptyCaseIsTheOnlyRedundantOne(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function f(int $x): void {
                    switch ($x) {
                        case 1:
                            echo "a";
                        case 1:
                        case 2:
                            echo "b";
                            break;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame([6], array_column(IssueBuffer::getIssuesDataForFile($file_path), 'line_from'));
    }

    public function testSwitchTrueSplitFallthroughReportsRiskyTruthinessOnlyOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function f(?string $s, bool $b): void {
                    switch (true) {
                        case $s:
                        case $b:
                            echo "a";
                            break;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['RiskyTruthyFalsyComparison'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testVariablesAreDefinedAfterASwitchWithAnImpossibleDefault(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                enum Type { case A; case B; }

                function f(Type $input): string {
                    switch ($input) {
                        case Type::A:
                            $output = "A";
                            break;
                        case Type::B:
                            $output = "B";
                            break;
                        default:
                            $output = "new type";
                    }

                    return $output;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['ParadoxicalCondition'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testGroupOfImpossibleCasesIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @param bool|null $a */
                function nonNumericStrings($a): string {
                    if (is_bool($a)) {
                        return "bool";
                    }
                    switch ($a) {
                        case "on":
                        case "yes":
                            return "on";
                    }
                    return "auto";
                }

                /** @param 1|2 $a */
                function withStatements(int $a): void {
                    switch ($a) {
                        case 5:
                            echo 5;
                        case 6:
                            echo 6;
                        case 7:
                            echo 7;
                    }
                }

                /** @param 1|2 $a */
                function looselyCompared(int $a): void {
                    switch ($a) {
                        case "5":
                        case "6":
                            echo 6;
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            [
                "8 DocblockTypeContradiction: 'on' does not contain null",
                '18 DocblockTypeContradiction: 5 does not contain 1|2',
                '20 DocblockTypeContradiction: 6 does not contain 1|2',
                '30 DocblockTypeContradiction: Docblock-defined type never for $a is never ~string(5)',
            ],
            array_map(
                static fn(IssueData $issue): string =>
                    $issue->line_from . ' ' . $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testGroupOfHundredsOfCasesFallingThroughIsAnalysedQuickly(): void
    {
        $labels = array_map(static fn(int $i): string => '"k' . $i . '"', range(0, 199));

        $this->addFile(
            'somefile.php',
            '<?php
                function f(string $s): int {
                    switch ($s) {
                        case ' . implode(":\ncase ", $labels) . ':
                            /** @psalm-check-type-exact $s = ' . implode('|', $labels) . ' */;
                            return 1;
                    }

                    return 0;
                }',
        );

        $start = hrtime(true);
        $this->analyzeFile('somefile.php', new Context());
        $nanoseconds = hrtime(true) - $start;

        // the labels before each label used to be analysed again for it: tens of seconds
        $this->assertLessThan(5_000_000_000, $nanoseconds);
    }

    /**
     * Sixty `case "kN": return N;` (N from 0), the first ones with a group and a fall-through
     *
     * @psalm-pure
     */
    private static function sixtyReturningCases(): string
    {
        $cases = array_map(static fn(int $i): string => 'case "k' . $i . '": return ' . $i . ";\n", range(0, 59));
        $cases[3] = "case \"k3\": case \"k4\": return 3;\n";
        $cases[4] = '';
        $cases[5] = "case \"k5\":\n";

        return implode('', $cases);
    }

    /**
     * @return non-empty-string
     * @psalm-pure
     */
    private static function sixtyFourLabels(): string
    {
        return implode('|', array_map(static fn(int $i): string => '"k' . $i . '"', range(0, 63)));
    }

    public function testDefaultAfterMoreThanFiftyCasesKnowsTheyDidNotMatch(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param ' . self::sixtyFourLabels() . ' $s */
                function f(string $s): int {
                    switch ($s) {
                        ' . self::sixtyReturningCases() . '
                        default:
                            /** @psalm-check-type-exact $s = "k60"|"k61"|"k62"|"k63" */;
                            return -1;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCodeAfterMoreThanFiftyReturningCasesKnowsTheyDidNotMatch(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param ' . self::sixtyFourLabels() . ' $s */
                function f(string $s): int {
                    switch ($s) {
                        ' . self::sixtyReturningCases() . '
                    }

                    /** @psalm-check-type-exact $s = "k60"|"k61"|"k62"|"k63" */;
                    return -1;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testConditionOfACaseAfterMoreThanFiftyCasesKnowsTheyDidNotMatch(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param "k60"|"k61"|"k62"|"k63" $s */
                function g(string $s): string {
                    return $s;
                }

                /** @param ' . self::sixtyFourLabels() . ' $s */
                function f(string $s): int {
                    switch ($s) {
                        ' . self::sixtyReturningCases() . '
                        case g($s):
                            return -1;
                    }

                    return -2;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCaseAfterMoreThanFiftyCasesCombinesTheirNegationsWithTheClausesBefore(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                function f(string $s, bool $b): int {
                    if ($s !== "k0" && !$b) {
                        return -1;
                    }

                    switch ($s) {
                        ' . self::sixtyReturningCases() . '
                        case "k60":
                            /** @psalm-check-type-exact $b = true */;
                            return 60;
                    }

                    return -2;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testLabelRepeatedAfterMoreThanFiftyCasesIsParadoxical(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function f(string $s): int {
                    switch ($s) {
                        ' . self::sixtyReturningCases() . '
                        case "k1":
                            return -1;
                    }

                    return -2;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['ParadoxicalCondition'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testCaseAssigningTheSwitchVariableAfterMoreThanFiftyCasesForgetsTheirNegations(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @return "k0"|"k1" */
                function g(): string {
                    return "k1";
                }

                /** @param ' . self::sixtyFourLabels() . ' $s */
                function f(string $s): int {
                    switch ($s) {
                        ' . self::sixtyReturningCases() . '
                        case ($s = g()):
                            return -1;
                        case "k0":
                            /** @psalm-check-type-exact $s = "k0" */;
                            return -2;
                    }

                    return -3;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'variableOnlySomeCasesDefineKeepsItsType' => [
                'code' => '<?php
                    function g(int $i): void {
                        switch ($i) {
                            case 1:
                                $s = "a";
                                break;
                        }

                        /** @psalm-check-type-exact $s? = \'a\' */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'switchTrueWhoseCasesLeaveNarrowsWhatTheyTestAfterIt' => [
                'code' => '<?php
                    /** @param array{k?: string} $offset */
                    function leaving(?string $null, ?DateTime $object, array $offset, int|string|null $several): int {
                        switch (true) {
                            case $null === null:
                                return 0;
                            case !$object instanceof DateTime:
                                throw new Exception();
                            case !isset($offset["k"]):
                                return 1;
                            case $several === null:
                            case is_int($several):
                                return 2;
                        }

                        return strlen($null . $object->format("Y") . $offset["k"] . $several) + strlen($several);
                    }

                    /** @param list<?string> $strings */
                    function inALoop(array $strings): void {
                        foreach ($strings as $string) {
                            switch (true) {
                                case $string === null:
                                    continue 2;
                            }

                            echo strlen($string);
                        }
                    }

                    final class Holder {
                        public ?string $property = null;

                        public function length(): int {
                            switch (true) {
                                case $this->property === null:
                                    return 0;
                            }

                            return strlen($this->property);
                        }
                    }

                    function length(string $s): int {
                        return strlen($s);
                    }

                    function byType(int|string|null $value): int {
                        switch (gettype($value)) {
                            case "NULL":
                                return 0;
                            case "integer":
                                return 1;
                        }

                        return length($value);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchTrueWhoseCasesLeaveKeepsWhatRelatesItsVariablesAfterIt' => [
                'code' => '<?php
                    function f(?string $a, ?string $b): int {
                        switch (true) {
                            case $a === null && $b === null:
                                return 0;
                        }

                        return $a === null ? strlen($b) : strlen($a);
                    }',
            ],
            'switchWhoseCasesGoOnNarrowsOnlyWhatTheyAllReplace' => [
                'code' => '<?php
                    function getInt(): ?int { return rand(0, 1) ? 5 : null; }
                    function getMixed(): mixed { return rand(0, 1) ? 5 : null; }
                    final class Holder { public ?int $property = null; }

                    $replaced = getInt();
                    switch ($replaced) {
                        case null:
                            $replaced = "a";
                            break;
                    }

                    $holder = new Holder();
                    $holder->property = getInt();
                    switch ($holder->property) {
                        case null:
                            $holder->property = 1;
                            break;
                    }
                    $property = $holder->property;

                    $kept = getInt();
                    switch ($kept) {
                        case null:
                            echo "a";
                            break;
                    }

                    $kept_by_one = getInt();
                    switch (true) {
                        case rand(0, 1) === 1:
                            break;
                        case $kept_by_one === null:
                            $kept_by_one = "a";
                            break;
                    }

                    $mixed = getMixed();
                    switch ($mixed) {
                        case null:
                            break;
                    }',
                'assertions' => [
                    '$replaced===' => "'a'|int",
                    '$property===' => 'int',
                    '$kept===' => 'int|null',
                    '$kept_by_one===' => "'a'|int|null",
                    '$mixed===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'caseEndingWithACallThatNeverReturnsLeavesTheSwitch' => [
                'code' => '<?php
                    function fail(): never { throw new Exception(); }

                    function byDefault(int $x): int {
                        switch ($x) {
                            case 1:
                                $a = 1;
                                break;
                            case 2:
                                $a = 2;
                                break;
                            default:
                                fail();
                        }

                        return $a;
                    }

                    function forNull(?int $x): int {
                        switch ($x) {
                            case null:
                                fail();
                        }

                        return $x;
                    }

                    function beforeABreak(?int $x): int {
                        switch ($x) {
                            case null:
                                fail();
                                break;
                        }

                        return $x;
                    }

                    function inEveryBranch(int $x, bool $b): int {
                        switch ($x) {
                            case 1:
                                $a = 1;
                                break;
                            default:
                                if ($b) {
                                    fail();
                                } else {
                                    throw new Exception();
                                }
                        }

                        return $a;
                    }

                    function afterANestedBreakAndBeforeABreak(int $x, bool $b): int {
                        switch ($x) {
                            case 1:
                                $a = 1;
                                break;
                            default:
                                if ($b) {
                                    $a = 2;
                                    break;
                                }
                                fail();
                                break;
                        }

                        return $a;
                    }

                    function impossibleDefault(bool $x): int {
                        switch ($x) {
                            case true:
                                return 1;
                            case false:
                                return 2;
                            default:
                                fail();
                        }
                    }

                    function afterANestedBreak(int $x, bool $b): int {
                        switch ($x) {
                            case 1:
                                $a = 1;
                                break;
                            default:
                                if ($b) {
                                    $a = 2;
                                    break;
                                }
                                fail();
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnevaluatedCode'],
                'php_version' => '8.1',
            ],
            'switchTrueWhoseCasesLeaveDoesNotNarrowWhatItsConditionsChange' => [
                'code' => '<?php
                    function getInt(): ?int { return rand(0, 1) ? 5 : null; }

                    final class Holder {
                        public ?int $property = null;

                        public function reset(): bool {
                            $this->property = getInt();
                            return false;
                        }
                    }

                    $holder = new Holder();
                    $holder->property = getInt();
                    $s = getInt();
                    $t = getInt();

                    switch (true) {
                        case $s === null:
                        case $t === null:
                            exit;
                        case ($s = getInt()) === 1:
                            exit;
                        case $holder->property === null:
                            exit;
                        case $holder->reset():
                            exit;
                    }

                    $property = $holder->property;',
                'assertions' => [
                    '$t===' => 'int',
                    '$property===' => 'int|null',
                ],
            ],
            'switchLeftByAGotoIsNotOnlyLeftWhereNoCaseMatches' => [
                'code' => '<?php
                    function fail(): never { throw new Exception(); }

                    function gotoOrThrow(?int $x, bool $b): string {
                        switch (true) {
                            case $x === null:
                                if ($b) {
                                    goto end;
                                }
                                throw new Exception();
                        }
                        end:
                        /** @psalm-check-type-exact $x = int|null */
                        return $x === null ? "null" : "int";
                    }

                    function gotoOrFail(?int $x, bool $b): string {
                        switch (true) {
                            case $x === null:
                                if ($b) {
                                    goto end;
                                }
                                fail();
                        }
                        end:
                        return $x === null ? "null" : "int";
                    }

                    function gotoBeforeALeavingCase(?int $x, ?int $y): string {
                        switch (true) {
                            case $x === null:
                                goto end;
                            case $y === null:
                                return "";
                        }
                        end:
                        return $x === null ? "null" : "int";
                    }

                    function gotoInACaseThatReplacesTheVariable(?int $x, bool $b): string {
                        switch ($x) {
                            case null:
                                if ($b) {
                                    goto end;
                                }
                                $x = 1;
                                break;
                        }
                        end:
                        return $x === null ? "null" : "int";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'variableIsDefinedAfterASwitchWhoseOtherCasesJumpBackBeforeIt' => [
                'code' => '<?php
                    function f(int $i): int {
                        $n = "a";
                        start:
                        switch ($i) {
                            case 1:
                                $y = 1;
                                break;
                            case 2:
                                $n = 5;
                                goto start;
                            default:
                                if (rand(0, 1)) {
                                    goto start;
                                }
                                throw new Exception();
                        }
                        /** @psalm-check-type-exact $n = "a"|5 */
                        return $y;
                    }',
            ],
            'switchWhoseConditionsWriteThroughAReferenceOrAGlobalDoesNotNarrowIt' => [
                'code' => '<?php
                    function getInt(): ?int { return rand(0, 1) ? 5 : null; }
                    function setNull(?int &$x): bool { $x = null; return false; }
                    function resetGlobal(): bool { global $g; $g = null; return false; }

                    function assigned(): void {
                        foreach ([1, 2] as $_) {
                            $x = getInt();
                            $r = &$x;
                            switch (true) {
                                case $x === null:
                                    continue 2;
                                case ($r = getInt()) === 3:
                                    continue 2;
                            }
                            if ($x === null) {
                                echo "reachable";
                            }
                        }
                    }

                    function passed(): void {
                        foreach ([1, 2] as $_) {
                            $x = getInt();
                            $r = &$x;
                            switch (true) {
                                case $x === null:
                                    continue 2;
                                case setNull($r):
                                    continue 2;
                            }
                            if ($x === null) {
                                echo "reachable";
                            }
                        }
                    }

                    function byACall(): void {
                        global $g;
                        if (!is_int($g) && $g !== null) {
                            return;
                        }
                        switch (true) {
                            case $g === null:
                                return;
                            case resetGlobal():
                                return;
                        }
                        if ($g === null) {
                            echo "reachable";
                        }
                    }

                    function replacedOrReset(): void {
                        global $g;
                        if (!is_int($g) && $g !== null) {
                            return;
                        }
                        switch ($g) {
                            case null:
                                $g = 1;
                                break;
                            case resetGlobal() ? 1 : 2:
                                $g = 3;
                                break;
                        }
                        if ($g === null) {
                            echo "reachable";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'globalOfTheFileACaseConditionResetsIsNotNarrowed' => [
                'code' => '<?php
                    function getInt(): ?int { return rand(0, 1) ? 5 : null; }
                    function resetGlobal(): bool { global $g; $g = null; return false; }

                    $g = getInt();
                    switch (true) {
                        case $g === null:
                            exit;
                        case resetGlobal():
                            exit;
                    }
                    if ($g === null) {
                        echo "reachable";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'switchWhoseConditionsWriteOutOfSightIsExhaustive' => [
                'code' => '<?php
                    function getBool(): bool { return rand(0, 1) === 1; }
                    function setBool(bool &$x): bool { $x = getBool(); return false; }
                    function readsGlobal(): bool { global $g; return $g === 5; }

                    function writesFirst(bool $b): int {
                        $a = getBool();
                        $r = &$a;
                        switch (true) {
                            case setBool($r):
                                $z = 5;
                                break;
                            case $a && $b:
                                $z = 1;
                                break;
                            case $a && !$b:
                                $z = 2;
                                break;
                            case !$a:
                                $z = 3;
                                break;
                        }

                        return $z;
                    }

                    function onlyReads(bool $b): int {
                        global $g;
                        if (!is_bool($g)) {
                            return 0;
                        }

                        switch (true) {
                            case $g && $b:
                                $z = 1;
                                break;
                            case readsGlobal():
                                $z = 5;
                                break;
                            case $g && !$b:
                                $z = 2;
                                break;
                            case !$g:
                                $z = 3;
                                break;
                        }

                        return $z;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'switchComparingWithAVariableItsConditionWritesThroughAReferenceDoesNotNarrow' => [
                'code' => '<?php
                    function getString(): ?string { return rand(0, 1) ? "a" : null; }
                    function setNull(?string &$x): bool { $x = null; return false; }

                    function f(?string $b): string {
                        $a = getString();
                        $r = &$a;
                        switch (true) {
                            case $a === null:
                                return "a";
                            case setNull($r):
                                return "b";
                            case $b !== $a:
                                return "c";
                        }

                        return $b === null ? "null" : "string";
                    }',
            ],
            'switchWhoseConditionsCallAMethodNarrowsWhatTheyTest' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        public function increment(): bool {
                            $this->n++;
                            return $this->n > 3;
                        }
                    }

                    function f(?Counter $a, ?Counter $b): int {
                        switch (true) {
                            case $a === null && $b === null:
                                return 0;
                            case $a !== null && $a->increment():
                                return 1;
                            case $a !== null:
                                return 2;
                        }

                        return $b->n;
                    }',
            ],
            'switchWhoseConditionsCompareWithAVariableTheyChangeDoesNotNarrow' => [
                'code' => '<?php
                    function setNull(?string &$x): bool { $x = null; return false; }

                    function assigned(?string $b, string $a, ?string $n): string {
                        switch (true) {
                            case ($a = $n) === "zz":
                                return "a";
                            case $b !== $a:
                                return "b";
                        }

                        return $b === null ? "null" : "string";
                    }

                    function passed(?string $b, ?string $a): string {
                        if ($a === null) {
                            return "";
                        }

                        switch (true) {
                            case setNull($a):
                                return "a";
                            case $b !== $a:
                                return "b";
                        }

                        return $b === null ? "null" : "string";
                    }

                    function throughAReference(?string $b, string $c): string {
                        $a = rand(0, 1) ? $c : null;
                        $r = &$a;
                        if ($a === null) {
                            return "";
                        }

                        switch (true) {
                            case setNull($r):
                                return "a";
                            case $b !== $a:
                                return "b";
                        }

                        return $b === null ? "null" : "string";
                    }',
            ],
            'switchDoesNotNarrowAVariableOnlyKnownThroughAnotherThatItsConditionWrites' => [
                'code' => '<?php
                    function setNull(?string &$x): bool { $x = null; return false; }

                    function f(?string $b, string $c): string {
                        $a = rand(0, 1) ? $c : null;
                        $r = &$a;
                        if ($a === null && $b === null) {
                            return "";
                        }

                        switch (true) {
                            case setNull($r):
                                return "a";
                            case $b !== null:
                                return "b";
                        }

                        return $a === null ? "null" : "string";
                    }',
            ],
            'switchOnAPropertyWithACallInACaseNarrowsIt' => [
                'code' => '<?php
                    final class Holder {
                        public ?string $property = null;

                        public function get(): string {
                            switch ($this->property) {
                                case null:
                                    return "";
                                case strtolower("A"):
                                    return "a";
                            }

                            return $this->property;
                        }
                    }',
            ],
            'switchOnAVariableWhoseConditionsWriteAnotherOutOfSightNarrowsIt' => [
                'code' => '<?php
                    function setNull(?string &$x): string { $x = null; return "c"; }

                    function f(?string $x, ?string $a): string {
                        $r = &$a;
                        switch ($x) {
                            case null:
                                return "a";
                            case setNull($r):
                                return "b";
                        }

                        return $x;
                    }',
            ],
            'switchOverAReferenceWhoseConditionsCallAFunctionIsExhaustive' => [
                'code' => '<?php
                    function parameter(int|string &$x): int {
                        switch (true) {
                            case is_int($x):
                                $a = 1;
                                break;
                            case is_string($x):
                                $a = 2;
                                break;
                        }

                        return $a;
                    }

                    /** @param list<int|string> $list */
                    function item(array $list): void {
                        foreach ($list as &$x) {
                            switch (true) {
                                case is_int($x):
                                    $a = 1;
                                    break;
                                case is_string($x):
                                    $a = 2;
                                    break;
                            }

                            echo $a;
                        }
                    }

                    /** @return "a"|"b" */
                    function getLabel(): string { return rand(0, 1) ? "a" : "b"; }

                    /** @param "a"|"b" $x */
                    function label(string &$x): int {
                        switch ($x) {
                            case getLabel():
                                return 0;
                            case "a":
                                return 1;
                            case "b":
                                return 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.0',
            ],
            'nestedSwitchThatBreaksOutOrNeverReturnsIsOnlyLeftByItsBreaks' => [
                'code' => '<?php
                    function fail(): never { throw new Exception(); }

                    function f(int $x, int $y, bool $b): int {
                        $a = null;
                        switch ($y) {
                            case 2:
                                $a = 2;
                                break;
                            default:
                                switch ($x) {
                                    default:
                                        if ($b) {
                                            $a = 1;
                                            break 2;
                                        }
                                        $a = 3;
                                        fail();
                                }
                                break;
                        }

                        /** @psalm-check-type-exact $a = 1|2 */
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnevaluatedCode'],
                'php_version' => '8.1',
            ],
            'mixedVariableACaseReplacesIsNotNarrowed' => [
                'code' => '<?php
                    function f(mixed $m): void {
                        switch ($m) {
                            case null:
                                $m = 1;
                                break;
                        }
                        if (!$m) {
                            echo "the string 0 does not match null";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringMapIsWrittenWithATemplateKeyAfterASwitchOnIt' => [
                'code' => '<?php
                    interface MockObject {}

                    abstract class TestCase {
                        /** @var class-string-map<T, T&MockObject> */
                        protected array $mocks = [];

                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T&MockObject
                         */
                        abstract protected function createMock(string $class): MockObject;

                        /**
                         * @template T of object
                         * @param class-string<T> $className
                         * @return T&MockObject
                         */
                        protected function createAutoMock(string $className): MockObject {
                            $mock = $this->createMock($className);

                            switch ($className) {
                                case ArrayObject::class:
                                    echo 1;
                                    break;
                                case ArrayIterator::class:
                                    echo 2;
                                    break;
                            }

                            $this->mocks[$className] = $mock;

                            return $mock;
                        }
                    }',
            ],
            'variableAssignedInACaseIsNotKeptAsItWasBeforeTheSwitch' => [
                'code' => '<?php
                    /** @param array{n: float} $a */
                    function f(array $a, int $i): void {
                        switch ($i) {
                            case 1:
                                $a = ["n" => 5];
                                break;
                        }

                        if (is_int($a["n"])) {
                            echo "assigned";
                        }
                    }',
            ],
            'arrayWrittenAtAnOffsetInACaseIsNotKeptAsItWasBeforeTheSwitch' => [
                'code' => '<?php
                    /** @param array{n: float} $a */
                    function f(array $a, int $i): void {
                        switch ($i) {
                            case 1:
                                $a["n"] = 5;
                                break;
                        }

                        if (is_int($a["n"])) {
                            echo "written";
                        }
                    }',
            ],
            'arrayWrittenAtANestedOffsetInACaseIsNotKeptAsItWasBeforeTheSwitch' => [
                'code' => '<?php
                    /** @param array{n: array{m: float}} $a */
                    function f(array $a, int $i): void {
                        switch ($i) {
                            case 1:
                                $a["n"]["m"] = 5;
                                break;
                        }

                        if (is_int($a["n"]["m"])) {
                            echo "written";
                        }
                    }',
            ],
            'switchOnAnOffsetOfAnArrayOrStringKeepsTheItemsOfTheArray' => [
                'code' => '<?php
                    /** @param list<list{int, string, int}|string> $tokens */
                    function test(array $tokens): void {
                        if (count($tokens) === 1) {
                            switch ($tokens[0][0]) {
                                case T_STRING:
                                    break;
                            }

                            test2($tokens);
                        }
                    }

                    /** @param list<list{int, string, int}|string> $_tokens */
                    function test2(array $_tokens): void {}',
            ],
            'offsetPassedByReferenceInACaseIsNotKeptAsItWasBeforeTheSwitch' => [
                'code' => '<?php
                    /** @param array{n: float} $a */
                    function f(array $a, int $i): void {
                        switch ($i) {
                            case 1:
                                settype($a["n"], "int");
                                break;
                        }

                        if (is_int($a["n"])) {
                            echo "written";
                        }
                    }',
            ],
            'variableSomeCasesDefineKeepsTheTypesOfEveryCase' => [
                'code' => '<?php
                    function g(int $i): void {
                        switch ($i) {
                            case 1:
                                $s = "a";
                                break;
                            case 2:
                                $s = 1;
                                break;
                        }

                        /** @psalm-check-type-exact $s? = \'a\'|1 */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'variableDefinedByALastCaseWithoutBreakKeepsItsType' => [
                'code' => '<?php
                    function g(int $i): void {
                        switch ($i) {
                            case 1:
                                $s = "a";
                                break;
                            case 2:
                                $s = 1;
                        }

                        /** @psalm-check-type-exact $s? = \'a\'|1 */;
                        if (isset($s) && $s === 1) {}
                    }',
            ],
            'variableDefinedBeforeANestedBreakOfACaseThatReturnsKeepsItsType' => [
                'code' => '<?php
                    function g(int $i): void {
                        switch ($i) {
                            case 1:
                                if (rand(0, 1)) {
                                    $s = "a";
                                    break;
                                }
                                return;
                        }

                        /** @psalm-check-type-exact $s? = \'a\' */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'variablePossiblyDefinedWithNoTypeBeforeTheSwitchStaysUntyped' => [
                'code' => '<?php
                    function f(int $n): void {
                        try {
                            echo $n;
                        } catch (Exception $e) {
                            $x = 1;
                        }

                        switch ($n) {
                            case 1:
                                $x = "s";
                                break;
                        }

                        if (isset($x) && $x === 1) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'variableACaseDefinesInANestedIfKeepsItsType' => [
                'code' => '<?php
                    function g(int $i): void {
                        switch ($i) {
                            case 1:
                                if (rand(0, 1)) {
                                    $s = "a";
                                    break;
                                }
                                $s = 1;
                                break;
                        }

                        /** @psalm-check-type-exact $s? = \'a\'|1 */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'switchOverGetClassOfFinalClassesIsExhaustive' => [
                'code' => '<?php
                    final class Bar {}
                    final class Baz {}

                    function test(Bar|Baz $instance): string {
                        switch (get_class($instance)) {
                            case Bar::class:
                                return "bar";

                            case Baz::class:
                                return "baz";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchOnGettypeWithAFunctionOfTheNamespaceNamedGettype' => [
                'code' => '<?php
                    namespace App;

                    function gettype(string $value): string { return $value; }

                    function text(int|string $value): string {
                        $type = \gettype($value);

                        switch ($type) {
                            case "string":
                                return $value;
                            default:
                                return "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeOfTheSameVariableOnBothBranchesNarrowsIt' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function foo(int|string $x): void {
                        $t = rand(0, 1) ? gettype($x) : gettype($x);

                        switch ($t) {
                            case "string":
                                takesString($x);
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchOverGetClassOfAClassThatIsNotFinalIsNotExhaustive' => [
                'code' => '<?php
                    final class Bar {}
                    class Baz {}

                    function test(Bar|Baz $instance): string {
                        switch (get_class($instance)) {
                            case Bar::class:
                                return "bar";

                            case Baz::class:
                                return "baz";
                        }

                        return "child of baz";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getDebugTypeOfTwoVariablesIsANonFalsyString' => [
                'code' => '<?php
                    $x = rand(0, 1) ? 1 : "a";
                    $y = rand(0, 1) ? 1.5 : [];
                    $t = rand(0, 1) ? get_debug_type($x) : get_debug_type($y);',
                'assertions' => [
                    '$t===' => 'non-falsy-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeOfThreeVariablesIsANonFalsyString' => [
                'code' => '<?php
                    $x = rand(0, 1) ? 1 : "a";
                    $y = rand(0, 1) ? 1.5 : [];
                    $z = rand(0, 1) ? null : true;
                    $t = rand(0, 1) ? gettype($x) : (rand(0, 1) ? gettype($y) : gettype($z));',
                'assertions' => [
                    '$t===' => 'non-falsy-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeAndGetDebugTypeOfTheSameVariableIsANonFalsyString' => [
                'code' => '<?php
                    $x = rand(0, 1) ? 1 : "a";
                    $t = rand(0, 1) ? gettype($x) : get_debug_type($x);',
                'assertions' => [
                    '$t===' => 'non-falsy-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeBesideOtherStringsIsAString' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nes(): string {
                        return "a";
                    }

                    $x = rand(0, 1) ? 1 : "a";
                    $nes = nes();
                    $s = (string) rand(0, 1);
                    $a = rand(0, 1) ? gettype($x) : $nes;
                    $b = rand(0, 1) ? $nes : gettype($x);
                    $c = rand(0, 1) ? gettype($x) : $s;',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                    '$b===' => 'non-empty-string',
                    '$c===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchCasesFallingThroughWithLooselyEqualLabelsAreNotRepeated' => [
                'code' => '<?php
                    function foo(string $a): void {
                        switch ($a) {
                            case "1":
                            case 1:
                            case "01":
                                echo "goodbye";
                        }
                    }',
            ],
            'switchCaseRepeatedInAnotherFallThroughGroupOfANestedSwitch' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {
                        switch ($a) {
                            case 1:
                                switch ($b) {
                                    case 1:
                                    case 2:
                                        echo "hello";
                                }
                            case 2:
                                echo "goodbye";
                        }
                    }',
            ],
            'continueTargetingALoopFromASwitchIsNotReported' => [
                'code' => '<?php
                    while (rand(0, 1)) {
                        foreach ([1, 2] as $i) {
                            switch ($i) {
                                case 1:
                                    foreach ([3, 4] as $j) {
                                        if ($j === 3) {
                                            continue;
                                        }
                                    }

                                    continue 2;
                                case 2:
                                    continue 3;
                            }
                        }
                    }',
            ],
            'switchOnNumericStringsComparesThemAsNumbers' => [
                'code' => '<?php
                    /** @param "01"|"1"|"x" $a */
                    function f(string $a): void {
                        switch ($a) {
                            case "1":
                                /** @psalm-check-type-exact $a = "01"|"1" */;
                                break;
                            default:
                                /** @psalm-check-type-exact $a = "x" */;
                        }
                    }

                    /** @param "a"|"b"|"c" $a */
                    function g(string $a): void {
                        switch ($a) {
                            case "a":
                                /** @psalm-check-type-exact $a = "a" */;
                                break;
                            case "b":
                                /** @psalm-check-type-exact $a = "b" */;
                                break;
                            default:
                                /** @psalm-check-type-exact $a = "c" */;
                        }
                    }',
            ],
            'groupedNumericStringCasesAreComparedAsNumbers' => [
                'code' => '<?php
                    /** @param "01"|"1"|"2"|"x" $a */
                    function f(string $a): void {
                        switch ($a) {
                            case "1":
                            case "2":
                                /** @psalm-check-type-exact $a = "01"|"1"|"2" */;
                                break;
                            default:
                                /** @psalm-check-type-exact $a = "x" */;
                        }
                    }',
            ],
            'groupedLiteralCasesNarrowTheirBodyAndTheCasesAfterThem' => [
                'code' => '<?php
                    const G = "g";

                    final class K {
                        const A = "ka";
                        const I = 7;
                    }

                    /** @param "a"|"b"|"c"|"d"|"e"|"g"|"ka" $s */
                    function f(string $s): void {
                        switch ($s) {
                            case "a":
                            case G:
                            case K::A:
                            case "b":
                                /** @psalm-check-type-exact $s = "a"|"b"|"g"|"ka" */;
                                break;
                            case "c":
                                /** @psalm-check-type-exact $s = "c" */;
                                break;
                            default:
                                /** @psalm-check-type-exact $s = "d"|"e" */;
                        }
                    }

                    function g(int $i): void {
                        switch ($i) {
                            case -1:
                            case 0:
                            case K::I:
                            case 3:
                                /** @psalm-check-type-exact $i = -1|0|3|7 */;
                                return;
                        }

                        /** @psalm-check-type-exact $i = int */;
                    }',
            ],
            'groupedCasesFallingThroughStatementsRunThemWhereTheirLabelsMatch' => [
                'code' => '<?php
                    function f(string $s): void {
                        $x = null;

                        switch ($s) {
                            case "a":
                                $x = 1;
                            case "b":
                            case "c":
                                /** @psalm-check-type-exact $x = 1|null */;
                                echo "c";
                            case "d":
                            case "e":
                                /** @psalm-check-type-exact $s = "a"|"b"|"c"|"d"|"e" */;
                                break;
                            case "f":
                                return;
                        }

                        /** @psalm-check-type-exact $x = 1|null */;
                    }',
            ],
            'switchTrueLastCaseOfAGroupIsAllThatIsLeft' => [
                'code' => '<?php
                    /** @param "a"|"b"|"c" $x */
                    function f(string $x): int {
                        switch (true) {
                            case $x === "a":
                                return 1;
                            case $x === "b":
                            case $x === "c":
                                /** @psalm-check-type-exact $x = "b"|"c" */;
                                return 2;
                        }
                    }',
            ],
            'switchTrueGroupNarrowsTheArrayOfTheOffsetsItsCasesTest' => [
                'code' => '<?php
                    /** @param array{o?: array{x?: int, y?: int}} $arr */
                    function nested(array $arr): int {
                        switch (true) {
                            case isset($arr["o"]["x"]):
                            case isset($arr["o"]["y"]):
                                return count($arr["o"]);
                            default:
                                return 0;
                        }
                    }

                    /** @param array{a?: int, b?: ?string} $arr */
                    function flat(array $arr): int {
                        switch (true) {
                            case isset($arr["a"]):
                            case isset($arr["b"]):
                                /** @psalm-check-type-exact $arr = array{a: int, b?: null|string}|array{b: string} */;
                                return count($arr);
                            default:
                                return 0;
                        }
                    }',
            ],
            'switchTrueGroupWhereEachCaseTestsAnotherTypeOfTheVariable' => [
                'code' => '<?php
                    function f(mixed $m): int {
                        switch (true) {
                            case is_int($m) && $m > 3:
                            case is_string($m) && $m !== "":
                            case is_array($m) && $m !== []:
                            case $m === null:
                                return 1;
                            default:
                                return 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchTrueGroupFallingIntoDefaultKnowsWhatTheEarlierCasesTested' => [
                'code' => '<?php
                    function f(?string $s): int {
                        switch (true) {
                            case $s === null:
                                return 2;
                            case strlen($s) > 3:
                            default:
                                return strlen($s);
                        }
                    }

                    function g(?DateTime $d, bool $b): int {
                        switch (true) {
                            case !$d:
                                return 2;
                            case $d->format("Y") === "2000":
                            case $b:
                            default:
                                return 1;
                        }
                    }',
            ],
            'switchTrueCaseReadAgainAfterAConditionOfTheGroupChangedIt' => [
                'code' => '<?php
                    final class A {
                        public bool $ready = false;

                        public function load(): bool {
                            $this->ready = (bool) rand(0, 1);
                            return (bool) rand(0, 1);
                        }

                        public function f(): int {
                            switch (true) {
                                case $this->ready:
                                case $this->load():
                                case $this->ready:
                                    return 1;
                                default:
                                    return 2;
                            }
                        }
                    }',
            ],
            'emptyCasesAfterACaseFallingThroughItsStatementsDoNotRunThem' => [
                'code' => '<?php
                    /** @param 1 $x */
                    function one(int $x): void {}

                    function f(int $x): void {
                        switch ($x) {
                            case 1:
                                one($x);
                            case 2:
                            case 3:
                            case 4:
                                /** @psalm-check-type-exact $x = 1|2|3|4 */;
                                break;
                        }
                    }',
            ],
            'groupedCasesOnAConditionThatWritesEvaluateItOnce' => [
                'code' => '<?php
                    function post(int $i): void {
                        switch ($i++) {
                            case 1:
                                echo "a";
                            case 2:
                                echo "b";
                                break;
                        }
                    }

                    function pre(int $i): void {
                        switch (--$i) {
                            case 1:
                                echo "a";
                            case 2:
                                echo "b";
                                /** @psalm-check-type-exact $i = 1|2 */;
                                break;
                        }
                    }

                    function add(int $i): void {
                        switch ($i += 2) {
                            case 1:
                                echo "a";
                            case 2:
                                echo "b";
                                /** @psalm-check-type-exact $i = 1|2 */;
                                break;
                        }
                    }

                    function assign(): void {
                        switch ($x = rand(0, 5)) {
                            case 1:
                                echo "a";
                            case 2:
                                echo "b";
                                /** @psalm-check-type-exact $x = 1|2 */;
                                break;
                        }
                    }

                    function nested(int $i): void {
                        switch ($i++ % 5) {
                            case 1:
                                echo "a";
                            case 2:
                                echo "b";
                                break;
                        }
                    }',
            ],
            'caseOnAPostIncrementedVariableNarrowsIt' => [
                'code' => '<?php
                    function post(int $i): void {
                        switch ($i++) {
                            case 1:
                                /** @psalm-check-type-exact $i = 2 */;
                                break;
                        }
                    }',
            ],
            'defaultFallingThroughInAPureFunction' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function f(int $i): int {
                        switch ($i) {
                            default:
                            case 1:
                                return 1;
                            case 2:
                                return 2;
                        }
                    }',
            ],
            'switchOnABoolWithBothValues' => [
                'code' => '<?php
                    function f(bool $b): int {
                        switch ($b) {
                            case true:
                                return 1;
                            case false:
                                return 2;
                        }
                    }

                    function g(?bool $b): int {
                        switch ($b) {
                            case null:
                                return 0;
                            case false:
                                return 1;
                            case true:
                                return 2;
                        }
                    }',
            ],
            'groupedCasesOnAPropertyAnOffsetOrACall' => [
                'code' => '<?php
                    final class P {
                        public string $p = "";
                        /** @var array{k: string} */
                        public array $arr = ["k" => ""];

                        public function q(): string {
                            return "";
                        }

                        public function onProperty(): void {
                            switch ($this->p) {
                                case "a":
                                case "b":
                                case "c":
                                    $p = $this->p;
                                    /** @psalm-check-type-exact $p = "a"|"b"|"c" */;
                                    return;
                            }

                            $p = $this->p;
                            /** @psalm-check-type-exact $p = string */;
                        }

                        public function onOffset(): void {
                            switch ($this->arr["k"]) {
                                case "a":
                                case "b":
                                case "c":
                                    $k = $this->arr["k"];
                                    /** @psalm-check-type-exact $k = "a"|"b"|"c" */;
                                    return;
                            }
                        }

                        public function onCall(): int {
                            switch ($this->q()) {
                                case "a":
                                case "b":
                                case "c":
                                    return 1;
                                case "d":
                                    return 2;
                            }

                            return 0;
                        }
                    }',
            ],
            'groupedCasesWithADefaultAmongThem' => [
                'code' => '<?php
                    /** @param "a"|"b"|"c"|"d"|"e" $s */
                    function f(string $s): void {
                        switch ($s) {
                            case "a":
                            default:
                            case "b":
                            case "c":
                                /** @psalm-check-type-exact $s = "a"|"b"|"c"|"d"|"e" */;
                                break;
                            case "d":
                                /** @psalm-check-type-exact $s = "d" */;
                        }
                    }',
            ],
            'groupedCasesAssigningInTheirLabelsAreComparedOneAfterTheOther' => [
                'code' => '<?php
                    final class A {
                        const L = "a";
                    }

                    final class B {
                        const L = "b";
                    }

                    function f(string $s): void {
                        switch ($s) {
                            case ($o = new A)::L:
                            case ($o = new B)::L:
                            case "c":
                                /** @psalm-check-type-exact $o = A|B */;
                        }
                    }',
            ],
            'assignmentInReturningCaseCondition' => [
                'code' => '<?php
                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(): void {
                        $x = 1;
                        switch (true) {
                            case ($x = "s") && c():
                                return;
                            default:
                                /** @psalm-check-type-exact $x = "s" */;
                                echo 1;
                        }
                        /** @psalm-check-type-exact $x = "s" */;
                        echo "after";
                    }',
            ],
            'assignmentInReturningCaseConditionWithoutDefault' => [
                'code' => '<?php
                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(): void {
                        $x = 1;
                        switch (true) {
                            case ($x = "s") && c():
                                return;
                        }
                        /** @psalm-check-type-exact $x = "s" */;
                        echo "after";
                    }',
            ],
            'assignmentInSecondCaseConditionAfterBreakingCase' => [
                'code' => '<?php
                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(bool $b): void {
                        $x = 1;
                        switch (true) {
                            case $b:
                                break;
                            case ($x = "s") && c():
                                return;
                            default:
                                /** @psalm-check-type-exact $x = "s" */;
                                echo 1;
                        }
                        /** @psalm-check-type-exact $x = 1|"s" */;
                        echo "after";
                    }',
            ],
            'assignmentInCaseConditionAfterFallthroughCase' => [
                'code' => '<?php
                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(int $v): void {
                        $x = 1;
                        switch (true) {
                            case $v === 1:
                                echo 1;
                            case ($x = "s") && c():
                                echo 2;
                            case $v === 3:
                                /** @psalm-check-type-exact $x = 1|"s" */;
                                return;
                        }
                    }',
            ],
            'assignmentInCaseConditionAfterFallthroughAssigningUndefinedBefore' => [
                'code' => '<?php
                    function g(): string {
                        return (string) random_int(0, 9);
                    }

                    function undefinedBefore(bool $a): void {
                        switch (true) {
                            case $a:
                                $y = "a";
                                // fallthrough
                            case ($y = g()) !== "":
                                echo $y;
                                return;
                        }
                    }',
            ],
            'assignmentInCaseConditionAfterFallthroughAssigningNullBefore' => [
                'code' => '<?php
                    function g(): string {
                        return (string) random_int(0, 9);
                    }

                    function nullBefore(bool $a): void {
                        $x = null;
                        switch (true) {
                            case $a:
                                $x = "a";
                                // fallthrough
                            case ($x = g()) !== "":
                                echo strlen($x);
                                return;
                        }
                    }',
            ],
            'assignmentInCaseConditionIsSeenThroughAReferenceAfterTheSwitch' => [
                'code' => '<?php
                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(): void {
                        $x = 1;
                        $r = &$x;
                        switch (true) {
                            case ($x = "s") && c():
                                return;
                        }
                        /** @psalm-check-type-exact $r = "s" */;
                        $r = "t";
                        /** @psalm-check-type-exact $x = "t" */;
                        echo $x;
                    }',
            ],
            'assignmentInCaseConditionIsSeenThroughAReferenceInALaterCase' => [
                'code' => '<?php
                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(): void {
                        $x = 1;
                        $r = &$x;
                        switch (true) {
                            case ($x = "s") && c():
                                return;
                            default:
                                /** @psalm-check-type-exact $r = "s" */;
                                $r = "u";
                                /** @psalm-check-type-exact $x = "u" */;
                                echo $x;
                        }
                    }',
            ],
            'assignmentsInCaseConditionsToAVariableAndItsReferenceKeepTheLastOne' => [
                'code' => '<?php
                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(): void {
                        $x = 0;
                        $r = &$x;
                        switch (true) {
                            case ($x = 1) && c():
                                return;
                            case ($r = 2) && c():
                                return;
                            case ($x = 3) && c():
                                return;
                        }
                        /** @psalm-check-type-exact $r = 3 */;
                        echo $x;
                    }',
            ],
            'assignmentInCaseConditionIsNarrowedWhereNoCaseMatches' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    function foo(): ?Foo {
                        return random_int(0, 1) ? new Foo : null;
                    }

                    function f(): void {
                        $x = new Foo;
                        switch (true) {
                            case ($x = foo()) === null:
                                return;
                        }
                        $x->bar();
                    }',
            ],
            'assignmentThatACaseConditionMaySkipIsNarrowedAfterTheSwitch' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    function foo(): ?Foo {
                        return random_int(0, 1) ? new Foo : null;
                    }

                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(): void {
                        $x = new Foo;
                        switch (true) {
                            case c() && ($x = foo()) === null:
                                return;
                        }
                        /** @psalm-check-type-exact $x = Foo */;
                        $x->bar();
                    }',
            ],
            'assignmentThatACaseConditionMaySkipIsNarrowedInLaterCases' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    function foo(): ?Foo {
                        return random_int(0, 1) ? new Foo : null;
                    }

                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(): void {
                        $x = new Foo;
                        switch (true) {
                            case c() && !($x = foo()):
                                return;
                            case c():
                                /** @psalm-check-type-exact $x = Foo */;
                                $x->bar();
                                break;
                            default:
                                /** @psalm-check-type-exact $x = Foo */;
                                $x->bar();
                        }
                    }',
            ],
            'variableDefinedInCaseConditionThatBreaksMayHoldWhatDidNotMatch' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    function foo(): ?Foo {
                        return random_int(0, 1) ? new Foo : null;
                    }

                    function f(): void {
                        switch (true) {
                            case random_int(0, 1) === 1:
                                break;
                            case ($x = foo()) === null:
                                break;
                        }
                        if (isset($x)) {
                            $x->bar();
                        }
                    }',
            ],
            'caseThatFallsThroughToAnAssignmentKeepsWhatItsConditionNarrowed' => [
                'code' => '<?php
                    function foo(): int|string {
                        return random_int(0, 1) ? 1 : "a";
                    }

                    function f(int|string $a): void {
                        switch (true) {
                            case is_string($a):
                                echo strlen($a);
                                // fallthrough
                            case ($a = foo()) === 5:
                                echo $a;
                                return;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'caseThatFallsThroughToAnAssignmentKeepsWhatAnOperandOfItsConditionNarrowed' => [
                'code' => '<?php
                    function foo(): int|string {
                        return random_int(0, 1) ? 1 : "a";
                    }

                    function f(int|string $a): void {
                        switch (true) {
                            case is_string($a) && random_int(0, 1):
                                echo strlen($a);
                                // fallthrough
                            case ($a = foo()) === 5:
                                echo $a;
                                return;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAssignedInCaseConditionThenWrittenByACallInALaterOne' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    function foo(): ?Foo {
                        return random_int(0, 1) ? new Foo : null;
                    }

                    final class A {
                        private ?Foo $foo = null;

                        private function reset(): bool {
                            $this->foo = foo();
                            return (bool) random_int(0, 1);
                        }

                        public function f(): void {
                            switch (true) {
                                case ($this->foo = null) === null && random_int(0, 1):
                                    return;
                                case $this->reset():
                                    return;
                            }
                            if ($this->foo !== null) {
                                $this->foo->bar();
                            }
                        }
                    }',
            ],
            'propertyOfAVariableReassignedInACaseConditionIsForgotten' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = null;
                        switch (true) {
                            case ($x = foo()) && random_int(0, 1):
                                return;
                        }
                        if ($x->name !== null) {
                            echo strlen($x->name);
                        }
                    }',
            ],
            'propertyOfAVariableReassignedInACaseConditionIsForgottenInTheDefault' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = null;
                        switch (true) {
                            case ($x = foo()) && random_int(0, 1):
                                return;
                            default:
                                if ($x->name === null) {
                                    return;
                                }
                                echo strlen($x->name);
                        }
                    }',
            ],
            'propertyOfAVariableReassignedInACaseConditionIsForgottenAfterADefault' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        switch (true) {
                            case ($x = foo()) && random_int(0, 1):
                                return;
                            default:
                                echo 1;
                        }
                        if ($x->name === null) {
                            echo 2;
                        }
                    }',
            ],
            'propertyOfAVariableReassignedInACaseConditionIsForgottenInALaterCase' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        switch (true) {
                            case ($x = foo()) && random_int(0, 1):
                                return;
                            case $x->name === "b":
                                echo $x->name;
                        }
                    }',
            ],
            'propertyOfAVariableReassignedInACaseConditionOfASwitchOnAValueIsForgotten' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x, int $i): void {
                        $x->name = null;
                        switch ($i) {
                            case 1:
                                return;
                            case ($x = foo())->n:
                                return;
                            case 3:
                                if ($x->name !== null) {
                                    echo strlen($x->name);
                                }
                        }
                    }',
            ],
            'propertyOfAVariableReassignedInACaseConditionThatReadsItIsForgotten' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    /** @psalm-pure */
                    function matches(int $n, ?string $name): bool {
                        return $name !== null && strlen($name) > $n;
                    }

                    function f(Foo $x): void {
                        $x->name = null;
                        switch (true) {
                            case matches(($x = foo())->n, $x->name):
                                return;
                        }
                        if ($x->name !== null) {
                            echo strlen($x->name);
                        }
                    }',
            ],
            'propertyAssignedInACaseConditionIsForgottenWhereALaterOneReassignsItsVariable' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        switch (true) {
                            case ($x->name = "a") && random_int(0, 1):
                                return;
                            case ($x = foo()) && random_int(0, 1):
                                return;
                        }
                        if ($x->name === null) {
                            echo 1;
                        }
                    }',
            ],
            'propertyAssignedInACaseConditionIsForgottenWhereALaterOneReassignsItsVariableAndReadsIt' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    /** @psalm-pure */
                    function matches(int $n, ?string $name): bool {
                        return $name !== null && strlen($name) > $n;
                    }

                    function f(Foo $x): void {
                        switch (true) {
                            case ($x->name = "a") && random_int(0, 1):
                                return;
                            case matches(($x = foo())->n, $x->name):
                                return;
                        }
                        if ($x->name === null) {
                            echo 1;
                        }
                    }',
            ],
            'propertyOfAVariableReassignedInANestedSwitchIsForgottenAfterTheIfAroundIt' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = null;
                        if (random_int(0, 1)) {
                            switch (true) {
                                case ($x = foo()) && random_int(0, 1):
                                    return;
                            }
                        }
                        if ($x->name !== null) {
                            echo strlen($x->name);
                        }
                    }',
            ],
            'switchOnlySomeCasesOfWhichWriteAVariableTheConditionAroundItTests' => [
                'code' => '<?php
                    function replace(bool $show, int $n): bool {
                        $rows = [];
                        if (rand(0, 1)) {
                            $rows["a"] = 1;
                        }
                        if (rand(0, 1)) {
                            $rows["b"] = 2;
                        }

                        if ($show && $rows) {
                            switch ($n) {
                                case 1:
                                    $rows = ["c" => 3];
                                    break;
                                case 2:
                                    echo "z";
                            }
                        }

                        /** @psalm-check-type-exact $rows = array{a?: 1, b?: 2}|array{c: 3} */
                        return isset($rows["c"]);
                    }

                    function replaceInACondition(bool $show, int $n): bool {
                        $rows = [];
                        if (rand(0, 1)) {
                            $rows["a"] = 1;
                        }
                        if (rand(0, 1)) {
                            $rows["b"] = 2;
                        }

                        if ($show && $rows) {
                            switch (true) {
                                case ($rows = ["c" => $n]) && $n > 2:
                                    return true;
                                case $n === 1:
                                    return false;
                            }
                        }

                        return isset($rows["c"]);
                    }

                    function replaceInAConditionBeforeACaseThatBreaks(bool $show, int $n): bool {
                        $rows = [];
                        if (rand(0, 1)) {
                            $rows["a"] = 1;
                        }
                        if (rand(0, 1)) {
                            $rows["b"] = 2;
                        }

                        if ($show && $rows) {
                            switch (true) {
                                case ($rows = ["c" => $n]) && $n > 2:
                                    return true;
                                case $n === 1:
                                    echo "z";
                            }
                        }

                        return isset($rows["c"]);
                    }

                    final class Row {
                        public string|int|null $id = null;

                        public function setId(): void {
                            $this->id = 5;
                        }
                    }

                    function replaceInACall(Row $row, ?string $id, bool $show, int $n): bool {
                        $row->id = $id;

                        if ($show && $row->id !== null) {
                            switch ($n) {
                                case 1:
                                    $row->setId();
                                    break;
                                case 2:
                                    echo "z";
                            }
                        }

                        return is_int($row->id);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'switchThatLeavesAVariableTheConditionAroundItTestsAsItIs' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string}|list<int> $x */
                    function f(array $x, int $n): int {
                        if (array_is_list($x)) {
                            switch ($n) {
                                case 1:
                                    if ($x === []) {
                                        echo "empty";
                                    }
                                    break;
                                case 2:
                                    if ($x !== []) {
                                        break;
                                    }
                                    return 2;
                                case 3:
                                    $x = [];
                                    return 1;
                            }
                        }

                        return $x[0] ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfAnArrayReassignedInACaseConditionIsForgotten' => [
                'code' => '<?php
                    /**
                     * @param array<string, ?string> $a
                     * @param array<string, ?string> $b
                     */
                    function f(array $a, array $b): void {
                        if ($a["k"] !== "a") {
                            return;
                        }
                        switch (true) {
                            case ($a = $b) !== [] && random_int(0, 1):
                                return;
                        }
                        if (isset($a["k"]) && $a["k"] === "b") {
                            echo 1;
                        }
                    }',
            ],
            'offsetNamedByAVariableReassignedInACaseConditionIsForgotten' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a, int $k): void {
                        if (!isset($a[$k]) || $a[$k] !== "a") {
                            return;
                        }
                        switch (true) {
                            case ($k = random_int(0, 5)) > 2:
                                return;
                        }
                        if (isset($a[$k]) && $a[$k] === "b") {
                            echo 1;
                        }
                    }',
            ],
            'clauseAboutAVariableReassignedInACaseConditionIsForgotten' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(?Foo $x, bool $b): void {
                        if ($b || $x === null) {
                            switch (true) {
                                case ($x = random_int(0, 1) ? foo() : null) && random_int(0, 1):
                                    return;
                            }
                            if (!$b && $x !== null) {
                                echo $x->n;
                            }
                        }
                    }',
            ],
            'clauseAboutAPropertyOfAVariableReassignedInACaseConditionIsForgottenInALaterCase' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x, bool $b): void {
                        if ($b || $x->name === null) {
                            switch (true) {
                                case ($x = foo()) && random_int(0, 1):
                                    return;
                                case !$b:
                                    if ($x->name !== null) {
                                        echo strlen($x->name);
                                    }
                            }
                        }
                    }',
            ],
            'variableReassignedInACaseConditionStaysNarrowedByTheLaterOnes' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(?Foo $x): void {
                        switch (true) {
                            case ($x = random_int(0, 1) ? foo() : null) && random_int(0, 1):
                                return;
                            case $x === null:
                                return;
                            case random_int(0, 1) === 1:
                                return;
                        }
                        echo $x->n;
                    }',
            ],
            'propertyAssignedInACaseConditionAfterItsVariableKeepsItsNewType' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    /** @psalm-pure */
                    function matches(int $n, ?string $name): bool {
                        return $name !== null && strlen($name) > $n;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        switch (true) {
                            case matches(($x = foo())->n, $x->name = "b"):
                                return;
                        }
                        $name = $x->name;
                        /** @psalm-check-type-exact $name = "b" */;
                    }',
            ],
            'propertyAssignedInACaseConditionAfterItsVariableKeepsItsTypesAfterABreak' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    /** @psalm-pure */
                    function matches(int $n, ?string $name): bool {
                        return $name !== null && strlen($name) > $n;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        switch (true) {
                            case random_int(0, 1) === 1:
                                break;
                            case matches(($x = foo())->n, $x->name = "b"):
                                return;
                        }
                        $name = $x->name;
                        /** @psalm-check-type-exact $name = "a"|"b" */;
                    }',
            ],
            'referenceToAPropertyAssignedInACaseConditionAfterItsVariableKeepsItsTypeAfterABreak' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    /** @psalm-pure */
                    function matches(int $n, ?string $name): bool {
                        return $name !== null && strlen($name) > $n;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        $old = &$x->name;
                        switch (true) {
                            case random_int(0, 1) === 1:
                                break;
                            case matches(($x = foo())->n, $x->name = "b"):
                                return;
                        }
                        $name = $x->name;
                        /** @psalm-check-type-exact $name = "a"|"b" */;
                        /** @psalm-check-type-exact $old = "a" */;
                    }',
            ],
            'propertyAssignedInALaterCaseConditionThanItsVariableKeepsItsNewType' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        switch (true) {
                            case ($x = foo()) && random_int(0, 1):
                                return;
                            case ($x->name = "b") && random_int(0, 1):
                                return;
                        }
                        $name = $x->name;
                        /** @psalm-check-type-exact $name = "b" */;
                    }',
            ],
            'propertyAssignedInALaterCaseConditionThanItsVariableKeepsItsTypesAfterABreak' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        switch (true) {
                            case random_int(0, 1) === 1:
                                break;
                            case ($x = foo()) && random_int(0, 1):
                                return;
                            case ($x->name = "b") && random_int(0, 1):
                                return;
                        }
                        $name = $x->name;
                        /** @psalm-check-type-exact $name = "a"|"b" */;
                    }',
            ],
            'propertyIsForgottenWhereACaseBreaksBetweenTheConditionsReassigningItsVariableAndIt' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        switch (true) {
                            case ($x = foo()) && random_int(0, 1):
                                return;
                            case random_int(0, 1) === 1:
                                break;
                            case ($x->name = "b") && random_int(0, 1):
                                return;
                        }
                        if ($x->name === null) {
                            echo 1;
                        }
                    }',
            ],
            'propertyOfAnotherVariableThanTheOneACaseConditionReassignsIsKept' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                        public int $n = 0;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x, Foo $y): void {
                        $x->name = "a";
                        switch (true) {
                            case ($y = foo()) && random_int(0, 1):
                                return;
                        }
                        $name = $x->name;
                        /** @psalm-check-type-exact $name = "a" */;
                        echo $y->n;
                    }',
            ],
            'propertyIsKeptWhereTheSwitchIsLeftBeforeTheConditionReassigningItsVariable' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        switch (true) {
                            case random_int(0, 1) === 1:
                                break;
                            case ($x = foo()) && random_int(0, 1):
                                return;
                            default:
                                return;
                        }
                        $name = $x->name;
                        /** @psalm-check-type-exact $name = "a" */;
                    }',
            ],
            'referenceToAPropertyOfAVariableReassignedInACaseConditionKeepsItsType' => [
                'code' => '<?php
                    final class Foo {
                        public ?string $name = null;
                    }

                    function foo(): Foo {
                        return new Foo;
                    }

                    function f(Foo $x): void {
                        $x->name = "a";
                        $name = &$x->name;
                        switch (true) {
                            case ($x = foo()) && random_int(0, 1):
                                return;
                        }
                        /** @psalm-check-type-exact $name = "a" */;
                        if ($x->name === null) {
                            echo 1;
                        }
                    }',
            ],
            'groupedCasesThatContinueOrBreakALoop' => [
                'code' => '<?php
                    /** @param list<string> $l */
                    function f(array $l): void {
                        foreach ($l as $s) {
                            switch ($s) {
                                case "a":
                                case "b":
                                case "c":
                                    continue 2;
                                case "d":
                                case "e":
                                case "f":
                                    break;
                                default:
                                    break 2;
                            }

                            /** @psalm-check-type-exact $s = "d"|"e"|"f" */;
                        }
                    }',
            ],
            'groupedCasesCoveringEverySubjectValueNeedNoReturnAfterTheSwitch' => [
                'code' => '<?php
                    /** @param "a"|"b"|"c"|"d" $s */
                    function f(string $s): int {
                        switch ($s) {
                            case "a":
                            case "b":
                            case "c":
                            case "d":
                                return 1;
                        }
                    }',
            ],
            'groupedCaseIsComparedWhereTheCaseBeforeItDidNotMatch' => [
                'code' => '<?php
                    final class O {
                        public function isEmpty(): bool {
                            return true;
                        }
                    }

                    function grouped(?O $v): void {
                        switch (true) {
                            case $v === null:
                            case $v->isEmpty():
                                return;
                        }
                    }',
            ],
            'caseAfterOneFallingThroughItsStatementsIsComparedWhereThatOneDidNotMatch' => [
                'code' => '<?php
                    final class O {
                        public function f(): int {
                            return rand(0, 5);
                        }
                    }

                    function fallsThrough(?O $v, bool $b): void {
                        switch (true) {
                            case $v === null:
                                if ($b) {
                                    break;
                                }
                                echo "x";
                            case $v->f() > 1:
                                echo "y";
                        }
                    }',
            ],
            'caseEndingWithAnInfiniteForThatLeavesTheSwitch' => [
                'code' => '<?php
                    function f(int $m): string {
                        switch ($m) {
                            case 1:
                                for (;;) {
                                    if (random_int(0, 1)) {
                                        $x = "a";
                                        break 2;
                                    }
                                    $x = 5;
                                }
                            case 2:
                                $x = "b";
                                break;
                            default:
                                $x = "c";
                        }
                        return $x;
                    }',
            ],
            'caseEndingWithAnInfiniteWhileThatLeavesTheSwitch' => [
                'code' => '<?php
                    function f(int $m): string {
                        switch ($m) {
                            case 1:
                                while (true) {
                                    if (random_int(0, 1)) {
                                        $x = "a";
                                        break 2;
                                    }
                                    $x = 5;
                                }
                            case 2:
                                $x = "b";
                                break;
                            default:
                                $x = "c";
                        }
                        return $x;
                    }',
            ],
            'caseEndingWithAnInfiniteDoWhileThatLeavesTheSwitch' => [
                'code' => '<?php
                    function f(int $m): string {
                        switch ($m) {
                            case 1:
                                do {
                                    if (random_int(0, 1)) {
                                        $x = "a";
                                        break 2;
                                    }
                                    $x = 5;
                                } while (true);
                            case 2:
                                $x = "b";
                                break;
                            default:
                                $x = "c";
                        }
                        return $x;
                    }',
            ],
            'caseEndingWithAnInfiniteLoopThatLeavesTheSwitchOrReturns' => [
                'code' => '<?php
                    function f(int $m): string {
                        switch ($m) {
                            case 1:
                                for (;;) {
                                    if (random_int(0, 1)) {
                                        $y = "a";
                                        break 2;
                                    }
                                    if (random_int(0, 1)) {
                                        return "z";
                                    }
                                }
                            default:
                                $y = "c";
                        }
                        return $y;
                    }',
            ],
            'caseEndingWithAnInfiniteLoopThatLeavesTheSwitchByAContinue' => [
                'code' => '<?php
                    function f(int $m): string {
                        switch ($m) {
                            case 1:
                                for (;;) {
                                    if (random_int(0, 1)) {
                                        $y = "a";
                                        continue 2;
                                    }
                                }
                            default:
                                $y = "c";
                        }
                        return $y;
                    }',
                'assertions' => [],
                'ignored_issues' => ['ContinueTargetingSwitch'],
            ],
            'caseEndingWithALoopTrueByItsTypeThatLeavesTheSwitch' => [
                'code' => '<?php
                    function f(int $m, stdClass $o): string {
                        switch ($m) {
                            case 1:
                                for (; $o;) {
                                    if (random_int(0, 1)) {
                                        $y = "a";
                                        break 2;
                                    }
                                }
                            default:
                                $y = "c";
                        }
                        return $y;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'caseWithAnInfiniteLoopThatLeavesTheSwitchInAnIf' => [
                'code' => '<?php
                    /** @return "a"|"b"|"c" */
                    function f(int $m, bool $b): string {
                        switch ($m) {
                            case 1:
                                if ($b) {
                                    while (true) {
                                        $y = "a";
                                        if (random_int(0, 1)) {
                                            break 2;
                                        }
                                    }
                                }
                                $y = "b";
                                break;
                            default:
                                $y = "c";
                        }
                        return $y;
                    }',
            ],
            'caseOfASwitchTrueIsComparedWhereTheCasesBeforeItDidNotMatch' => [
                'code' => '<?php
                    final class O {
                        public function f(): int {
                            return rand(0, 5);
                        }
                    }

                    function checkedWithInstanceof(?O $v): void {
                        switch (true) {
                            case false === ($v instanceof O):
                                break;
                            case $v->f() < 3:
                                break;
                        }
                    }

                    function checkedWithNull(?O $v): void {
                        switch (true) {
                            case $v === null:
                                break;
                            case $v->f() < 3:
                                break;
                        }
                    }',
            ],
            'switchOnAVariableNamedLikeTheTemporaryOneKeepsIt' => [
                'code' => '<?php
                    function bar(int $__tmp_switch__1): int {
                        switch ($__tmp_switch__1) {
                            case 1:
                                break;
                        }

                        return $__tmp_switch__1;
                    }',
            ],
            'continueTargetingAnOuterSwitchLeavesItLikeBreak' => [
                'code' => '<?php
                    $outer = uniqid();
                    $inner = uniqid();

                    switch ($outer) {
                        case "A":
                            switch ($inner) {
                                case "x":
                                    $q = 1;
                                    continue 2;
                            }

                            $q = 2;
                            break;
                        default:
                            $q = 3;
                    }',
                'assertions' => [
                    '$q===' => '1|2|3',
                ],
                'ignored_issues' => ['ContinueTargetingSwitch'],
                'php_version' => '7.4',
            ],
            'continueTargetingTheOutermostOfThreeSwitchesLeavesIt' => [
                'code' => '<?php
                    $outer = uniqid();
                    $middle = uniqid();
                    $inner = uniqid();

                    switch ($outer) {
                        case "A":
                            switch ($middle) {
                                case "m":
                                    switch ($inner) {
                                        case "x":
                                            $q = 1;
                                            continue 3;
                                    }

                                    $q = 2;
                                    break 2;
                            }

                            $q = 3;
                            break;
                        default:
                            $q = 4;
                    }',
                'assertions' => [
                    '$q===' => '1|2|3|4',
                ],
                'ignored_issues' => ['ContinueTargetingSwitch'],
                'php_version' => '7.4',
            ],
            'continueTargetingAnOuterSwitchInALoopLeavesTheSwitchNotTheLoop' => [
                'code' => '<?php
                    $r = 0;
                    foreach (["A", "B"] as $s) {
                        switch ($s) {
                            case "A":
                                switch (uniqid()) {
                                    case "x":
                                        $q = 1;
                                        continue 2;
                                }

                                $q = 2;
                                break;
                            default:
                                $q = 3;
                        }

                        $r = $q;
                    }',
                'assertions' => [
                    '$r===' => '1|2|3',
                ],
                'ignored_issues' => ['ContinueTargetingSwitch'],
                'php_version' => '7.4',
            ],
            'continueTwoFromASwitchInANestedLoopContinuesTheInnerLoop' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        foreach ([1, 2] as $_) {
                            $x = null;
                            foreach ($a as $v) {
                                if ($x !== null) {
                                    echo "seen";
                                }
                                switch ($v) {
                                    case 1:
                                        $x = 1;
                                        continue 2;
                                }
                            }
                        }
                    }',
            ],
            'continueInASwitchInALoopLeavesTheSwitch' => [
                'code' => '<?php
                    $r = 0;
                    foreach ([1, 2] as $i) {
                        switch ($i) {
                            case 1:
                                $q = 1;
                                continue;
                            default:
                                $q = 2;
                        }

                        $r = $q;
                    }',
                'assertions' => [
                    '$r===' => '1|2',
                ],
                'ignored_issues' => ['ContinueTargetingSwitch'],
            ],
            'conditionalContinueLeavesTheSwitchLikeBreak' => [
                'code' => '<?php
                    $q = 1;
                    switch (rand(0, 5)) {
                        case 1:
                            $q = "x";
                            if (rand(0, 1)) {
                                continue;
                            }
                            $q = 2;
                            break;
                    }',
                'assertions' => [
                    '$q===' => "'x'|1|2",
                ],
                'ignored_issues' => ['ContinueTargetingSwitch'],
            ],
            'conditionalContinueInALoopLeavesTheSwitchLikeBreak' => [
                'code' => '<?php
                    $r = 1;
                    foreach ([1, 2] as $i) {
                        $q = 1;
                        switch ($i) {
                            case 1:
                                $q = "x";
                                if (rand(0, 1)) {
                                    continue;
                                }
                                $q = 2;
                                break;
                        }

                        $r = $q;
                    }',
                'assertions' => [
                    '$r===' => "'x'|1|2",
                ],
                'ignored_issues' => ['ContinueTargetingSwitch'],
            ],
            'propertyACaseForgetsByNarrowingItsObjectIsNotPossiblyUndefinedAfterTheSwitch' => [
                'code' => '<?php
                    interface I {}

                    abstract class A {
                        public function __construct(public string $s) {}
                    }

                    function takesString(string $s): void {}

                    function f(A $a): void {
                        echo $a->s;

                        $x = $y = 0;
                        while (rand(0, 1)) {
                            $x = $y;
                            $y = 1;

                            takesString($a->s);

                            switch (rand(0, 1)) {
                                case 1:
                                    if (!$a instanceof I) {
                                        break;
                                    }
                                    break;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'caseNarrowingTheObjectOfANarrowedPropertyKeepsItWithDefault' => [
                'code' => '<?php
                    class B { public ?string $p = null; }
                    final class C extends B {}
                    interface I {}

                    function takesString(string $s): void {}

                    function f(B $b): void {
                        if ($b->p !== null) {
                            switch (true) {
                                case $b instanceof C:
                                    echo 1;
                                    break;
                                default:
                                    break;
                            }

                            takesString($b->p);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'caseNarrowingTheObjectWithAnInterfaceKeepsTheNarrowedProperty' => [
                'code' => '<?php
                    class B { public ?string $p = null; }
                    final class C extends B {}
                    interface I {}

                    function takesString(string $s): void {}

                    function f(B $b): void {
                        if ($b->p !== null) {
                            switch (true) {
                                case $b instanceof I:
                                    echo 1;
                                    break;
                                default:
                                    break;
                            }

                            takesString($b->p);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'caseNarrowingTheObjectWithoutDefaultKeepsTheNarrowedProperty' => [
                'code' => '<?php
                    class B { public ?string $p = null; }
                    final class C extends B {}
                    interface I {}

                    function takesString(string $s): void {}

                    function f(B $b): void {
                        if ($b->p !== null) {
                            switch (true) {
                                case $b instanceof C:
                                    echo 1;
                                    break;
                            }

                            takesString($b->p);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'caseBreakingOutOfANegatedInstanceofKeepsTheNarrowedProperty' => [
                'code' => '<?php
                    class B { public ?string $p = null; }
                    final class C extends B {}
                    interface I {}

                    function takesString(string $s): void {}

                    function f(B $b, int $x): void {
                        if ($b->p !== null) {
                            switch ($x) {
                                case 1:
                                    if (!$b instanceof C) {
                                        break;
                                    }

                                    break;
                            }

                            takesString($b->p);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'forgottenOffsetBoundByReferenceLeavesNoDanglingReference' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function offsetIsTheReference(array $a, string $k, int $c): void {
                        if (is_int($a[$k])) {
                            $r = &$a[$k];
                            switch ($c) {
                                case 1:
                                    $k = "zz";
                                    break;
                                default:
                                    break;
                            }
                            if ($c === 2) {
                                echo $r;
                            }
                        }
                    }

                    /** @param array<string, mixed> $a */
                    function offsetIsReferenced(array $a, string $k, int $c): void {
                        $x = 1;
                        $a[$k] = &$x;
                        $y = &$a[$k];
                        switch ($c) {
                            case 1:
                                $k = "zz";
                                break;
                            default:
                                break;
                        }
                        if ($c === 2) {
                            echo $x, $y;
                        }
                    }',
            ],
            'caseWritingOtherOffsetsOfTheArrayKeepsTheNarrowedOffset' => [
                'code' => '<?php
                    /** @param array{x: array<string, mixed>, z: array{y: mixed}} $a */
                    function f(array $a, string $k, bool $c): string {
                        if (is_string($a["z"]["y"])) {
                            switch ($k) {
                                case "a":
                                    $a["x"]["y"] = 1;
                                    break;
                                case "b":
                                    $a["z"]["w"] = 1;
                                    if ($c) {
                                        break;
                                    }
                                    $a["z"]["u"]["t"] = 2;
                                    break;
                                default:
                                    break;
                            }
                            return $a["z"]["y"];
                        }
                        return "";
                    }',
            ],
            'caseNotChangingTheKeyOfANarrowedOffsetKeepsTheNarrowing' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function caseThatReturns(array $a, string $k, int $c): void {
                        if (is_int($a[$k])) {
                            switch ($c) {
                                case 1:
                                    $k = "zz";
                                    return;
                                default:
                                    break;
                            }
                            /** @psalm-check-type-exact $a[$k] = int */;
                        }
                    }

                    /** @param array<string, mixed> $a */
                    function caseThatLeavesTheLoop(array $a, string $k): void {
                        if (is_int($a[$k])) {
                            foreach ([1, 2] as $c) {
                                switch ($c) {
                                    case 1:
                                        $k = "zz";
                                        break 2;
                                    default:
                                        break;
                                }
                                /** @psalm-check-type-exact $a[$k] = int */;
                                return;
                            }
                        }
                    }

                    /** @param array<string, mixed> $a */
                    function caseThatContinuesTheLoop(array $a, string $k): void {
                        foreach ([1, 2] as $c) {
                            if (!is_int($a[$k])) {
                                continue;
                            }
                            switch ($c) {
                                case 1:
                                    $k = "zz";
                                    continue 2;
                                default:
                                    break;
                            }
                            /** @psalm-check-type-exact $a[$k] = int */;
                        }
                    }

                    /** @param array<string, mixed> $a */
                    function caseOnlyComparingTheKey(array $a, string $k, int $c): void {
                        if (is_int($a[$k])) {
                            switch ($c) {
                                case 1:
                                    if ($k === "x") {
                                        echo 1;
                                    }
                                    break;
                                default:
                                    break;
                            }
                            /** @psalm-check-type-exact $a[$k] = int */;
                        }
                    }',
            ],
            'switchWithoutDefaultNarrowsTheSubjectWhenEveryCaseReturns' => [
                'code' => '<?php
                    /** @param "a"|"b"|"c" $letter */
                    function f(string $letter): string {
                        switch ($letter) {
                            case "a":
                                return "A";
                            case "b":
                                return "B";
                        }

                        return $letter;
                    }

                    /** @return "a"|"b"|"c" */
                    function letter(): string {
                        return "a";
                    }

                    $letter = letter();
                    switch ($letter) {
                        case "a":
                            throw new Exception();
                        case "b":
                            throw new Exception();
                    }

                    $rest = $letter;',
                'assertions' => ['$rest===' => "'c'"],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentThroughAReferenceInACaseIsNotSeenByTheNextCase' => [
                'code' => '<?php
                    function f(int $n, mixed $x, mixed $y): void {
                        $alias = &$n;
                        switch ($x) {
                            case "a":
                                break;
                            case $y:
                                $alias = "str";
                                break;
                            case "b":
                                /** @psalm-check-type-exact $n = int */;
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'varBoundByReferenceInEveryCaseIsDefinedAfterTheSwitch' => [
                'code' => '<?php
                    function f(int $i, string $value, string $other): string {
                        switch ($i) {
                            case 1:
                                $a = &$value;
                                break;
                            default:
                                $a = &$other;
                        }
                        return $a;
                    }',
            ],
            'switchWithoutDefaultNarrowsNullWhenEveryCaseReturns' => [
                'code' => '<?php
                    function f(?string $type): int {
                        switch ($type) {
                            case null:
                                return 0;
                            case "a":
                                return 1;
                        }

                        throw new InvalidArgumentException(sprintf("Unknown %s", $type));
                    }',
            ],
            'switchWithoutDefaultAfterANullCaseKeepsTheStringsThatAreNotNull' => [
                'code' => '<?php
                    /** @return ?string */
                    function value() {
                        return null;
                    }

                    $type = value();
                    switch ($type) {
                        case null:
                            throw new Exception();
                        case "a":
                            throw new Exception();
                    }

                    $rest = $type;',
                'assertions' => [
                    '$rest===' => 'non-empty-string',
                ],
            ],
            'switchWithoutDefaultAfterANullCaseOfAnIntDropsTheNull' => [
                'code' => '<?php
                    /** @return ?int */
                    function value() {
                        return null;
                    }

                    $type = value();
                    switch ($type) {
                        case null:
                            throw new Exception();
                        case 1:
                            throw new Exception();
                    }

                    $rest = $type;',
                'assertions' => [
                    '$rest===' => 'int',
                ],
            ],
            'switchWithoutDefaultKeepsTheSubjectWhenACaseBreaks' => [
                'code' => '<?php
                    /** @return "a"|"b"|"c" */
                    function letter(): string {
                        return "a";
                    }

                    $letter = letter();
                    switch ($letter) {
                        case "a":
                            break;
                        case "b":
                            throw new Exception();
                    }
                    $rest = $letter;',
                'assertions' => ['$rest===' => "'a'|'b'|'c'"],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchTrueOverAUnionOfFinalClassesIsExhaustive' => [
                'code' => '<?php
                    final class Bar {}
                    final class Baz {}

                    function test(Bar|Baz $instance): string {
                        switch (true) {
                            case $instance instanceof Bar:
                                return "bar";
                            case $instance instanceof Baz:
                                return "baz";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchTrueOverAClassAndItsOwnInstanceofIsExhaustive' => [
                'code' => '<?php
                    class Open {}

                    function test(Open $instance): string {
                        switch (true) {
                            case $instance instanceof Open:
                                return "open";
                        }
                    }',
            ],
            'conditionalBreakOfAnExitingCaseKeepsTheTypeOfAVarDefinedBeforeTheSwitch' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $a): void {
                        $x = 1;
                        switch ($a) {
                            case 2:
                                if (rand()) {
                                    $x = 'a';
                                    break;
                                }

                                throw new Exception();
                            default:
                                $x = 2;
                        }

                        /** @psalm-check-type-exact $x = 'a'|2 */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalBreakBeforeACaseThatDefinesTheVarAndADefaultThatThrows' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $a): void {
                        $x = 1;
                        switch ($a) {
                            case 2:
                                if (rand()) {
                                    $x = 'a';
                                    break;
                                }

                                throw new Exception();
                            case 1:
                                $x = 2;
                                break;
                            default:
                                throw new Exception();
                        }

                        /** @psalm-check-type-exact $x = 'a'|2 */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalBreakWithoutAssignmentKeepsTheTypeBeforeTheSwitch' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $a): void {
                        $x = 1;
                        switch ($a) {
                            case 2:
                                if (rand()) {
                                    break;
                                }

                                throw new Exception();
                            case 1:
                                $x = 2;
                                break;
                            default:
                                throw new Exception();
                        }

                        /** @psalm-check-type-exact $x = 1|2 */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalBreaksOfTwoExitingCasesBeforeTheDefaultThatDefinesTheVar' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $a): void {
                        $x = 1;
                        switch ($a) {
                            case 2:
                                if (rand()) {
                                    $x = 'b';
                                    break;
                                }

                                throw new Exception();
                            case 3:
                                if (rand()) {
                                    $x = 'a';
                                    break;
                                }

                                throw new Exception();
                            default:
                                $x = 2;
                        }

                        /** @psalm-check-type-exact $x = 'a'|'b'|2 */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalBreakOfAnExitingCaseInALoopKeepsTheVarOfTheFirstPass' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $a): void {
                        foreach ([1, 2] as $i) {
                            switch ($i) {
                                case 1:
                                    if (rand()) {
                                        $b = 1;
                                        break;
                                    }

                                    throw new Exception();
                                default:
                                    $b = 2;
                            }

                            /** @psalm-check-type-exact $b = 1|2 */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalBreaksOfACaseThatEndsInAThrowMergeTheTypes' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $n): void {
                        switch ($n) {
                            case 1:
                                $b = 10;
                                break;
                            case 2:
                                if (rand()) {
                                    $b = 20;
                                    break;
                                }

                                throw new Exception();
                            default:
                                throw new Exception();
                        }

                        /** @psalm-check-type-exact $b = 10|20 */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalBreakOfAnExitingCaseBeforeTheCaseThatDefinesTheVar' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $n): void {
                        switch ($n) {
                            case 2:
                                if (rand()) {
                                    $b = 20;
                                    break;
                                }

                                throw new Exception();
                            case 1:
                                $b = 10;
                                break;
                            default:
                                throw new Exception();
                        }

                        /** @psalm-check-type-exact $b = 10|20 */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalBreakThenThrowDefinesVar' => [
                'code' => '<?php
                    function foo(int $a): int {
                        switch ($a) {
                            case 1:
                                $b = 10;
                                break;
                            case 2:
                                if (rand(1, 10) === 5) {
                                    $b = 20;
                                    break;
                                }
                                throw new Exception("x");
                            default:
                                throw new Exception("y");
                        }

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'conditionalBreakFallingIntoThrowDefinesVar' => [
                'code' => '<?php
                    function foo(int $a): int {
                        switch ($a) {
                            case 1:
                                $b = 10;
                                break;
                            case 2:
                                if (rand(1, 10) === 5) {
                                    $b = 20;
                                    break;
                                }
                            default:
                                throw new Exception("y");
                        }

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'conditionalBreakInFirstCaseDefinesVar' => [
                'code' => '<?php
                    function foo(int $a): int {
                        switch ($a) {
                            case 2:
                                if (rand(1, 10) === 5) {
                                    $b = 20;
                                    break;
                                }
                                throw new Exception("x");
                            case 1:
                                $b = 10;
                                break;
                            default:
                                throw new Exception("y");
                        }

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'conditionalBreakOnTrueSwitch' => [
                'code' => '<?php
                    function foo(int $a): int {
                        switch (true) {
                            case $a === 1:
                                $b = 10;
                                break;
                            case $a === 2:
                                if (rand(1, 10) === 5) {
                                    $b = 20;
                                    break;
                                }
                            default:
                                throw new Exception("y");
                        }

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'caseConditionReassigningAVariableIsNotNarrowedByAnEarlierCase' => [
                'code' => '<?php
                    function f(string $type): void {
                        switch (true) {
                            case false !== $pos = strpos($type, "<"):
                                echo substr($type, $pos + 1, -1);
                                break;
                            case false !== $pos = strrpos($type, "["):
                                /** @psalm-check-type-exact $pos = int<0, max> */
                                echo substr($type, 0, $pos);
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'caseConditionReassigningAVariableKeepsTheEarlierCasesOfOtherVariables' => [
                'code' => '<?php
                    function f(?int $a, string $type): void {
                        switch (true) {
                            case $a === null:
                                break;
                            case false !== $pos = strpos($type, "<"):
                                /** @psalm-check-type-exact $a = int */
                                echo $a + $pos;
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'switchTrueCaseThatCanMatch' => [
                'code' => '<?php
                    class Foo {}
                    class Bar extends Foo {}

                    function f(Foo $a): int {
                        switch (true) {
                            case $a instanceof Bar:
                                return 1;
                            default:
                                return 2;
                        }
                    }',
            ],
            'switchOnAnOffsetNarrowsTheArray' => [
                'code' => '<?php
                    /** @param array{type: string, n: int} $m */
                    function f(array $m): void {
                        switch ($m["type"]) {
                            case "a":
                            case "b":
                                /** @psalm-check-type-exact $m = array{n: int, type: "a"|"b"} */
                                break;
                            case "c":
                                /** @psalm-check-type-exact $m = array{n: int, type: "c"} */
                                break;
                        }
                    }',
            ],
            'switchNarrowsAnArrayKeyToTheNonNumericStringsOfItsCases' => [
                'code' => '<?php
                    /** @return array-key */
                    function getKey() {
                        return "a";
                    }

                    $key = getKey();
                    $letter = null;
                    $number = null;
                    switch ($key) {
                        case "a":
                        case "b":
                            $letter = $key;
                            break;
                        case "1":
                            $number = $key;
                            break;
                    }',
                'assertions' => [
                    '$letter===' => "'a'|'b'|null",
                    '$number===' => 'array-key|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchKeepsAnArrayKeyLooselyEqualToAStringBeforePhp8' => [
                'code' => '<?php
                    /** @return array-key */
                    function getKey() {
                        return "a";
                    }

                    $key = getKey();
                    $letter = null;
                    switch ($key) {
                        case "a":
                            $letter = $key;
                            break;
                    }',
                'assertions' => [
                    '$letter===' => 'array-key|null',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'switchOnAnIntCanMatchANonNumericStringBeforePhp8' => [
                'code' => '<?php
                    function isBar(int $x): bool {
                        switch ($x) {
                            case "bar":
                                return true;
                            default:
                                return false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'switchComparesNumericStringsNullBoolsAndFloatsLoosely' => [
                'code' => '<?php
                    function int(int $x): string {
                        switch ($x) {
                            case "1 ":
                                return "one";
                            case " 2":
                                return "two";
                            case "3.0":
                                return "three";
                            default:
                                return "other";
                        }
                    }

                    function nullableInt(?int $x): string {
                        switch ($x) {
                            case "":
                                return "null";
                            default:
                                return "other";
                        }
                    }

                    function bool(bool $x): string {
                        switch ($x) {
                            case "foo":
                                return "true";
                            default:
                                return "false";
                        }
                    }

                    function float(float $x): string {
                        switch ($x) {
                            case "INF":
                                return "infinite";
                            default:
                                return "other";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getClassConstArg' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return void
                         */
                        public function fooFoo() {

                        }
                    }

                    class B {
                        /**
                         * @return void
                         */
                        public function barBar() {

                        }
                    }

                    $a = rand(0, 10) ? new A() : new B();

                    switch (get_class($a)) {
                        case A::class:
                            $a->fooFoo();
                            break;

                        case B::class:
                            $a->barBar();
                            break;
                    }',
            ],
            'getClassExteriorArgClassConsts' => [
                'code' => '<?php
                    /** @return void */
                    function foo(Exception $e) {
                        switch (get_class($e)) {
                            case InvalidArgumentException::class:
                                $e->getMessage();
                                break;

                            case LogicException::class:
                                $e->getMessage();
                                break;
                        }
                    }

                    ',
            ],
            'switchGetClassVar' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        public function foo(): void {}
                    }

                    function takesA(A $a): void {
                        $class = get_class($a);
                        switch ($class) {
                            case B::class:
                                $a->foo();
                                break;
                        }
                    }',
            ],
            'getTypeArg' => [
                'code' => '<?php
                    function testInt(int $var): void {

                    }

                    function testString(string $var): void {

                    }

                    $a = rand(0, 10) ? 1 : "two";

                    switch (gettype($a)) {
                        case "string":
                            testString($a);
                            break;

                        case "integer":
                            testInt($a);
                            break;
                    }',
            ],
            'getTypeVarReassigned' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    function foo(int|string $x): void {
                        $t = gettype($x);
                        $x = 5;

                        switch ($t) {
                            case "string":
                                takesInt($x);
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getTypeVarUnsetAndReassigned' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    function foo(int|string $x): void {
                        $t = gettype($x);
                        unset($x);
                        $x = 5;

                        switch ($t) {
                            case "string":
                                takesInt($x);
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getTypeCopiedVarReassigned' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    function foo(int|string $x): void {
                        $t = gettype($x);
                        $x = 5;
                        $u = $t;

                        switch ($u) {
                            case "string":
                                takesInt($x);
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getTypeVarWrittenByReference' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /** @param-out int $i */
                    function setInt(mixed &$i): void {
                        $i = 5;
                    }

                    function foo(int|string $x): void {
                        $t = gettype($x);
                        setInt($x);

                        switch ($t) {
                            case "string":
                                takesInt($x);
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getTypeResultAfterReassignment' => [
                'code' => '<?php
                    $x = rand(0, 1) ? 1 : "a";
                    $t = gettype($x);
                    $x = 5;',
                'assertions' => [
                    '$t===' => 'non-falsy-string',
                ],
            ],
            'getDebugTypeResultAfterReassignment' => [
                'code' => '<?php
                    $x = rand(0, 1) ? 1 : "a";
                    $t = get_debug_type($x);
                    $x = 5;',
                'assertions' => [
                    '$t===' => 'non-falsy-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getClassResultAfterReassignment' => [
                'code' => '<?php
                    $x = new ArrayObject();
                    $t = get_class($x);
                    $x = new stdClass();',
                'assertions' => [
                    '$t===' => 'class-string',
                ],
            ],
            'switchTruthy' => [
                'code' => '<?php
                    class A {
                       /**
                        * @var ?string
                        */
                       public $a = null;
                       /**
                        * @var ?string
                        */
                       public $b = null;
                    }
                    function f(A $obj): string {
                      switch (true) {
                        case $obj->a !== null:
                          return $obj->a; // definitely not null
                        case !is_null($obj->b):
                          return $obj->b; // definitely not null
                        default:
                          throw new \InvalidArgumentException("$obj->a or $obj->b must be set");
                      }
                    }',
            ],
            'switchMoTruthy' => [
                'code' => '<?php
                    class A {
                       /**
                        * @var ?string
                        */
                       public $a = null;
                       /**
                        * @var ?string
                        */
                       public $b = null;
                    }
                    function f(A $obj): string {
                      switch (true) {
                        case $obj->a:
                          return $obj->a; // definitely not null
                        case $obj->b:
                          return $obj->b; // definitely not null
                        default:
                          throw new \InvalidArgumentException("$obj->a or $obj->b must be set");
                      }
                    }',
            ],
            'switchWithBadBreak' => [
                'code' => '<?php
                    class A {}

                    function foo(): A {
                        switch (rand(0,1)) {
                            case true:
                                return new A;
                                break;
                            default:
                                return new A;
                        }
                    }',
            ],
            'switchCaseExpression' => [
                'code' => '<?php
                    switch (true) {
                        case preg_match("/(d)ata/", "some data in subject string", $matches):
                            return $matches[1];
                        default:
                            throw new RuntimeException("none found");
                    }',
            ],
            'switchBools' => [
                'code' => '<?php
                    $x = false;
                    $y = false;

                    foreach ([1, 2, 3] as $v)  {
                        switch($v) {
                            case 3:
                                $y = true;
                                break;
                            case 2:
                                $x = true;
                                break;
                            default:
                                break;
                        }
                    }',
                'assertions' => [
                    '$x' => 'bool',
                    '$y' => 'bool',
                ],
            ],
            'continueIsBreak' => [
                'code' => '<?php
                    switch(2) {
                        case 2:
                            echo "two\n";
                            continue;
                    }',
                'ignored_issues' => ['ContinueTargetingSwitch'],
            ],
            'defaultAboveCase' => [
                'code' => '<?php
                    function foo(string $a) : string {
                      switch ($a) {
                        case "a":
                          return "hello";

                        default:
                        case "b":
                          return "goodbye";
                      }
                    }',
            ],
            'dontResolveTypesBadly' => [
                'code' => '<?php
                    $a = new A;

                    switch (rand(0,1)) {
                        case 0:
                        case 1:
                            $dt = $a->maybeReturnsDT();
                            if (!is_null($dt)) {
                                $dt = $dt->format(\DateTime::ISO8601);
                            }
                            break;
                    }

                    class A {
                        public function maybeReturnsDT(): ?\DateTimeInterface {
                            return rand(0,1) ? new \DateTime("now") : null;
                        }
                    }',
            ],
            'issetInFallthrough' => [
                'code' => '<?php
                    function foo() : void {
                        switch(rand() % 4) {
                            case 0:
                                echo "here";
                                break;
                            case 1:
                                $x = rand() % 4;
                            case 2:
                                if (isset($x) && $x > 2) {
                                    echo "$x is large";
                                }
                                break;
                        }
                    }',
            ],
            'switchTrueCoalescingCaseConditionWithFallthrough' => [
                'code' => '<?php
                    /** @param array{k?: "a"|"b"} $a */
                    function f(array $a): string {
                        $r = "";
                        switch (true) {
                            case ($a["k"] ?? "") === "a":
                                $r .= "1";
                            case ($a["k"] ?? "") === "b":
                                $r .= "2";
                        }

                        return $r;
                    }',
            ],
            'switchTrueFallthroughChecksTruthinessAfterEarlierLabelsDidNotMatch' => [
                'code' => '<?php
                    function f(?string $s, bool $b): void {
                        switch (true) {
                            case $s === null:
                                echo "null";
                            case $s:
                                echo "a";
                            case $b:
                                break;
                        }
                    }',
            ],
            'switchTrueFallthroughKeepsTheSuppressionOfTheCase' => [
                'code' => '<?php
                    function f(?string $s, bool $b): void {
                        switch (true) {
                            /** @psalm-suppress RiskyTruthyFalsyComparison */
                            case $s:
                                echo "1";
                            case $b:
                                echo "2";
                        }
                    }',
            ],
            'switchTrueFallthroughKeepsTheSuppressionOfALaterEmptyCase' => [
                'code' => '<?php
                    function f(bool $b): void {
                        switch (true) {
                            case $b:
                                echo "1";
                            /** @psalm-suppress RedundantCondition */
                            case 1:
                            default:
                                echo "2";
                        }
                    }',
            ],
            'switchTrueFallthroughKeepsTheSuppressionOfAStackOfEmptyCases' => [
                'code' => '<?php
                    function f(bool $a, ?string $t, bool $b): void {
                        switch (true) {
                            /** @psalm-suppress RiskyTruthyFalsyComparison */
                            case $a:
                            case $t:
                            case $b:
                                echo "1";
                        }
                    }',
            ],
            'switchTrueFallthroughKeepsTheSuppressionOfAStackAfterACaseBody' => [
                'code' => '<?php
                    function f(bool $a, bool $b, ?string $t, bool $c): void {
                        switch (true) {
                            case $a:
                                echo "1";
                            /** @psalm-suppress RiskyTruthyFalsyComparison */
                            case $b:
                            case $t:
                            case $c:
                                echo "2";
                        }
                    }',
            ],
            'switchTrueMixedCaseConditionsAcrossTwoFallthroughs' => [
                'code' => '<?php
                    /** @param array{k?: "a"|"b"|"c"} $a */
                    function f(array $a): string {
                        $r = "";
                        switch (true) {
                            case ($a["k"] ?? "") === "a":
                                $r .= $a["k"];
                            case isset($a["k"]) && $a["k"] === "b":
                                $r .= $a["k"];
                            case ($a["k"] ?? "") === "c":
                                $r .= "3";
                        }

                        return $r;
                    }',
            ],
            'aLongFallThroughGroupNarrowsToItsLabels' => [
                'code' => '<?php
                    function f(string $s): string {
                        switch ($s) {
                            case "a":
                            case "b":
                            case "c":
                            case "d":
                            case "e":
                            case "f":
                            case "g":
                                /** @psalm-check-type-exact $s = "a"|"b"|"c"|"d"|"e"|"f"|"g" */
                                return $s;
                        }

                        /** @psalm-check-type-exact $s = string */
                        return "";
                    }

                    function g(int|string $s): int {
                        switch ($s) {
                            case 1:
                            case 2:
                            case "a":
                            case 3:
                            case "b":
                            case 4:
                                /** @psalm-check-type-exact $s = 1|2|3|4|non-empty-string */
                                return 1;
                            default:
                                return 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aFallThroughGroupOfACoalescedValueNarrowsToItsLabels' => [
                'code' => '<?php
                    function f(?string $s): string {
                        switch ($s ?? "") {
                            case "a":
                            case "b":
                            case "c":
                                /** @psalm-check-type-exact $s = "a"|"b"|"c" */
                                return $s;
                        }

                        /** @psalm-check-type-exact $s = null|string */
                        return "";
                    }

                    /** @param array{k?: string} $a */
                    function g(array $a): void {
                        switch ($a["k"] ?? "a") {
                            case "a":
                            case "b":
                                /** @psalm-check-type-exact $a = array{k?: "a"|"b"} */
                                break;
                            default:
                                /** @psalm-check-type-exact $a = array{k: string} */
                        }
                    }',
            ],
            'emptyCasesFallingIntoOneWithStatementsBeforeThem' => [
                'code' => '<?php
                    function f(?string $s): string {
                        $r = "";
                        switch ($s ?? "") {
                            case "a":
                                $r = $s;
                            case "b":
                            case "c":
                                /** @psalm-check-type-exact $s = "a"|"b"|"c" */
                                /** @psalm-check-type-exact $r = ""|"a" */
                                return $r . $s;
                        }

                        return $r;
                    }',
            ],
            'emptyDefaultFallingIntoALabel' => [
                'code' => '<?php
                    function f(?string $s): void {
                        switch ($s ?? "") {
                            case "a":
                                break;
                            default:
                            case "b":
                                /** @psalm-check-type-exact $s = null|string */
                                echo 1;
                        }
                    }',
            ],
            'groupOfACoalescedValueWithConstantOrNegativeLabels' => [
                'code' => '<?php
                    final class K {
                        const A = "a";
                        const Z = "z";
                    }

                    function f(?string $s, ?int $i): void {
                        switch ($s ?? K::Z) {
                            case K::A:
                            case "b":
                            case "c":
                                /** @psalm-check-type-exact $s = "a"|"b"|"c" */
                                echo 1;
                        }

                        switch ($i ?? -1) {
                            case 5:
                                echo 0;
                            case -2:
                            case 1:
                                /** @psalm-check-type-exact $i = -2|1|5 */
                                echo 1;
                        }
                    }',
            ],
            'groupOfACoalescedValueHoldingItsDefaultWrittenAsAClassString' => [
                'code' => '<?php
                    function classStringLabel(?string $s): void {
                        switch ($s ?? "stdClass") {
                            case stdClass::class:
                            case "other":
                                /** @psalm-check-type-exact $s = "other"|stdClass::class|null */
                                echo 1;
                        }
                    }

                    function classStringDefault(?string $s): void {
                        switch ($s ?? stdClass::class) {
                            case ArrayObject::class:
                            case "other":
                                /** @psalm-check-type-exact $s = "other"|ArrayObject::class */
                                echo 1;
                        }
                    }',
            ],
            'variableAssignedInALaterLabelOfACoalescedValue' => [
                'code' => '<?php
                    function g(): string {
                        return "b";
                    }

                    function f(?string $s): void {
                        $x = null;
                        switch ($s ?? "") {
                            case "":
                            case ($x = g()):
                                /** @psalm-check-type-exact $x = null|string */
                                echo 1;
                        }

                        switch ($s ?? "") {
                            case "a":
                            case ($s = "b"):
                            case "c":
                                /** @psalm-check-type-exact $s = "a"|"b" */
                                echo 1;
                        }
                    }',
            ],
            'groupOfACoalescedValueHoldingAllItsValuesBeforeItsDefault' => [
                'code' => '<?php
                    /** @param array{k?: "a"|"b"} $a */
                    function f(array $a): string {
                        switch ($a["k"] ?? "") {
                            case "a":
                            case "b":
                                return "x";
                            case "":
                                return "y";
                        }

                        return "z";
                    }',
            ],
            'groupOfACoalescedOffsetFallingIntoDefault' => [
                'code' => '<?php
                    /** @param array{k?: "a"|"b"|"c"} $a */
                    function f(array $a): string {
                        $r = "";
                        switch ($a["k"] ?? "") {
                            case "a":
                                $r .= "1";
                            case "b":
                                $r .= "2";
                            default:
                                $r .= "3";
                        }

                        return $r;
                    }',
            ],
            'groupOfACoalescedOffsetWithAVariableLabelOrDefault' => [
                'code' => '<?php
                    /**
                     * @param array{k?: "a"|"b"|"c"} $a
                     * @param "b" $label
                     * @param "z" $default
                     */
                    function f(array $a, string $label, string $default): string {
                        switch ($a["k"] ?? "") {
                            case "a":
                            case $label:
                                return "x";
                        }

                        switch ($a["k"] ?? $default) {
                            case "a":
                            case "b":
                                return "y";
                        }

                        return "z";
                    }',
            ],
            'groupOfAnOffsetThatMayBeMissingHoldingItsDefault' => [
                'code' => '<?php
                    /**
                     * @param array<string, string> $a
                     * @param array{a?: string, b?: string} $shape
                     */
                    function f(array $a, array $shape, string $k): void {
                        switch ($a[$k] ?? "a") {
                            case "a":
                            case "b":
                                $x = $a[$k] ?? null;
                                /** @psalm-check-type-exact $x = "a"|"b"|null */
                        }

                        switch ($shape[$k] ?? "a") {
                            case "a":
                            case "b":
                                $x = $shape[$k] ?? null;
                                /** @psalm-check-type-exact $x = "a"|"b"|null */
                        }
                    }',
            ],
            'switchManyGetClass' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}
                    class D extends A {}

                    function foo(A $a) : void {
                        switch(get_class($a)) {
                            case B::class:
                            case C::class:
                            case D::class:
                                echo "goodbye";
                        }
                    }',
            ],
            'switchManyStrings' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        switch($s) {
                            case "a":
                            case "b":
                            case "c":
                                echo "goodbye";
                        }
                    }',
            ],
            'allSwitchesMet' => [
                'code' => '<?php
                    $a = rand(0, 1) ? "a" : "b";

                    switch ($a) {
                        case "a":
                            $foo = "hello";
                            break;

                        case "b":
                            $foo = "goodbye";
                            break;
                    }

                    echo $foo;',
            ],
            'impossibleCaseDefaultWithThrow' => [
                'code' => '<?php
                    $a = rand(0, 1) ? "a" : "b";

                    switch ($a) {
                        case "a":
                            break;

                        case "b":
                            break;

                        default:
                            throw new \Exception("should never happen");
                    }',
            ],
            'switchOnUnknownInts' => [
                'code' => '<?php
                    function foo(int $a, int $b, int $c) : void {
                        switch ($a) {
                            case $b:
                                break;
                            case $c:
                                break;
                        }
                    }',
            ],
            'switchNullable1' => [
                'code' => '<?php
                    function foo(?string $s) : void {
                        switch ($s) {
                            case "hello":
                            case "goodbye":
                                echo "cool";
                                break;
                            case "hello again":
                                echo "cool";
                                break;
                        }
                    }',
            ],
            'switchNullable2' => [
                'code' => '<?php
                    function foo(?string $s) : void {
                        switch ($s) {
                            case "hello":
                                echo "cool";
                            case "goodbye":
                                echo "cooler";
                                break;
                            case "hello again":
                                echo "cool";
                                break;
                        }
                    }',
            ],
            'switchNullable3' => [
                'code' => '<?php
                    function foo(?string $s) : void {
                        switch ($s) {
                            case "hello":
                                echo "cool";
                                break;
                            case "goodbye":
                                echo "cool";
                                break;
                            case "hello again":
                                echo "cool";
                                break;
                        }
                    }',
            ],
            'switchNullable4' => [
                'code' => '<?php
                    function foo(?string $s, string $a, string $b) : void {
                        switch ($s) {
                            case $a:
                            case $b:
                                break;
                        }
                    }',
            ],
            'removeChangedVarsFromReasonableClauses' => [
                'code' => '<?php
                    function r() : bool {
                        return (bool)rand(0, 1);
                    }

                    function foo(string $s) : void {
                        if (($s === "a" || $s === "b")
                            && ($s === "a" || r())
                            && ($s === "b" || r())
                            && (r() || r())
                        ) {
                            // do something
                        } else {
                            return;
                        }

                        switch ($s) {
                            case "a":
                                break;
                            case "b":
                                break;
                        }
                    }',
            ],
            'preventBadClausesFromBleeding' => [
                'code' => '<?php
                    function foo (string $s) : void {
                        if ($s === "a" && rand(0, 1)) {

                        } elseif ($s === "b" && rand(0, 1)) {

                        } else {
                            return;
                        }

                        switch ($s) {
                            case "a":
                                echo "hello";
                                break;
                            case "b":
                                echo "goodbye";
                                break;
                        }
                    }',
            ],
            'alwaysReturns' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b" $s
                     */
                    function foo(string $s) : string {
                        switch ($s) {
                            case "a":
                                return "hello";

                            case "b":
                            return "goodbye";
                        }
                    }',
            ],
            'switchVarConditionalAssignment' => [
                'code' => '<?php
                    switch (rand(0, 4)) {
                        case 0:
                            $b = 2;
                            if (rand(0, 1)) {
                                $a = false;
                                break;
                            }

                        default:
                            $a = true;
                            $b = 1;
                    }',
                'assertions' => [
                    '$a' => 'bool',
                    '$b' => 'int',
                ],
            ],
            'switchVarConditionalReAssignment' => [
                'code' => '<?php
                    $a = false;
                    switch (rand(0, 4)) {
                        case 0:
                            $b = 1;
                            if (rand(0, 1)) {
                                $a = false;
                                break;
                            }

                        default:
                            $a = true;
                    }',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'moreThan30Cases' => [
                'code' => '<?php
                    function f(string $a) : void {
                        switch ($a) {
                            case "a":
                            case "b":
                            case "c":
                            case "d":
                            case "e":
                            case "f":
                            case "g":
                            case "h":
                            case "i":
                            case "j":
                            case "k":
                            case "l":
                            case "m":
                            case "n":
                            case "o":
                            case "p":
                            case "q":
                            case "r":
                            case "s":
                            case "t":
                            case "u":
                            case "v":
                            case "w":
                            case "x":
                            case "y":
                            case "z":
                            case "A":
                            case "B":
                            case "C":
                            case "D":
                            case "E":
                                return;
                        }
                    }',
            ],
            'anotherLongSwitch' => [
                'code' => '<?php
                    /**
                     * @param  ?string  $fq_const_name
                     * @param  string   $const_name
                     * @param array<string, bool> $predefined_constants
                     *
                     * @return string|null
                     */
                    function getGlobalConstType(
                        ?string $fq_const_name,
                        string $const_name,
                        array $predefined_constants
                    ) {
                        if ($const_name === "STDERR"
                            || $const_name === "STDOUT"
                            || $const_name === "STDIN"
                        ) {
                            return "hello";
                        }

                        if ($fq_const_name !== null && (isset($predefined_constants[$fq_const_name])
                            || isset($predefined_constants[$const_name])
                        )) {
                            switch ($const_name) {
                                case "PHP_MAJOR_VERSION":
                                case "PHP_ZTS":
                                    return "int";

                                case "PHP_FLOAT_EPSILON":
                                case "PHP_FLOAT_MAX":
                                case "PHP_FLOAT_MIN":
                                    return "float";
                            }

                            if (isset($predefined_constants[$fq_const_name])) {
                                return "mixed";
                            }

                            return "hello";
                        }

                        return null;
                    }',
            ],
            'evenLongerSwitch' => [
                'code' => '<?php
                    function foo(string $f) : string {
                        switch ($f) {
                            case "str1";
                                return "foo1";
                            case "str2";
                                return "foo2";
                            case "str3";
                                return "foo3";
                            case "str4";
                                return "foo4";
                            case "str5";
                                return "foo5";
                            case "str6";
                                return "foo6";
                            case "str7";
                                return "foo7";
                            case "str8";
                                return "foo8";
                            case "str9";
                                return "foo9";
                            case "str10";
                                return "foo10";
                            case "str11";
                                return "foo11";
                            case "str12";
                                return "foo12";
                            case "str13";
                                return "foo13";
                            case "str14";
                                return "foo14";
                            case "str15";
                                return "foo15";
                            case "str16";
                                return "foo16";
                            case "str17";
                                return "foo17";
                            case "str18";
                                return "foo18";
                            case "str19";
                                return "foo19";
                            case "str20";
                                return "foo20";
                            case "str21";
                                return "foo21";
                            case "str22";
                                return "foo22";
                            case "str23";
                                return "foo23";
                            case "str24";
                                return "foo24";
                            case "str25";
                                return "foo25";
                            case "str26";
                                return "foo26";
                            case "str27";
                                return "foo27";
                            case "str28";
                                return "foo28";
                            case "str29";
                                return "foo29";
                            case "str30";
                                return "foo30";
                            case "str31";
                                return "foo31";
                            case "str32";
                                return "foo32";
                            case "str33";
                                return "foo33";
                            case "str34";
                                return "foo34";
                            case "str35";
                                return "foo35";
                            case "str36";
                                return "foo36";
                            case "str37";
                                return "foo37";
                            case "str38";
                                return "foo38";
                            case "str39";
                                return "foo39";
                            case "str40";
                                return "foo40";
                            case "str41";
                                return "foo41";
                            case "str42";
                                return "foo42";
                            case "str43";
                                return "foo43";
                            case "str44";
                                return "foo44";
                            case "str45";
                                return "foo45";
                            case "str46";
                                return "foo46";
                            case "str47";
                                return "foo47";
                            case "str48";
                                return "foo48";
                            case "str49";
                                return "foo49";
                            case "str50";
                                return "foo50";
                            case "str51";
                                return "foo51";
                            case "str52";
                                return "foo52";
                            case "str53";
                                return "foo53";
                            case "str54";
                                return "foo54";
                            case "str55";
                                return "foo55";
                            case "str56";
                                return "foo56";
                            case "str57";
                                return "foo57";
                            case "str58";
                                return "foo58";
                            case "str59";
                                return "foo59";
                            case "str60";
                                return "foo60";
                            case "str61";
                                return "foo61";
                            case "str62";
                                return "foo62";
                            case "str63";
                                return "foo63";
                            case "str64";
                                return "foo64";
                            case "str65";
                                return "foo65";
                            case "str66";
                                return "foo66";
                            case "str67";
                                return "foo67";
                            case "str68";
                                return "foo68";
                            case "str70";
                                return "foo70";
                            case "str71";
                                return "foo71";
                            case "str72";
                                return "foo72";
                            case "str73";
                                return "foo73";
                            case "str74";
                                return "foo74";
                            case "str75";
                                return "foo75";
                            case "str76";
                                return "foo76";
                            case "str77";
                                return "foo77";
                            case "str78";
                                return "foo78";
                            case "str79";
                                return "foo79";
                            case "str80";
                                return "foo80";
                            case "str81";
                                return "foo81";
                            case "str82";
                                return "foo82";
                            case "str83";
                                return "foo83";
                            case "str84";
                                return "foo84";
                            case "str85";
                                return "foo85";
                            case "str86";
                                return "foo86";
                            case "str87";
                                return "foo87";
                            case "str88";
                                return "foo88";
                            case "str89";
                                return "foo89";
                            case "str90";
                                return "foo90";
                            case "str91";
                                return "foo91";
                            case "str92";
                                return "foo92";
                            case "str93";
                                return "foo93";
                            case "str94";
                                return "foo94";
                            case "str95";
                                return "foo95";
                            case "str96";
                                return "foo96";
                            case "str97";
                                return "foo97";
                            case "str98";
                                return "foo98";
                            case "str99";
                                return "foo99";
                            case "str100";
                                return "foo100";
                            case "str101";
                                return "foo101";
                            case "str102";
                                return "foo102";
                            case "str103";
                                return "foo103";
                            case "str104";
                                return "foo104";
                            case "str105";
                                return "foo105";
                            case "str106";
                                return "foo106";
                            case "str107";
                                return "foo107";
                            case "str108";
                                return "foo108";
                            case "str109";
                                return "foo109";
                            case "str110";
                                return "foo110";
                            case "str111";
                                return "foo111";
                            case "str112";
                                return "foo112";
                            case "str113";
                                return "foo113";
                            case "str114";
                                return "foo114";
                            case "str115";
                                return "foo115";
                            case "str116";
                                return "foo116";
                            case "str117";
                                return "foo117";
                            case "str118";
                                return "foo118";
                            case "str119";
                                return "foo119";
                            case "str120";
                                return "foo120";
                            case "str121";
                                return "foo121";
                            case "str122";
                                return "foo122";
                            case "str123";
                                return "foo123";
                            case "str124";
                                return "foo124";
                            case "str125";
                                return "foo125";
                            case "str126";
                                return "foo126";
                            case "str127";
                                return "foo127";
                            case "str128";
                                return "foo128";
                            case "str129";
                                return "foo129";
                            case "str130";
                                return "foo130";
                            case "str131";
                                return "foo131";
                            case "str132";
                                return "foo132";
                            case "str133";
                                return "foo133";
                            case "str134";
                                return "foo134";
                            case "str135";
                                return "foo135";
                            case "str136";
                                return "foo136";
                            case "str137";
                                return "foo137";
                            case "str138";
                                return "foo138";
                            case "str139";
                                return "foo139";
                            case "str140";
                                return "foo140";
                            case "str141";
                                return "foo141";
                            case "str142";
                                return "foo142";
                            case "str143";
                                return "foo143";
                            case "str144";
                                return "foo144";
                            case "str145";
                                return "foo145";
                            case "str146";
                                return "foo146";
                            case "str147";
                                return "foo147";
                            case "str148";
                                return "foo148";
                            case "str149";
                                return "foo149";
                            default;
                                return "foo69";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'switchTruthyWithBoolean' => [
                'code' => '<?php
                    $a = rand(0,1) ? new \DateTime() : null;

                    switch(true) {
                        case $a !== null && $a->format("Y") === "2020":
                            $a->format("d-m-Y");
                    }',
            ],
            'evenWorseSwitch' => [
                'code' => '<?php
                    function foo(string $locale) : int {
                        switch ($locale) {
                            case "af":
                            case "af_ZA":
                            case "bn":
                            case "bn_BD":
                            case "bn_IN":
                            case "bg":
                            case "bg_BG":
                            case "ca":
                            case "ca_AD":
                            case "ca_ES":
                            case "ca_FR":
                            case "ca_IT":
                            case "da":
                            case "da_DK":
                            case "de":
                            case "de_AT":
                            case "de_BE":
                            case "de_CH":
                            case "de_DE":
                            case "de_LI":
                            case "de_LU":
                            case "el":
                            case "el_CY":
                            case "el_GR":
                            case "en":
                            case "en_AG":
                            case "en_AU":
                            case "en_BW":
                            case "en_CA":
                            case "en_DK":
                            case "en_GB":
                            case "en_HK":
                            case "en_IE":
                            case "en_IN":
                            case "en_NG":
                            case "en_NZ":
                            case "en_PH":
                            case "en_SG":
                            case "en_US":
                            case "en_ZA":
                            case "en_ZM":
                            case "en_ZW":
                            case "es_VE":
                                return 3;
                        }

                        return 4;
                    }',
            ],
            'suppressParadox' => [
                'code' => '<?php
                    /** @psalm-var 1|2|3 $i */
                    $i = rand(1, 3);

                    /** @psalm-suppress ParadoxicalCondition */
                    switch($i) {
                        case 1: break;
                        case 2: break;
                        case 3: break;
                        default:
                            echo "bar";
                    }',
            ],
            'switchGetClassProperty' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    class C {
                        /** @var mixed */
                        public $a;

                        function foo() : void {
                            if (rand(0, 1)) {
                                $this->a = new A();
                            }

                            /** @psalm-suppress MixedArgument */
                            switch (get_class($this->a)) {
                                case B::class:
                                    echo "here";
                            }
                        }
                    }',
            ],
            'noCrashOnComplicatedCases' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}

                    /**
                     * @psalm-suppress MixedAssignment
                     * @psalm-suppress MixedArrayAccess
                     */
                    function foo(array $columns) : bool
                    {
                        foreach ($columns as $c) {
                            switch (true) {
                                case isset($c["a"]) || $c["b"] || $c["c"]:
                                case $c["t"] instanceof A && rand(0, 1):
                                case $c["t"] instanceof B && rand(0, 1):
                                case $c["t"] instanceof C && rand(0, 1):
                                    return false;
                            }
                        }

                        return true;
                    }',
            ],
            'alwaysReturnsWithConditionalReturnFirst' => [
                'code' => '<?php
                    function getRows(string $s) : int {
                        if (rand(0, 1)) {
                            return 1;
                        }

                        switch ($s) {
                            case "a":
                                return 2;
                            default:
                                return 1;
                        }
                    }',
            ],
            'loopWithSwitchAlwaysReturns' => [
                'code' => '<?php
                    function b(): int {
                        foreach([1,2] as $i) {
                            continue;
                        }

                        switch (random_int(1, 10)) {
                            case 1:
                                return 1;
                            default:
                                return 2;
                        }
                    }',
            ],
            'noCrashWithComplexMethodCallSwitches' => [
                'code' => '<?php
                    function fromFoo(): int {
                       switch (true) {
                           case (rand(0, 1) && rand(0, 2)):
                           case (rand(0, 3) && rand(0, 4)):
                           case (rand(0, 5) && rand(0, 6)):
                           case (rand(0, 7) && rand(0, 8)):
                           case (rand(0, 7) && rand(0, 8)):
                           case (rand(0, 7) && rand(0, 8)):
                           case (rand(0, 7) && rand(0, 8)):
                               return 1;
                           default:
                               return 0;
                       }
                   }',
            ],
            'terminatesAfterContinueInsideWhile' => [
                'code' => '<?php
                    function foo(): int {
                        switch (true) {
                            default:
                                while (rand(0, 1)) {
                                    if (rand(0, 1)) {
                                        continue;
                                    }
                                    return 1;
                                }
                                return 2;
                        }
                    }',
            ],
            'switchDoesNotReturnNever' => [
                'code' => '<?php
                    function a(int $i): ?bool {
                        switch($i) {
                            case 1:
                                return false;
                            default:
                                return null;
                        }
                    }',
            ],
            'nonTotalSwitchStillSometimesExits' => [
                'code' => '<?php
                    function takesAnInt(string $str): ?int{
                        switch ($str) {
                            case "a":
                                return 5;

                            case "b":
                                return null;
                        }

                        throw new Exception();
                    }',
            ],
            'switchWithLeftoverFunctionCallUsesTheFunction' => [
                'code' => '<?php

                    function bar (string $name): int {
                        switch ($name) {
                                case "a":
                                case ucfirst("a"):
                                    return 1;
                        }
                        return -1;
                    }',
            ],
            'issetOfVarFromLaterCaseEndingInConditionalThrow' => [
                'code' => '<?php
                    function f(string $s, bool $flag): void {
                        switch ($s) {
                            case "D":
                                echo "d";
                                break;
                            case "A":
                                $rec = 1;
                                if ($flag) {
                                    throw new RuntimeException("x");
                                }
                                break;
                        }
                        if (isset($rec)) {
                            echo $rec;
                        }
                    }',
            ],
            'issetOfVarPossiblyAssignedInLaterCaseEndingInConditionalThrow' => [
                'code' => '<?php
                    function f(string $s, bool $flag, bool $x): void {
                        switch ($s) {
                            case "D":
                                break;
                            case "A":
                                if ($x) {
                                    $rec = 1;
                                }
                                if ($flag) {
                                    throw new RuntimeException("x");
                                }
                                break;
                        }
                        if (isset($rec)) {
                            echo "set";
                        }
                    }',
            ],
            'issetOfVarsFromTwoCasesEndingInConditionalThrow' => [
                'code' => '<?php
                    function f(string $s, bool $flag): void {
                        switch ($s) {
                            case "A":
                                $a = 1;
                                if ($flag) {
                                    throw new RuntimeException("x");
                                }
                                break;
                            case "B":
                                $b = 1;
                                if ($flag) {
                                    throw new RuntimeException("x");
                                }
                                break;
                            default:
                                break;
                        }
                        if (isset($a) || isset($b)) {
                            echo "set";
                        }
                    }',
            ],
            'issetOfVarFromNestedSwitchInLaterCaseEndingInConditionalThrow' => [
                'code' => '<?php
                    function f(string $s, string $u, bool $flag): void {
                        switch ($s) {
                            case "D":
                                break;
                            case "A":
                                switch ($u) {
                                    case "x":
                                        break;
                                    case "y":
                                        $rec = 1;
                                        break;
                                }
                                if ($flag) {
                                    throw new RuntimeException("x");
                                }
                                break;
                        }
                        if (isset($rec)) {
                            echo "set";
                        }
                    }',
            ],
            'issetOfVarFromNestedSwitchCaseEndingInConditionalThrow' => [
                'code' => '<?php
                    function f(string $s, string $u, bool $flag): void {
                        switch ($s) {
                            case "D":
                                break;
                            case "A":
                                switch ($u) {
                                    case "y":
                                        $rec = 1;
                                        if ($flag) {
                                            throw new RuntimeException("x");
                                        }
                                        break;
                                    case "x":
                                        break;
                                }
                                break;
                        }
                        if (isset($rec)) {
                            echo "set";
                        }
                    }',
            ],
            'issetOfVarFromCaseAfterDefaultEndingInConditionalThrow' => [
                'code' => '<?php
                    function f(string $s, bool $flag): void {
                        switch ($s) {
                            default:
                                break;
                            case "A":
                                $rec = 1;
                                if ($flag) {
                                    throw new RuntimeException("x");
                                }
                                break;
                        }
                        if (isset($rec)) {
                            echo "set";
                        }
                    }',
            ],
            'breakTwoOutOfNestedSwitchKeepsItsValueAfterTheOuterSwitch' => [
                'code' => '<?php
                    /** @var string */
                    $s = (string) rand(0, 1);
                    /** @var string */
                    $u = (string) rand(0, 1);
                    switch ($s) {
                        case "A":
                            switch ($u) {
                                case "x":
                                    $q = 1;
                                    break 2;
                            }
                            $q = 2;
                            break;
                        default:
                            $q = 3;
                    }',
                'assertions' => [
                    '$q===' => '1|2|3',
                ],
            ],
            'breakTwoOutOfEveryCaseOfNestedSwitch' => [
                'code' => '<?php
                    /** @var string */
                    $s = (string) rand(0, 1);
                    /** @var string */
                    $u = (string) rand(0, 1);
                    switch ($s) {
                        case "A":
                            switch ($u) {
                                case "x":
                                    $q = 1;
                                    break 2;
                                default:
                                    $q = 2;
                                    break 2;
                            }
                            break;
                        default:
                            $q = 3;
                    }',
                'assertions' => [
                    '$q===' => '1|2|3',
                ],
            ],
            'breakTwoOutOfNestedSwitchStaysInTheLoop' => [
                'code' => '<?php
                    /** @var string */
                    $s = (string) rand(0, 1);
                    /** @var string */
                    $u = (string) rand(0, 1);
                    $q = null;
                    while (true) {
                        switch ($s) {
                            case "A":
                                switch ($u) {
                                    case "x":
                                        break 2;
                                }
                                exit;
                        }
                        $q = 1;
                        if (rand(0, 1)) {
                            break;
                        }
                    }',
                'assertions' => [
                    '$q===' => '1',
                ],
            ],
            'breakOutOfNestedSwitchCaseThatEndsWithBreakTwo' => [
                'code' => '<?php
                    function f(string $s, string $u, bool $c): void {
                        switch ($s) {
                            case "A":
                                switch ($u) {
                                    case "x":
                                        if ($c) {
                                            $q = 1;
                                            break;
                                        }
                                        break 2;
                                    default:
                                        $q = 2;
                                }
                                echo $q;
                                break;
                        }
                    }',
            ],
            'breakInLoopKeepsWhatTheVarWasCheckedForWhenTheCaseChangesItBeforeReturning' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(?int $a, string $s, bool $c, array $l): void {
                        $b = $a !== null;
                        foreach ($l as $_) {
                            switch ($s) {
                                case "A":
                                    if ($c) {
                                        break;
                                    }
                                    $a = null;
                                    return;
                            }
                        }
                        if ($b) {
                            echo $a + 1;
                        }
                    }',
            ],
            'breakKeepsWhatTheVarWasCheckedForWhenTheCaseChangesItBeforeReturning' => [
                'code' => '<?php
                    function f(?int $a, string $s, bool $c): void {
                        $b = $a !== null;
                        switch ($s) {
                            case "A":
                                if ($c) {
                                    break;
                                }
                                $a = null;
                                return;
                        }
                        if ($b) {
                            echo $a + 1;
                        }
                    }',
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
            'variableUnsetBeforeABreakOfACaseThatReturnsIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(int $i, bool $c): void {
                        $x = 1;
                        switch ($i) {
                            case 1:
                                if ($c) {
                                    unset($x);
                                    break;
                                }
                                return;
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'openArrayShapeACaseReplacesKeepsTheTypesOfTheCasesThatLeaveItAlone' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, ...<string, string>} $a
                     * @param array{b: float, ...} $b
                     */
                    function f(string $s, array $a, array $b): void {
                        switch ($s) {
                            case "1":
                                break;
                            case "2":
                                $a = $b;
                                break;
                            case "3":
                                break;
                            case "4":
                                break;
                            case "5":
                                break;
                        }

                        /** @psalm-trace $a */
                        echo "end";
                    }',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:22:25 - $a: non-empty-array{a?: int|mixed|string, b?: float|string',
            ],
            'variableAssignedInALaterLabelOfACoalescedValueMayBeUndefined' => [
                'code' => '<?php
                    function g(): string {
                        return "b";
                    }

                    function f(?string $s): void {
                        switch ($s ?? "") {
                            case "":
                            case ($x = g()):
                                echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'impossibleLabelInAGroupOfACoalescedCall' => [
                'code' => '<?php
                    /** @return "a"|"b"|null */
                    function g(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    switch (g() ?? "") {
                        case "a":
                        case "zz":
                            echo 1;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'impossibleLabelInAGroupOfACoalescedValueHoldingItsDefault' => [
                'code' => '<?php
                    /** @param "a"|"b"|null $s */
                    function f(?string $s): void {
                        switch ($s ?? "c") {
                            case "c":
                            case "zz":
                            case "b":
                                echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'offsetOfAListThatMayBeMissingInAGroupHoldingItsDefault' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (preg_match("/a(b)?/", $s, $m) !== 1) {
                            return 1;
                        }

                        switch ($m[1] ?? "") {
                            case "":
                            case "b":
                                return strlen($m[1]);
                        }

                        return 5;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nestedOffsetThatMayBeMissingInAGroupHoldingItsDefault' => [
                'code' => '<?php
                    /** @param array{k: array{l?: string}} $a */
                    function f(array $a): string {
                        switch ($a["k"]["l"] ?? "a") {
                            case "a":
                            case "b":
                                return $a["k"]["l"];
                        }

                        return "";
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'coalesceOfAnOffsetThatIsAlwaysSetInASwitch' => [
                'code' => '<?php
                    /** @param array{k: "a"|"b"|"c"} $a */
                    function f(array $a): string {
                        switch ($a["k"] ?? "") {
                            case "a":
                            case "b":
                                return "x";
                        }

                        return "z";
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33',
            ],
            'impossibleGroupOfACoalescedValue' => [
                'code' => '<?php
                    /** @param "a"|"b"|null $s */
                    function f(?string $s): void {
                        switch ($s ?? "") {
                            case "yy":
                            case "ww":
                                echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'impossibleCaseOfAnOffsetTheConditionAssigns' => [
                'code' => '<?php
                    /** @return "a"|"b" */
                    function get(): string {
                        return "a";
                    }

                    /** @param ArrayObject<string, string> $o */
                    function f(ArrayObject $o): void {
                        switch ($o["k"] = get()) {
                            case "a":
                                echo 1;
                                break;
                            case "d":
                                echo 2;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'impossibleDefaultAssigningTheVariable' => [
                'code' => '<?php
                    /** @param "a"|"b" $s */
                    function f(string $s): string {
                        switch ($s) {
                            case "a":
                                break;
                            case "b":
                                break;
                            default:
                                $s = "c";
                        }

                        return $s;
                    }',
                'error_message' => 'ParadoxicalCondition',
            ],
            'repeatedLastValueOfABool' => [
                'code' => '<?php
                    function f(bool $b): void {
                        switch ($b) {
                            case true:
                                echo 1;
                                break;
                            case false:
                                echo 2;
                                break;
                            case false:
                                echo 3;
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34',
            ],
            'variableACaseOnlyReadsStaysUndefinedAfterTheSwitch' => [
                'code' => '<?php
                    function g(int $i): void {
                        switch ($i) {
                            case 1:
                                /** @psalm-suppress UndefinedVariable */
                                echo $s;
                                break;
                        }

                        echo $s;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30',
                'error_levels' => ['MixedArgument'],
            ],
            'variableACasePassesToAnUnknownFunctionStaysUndefinedAfterTheSwitch' => [
                'code' => '<?php
                    function g(int $i): void {
                        switch ($i) {
                            case 1:
                                /** @psalm-suppress UndefinedFunction, PossiblyUndefinedVariable */
                                undefined_fn($s);
                                break;
                        }

                        echo $s;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30',
                'error_levels' => ['MixedArgument'],
            ],
            'issetOfVarFromLaterCaseEndingInConditionalThrowKnowsItsValue' => [
                'code' => '<?php
                    function f(string $s, bool $flag): void {
                        switch ($s) {
                            case "D":
                                echo "d";
                                break;
                            case "A":
                                $rec = 1;
                                if ($flag) {
                                    throw new RuntimeException("x");
                                }
                                break;
                        }
                        if (isset($rec)) {
                            echo $rec === 1 ? "one" : "other";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'switchOverGetClassOfAClassThatIsNotFinalMayMatchNoCase' => [
                'code' => '<?php
                    final class Bar {}
                    class Baz {}

                    function test(Bar|Baz $instance): string {
                        switch (get_class($instance)) {
                            case Bar::class:
                                return "bar";

                            case Baz::class:
                                return "baz";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'gettypeOfTwoVariablesNarrowsNeitherOfThem' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function foo(int|string $x, int|string $y): void {
                        $t = rand(0, 1) ? gettype($x) : gettype($y);

                        switch ($t) {
                            case "string":
                                takesString($x);
                                break;
                        }
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:45',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'gettypeBesideALiteralOfItsArmNarrowsNothing' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function foo(int|string $x): void {
                        $t = rand(0, 1) ? gettype($x) : "string";

                        switch ($t) {
                            case "string":
                                takesString($x);
                                break;
                        }
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:45',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getDebugTypeAfterALiteralOfItsArmNarrowsNothing' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function foo(int|string $x): void {
                        $t = rand(0, 1) ? "string" : get_debug_type($x);

                        switch ($t) {
                            case "string":
                                takesString($x);
                                break;
                        }
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:45',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'gettypeOfThreeVariablesNarrowsNoneOfThem' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function foo(int|string $x, int|string $y, int|string $z): void {
                        $t = rand(0, 1) ? gettype($x) : (rand(0, 1) ? gettype($y) : gettype($z));

                        switch ($t) {
                            case "string":
                                takesString($x);
                                break;
                        }
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:45',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'continueTargetingASwitchInALoop' => [
                'code' => '<?php
                    foreach ([1, 2] as $i) {
                        switch ($i) {
                            case 1:
                                continue;
                        }

                        echo $i;
                    }',
                'error_message' => 'ContinueTargetingSwitch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33 - "continue" targeting switch is equivalent to "break". Did you mean to use "continue 2',
            ],
            'continueTargetingASwitchOutsideALoop' => [
                'code' => '<?php
                    function f(string $s): void {
                        switch ($s) {
                            case "A":
                                continue;
                        }
                    }',
                'error_message' => 'ContinueTargetingSwitch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33 - "continue" targeting switch is equivalent to "break',
            ],
            'continueTwoTargetingAnOuterSwitch' => [
                'code' => '<?php
                    foreach ([1, 2] as $i) {
                        switch ($i) {
                            case 1:
                                switch ($i) {
                                    case 1:
                                        continue 2;
                                }
                        }
                    }',
                'error_message' => 'ContinueTargetingSwitch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:41 - "continue 2" targeting switch is equivalent to "break 2". Did you mean to use "continue 3',
            ],
            'caseWritingADynamicKeyOfTheArrayForgetsTheNarrowedOffset' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function f(array $a, string $k, string $j): string {
                        if (isset($a["z"]) && is_string($a["z"])) {
                            switch ($k) {
                                case "a":
                                    $a[$j] = 1;
                                    break;
                                default:
                                    break;
                            }
                            return $a["z"];
                        }
                        return "";
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36 - The inferred type \'1|string\' does not match',
            ],
            'lastCaseFallingOffTheEndAssigningTheKeyOfANarrowedOffsetForgetsTheNarrowing' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /** @param array<string, mixed> $a */
                    function f(array $a, string $k, int $c): void {
                        if (is_int($a[$k])) {
                            switch ($c) {
                                case 1:
                                    break;
                                case 2:
                                    $k = "zz";
                            }

                            takesInt($a[$k]);
                        }
                    }',
                'error_message' => 'MixedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'caseAssigningTheKeyOfANarrowedOffsetForgetsTheNarrowing' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /** @param array<string, mixed> $a */
                    function f(array $a, string $k, int $c): void {
                        if (is_int($a[$k])) {
                            switch ($c) {
                                case 1:
                                    $k = "zz";
                                    break;
                                default:
                                    break;
                            }
                            takesInt($a[$k]);
                        }
                    }',
                'error_message' => 'MixedArgument',
            ],
            'caseAssigningTheKeyOfANarrowedOffsetBeforeANestedBreakForgetsTheNarrowing' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /** @param array<string, mixed> $a */
                    function f(array $a, string $k, int $c, bool $b): void {
                        if (is_int($a[$k])) {
                            switch ($c) {
                                case 1:
                                    $k = "zz";
                                    if ($b) {
                                        break;
                                    }
                                    return;
                                default:
                                    break;
                            }
                            takesInt($a[$k]);
                        }
                    }',
                'error_message' => 'MixedArgument',
            ],
            'caseOfASwitchWithoutDefaultAssigningTheKeyOfANarrowedOffsetForgetsTheNarrowing' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /** @param array<string, mixed> $a */
                    function f(array $a, string $k, int $c): void {
                        if (is_int($a[$k])) {
                            switch ($c) {
                                case 1:
                                    $k = "zz";
                                    break;
                            }
                            takesInt($a[$k]);
                        }
                    }',
                'error_message' => 'MixedArgument',
            ],
            'defaultOfASwitchOnNumericStringsEqualToTheCasesIsImpossible' => [
                'code' => '<?php
                    /** @param "01"|"1" $a */
                    function f(string $a): void {
                        switch ($a) {
                            case "1":
                                break;
                            default:
                                echo "never";
                        }
                    }',
                'error_message' => 'ParadoxicalCondition',
            ],
            'groupedNonNumericStringCasesAreComparedAsOneInArray' => [
                'code' => '<?php
                    /** @param "a"|"b" $a */
                    function f(string $a): void {
                        switch ($a) {
                            case "a":
                            case "b":
                            case "c":
                                echo $a;
                                break;
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'groupedCasesRepeatingALabel' => [
                'code' => '<?php
                    function f(string $s): void {
                        switch ($s) {
                            case "a":
                            case "b":
                            case "a":
                            case "c":
                                echo $s;
                                break;
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'groupedCasesWithALabelTheSubjectCannotBe' => [
                'code' => '<?php
                    /** @param "a"|"b" $s */
                    function f(string $s): void {
                        switch ($s) {
                            case "a":
                            case "z":
                            case "b":
                                echo $s;
                                break;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'groupedCasesWithALabelAnIntOrStringCannotBe' => [
                'code' => '<?php
                    /** @param "a"|"b"|int $s */
                    function f(int|string $s): void {
                        switch ($s) {
                            case "a":
                            case "z":
                            case "b":
                                echo $s;
                                break;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'groupedCasesOnAPropertyRepeatingALabelOfAnEarlierGroup' => [
                'code' => '<?php
                    final class P {
                        public string $p = "";

                        public function f(): void {
                            switch ($this->p) {
                                case "a":
                                case "b":
                                case "c":
                                    return;
                                case "d":
                                case "b":
                                case "e":
                                    echo $this->p;
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:38',
            ],
            'switchTrueCaseThatReassignsAVariableDropsTheEarlierNegations' => [
                'code' => '<?php
                    final class O {
                        public function isEmpty(): bool { return true; }
                    }

                    function g(): ?O { return rand(0, 1) ? new O() : null; }

                    function reassigned(?O $v): void {
                        switch (true) {
                            case $v === null:
                            case ($v = g()) instanceof Exception:
                            case $v->isEmpty():
                                return;
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'switchTrueCaseThatReassignsAVariableAfterReturningCasesDropsTheEarlierNegations' => [
                'code' => '<?php
                    final class O {
                        public function isEmpty(): bool { return true; }
                    }

                    function g(): ?O { return rand(0, 1) ? new O() : null; }

                    function reassigned(?O $v): void {
                        switch (true) {
                            case $v === null:
                                return;
                            case ($v = g()) instanceof Exception:
                                return;
                            case $v->isEmpty():
                                return;
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'bodySharedByGroupedCasesIsNotNarrowedByTheCaseBeforeIt' => [
                'code' => '<?php
                    final class O {
                        public function f(): int {
                            return rand(0, 5);
                        }
                    }

                    function grouped(?O $v): void {
                        switch (true) {
                            case $v === null:
                            case rand(0, 1) === 1:
                                echo $v->f();
                                break;
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'conditionAfterACaseAssigningTheVariableIsNotNarrowedByIt' => [
                'code' => '<?php
                    final class O {
                        public function isEmpty(): bool {
                            return true;
                        }
                    }

                    function g(): ?O {
                        return rand(0, 1) ? new O() : null;
                    }

                    function assigned(?O $v): void {
                        switch (true) {
                            case ($v = g()) === null:
                            case $v->isEmpty():
                                return;
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'switchTrueFallthroughReportsRiskyTruthinessBeforeGroupNarrowing' => [
                'code' => '<?php
                    function f(?string $s): void {
                        switch (true) {
                            case $s:
                                echo "a";
                            case $s !== null:
                                break;
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34',
            ],
            'switchTrueFallthroughReportsRiskyTruthinessOnAnEmptyLabel' => [
                'code' => '<?php
                    function f(?string $s, bool $b, bool $c): void {
                        switch (true) {
                            case $s:
                            case $b:
                                echo "a";
                            case $c:
                                break;
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34',
            ],
            'switchTrueFallthroughSuppressionDoesNotCoverTheNextLabel' => [
                'code' => '<?php
                    function f(?string $s, ?string $t, bool $b): void {
                        switch (true) {
                            /** @psalm-suppress RiskyTruthyFalsyComparison */
                            case $s:
                                echo "1";
                            case $t:
                                echo "2";
                            case $b:
                                echo "3";
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'switchTrueFallthroughSuppressionDoesNotCoverAnEmptyLabelAfterABody' => [
                'code' => '<?php
                    function f(?string $s, ?string $t, bool $b): void {
                        switch (true) {
                            /** @psalm-suppress RiskyTruthyFalsyComparison */
                            case $s:
                                echo "1";
                            case $t:
                            case $b:
                                echo "2";
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'switchTrueFallthroughStackSuppressionDoesNotCoverALabelWithABody' => [
                'code' => '<?php
                    function f(?string $s, ?string $t, bool $b): void {
                        switch (true) {
                            /** @psalm-suppress RiskyTruthyFalsyComparison */
                            case $s:
                            case $t:
                                echo "1";
                            case $b:
                                echo "2";
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'switchTrueFallthroughStillReportsRedundantIssetInOriginalLabel' => [
                'code' => '<?php
                    /** @param array{k: "a"|"b"} $a */
                    function f(array $a): string {
                        $r = "";
                        switch (true) {
                            case isset($a["k"]) && $a["k"] === "a":
                                $r .= "1";
                            case $a["k"] === "b":
                                $r .= "2";
                        }

                        return $r;
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'switchTrueFallthroughStillReportsRedundantIssetInCaseBody' => [
                'code' => '<?php
                    /** @param array{k?: "a"|"b"} $a */
                    function f(array $a): string {
                        $r = "";
                        switch (true) {
                            case ($a["k"] ?? "") === "a":
                                if (isset($a["k"])) {
                                    $r .= "1";
                                }
                            case ($a["k"] ?? "") === "b":
                                $r .= "2";
                        }

                        return $r;
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37',
            ],
            'bodyReachedThroughAFallThroughIsNotNarrowedByTheCaseBeforeIt' => [
                'code' => '<?php
                    final class O {
                        public function f(): int {
                            return rand(0, 5);
                        }
                    }

                    function fallThrough(?O $v): void {
                        switch (true) {
                            case $v === null:
                                echo "null";
                            case rand(0, 1) === 1:
                                echo $v->f();
                                break;
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'getTypeVarReassignedInOneBranch' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function foo(int|string $x): void {
                        $t = gettype($x);
                        if (rand(0, 1)) {
                            $x = 5.0;
                        }

                        switch ($t) {
                            case "string":
                                takesString($x);
                                break;
                        }
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:45',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'switchTrueWithACaseThatAssignsItsVariableIsNotExhaustive' => [
                'code' => '<?php
                    final class A {}
                    function f(): ?A { return rand(0, 1) ? new A() : null; }

                    function assignInCase(): string {
                        $y = new A();
                        switch (true) {
                            case ($y = f()) instanceof A:
                                return "a";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'switchForgetsWhatRelatedAVariableItsConditionAssigns' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, ?string $replacement): int {
                        if ($a === null && $b === null) {
                            return 0;
                        }

                        switch (true) {
                            case ($a = $replacement) !== null:
                                return 1;
                        }

                        return strlen($b);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'switchForgetsWhatRelatedAVariableItsConditionWritesThroughAReference' => [
                'code' => '<?php
                    function setNull(?string &$x): bool { $x = null; return false; }

                    function f(?string $a, ?string $b): int {
                        if ($a === null && $b === null) {
                            return 0;
                        }

                        $r = &$a;

                        switch (true) {
                            case setNull($r):
                                return 1;
                            case $a !== null:
                                return 2;
                        }

                        return strlen($b);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'switchForgetsWhatRelatedAGlobalItsConditionResets' => [
                'code' => '<?php
                    function resetGlobal(): bool { global $g; $g = null; return false; }

                    function f(?string $b): int {
                        global $g;
                        if (!is_string($g) && $g !== null) {
                            return 5;
                        }

                        switch (true) {
                            case $g === null && $b === null:
                                return 0;
                            case resetGlobal():
                                return 1;
                            case $g !== null:
                                return 2;
                        }

                        return strlen($b);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'switchTrueWithACaseThatPassesItsVariableByReferenceIsNotExhaustive' => [
                'code' => '<?php
                    function byRef(string $s): string {
                        $m = 1;
                        switch (true) {
                            case preg_match("/a/", $s, $m) === 1:
                                return "a";
                            case $m === 1:
                                return "b";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'switchTrueWithACaseThatCallsAMethodChangingTheTestedPropertyIsNotExhaustive' => [
                'code' => '<?php
                    final class A {}

                    final class Holder {
                        public ?A $a = null;

                        public function reset(): bool {
                            $this->a = null;
                            return false;
                        }
                    }

                    function viaMethod(Holder $h): string {
                        if ($h->a === null) {
                            return "early";
                        }
                        switch (true) {
                            case $h->reset():
                                return "r";
                            case $h->a instanceof A:
                                return "a";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'switchTrueOverASubclassIsNotExhaustive' => [
                'code' => '<?php
                    class Open {}
                    class Sub extends Open {}

                    function test(Open $instance): string {
                        switch (true) {
                            case $instance instanceof Sub:
                                return "sub";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'switchTrueOverUnrelatedConditionsIsNotExhaustive' => [
                'code' => '<?php
                    function test(int $a, int $b): string {
                        switch (true) {
                            case $a > 1:
                                return "a";
                            case $b > 1:
                                return "b";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'varFromBreakTwoOutOfNestedSwitchIsUndefinedAfterIt' => [
                'code' => '<?php
                    function f(string $s, string $u): void {
                        switch ($s) {
                            case "A":
                                switch ($u) {
                                    case "x":
                                        $q = 1;
                                        break 2;
                                }
                                echo $q;
                                break;
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'varFromContinueTwoOutOfNestedSwitchIsUndefinedAfterIt' => [
                'code' => '<?php
                    function f(string $s, string $u): void {
                        switch ($s) {
                            case "A":
                                switch ($u) {
                                    case "x":
                                        $q = 1;
                                        continue 2;
                                }
                                echo $q;
                                break;
                        }
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:38',
                'error_levels' => ['ContinueTargetingSwitch'],
            ],
            'varFromCaseThatThrowsOrBreaksTwoIsUndefinedAfterNestedSwitch' => [
                'code' => '<?php
                    function f(string $s, string $u, bool $c): void {
                        switch ($s) {
                            case "A":
                                switch ($u) {
                                    case "x":
                                        $q = 1;
                                        if ($c) {
                                            throw new RuntimeException();
                                        }
                                        break 2;
                                }
                                echo $q;
                                break;
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'breakTwoOutOfNestedSwitchForgetsWhatTheVarWasCheckedFor' => [
                'code' => '<?php
                    function f(?int $a, string $s, string $u): void {
                        $b = $a !== null;
                        switch ($s) {
                            case "A":
                                switch ($u) {
                                    default:
                                        $a = null;
                                        break 2;
                                }
                        }
                        if ($b) {
                            echo $a + 1;
                        }
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'breakTwoOutOfLoopInCaseForgetsWhatTheVarWasCheckedFor' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(?int $a, string $s, string $u, array $l): void {
                        $b = $a !== null;
                        switch ($s) {
                            case "A":
                                foreach ($l as $_) {
                                    switch ($u) {
                                        default:
                                            $a = null;
                                            break 2;
                                    }
                                }
                        }
                        if ($b) {
                            echo $a + 1;
                        }
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'breakBeforeReturnForgetsWhatTheVarWasCheckedFor' => [
                'code' => '<?php
                    function f(?int $a, string $s, bool $c): void {
                        $b = $a !== null;
                        switch ($s) {
                            case "A":
                                if ($c) {
                                    $a = null;
                                    break;
                                }
                                return;
                        }
                        if ($b) {
                            echo $a + 1;
                        }
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'breakTwoOutOfLoopAfterBreakForgetsWhatTheVarWasCheckedFor' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(?int $a, string $s, bool $c, array $l): void {
                        $b = $a !== null;
                        foreach ($l as $_) {
                            switch ($s) {
                                case "A":
                                    if ($c) {
                                        break;
                                    }
                                    $a = null;
                                    break 2;
                            }
                        }
                        if ($b) {
                            echo $a + 1;
                        }
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'continueTwoAfterBreakForgetsWhatTheVarWasCheckedFor' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(?int $a, string $s, bool $c, array $l): void {
                        $b = $a !== null;
                        foreach ($l as $_) {
                            switch ($s) {
                                case "A":
                                    if ($c) {
                                        break;
                                    }
                                    $a = null;
                                    continue 2;
                            }
                        }
                        if ($b) {
                            echo $a + 1;
                        }
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'varFromBreakTwoOutOfLoopIsUndefinedAfterTheSwitch' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, string $s): void {
                        foreach ($l as $_) {
                            switch ($s) {
                                case "x":
                                    $q = 1;
                                    break 2;
                            }
                            echo $q;
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'varFromBreakTwoOutOfLoopIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, string $s): void {
                        foreach ($l as $_) {
                            switch ($s) {
                                case "x":
                                    $q = 1;
                                    break 2;
                            }
                        }
                        echo $q;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'assignmentThatACaseConditionMaySkipIsNotNarrowedOnFallthrough' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    function foo(): ?Foo {
                        return random_int(0, 1) ? new Foo : null;
                    }

                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(): void {
                        $x = new Foo;
                        switch (true) {
                            case c() && ($x = foo()) === null:
                                echo "a";
                                // fallthrough
                            case c():
                                $x->bar();
                                return;
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'assignmentThatACaseConditionMaySkipIsNotNarrowedWhereItsValueIsCompared' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    function foo(): ?Foo {
                        return random_int(0, 1) ? new Foo : null;
                    }

                    function c(): bool {
                        return (bool) random_int(0, 1);
                    }

                    function f(bool $b): void {
                        $x = new Foo;
                        switch ($b) {
                            case c() && ($x = foo()) === null:
                                return;
                        }
                        $x->bar();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'typeReadInACaseConditionIsForgottenInTheCasesAfterAWriteOfTheVariable' => [
                'code' => '<?php
                    function foo(): int|string {
                        return random_int(0, 1) ? 1 : "a";
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    function f(int|string $a): void {
                        switch (true) {
                            case ($type = gettype($a)) === "integer" && random_int(0, 1):
                                return;
                            case ($a = foo()) === 5:
                                return;
                            case $type === "string":
                                takesString($a);
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeReadInACaseConditionIsForgottenAfterTheSwitchWhereAnotherConditionWritesTheVariable' => [
                'code' => '<?php
                    function foo(): int|string {
                        return random_int(0, 1) ? 1 : "a";
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    function f(int|string $a): void {
                        switch (true) {
                            case ($type = gettype($a)) === "integer" && random_int(0, 1):
                                return;
                            case ($a = foo()) === 5:
                                return;
                        }
                        if ($type === "string") {
                            takesString($a);
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeReadInACaseConditionThatFallsThroughIsForgottenOnceTheNextOneWritesTheVariable' => [
                'code' => '<?php
                    function foo(): int|string {
                        return random_int(0, 1) ? 1 : "a";
                    }

                    function f(int|string $a): void {
                        switch (true) {
                            case ($type = gettype($a)) === "string" && random_int(0, 1):
                                echo "x";
                                // fallthrough
                            case ($a = foo()) === 5:
                                if ($type === "string") {
                                    echo strlen($a);
                                }
                                return;
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignmentInCaseConditionAfterFallthroughUndefinedOnFallthrough' => [
                'code' => '<?php
                    function g(): string {
                        return (string) random_int(0, 9);
                    }

                    function undefinedOnFallthrough(bool $a): void {
                        switch (true) {
                            case $a:
                                echo "a";
                                // fallthrough
                            case ($z = g()) !== "":
                                echo $z;
                                return;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varFromContinueTwoOutOfSwitchIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, string $s): void {
                        foreach ($l as $_) {
                            switch ($s) {
                                case "x":
                                    $q = 1;
                                    continue 2;
                            }
                        }
                        echo $q;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varBoundByReferenceInAnotherCaseOfASwitchInALoopIsPossiblyUndefined' => [ // #17046
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function f(array $tokens, string $value): void {
                        $state = "start";
                        foreach ($tokens as $token) {
                            switch ($state) {
                                case "start":
                                    $current = &$value;
                                    $state = "next";
                                    break;
                                case "next":
                                    echo $current, $token;
                                    break;
                            }
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:42 - Possibly undefined variable $current, first seen on line 8',
            ],
            'varBoundByReferenceToAnItemInALaterCaseOfASwitchInALoopIsPossiblyUndefined' => [
                'code' => '<?php
                    /**
                     * @param list<string> $tokens
                     * @param array{a: string} $values
                     */
                    function f(array $tokens, array $values): void {
                        $state = "start";
                        while ($tokens) {
                            array_pop($tokens);
                            switch ($state) {
                                case "next":
                                    echo $current;
                                    break;
                                case "start":
                                    $current = &$values["a"];
                                    $state = "next";
                                    break;
                            }
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:42 - Possibly undefined variable $current, first seen on line 15',
            ],
            'varBoundByReferenceInACaseIsPossiblyUndefinedAfterTheSwitch' => [
                'code' => '<?php
                    function f(int $i, string $value): void {
                        switch ($i) {
                            case 1:
                                $a = &$value;
                                break;
                        }
                        echo $a;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:30 - Possibly undefined variable $a, first seen on line 5',
            ],
            'varBoundByReferenceThenUnsetInACaseIsUndefinedAfterTheSwitch' => [
                'code' => '<?php
                    function f(int $i, string $value): void {
                        switch ($i) {
                            case 1:
                                $a = &$value;
                                unset($a);
                                break;
                        }
                        echo $a;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:30 - Cannot find referenced variable $a',
            ],
            'varFromCaseEndingInBreakTwoIsUndefinedAfterNestedSwitch' => [
                'code' => '<?php
                    function f(string $s, string $u, bool $c): void {
                        switch ($s) {
                            case "A":
                                switch ($u) {
                                    case "x":
                                        if ($c) {
                                            break;
                                        }
                                        $r = 1;
                                        break 2;
                                    default:
                                }
                                echo $r;
                                break;
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'varFromConditionalBreakIsPossiblyUndefinedAfterSwitch' => [
                'code' => '<?php
                    function f(string $s, bool $c): void {
                        switch ($s) {
                            case "A":
                                if ($c) {
                                    $q = 1;
                                    break;
                                }
                                break;
                        }
                        echo $q;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varFromLaterCaseEndingInConditionalThrowIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(string $s, bool $flag): int {
                        switch ($s) {
                            case "D":
                                break;
                            case "A":
                                $rec = 1;
                                if ($flag) {
                                    throw new RuntimeException("x");
                                }
                                break;
                        }
                        return $rec;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedOnlyBeforeTheThrowOfLaterCaseIsUndefined' => [
                'code' => '<?php
                    function f(string $s, bool $flag): int {
                        switch ($s) {
                            case "D":
                                break;
                            case "A":
                                if ($flag) {
                                    $thrown = 1;
                                    throw new RuntimeException((string) $thrown);
                                }
                                break;
                        }
                        return $thrown;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32 - Cannot find',
            ],
            'oneBreakOfACaseThatEndsInAThrowLacksTheVar' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $n): int {
                        switch ($n) {
                            case 2:
                                if (rand()) {
                                    $b = 1;
                                    break;
                                }

                                if (rand()) {
                                    break;
                                }

                                throw new Exception();
                            default:
                                $b = 5;
                        }

                        return $b;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:12',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionalBreakWithoutSettingVarThenThrow' => [
                'code' => '<?php
                    function foo(int $a): int {
                        switch ($a) {
                            case 1:
                                $b = 10;
                                break;
                            case 2:
                                if (rand(1, 10) === 5) {
                                    break;
                                }
                                throw new Exception("x");
                            default:
                                throw new Exception("y");
                        }

                        return $b;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'conditionalBreakThenFallThroughToNonThrowingCase' => [
                'code' => '<?php
                    function foo(int $a): int {
                        switch ($a) {
                            case 1:
                                $b = 10;
                                break;
                            case 2:
                                if (rand(1, 10) === 5) {
                                    $b = 20;
                                    break;
                                }
                            default:
                                echo "y";
                        }

                        return $b;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'conditionalBreakThenEndInFirstCaseOtherCaseDoesNotSet' => [
                'code' => '<?php
                    function foo(int $a): int {
                        switch ($a) {
                            case 2:
                                if (rand(1, 10) === 5) {
                                    $b = 20;
                                    break;
                                }
                                throw new Exception("x");
                            case 1:
                                break;
                            default:
                                throw new Exception("y");
                        }

                        return $b;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'caseConditionAssigningAnotherVariableStillContradictsAnEarlierCase' => [
                'code' => '<?php
                    function f(?int $a, string $type): void {
                        switch (true) {
                            case $a === null:
                                break;
                            case false !== ($pos = strpos($type, "<")) && $a === null:
                                echo $pos;
                                break;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'switchTrueCaseThatCannotMatch' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    function f(Foo $a): int {
                        switch (true) {
                            case $a instanceof Bar:
                                return 1;
                            default:
                                return 2;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34 - Cannot resolve types for $a - Foo does not contain Bar',
            ],
            'switchTrueCaseInsideAGroupRepeatsAnother' => [
                'code' => '<?php
                    function f(int $a, bool $b, bool $c): int {
                        switch (true) {
                            case $b && $c:
                            case $a > 5:
                            case $b && $c:
                            case $a === 3:
                                return 1;
                            default:
                                return 2;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:40',
            ],
            'switchTrueCaseInsideAGroupThatAlwaysMatches' => [
                'code' => '<?php
                    class Foo {}

                    function f(Foo $a, bool $b, bool $c): int {
                        switch (true) {
                            case $b:
                            case $a instanceof Foo:
                            case $c:
                                return 1;
                            default:
                                return 2;
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'switchTrueCaseRepeatedInAGroupFallingIntoDefault' => [
                'code' => '<?php
                    function f(int $a, bool $b, bool $c): int {
                        switch (true) {
                            case $a === 1:
                                return 1;
                            case $b && $c:
                            case $a > 5:
                            case $b && $c:
                            default:
                                return 2;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:40',
            ],
            'switchTrueBodyIsAnalysedAfterASuppressedUndefinedClassInItsGroup' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    function f(bool $b, bool $c, ?string $s): int {
                        switch (true) {
                            case $b:
                            case \UndefinedOne::foo():
                            case $c:
                                return strlen($s);
                            default:
                                return 0;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:47',
            ],
            'switchReturnTypeWithFallthroughAndBreak' => [
                'code' => '<?php
                    class A {
                        /** @return bool */
                        public function fooFoo() {
                            switch (rand(0,10)) {
                                case 1:
                                    break;
                                default:
                                    return true;
                            }
                        }
                    }',
                'error_message' => 'InvalidNullableReturnType',
            ],
            'switchReturnTypeWithFallthroughAndConditionalBreak' => [
                'code' => '<?php
                    class A {
                        /** @return bool */
                        public function fooFoo() {
                            switch (rand(0,10)) {
                                case 1:
                                    if (rand(0,10) === 5) {
                                        break;
                                    }
                                default:
                                    return true;
                            }
                        }
                    }',
                'error_message' => 'InvalidNullableReturnType',
            ],
            'switchReturnTypeWithNoDefault' => [
                'code' => '<?php
                    class A {
                        /** @return bool */
                        public function fooFoo() {
                            switch (rand(0,10)) {
                                case 1:
                                case 2:
                                    return true;
                            }
                        }
                    }',
                'error_message' => 'InvalidNullableReturnType',
            ],
            'getClassArgWrongClass' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {

                        }
                    }

                    class B {
                        /** @return void */
                        public function barBar() {

                        }
                    }

                    $a = rand(0, 10) ? new A() : new B();

                    switch (get_class($a)) {
                        case A::class:
                            $a->barBar();
                            break;
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'getClassMissingClass' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    $a = rand(0, 10) ? new A() : new B();

                    switch (get_class($a)) {
                        case C::class:
                            break;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'getTypeNotAType' => [
                'code' => '<?php
                    $a = rand(0, 10) ? 1 : "two";

                    switch (gettype($a)) {
                        case "int":
                            break;
                    }',
                'error_message' => 'UnevaluatedCode',
            ],
            'getTypeArgWrongArgs' => [
                'code' => '<?php
                    function testInt(int $var): void {

                    }

                    function testString(string $var): void {

                    }

                    $a = rand(0, 10) ? 1 : "two";

                    switch (gettype($a)) {
                        case "string":
                            testInt($a);

                        case "integer":
                            testString($a);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'switchBadMethodCallInCase' => [
                'code' => '<?php
                    function f(string $p): void { }

                    switch (true) {
                        case $q = (bool) rand(0,1):
                            f($q); // this type problem is not detected
                            break;
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'continueIsNotBreak' => [
                'code' => '<?php
                    switch(2) {
                        case 2:
                            echo "two\n";
                            continue 2;
                    }',
                'error_message' => 'ContinueOutsideLoop',
            ],
            'defaultAboveCaseThatBreaks' => [
                'code' => '<?php
                    function foo(string $a) : string {
                      switch ($a) {
                        case "a":
                          return "hello";

                        default:
                        case "b":
                          break;

                        case "c":
                          return "goodbye";
                      }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'switchManyGetClassWithRepetitionWithProperLineNumber' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}
                    class D extends A {}

                    function foo(A $a) : void {
                        switch(get_class($a)) {
                            case B::class:
                            case C::class:
                            case B::class:
                            case C::class:
                            case D::class:
                                echo "goodbye";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:34',
            ],
            'switchRepeatedIntCaseFallingThroughIsReportedOnTheRepeatedCase' => [
                'code' => '<?php
                    function foo(int $a): void {
                        switch ($a) {
                            case 1:
                            case 2:
                            case 1:
                                echo "goodbye";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'switchRepeatedStringCaseFallingThroughWithStatementsIsReportedOnTheRepeatedCase' => [
                'code' => '<?php
                    function foo(string $a): void {
                        switch ($a) {
                            case "a":
                                echo "hello";
                            case "b":
                            case "a":
                            case "c":
                                echo "goodbye";
                                break;
                            case "d":
                                echo "bye";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'switchRepeatedCaseAfterABreakIsStillParadoxical' => [
                'code' => '<?php
                    function foo(int $a): void {
                        switch ($a) {
                            case 1:
                                echo "hello";
                                break;
                            case 1:
                                echo "goodbye";
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'earlierLabelTestedInTheBodyOfACaseOnAVariable' => [
                'code' => '<?php
                    function f(string $s, string $t): void {
                        switch ($s) {
                            case "a":
                                break;
                            case $t:
                                if ($s === "a") {
                                    echo "unreachable";
                                }
                                break;
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7',
            ],
            'repeatedCaseValue' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    switch ($a) {
                        case 0:
                            break;

                        case 0:
                            echo "I never get here";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7',
            ],
            'impossibleCaseValue' => [
                'code' => '<?php
                    $a = rand(0, 1) ? "a" : "b";

                    switch ($a) {
                        case "a":
                            break;

                        case "b":
                            break;

                        case "c":
                            echo "impossible";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11',
            ],
            'nonNumericCaseOfAnInt' => [
                'code' => '<?php
                    function isBar(int $x): bool {
                        switch ($x) {
                            case "bar":
                                return true;
                            default:
                                return false;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nonNumericCaseOfANullableInt' => [
                'code' => '<?php
                    function isBar(?int $x): bool {
                        switch ($x) {
                            case "bar":
                                return true;
                            default:
                                return false;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nonNumericCaseOfADocblockInt' => [
                'code' => '<?php
                    /** @param int $x */
                    function isBar($x): bool {
                        switch ($x) {
                            case "bar":
                                return true;
                            default:
                                return false;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impossibleCaseDefault' => [
                'code' => '<?php
                    $a = rand(0, 1) ? "a" : "b";

                    switch ($a) {
                        case "a":
                            break;

                        case "b":
                            break;

                        default:
                            echo "impossible";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11',
            ],
            'breakWithoutSettingVar' => [
                'code' => '<?php
                    function foo(int $i) : void {
                        switch ($i) {
                            case 0:
                                if (rand(0, 1)) {
                                    break;
                                }

                            default:
                                $a = true;
                        }

                        if ($a) {}
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'getClassExteriorArgStringType' => [
                'code' => '<?php
                    /** @return void */
                    function foo(Exception $e) {
                        switch (get_class($e)) {
                            case "InvalidArgumentException":
                                break;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'paradoxInFunctionCall' => [
                'code' => '<?php
                    /** @psalm-return 1|2|3 */
                    function foo() {
                        /** @psalm-var 1|2|3 $bar */
                        $bar = rand(1, 3);
                        return $bar;
                    }

                    switch(foo()) {
                        case 1: break;
                        case 2: break;
                        case 3: break;
                        default:
                            echo "bar";
                    }',
                'error_message' => 'ParadoxicalCondition',
            ],
            'loopWithSwitchDoesntReturnFirstCase' => [
                'code' => '<?php
                    function b(): int {
                        switch (random_int(1, 10)) {
                            case 1:
                                foreach([1,2] as $i) {
                                    continue;
                                }
                                break;

                            default:
                                return 2;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'clearDependentTypeWhenAssigning' => [
                'code' => '<?php
                    class A {}

                    class AChild extends A {
                        public function bar() : void {}
                    }

                    class B {}

                    function foo(A $a) : void {
                        $a_class = get_class($a);

                        $a = new B();

                        switch ($a_class) {
                            case AChild::class:
                                $a->bar();
                        }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'switchTemporaryVariableIsNotDefinedAfterTheSwitch' => [
                'code' => '<?php function bar(): int { switch (rand(0, 1)) { case 1: break; }
                        return $__tmp_switch__36;
                    }',
                'error_message' => 'UndefinedVariable',
            ],
        ];
    }
}
