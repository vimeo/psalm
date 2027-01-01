<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class AssignmentInConditionalTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testAPossiblyUndefinedVariableIsSetWhereItIsNotNull(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Item {
                    public function name(): string {
                        return "i";
                    }
                }

                function f(bool $first): string {
                    if ($first) {
                        $item = new Item();
                    }

                    if ($item === null) {
                        echo $item;
                        return "";
                    }

                    return $item->name();
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'PossiblyUndefinedVariable 13:25',
                'PossiblyUndefinedVariable 14:30',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAnOffsetAssignedInAnAndOperandIsNotCheckedAgainstWhatEarlierOperandsSaidOfItsArray(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function nextId(): int {
                    return rand(1, 100);
                }

                function f(?array $row): void {
                    if ($row === null && ($row["id"] = nextId()) && $row !== null) {
                        echo 1;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['RedundantCondition 7:69: array{id: int} can never be null'],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAWriteToAnOffsetInTheConditionLeavesTheChecksOfItsArrayToTheOperands(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function nextId(): int {
                    return rand(1, 100);
                }

                function first(?array $row): void {
                    if (($row["id"] = nextId()) && $row !== null) {
                        echo 1;
                    }
                }

                function typeCheck(array $a): void {
                    if (($a["x"] = 1) && is_string($a)) {
                        echo 1;
                    }
                }

                function notWritten(array $a, int $i): void {
                    if (($a["x"] = 1) && is_string($i)) {
                        echo 1;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'RedundantCondition 7:52: array{id: int, ...<array-key, mixed>} can never be null',
                'TypeDoesNotContainType 13:42: Type array{x: 1, ...<array-key, mixed>} for $a is never string',
                'TypeDoesNotContainType 19:42: Type int for $i is never string',
                'TypeDoesNotContainType 19:25: Type int for $i is never string',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'offsetAssignedInTheLeftOfAndChangesItsArrayForTheRightAndTheBody' => [
                'code' => '<?php
                    function nextId(): int {
                        return rand(1, 100);
                    }

                    /** @param array{id: int} $row */
                    function save(array $row): void {
                        echo $row["id"];
                    }

                    function rightOperand(): bool {
                        $row = [];

                        return ($row["id"] = nextId()) && count($row) === 1;
                    }

                    function nestedOffset(): bool {
                        $row = [];

                        return ($row["a"]["b"] = nextId()) && count($row) === 1;
                    }

                    function body(bool $dry_run): void {
                        $row = [];
                        if (($row["id"] = nextId()) && !$dry_run) {
                            save($row);
                        }
                    }

                    function elseBranch(bool $c): void {
                        $row = [];
                        if (($row["id"] = nextId()) > 5 && $c) {
                            /** @psalm-check-type-exact $row = array{id: int<6, max>} */
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $row = array{id: int} */
                            echo 2;
                        }
                    }',
            ],
            'referenceToAnOffsetOfAPropertyInAnAndOperandKeepsThePropertyUnassigned' => [
                'code' => '<?php
                    function bind(int $i, ?int &$r): void {
                        $r = $i;
                    }

                    final class Holder {
                        /** @var array{x?: int|null} */
                        public array $items = [];
                    }

                    $holder = new Holder();

                    if (isset($holder->items["x"]) && ($closure = bind(1, $holder->items["x"], ...)) !== null) {
                        $items = $holder->items;
                    }',
                'assertions' => [
                    '$items===' => 'array{x: int|null}',
                ],
                'ignored_issues' => ['RedundantCondition', 'PossiblyUndefinedVariable'],
                'php_version' => '8.6',
            ],
            'offsetAssignedInAnOperandReplacesWhatEarlierOperandsSaidOfItsArray' => [
                'code' => '<?php
                    function nextId(): int {
                        return rand(1, 100);
                    }

                    /** @param array{id: int} $row */
                    function isSaved(array $row): bool {
                        return $row["id"] > 0;
                    }

                    function emptyBefore(array $row): void {
                        if ($row === [] && ($row["id"] = nextId()) && rand(0, 1)) {
                            /** @psalm-check-type-exact $row = array{id: int} */
                            echo 1;
                        }
                    }

                    function orRightOperand(): bool {
                        $row = [];

                        return !($row["id"] = nextId()) || isSaved($row);
                    }

                    function assignedOnlyWhenTheLeftHolds(bool $c): void {
                        $row = [];
                        if ($c && ($row["id"] = nextId())) {
                            /** @psalm-check-type-exact $row = array{id: int} */
                            echo 1;
                        }
                        /** @psalm-check-type-exact $row = array{id?: int} */
                        echo 2;
                    }',
            ],
            'variableAssignedInThePossiblySkippedOperandOfAnAndHasItsType' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    $enabled = (bool) rand(0, 1);
                    $matches = $enabled && check($captured = "b");',
                'assertions' => [
                    '$captured===' => "'b'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'clauseOfAVarAssignedInTheConditionIsNotKeptInTheElseifAfterAnAnd' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function andElseif(bool $x): void {
                        $tag = get("a");
                        $has = $tag !== null;
                        if ($x && ($tag = get("b")) === "b") {
                            echo 1;
                        } elseif ($has && $tag === null) {
                            echo 2;
                        }
                    }',
            ],
            'clauseOfAVarAssignedInTheConditionIsNotKeptInTheElseAfterAnAnd' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function andElse(bool $x): void {
                        $tag = get("a");
                        $has = $tag !== null;
                        if ($x && ($tag = get("b")) === "b") {
                            echo 1;
                        } else {
                            if ($has && $tag === null) {
                                echo 2;
                            }
                        }
                    }',
            ],
            'clauseOfAVarAssignedInTheConditionIsNotKeptInTheElseAfterAnOr' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function orElse(bool $x): void {
                        $tag = get("a");
                        $has = $tag !== null;
                        if ($x || ($tag = get("b")) === "b" || !$has) {
                            echo 1;
                        } else {
                            if ($tag === null) {
                                echo 2;
                            }
                        }
                    }',
            ],
            'clauseTheConditionMadeOfTheVarItAssignsIsKeptInTheElse' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function f(?string $tag): void {
                        if (($has = $tag !== null) && rand(0, 1)) {
                            echo 1;
                        } else {
                            if ($has) {
                                takesString($tag);
                            }
                        }
                    }',
            ],
            'clauseTheConditionMadeOfTheVarItAssignsIsKeptInTheElseif' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function f(?string $tag): void {
                        if (($has = $tag !== null) && rand(0, 1)) {
                            echo 1;
                        } elseif ($has) {
                            takesString($tag);
                        }
                    }',
            ],
            'clauseTheConditionMakesAgainOfTheVarItAssignsIsKeptInTheElseif' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function f(?string $tag): void {
                        $has = $tag !== null;
                        if (($has = $tag !== null) && rand(0, 1)) {
                            echo 1;
                        } elseif ($has) {
                            takesString($tag);
                        }
                    }',
            ],
            'clauseTheConditionMakesAgainOfTheVarItAssignsIsKeptInTheElse' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function f(?string $tag): void {
                        $has = $tag !== null;
                        if (($has = $tag !== null) && rand(0, 1)) {
                            echo 1;
                        } else {
                            if ($has) {
                                takesString($tag);
                            }
                        }
                    }',
            ],
            'clauseOfAVarAssignedInTheConditionIsNotKeptAfterAnIfThatReturns' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function andReturn(bool $x): void {
                        $tag = get("a");
                        $has = $tag !== null;
                        if ($x && ($tag = get("b")) === "b") {
                            return;
                        }
                        if ($has && $tag === null) {
                            echo 2;
                        }
                    }',
            ],
            'variableAssignedBeforeABreakInTheElseIsNotTypedByTheIf' => [
                'code' => '<?php
                    /** @return list<string> */
                    function getList(): array {
                        return [];
                    }

                    if (rand(0, 1)) {
                        $found = 1;
                    } else {
                        foreach (getList() as $item) {
                            $found = $item;
                            break;
                        }
                    }

                    $b = $found ?? null;',
                'assertions' => [
                    '$b===' => '1|null|string',
                ],
            ],
            'variableAssignedInACatchInTheElseIsNotTypedByTheIf' => [
                'code' => '<?php
                    function load(): void {
                        if (rand(0, 1) === 1) {
                            throw new RuntimeException("x");
                        }
                    }

                    if (rand(0, 1)) {
                        $searched = 1;
                    } else {
                        try {
                            load();
                        } catch (Exception $e) {
                            $searched = "";
                        }
                    }

                    $b = $searched ?? null;',
                'assertions' => [
                    '$b===' => 'mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'variableDefinedInSomeBranchesKeepsItsTypeWhenPossiblyUndefined' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $a = 1;
                    } elseif (rand(0, 1)) {
                        $a = "b";
                    }

                    $b = $a;',
                'assertions' => [
                    '$b===' => "'b'|1|null",
                ],
                'ignored_issues' => ['PossiblyUndefinedGlobalVariable'],
            ],
            'variableAssignedInAnElseifConditionKeepsTheValuesOfThePathsSkippingTheBranch' => [
                'code' => '<?php
                    function f(bool $skip, bool $value, bool $gate): void {
                        if ($skip) {
                        } elseif (($a = $value) && $gate) {
                        }

                        if (isset($a) && $a === false) {
                            echo "false";
                        }
                    }',
            ],
            'elseifTestsAgainAVariablePossiblyWrittenByReferenceBefore' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    /** @param-out non-empty-string|null $value */
                    function fill(?string &$value): bool {
                        $value = get("b");
                        return true;
                    }

                    function f(bool $w, bool $x, bool $z): void {
                        $tag = get("a");

                        if ($tag === null && $w) {
                            echo 1;
                        } elseif ($w && (($x && fill($tag)) || $z) && $tag === null) {
                            echo 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'elseifTestsAgainAVariableATernaryArmAssigns' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    /** @param-out non-empty-string|null $value */
                    function fill(?string &$value): bool {
                        $value = get("b");
                        return true;
                    }

                    function f(bool $w, bool $x, bool $z): void {
                        $tag = get("a");

                        if ($tag === null && $w) {
                            echo 1;
                        } elseif ($w && ($x ? ($tag = get("b")) === null : $z) && $tag === null) {
                            echo 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'elseifTestsAgainAVariableAMatchArmAssigns' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    /** @param-out non-empty-string|null $value */
                    function fill(?string &$value): bool {
                        $value = get("b");
                        return true;
                    }

                    function f(bool $w, bool $x, bool $z): void {
                        $tag = get("a");

                        if ($tag === null && $w) {
                            echo 1;
                        } elseif ($w && match (true) { $x => ($tag = get("b")) === null, default => $z } && $tag === null) {
                            echo 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'laterElseifTestsAVariableAnElseifPossiblyAssigned' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    /** @param-out non-empty-string|null $value */
                    function fill(?string &$value): bool {
                        $value = get("b");
                        return true;
                    }

                    function f(bool $w, bool $x, bool $z): void {
                        $tag = get("a");

                        if ($tag === null && $w) {
                            echo 1;
                        } elseif ($w && ($x ? ($tag = get("b")) === null : $z) && $x) {
                            echo 2;
                        } elseif ($w && $tag === null) {
                            echo 3;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'elseTestsAVariableAnElseifPossiblyWroteByReference' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    /** @param-out non-empty-string|null $value */
                    function fill(?string &$value): bool {
                        $value = get("b");
                        return true;
                    }

                    function f(bool $w, bool $x, bool $z): void {
                        $tag = get("a");

                        if ($tag === null && $w) {
                            echo 1;
                        } elseif (($x ? fill($tag) : $z) && $w) {
                            echo 2;
                        } else {
                            if ($w && $tag === null) {
                                echo 3;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableReassignedInAnElseifConditionKeepsTheValueOfTheBranch' => [
                'code' => '<?php
                    function validate(string $name): ?string {
                        return $name === "" ? "The name is empty" : null;
                    }

                    function save(string $name, bool $force): void {
                        $error = null;

                        if ($force) {
                            echo "forced";
                        } elseif (($error = validate($name)) !== null) {
                            echo "invalid";
                        }

                        if ($error !== null) {
                            echo $error;
                        }
                    }

                    function withElse(string $name, bool $force): void {
                        $error = null;

                        if ($force) {
                            echo "forced";
                        } elseif (($error = validate($name)) !== null) {
                            echo "invalid";
                        } else {
                            /** @psalm-check-type-exact $error = null */;
                            echo "valid";
                        }
                        /** @psalm-check-type-exact $error = string|null */;
                    }

                    function narrowedByALaterElseif(string $name, bool $force, bool $strict): void {
                        $error = null;

                        if ($force) {
                            echo "forced";
                        } elseif (($error = validate($name)) !== null && $strict) {
                            return;
                        } elseif ($error !== null) {
                            echo "invalid";
                        }
                        /** @psalm-check-type-exact $error = string|null */;
                    }',
            ],
            'globalBoundToAVariableSomeBranchesDefineIsNullWhenUnset' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $g = 1;
                    }

                    final class C {
                        public function m(): ?int {
                            global $g;
                            /** @psalm-check-type-exact $g = int|null */;
                            return $g;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement', 'MixedInferredReturnType'],
            ],
            'possiblyUndefinedVariableIsNullWhereItIsFalsy' => [
                'code' => '<?php
                    function f(bool $flag): void {
                        if ($flag) {
                            $a = "s";
                        }

                        if (!$a) {
                            /** @psalm-check-type-exact $a? = null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable'],
            ],
            'variableAssignedInTheConditionKeepsTheValuesOfThePathsSkippingTheBranch' => [
                'code' => '<?php
                    function f(string $s): void {
                        if ($s !== "" && ($pos = strpos($s, "x"))) {
                        }

                        if (isset($pos) && $pos === 0) {
                            echo "first";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'conditionallyCreatedObjectStaysFreshWhereItIsNotNull' => [
                'code' => '<?php
                    final class Box {
                        public int $v = 0;
                    }

                    /** @psalm-pure */
                    function f(bool $flag): int {
                        if ($flag) {
                            $box = new Box();
                        }

                        /** @psalm-suppress PossiblyUndefinedVariable */
                        if ($box !== null) {
                            $box->v = 1;
                            return $box->v;
                        }

                        return 0;
                    }',
            ],
            'passingAPossiblyUndefinedVariableByReferenceDefinesIt' => [
                'code' => '<?php
                    function f(bool $flag, string $s): int {
                        if ($flag) {
                            $m = [];
                        }

                        preg_match("/x/", $s, $m);

                        return count($m);
                    }',
            ],
            'negatedAssignedVariableIsTruthyOnTheRightOfOr' => [
                'code' => '<?php
                    function takesObject(object $o): bool {
                        return true;
                    }

                    function check(?object $q): bool {
                        return !($proxy = $q) || takesObject($proxy);
                    }',
            ],
            'assignmentInTheMatchArmsOfTheValueOfAnOuterAssignmentOfTheSameVariable' => [
                'code' => '<?php
                    interface ViewFactory {
                        public function exists(string $view): bool;
                    }

                    function guess(ViewFactory $views, string $component): ?string {
                        foreach ([1, 2] as $_) {
                            try {
                                if (! is_null($guess = match (true) {
                                    $views->exists($guess = "a" . $component) => $guess,
                                    $views->exists($guess = "b" . $component) => $guess,
                                    default => null,
                                })) {
                                    return $guess;
                                }
                            } catch (InvalidArgumentException) {
                            }
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInTheOffsetOfAnIssetInATryIsDefined' => [
                'code' => '<?php
                    function keyOf(string $t): string {
                        return $t;
                    }

                    /** @param list<string> $templates */
                    function warm(array $templates): void {
                        $seen = [];

                        foreach ($templates as $t) {
                            try {
                                if (!isset($seen[$k = keyOf($t)])) {
                                    $seen[$k] = true;
                                }
                            } catch (Error) {
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInTheOffsetOfAnIssetKeepsTheTypeAfterIt' => [
                'code' => '<?php
                    function connectionName(UnitEnum|string|null $name): string {
                        return $name instanceof UnitEnum ? $name->name : (string) $name;
                    }

                    function defaultName(): string {
                        return "default";
                    }

                    /** @param array<string, int> $connections */
                    function connection(array $connections, UnitEnum|string|null $name = null): int {
                        if (isset($connections[$name = connectionName($name) ?: defaultName()])) {
                            return $connections[$name];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.1',
            ],
            'assignmentInAPlainIfKeepsTheTypeAfterIt' => [
                'code' => '<?php
                    /** @return (callable(int): bool)|null */
                    function handler() {
                        return null;
                    }

                    if ($handler = handler()) {
                        if (\\is_array($handler)) {
                            echo "array";
                        }
                    }',
                'assertions' => [
                    '$handler===' => 'callable-array{0: class-string|object, 1: non-empty-string}'
                        . '|callable-object(int):bool|callable-string|null',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.3',
            ],
            'assignmentInTheRightOperandOfAndIsEitherTypeInTheElse' => [
                'code' => '<?php
                    function fetch(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function check(bool $a): void {
                        $v = new stdClass();

                        if ($a && ($v = fetch())) {
                            echo "found";
                        } else {
                            /** @psalm-check-type-exact $v = \'\'|\'0\'|null|stdClass */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentInTheRightOperandOfAndIsEitherTypeInTheElseOfAnElseif' => [
                'code' => '<?php
                    function fetch(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function check(bool $a, bool $b): void {
                        $v = new stdClass();

                        if ($b) {
                            echo "b";
                        } elseif ($a && ($v = fetch())) {
                            /** @psalm-check-type-exact $v = non-falsy-string */;
                        } else {
                            /** @psalm-check-type-exact $v = \'\'|\'0\'|null|stdClass */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentInTheRightOperandOfAndInAWhileIsNarrowedInTheBody' => [
                'code' => '<?php
                    function fetch(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function check(bool $a): void {
                        $v = new stdClass();

                        while ($a && ($v = fetch())) {
                            /** @psalm-check-type-exact $v = non-falsy-string */;
                            $a = false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentInTheRightOperandOfAnAndInAGuardClauseIsSetAfterIt' => [
                'code' => '<?php
                    function fetch(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function check(bool $a): void {
                        $v = new stdClass();

                        if (!$a || !($v = fetch())) {
                            return;
                        }

                        /** @psalm-check-type-exact $v = non-falsy-string */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentComparedWithTrueIsNarrowedInTheBody' => [
                'code' => '<?php
                    function label(): string {
                        return rand(0, 1) ? "a" : "";
                    }

                    function check(): int {
                        $value = new stdClass();

                        if (($value = label()) == true) {
                            /** @psalm-check-type-exact $value = non-falsy-string */;
                            return strlen($value);
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentInTheRightOperandOfAndInAnIfKeepsTheEarlierType' => [
                'code' => '<?php
                    function fetch(): ?float {
                        return rand(0, 1) ? 1.5 : null;
                    }

                    function check(bool $enabled): void {
                        $value = 0;
                        if ($enabled && null !== ($value = fetch())) {
                            echo "found";
                        }

                        /** @psalm-check-type-exact $value = 0|float|null */;
                    }',
            ],
            'assignmentInTheRightOperandOfAndInAnIfIsNarrowedInTheBody' => [
                'code' => '<?php
                    function fetch(): ?float {
                        return rand(0, 1) ? 1.5 : null;
                    }

                    function check(bool $enabled): void {
                        $value = 0;
                        if ($enabled && null !== ($value = fetch())) {
                            /** @psalm-check-type-exact $value = float */;
                        }
                    }',
            ],
            'assignmentInTheRightOperandOfAnAndInsideAnOrIsNotNullInTheBody' => [
                'code' => '<?php
                    interface Argument {
                        public function name(): string;
                    }

                    final class Tagged implements Argument {
                        public function name(): string {
                            return "tagged";
                        }
                    }

                    final class Locator implements Argument {
                        public function name(): string {
                            return "locator";
                        }

                        public function getTagged(): ?Tagged {
                            return null;
                        }
                    }

                    function dump(Argument $value): string {
                        $tag = $value;

                        if ($value instanceof Tagged
                            || ($value instanceof Locator && ($tag = $value->getTagged()))
                        ) {
                            return $tag->name();
                        }

                        return "";
                    }',
            ],
            'assignmentInBothOperandsOfOrInAnIfIsEitherOfThem' => [
                'code' => '<?php
                    function getPath(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function foo(?string $s): string {
                        if (($path = $s) || ($path = getPath())) {
                            /** @psalm-check-type-exact $path = non-falsy-string */
                            return $path;
                        }

                        return "b";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentInANegatedAndLeftOfAnOrIsEitherValueInTheBody' => [
                'code' => '<?php
                    function get(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    function f(bool $a, bool $b): void {
                        $i = "before";
                        if (!($a && ($i = get()) !== null) || $b) {
                            /** @psalm-check-type-exact $i = "before"|int|null */
                        }
                    }

                    function g(bool $a, bool $b): void {
                        $i = "before";
                        if ($b) {
                        } elseif (!($a && ($i = get()) !== null) || rand(0, 1)) {
                            /** @psalm-check-type-exact $i = "before"|int|null */
                        }
                    }',
            ],
            'arrayItemAssignedInANegatedAndLeftOfAnOrIsEitherValueInTheBody' => [
                'code' => '<?php
                    /** @param array<string, ?int> $a */
                    function f(array $a, bool $b, bool $c): bool {
                        $a["k"] = 5;
                        if (!($b && ($a["k"] = $a["l"] ?? null) !== null) || $c) {
                            return $a["k"] === null;
                        }

                        return false;
                    }',
            ],
            'variableReassignedInAnOrUntilItIsNotNullIsNotNullInTheBody' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, ?string $c): string {
                        if ($a !== null || ($a = $b) !== null) {
                            return $a;
                        }

                        if ($a !== null || ($a = $b) !== null || ($a = $c) !== null) {
                            return $a;
                        }

                        return "";
                    }',
            ],
            'arrayItemWrittenByReferenceRightOfAnOrIsEitherValueAfterIt' => [
                'code' => '<?php
                    /** @param-out string $s */
                    function set(mixed &$s): bool {
                        $s = "a";
                        return true;
                    }

                    function f(bool $b): void {
                        $a = ["k" => 1];
                        $_ok = $b || set($a["k"]);
                        /** @psalm-check-type-exact $a = array{k: 1|string} */
                        echo 1;
                    }

                    function g(bool $b): void {
                        $a = ["k" => 1];
                        $_ok = $b && set($a["k"]);
                        /** @psalm-check-type-exact $a = array{k: 1|string} */
                        echo 1;
                    }

                    function unknownKey(bool $b, int $k): void {
                        $a = [1, 2];
                        $_ok = $b && set($a[$k + 1]);
                        /** @psalm-check-type-exact $a = list{1|string, 2|string} */
                        echo 1;
                    }

                    function h(bool $b): void {
                        $a = ["k" => 1];
                        if ($b || set($a["k"])) {
                            /** @psalm-check-type-exact $a = array{k: 1|string} */
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayItemPushedToRightOfAnOperatorMayHaveOneMoreValueAfterIt' => [
                'code' => '<?php
                    function f(bool $b): bool {
                        $a = ["l" => [1]];
                        $_ok = $b && array_push($a["l"], 2) > 5;
                        return isset($a["l"][1]);
                    }

                    function g(bool $b): bool {
                        $a = ["l" => [1]];
                        $_ok = $b || array_push($a["l"], 2) > 5;
                        return isset($a["l"][1]);
                    }',
            ],
            'whatIsKnownOfAnArrayItemHoldsAfterACallWritesInAnotherOne' => [
                'code' => '<?php
                    /** @param array{e: ?string, l: array<string, int>} $x */
                    function writtenUnderAnUnknownKey(array $x, int $n): string {
                        if ($n > 3 && $x["e"] === null) {
                            return "";
                        }

                        preg_match("/a/", "a", $x["l"][uniqid()]);
                        return $n > 3 ? $x["e"] : "";
                    }

                    /** @param array{e: ?string, l: list<int>} $x */
                    function sorted(array $x, int $n): string {
                        if ($n > 3 && $x["e"] === null) {
                            return "";
                        }

                        sort($x["l"]);
                        return $n > 3 ? $x["e"] : "";
                    }

                    /** @param array{e: ?string, l: list<int>} $x */
                    function pushed(array $x, int $n): string {
                        if ($n > 3 && $x["e"] === null) {
                            return "";
                        }

                        array_push($x["l"], 1);
                        return $n > 3 ? $x["e"] : "";
                    }',
            ],
            'variableDefinedByTheRightOfAnOrOrByTheIfIsDefinedAfterIt' => [
                'code' => '<?php
                    /** @return int|false */
                    function get() {
                        return rand(0, 3) ?: false;
                    }

                    function noElse(bool $t): int {
                        if ($t || ($x = get()) === false) {
                            $x = 1;
                        }

                        return $x;
                    }

                    function withElse(bool $t): int {
                        if ($t || ($x = get()) === false) {
                            $x = 1;
                        } else {
                            echo 1;
                        }

                        return $x;
                    }

                    function withElseIf(bool $t): int {
                        if ($t || ($x = get()) === false) {
                            $x = 1;
                        } elseif (rand(0, 1)) {
                            echo 1;
                        }

                        return $x;
                    }',
            ],
            'variableDefinedByTwoOperandsOfAnOrOrByTheIfHasTheTypeOfTheLastOneAfterIt' => [
                'code' => '<?php
                    /** @return int|false */
                    function get() {
                        return rand(0, 3) ?: false;
                    }

                    function find(int $i): ?string {
                        return rand(0, 1) ? "s$i" : null;
                    }

                    function f(bool $t): string {
                        if ($t || ($x = get()) === false || ($x = find($x)) === null) {
                            $x = "a";
                        }

                        return $x;
                    }',
            ],
            'variableDefinedByTheRightOfANegatedAndKeepsItsTypeAfterTheIf' => [
                'code' => '<?php
                    function f(string $s, bool $t): string {
                        if (!($t && preg_match("/a/", $s, $m))) {
                            echo 1;
                        }

                        return $m[0] ?? "";
                    }',
            ],
            'variableAnOperandOfAnOrCopiesIsNotNarrowedInTheBody' => [
                'code' => '<?php
                    function get(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(?string $s): void {
                        if (($p = $s) !== null || ($p = get()) !== null) {
                            /**
                             * @psalm-check-type-exact $p = string
                             * @psalm-check-type-exact $s = null|string
                             */
                            echo $p;
                        }
                    }',
            ],
            'whatWasKnownOfAVariableTheLeftOfAnOrWritesDoesNotHoldAfterIt' => [
                'code' => '<?php
                    /** @param-out null $a */
                    function nullify(?int &$a): bool {
                        $a = null;
                        return true;
                    }

                    function f(?int $a, bool $x): void {
                        if ($x || $a !== null) {
                            $_ok = (nullify($a) && !$x) || throw new Exception();
                            /** @psalm-check-type-exact $a = null */
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayPoppedLeftOfAnOrMayBeEmptyInTheBody' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $l */
                    function f(array $l, bool $c): void {
                        if (array_pop($l) === 3 || $c) {
                            /** @psalm-check-type-exact $l = list<int> */
                        }
                    }',
            ],
            'propertyResetInAnOperandOfAnOrMayBeNullInTheBody' => [
                'code' => '<?php
                    class A {
                        public ?int $i = null;

                        private function reset(): bool {
                            $this->i = null;
                            return true;
                        }

                        public function left(bool $a, bool $b): bool {
                            $this->i = 1;
                            return !($a && $this->reset()) || $b ? $this->i === null : false;
                        }

                        public function right(bool $a): bool {
                            if ($a || ($this->i !== null && $this->reset())) {
                                return $this->i === null;
                            }

                            return false;
                        }
                    }',
            ],
            'leftOfAnOrHoldsWhenItsRightSideNeverReturns' => [
                'code' => '<?php
                    /** @return never */
                    function fail(): void {
                        throw new Exception();
                    }

                    function get(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    function throws(?string $s): string {
                        $_ok = $s !== null || throw new Exception();
                        return $s;
                    }

                    function exits(?string $s): string {
                        $_ok = $s !== null || exit;
                        return $s;
                    }

                    function calls(?string $s): string {
                        $_ok = $s !== null || fail();
                        return $s;
                    }

                    function assigns(): int {
                        $_ok = ($i = get()) !== null || throw new Exception();
                        return $i;
                    }

                    function inBody(?string $s): string {
                        if ($s !== null || throw new Exception()) {
                            return $s;
                        }

                        return "";
                    }

                    function inAnd(?string $s, bool $b): string {
                        return $b && ($s !== null || throw new Exception()) ? $s : "";
                    }

                    function eitherOfTwo(?string $a, ?string $b): string {
                        $_ok = $a !== null || $b !== null || throw new Exception();
                        return $a ?? $b;
                    }

                    function both(?int $a, ?int $b): int {
                        $_ok = ($a !== null && $b !== null) || throw new Exception();
                        return $a + $b;
                    }

                    function reference(?int $a): int {
                        $b = &$a;
                        $_ok = $a !== null || throw new Exception();
                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'whatTheLeftOfAnOrResetsIsForgottenWhenItsRightSideNeverReturns' => [
                'code' => '<?php
                    class A {
                        public ?int $i = null;

                        private function reset(): bool {
                            $this->i = null;
                            return true;
                        }

                        public function f(): bool {
                            $_ok = ($this->i !== null && $this->reset()) || throw new Exception();
                            return $this->i === null;
                        }

                        public function g(): bool {
                            if (($this->i !== null && $this->reset()) || throw new Exception()) {
                                return $this->i === null;
                            }

                            return false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'theFifthOperandOfAnOrKnowsWhatTheFirstOneChecked' => [
                'code' => '<?php
                    function f(bool $a, bool $b, bool $c): bool {
                        return !function_exists("maybe_defined") || $a || $b || $c || (bool) maybe_defined();
                    }

                    function g(bool $a, bool $b, bool $c): bool {
                        return !defined("MAYBE_DEFINED") || $a || $b || $c || MAYBE_DEFINED === 1;
                    }',
            ],
            'functionsCheckedInEachOperandOfAnOrExistAfterAnIfThatLeaves' => [
                'code' => '<?php
                    function f(): void {
                        if (!function_exists("maybe_a") || !function_exists("maybe_b") || !function_exists("maybe_c")) {
                            return;
                        }

                        maybe_a();
                        maybe_b();
                        maybe_c();
                    }',
            ],
            'variableAssignedInTheSkippedOperandOfAnOrKeepsItsTypeAfterIt' => [
                'code' => '<?php
                    function f(bool $a): void {
                        $_ok = $a || ($i = rand(0, 5)) > 2;
                        if (isset($i)) {
                            /** @psalm-check-type-exact $i = int<0, 5> */
                        }
                    }',
            ],
            'assignmentInTheRightOperandOfAndInAnIfWithAFloatPreviously' => [
                'code' => '<?php
                    class Check {
                        private bool $isTrue = false;
                        private ?float $value = 0.0;

                        public function isTrue(): bool {
                            return $this->isTrue;
                        }

                        public function getValue(): ?float {
                            return $this->value;
                        }
                    }

                    function run(Check $check): void {
                        $bar = .0;

                        if ($check->isTrue() && null === ($bar = $check->getValue())) {
                            echo "condition match";
                        }

                        if ($bar) {
                            echo "condition 2 match";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'binaryComparisonAssignedInConditional' => [
                'code' => '<?php
                    function f(string $s): void {
                        if ($b = ($s === "\xFF\xFE")) {}
                    }',
            ],
            'negatedBinaryComparisonAssignedInConditional' => [
                'code' => '<?php
                    function f(string $s): void {
                        if (!($b = ($s === "\xFF\xFE"))) {}
                    }',
            ],
            'orWithAssignment' => [
                'code' => '<?php
                    function maybeString(): ?string {
                        return rand(0, 10) > 4 ? "test" : null;
                    }

                    function test(): string {
                        $foo = maybeString();
                        ($foo !== null) || ($foo = "");

                        return $foo;
                    }',
            ],
            'andWithAssignment' => [
                'code' => '<?php
                    function maybeString(): ?string {
                        return rand(0, 10) > 4 ? "test" : null;
                    }

                    function test(): string {
                        $foo = maybeString();
                        ($foo === null) && ($foo = "");

                        return $foo;
                    }',
            ],
            'assertHardConditionalWithString' => [
                'code' => '<?php
                    interface Converter {
                        function maybeConvert(string $value): ?SomeObject;
                    }

                    interface SomeObject {
                        function isValid(): bool;
                    }

                    function exampleWithOr(Converter $converter, string $value): SomeObject {
                        if (($value = $converter->maybeConvert($value)) === null || !$value->isValid()) {
                            throw new Exception();
                        }

                        return $value; // $value is SomeObject here and cannot be a string
                    }',
            ],
            'assertOnRemainderOfArray' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedReturnStatement
                     */
                    function foo(string $file_name) : int|float|string {
                        while ($data = getData()) {
                            if (is_numeric($data[0])) {
                                for ($i = 1; $i < count($data); $i++) {
                                    return $data[$i];
                                }
                            }
                        }

                        return 5;
                    }

                    function getData() : ?array {
                        return rand(0, 1) ? ["a", "b", "c"] : null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertVarRedefinedInIfWithExtraIf' => [
                'code' => '<?php
                    class O {}

                    /**
                     * @param mixed $value
                     */
                    function exampleWithOr($value): O {
                        if (!is_string($value)) {
                            return new O();
                        }

                        if (($value = rand(0, 1) ? new O : null) === null) {
                            return new O();
                        }

                        return $value;
                    }',
            ],
            'SKIPPED-assertVarRedefinedInOpWithAnd' => [ // #13921
                'code' => '<?php
                    class O {
                        public function foo() : bool { return true; }
                    }

                    /** @var mixed */
                    $value = $_GET["foo"];

                    $a = is_string($value) && (($value = rand(0, 1) ? new O : null) !== null) && $value->foo();',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'assertVarRedefinedInOpWithOr' => [
                'code' => '<?php
                    class O {
                        public function foo() : bool { return true; }
                    }

                    /** @var mixed */
                    $value = $_GET["foo"];

                    $a = !is_string($value) || (($value = rand(0, 1) ? new O : null) === null) || $value->foo();',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'assertVarInOrAfterAnd' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}

                    function takesA(A $a): void {}

                    function foo(?A $a, ?A $b): void {
                        $c = ($a instanceof B && $b instanceof B) || ($a instanceof C && $b instanceof C);
                    }',
            ],
            'assertAssertionsWithCreation' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}

                    function getA(A $a): ?A {
                        return rand(0, 1) ? $a : null;
                    }

                    function foo(?A $a, ?A $c): void {
                        $c = $a && ($b = getA($a)) && $c ? 1 : 0;
                    }',
            ],
            'definedInBothBranchesOfConditional' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function getA(): ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    function foo(): void {
                        $a = null;
                        if (($a = getA()) || ($a = getA())) {
                            $a->foo();
                        }
                    }',
            ],
            'definedInConditionalAndCheckedInSubbranch' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function getA(): ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    function foo(): void {
                        if (($a = getA()) || rand(0, 1)) {
                            if ($a) {
                                $a->foo();
                            }
                        }
                    }',
            ],
            'definedInRhsOfConditionalInNegation' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function getA(): ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    function foo(): void {
                        if (rand(0, 1) && ($a = getA()) !== null) {
                            $a->foo();
                        }
                    }',
            ],
            'definedInOrRHS' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function getA(): ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    function foo(bool $b): void {
                        $a = null;
                        if (!$b || !($a = getA())) {
                            return;
                        }
                        $a->foo();
                    }',
            ],
            'definedInOrRHSOfElseIfWithoutElse' => [
                'code' => '<?php
                    function find(string $k): ?string {
                        return $k === "" ? null : $k;
                    }

                    function f(string $k, bool $skip): string {
                        if ($skip) {
                            return "";
                        } elseif ($k === "" || ($v = find($k)) === null) {
                            return "";
                        }

                        /** @psalm-check-type-exact $v = string */
                        return $v;
                    }

                    function g(string $k, bool $skip): string {
                        $v = null;
                        if ($skip) {
                            return "";
                        } elseif ($k === "" || ($v = find($k)) === null) {
                            return "";
                        }

                        /** @psalm-check-type-exact $v = string */
                        return $v;
                    }',
            ],
            'possiblyDefinedVarInAssertion' => [
                'code' => '<?php
                    class A {
                        public function test() : bool { return true; }
                    }

                    function getMaybeA() : ?A { return rand(0, 1) ? new A : null; }

                    function foo() : void {
                        if (rand(0, 10) && ($a = getMaybeA()) && !$a->test()) {
                            return;
                        }

                        echo isset($a);
                    }',
            ],
            'applyTruthyAssertionsToRightHandSideOfAssignment' => [
                'code' => '<?php
                    function takesAString(string $name): void {}

                    function randomReturn(): ?string {
                        return rand(1,2) === 1 ? "foo" : null;
                    }

                    $name = randomReturn();

                    if ($foo = ($name !== null)) {
                        takesAString($name);
                    }',
            ],
            'maintainTruthinessInsideAssignment' => [
                'code' => '<?php
                    class C {
                        public function foo() : void {}
                    }

                    class B {
                        public ?C $c = null;
                    }

                    function updateBackgroundClip(?B $b): void {
                        if (!$b || !($a = $b->c)) {
                            // do something
                        } else {
                            $a->foo();
                        }
                    }',
            ],
            'allowBasicOrAssignment' => [
                'code' => '<?php
                    function test(): int {
                        if (rand(0, 1) || ($a = rand(0, 10)) === 0) {
                            return 0;
                        }

                        return $a;
                    }

                    function test2(?string $comment): ?string {
                        if ($comment === null || preg_match("/.*/", $comment, $match) === 0) {
                            return null;
                        }

                        return $match[0];
                    }',
            ],
            'noParadoxicalConditionAfterTwoAssignments' => [
                'code' => '<?php
                    function foo(string $str): ?int {
                        if (rand(0, 1) || (!($pos = strpos($str, "a")) && !($pos = strpos($str, "b")))) {
                            return null;
                        }

                        return $pos;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'noParadoxicalConditionWhenAnAndOperandAssignsAgainAVariableTestedBefore' => [
                'code' => '<?php
                    function findNumber(string $a, string $b, bool $flag): string {
                        if (preg_match("/a(\w+)/", $a, $match)) {
                            return $match[1];
                        }

                        if ($flag && preg_match("/b(\w+)/", $b, $match)) {
                            return $match[1];
                        }

                        return "";
                    }

                    function fetch(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    function reassigned(?int $x, bool $flag): int {
                        if ($x === null) {
                            return 0;
                        }

                        if ($flag && ($x = fetch()) === null) {
                            return 1;
                        }

                        return 2;
                    }

                    final class A {}

                    function objectReassigned(?A $a, ?A $b): void {
                        if ($a && $b) {
                            return;
                        }

                        if ($a && ($b = new A())) {
                            echo "reached";
                        }
                    }',
            ],
            'assignmentInIf' => [
                'code' => '<?php
                    if ($row = (rand(0, 10) ? [5] : null)) {
                        echo $row[0];
                    }',
            ],
            'negatedAssignmentInIf' => [
                'code' => '<?php
                    if (!($row = (rand(0, 10) ? [5] : null))) {
                        // do nothing
                    }
                    else {
                        echo $row[0];
                    }',
            ],
            'assignInElseIf' => [
                'code' => '<?php
                    if (rand(0, 10) > 5) {
                        echo "hello";
                    } elseif ($row = (rand(0, 10) ? [5] : null)) {
                        echo $row[0];
                    }',
            ],
            'truthyValueAssignedInAnElseIfConditionReachesTheCodeAfterTheIf' => [
                'code' => '<?php
                    function f(int $n): void {
                        $i = "x";
                        if ($n) {
                        } elseif ($i = rand(0, 1) ? 3 : 0) {
                        }

                        /** @psalm-check-type-exact $i = "x"|0|3 */
                        echo $i;
                    }',
            ],
            'intRangeAssignedInAnElseIfConditionReachesTheCodeAfterTheIf' => [
                'code' => '<?php
                    /** @return int<0, max> */
                    function g(): int {
                        return rand(0, 9);
                    }

                    function f(int $n): void {
                        $i = 0;
                        if ($n) {
                        } elseif ($i = g()) {
                        }

                        /** @psalm-check-type-exact $i = int<0, max> */
                        if ($i > 0) {
                            echo $i;
                        }
                    }',
            ],
            'variableOnlyAnElseIfConditionAssignsHasItsTypeAfterTheIf' => [
                'code' => '<?php
                    /** @return int<0, 9> */
                    function g(): int {
                        return rand(0, 9);
                    }

                    $c = (bool) rand(0, 1);

                    if ($c) {
                    } elseif (($a = g()) > 3) {
                    }
                    $after = $a ?? null;

                    if ($c) {
                    } elseif (($b = g()) > 3) {
                        $b = "body";
                    }
                    $assigned_by_the_body = $b ?? null;

                    if ($c) {
                    } elseif (($d = g()) > 3) {
                    } else {
                        $d = "else";
                    }
                    $assigned_by_the_else = $d ?? null;

                    if ($c) {
                    } elseif (($e = g()) > 3) {
                    } elseif (($e = g() ? "yes" : "no") === "yes") {
                    }
                    $assigned_twice = $e ?? null;

                    if ($c) {
                    } elseif (rand(0, 1) && ($f = g()) > 3) {
                        return;
                    }
                    $leaving = $f ?? null;',
                'assertions' => [
                    '$after===' => 'int<0, 9>|null',
                    '$assigned_by_the_body===' => "'body'|int<0, 3>|null",
                    '$assigned_by_the_else===' => "'else'|int<4, 9>|null",
                    '$assigned_twice===' => "'no'|'yes'|int<4, 9>|null",
                    '$leaving===' => 'int<0, 9>|null',
                ],
            ],
            'variableAnElseIfConditionAssignsHasOnlyTheTypesOfThePathsReachingTheEnd' => [
                'code' => '<?php
                    function f(bool $a, bool $b, ?string $input): ?int {
                        if ($a) {
                        } elseif ($b) {
                            $v = 1;
                        } elseif (($v = $input) !== null) {
                            return null;
                        }
                        return $v ?? null;
                    }',
            ],
            'variableABranchMayDefineInANestedStatementHasItsTypeAfterTheIf' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);

                    if ($c) {
                    } elseif (rand(0, 1)) {
                        while (true) {
                            if (rand(0, 1)) {
                                $a = "loop";
                                break;
                            }
                            if (rand(0, 1)) {
                                break;
                            }
                        }
                    } elseif (($a = rand(0, 9)) > 3) {
                    }
                    $loop = $a ?? null;

                    if ($c) {
                    } elseif (rand(0, 1)) {
                        switch (rand(0, 3)) {
                            case 1:
                                $b = "switch";
                                break;
                            case 2:
                                break;
                        }
                    } elseif (($b = rand(0, 9)) > 3) {
                    }
                    $switch = $b ?? null;

                    if ($c) {
                    } else {
                        if (rand(0, 1) && ($d = rand(0, 9)) > 3) {
                        }
                    }
                    $and = $d ?? null;

                    if ($c) {
                    } elseif (rand(0, 1)) {
                        while (true) {
                            if (rand(0, 1)) {
                                $e["k"] = "item";
                                break;
                            }
                            if (rand(0, 1)) {
                                break;
                            }
                        }
                    } elseif (($e = rand(0, 9)) > 3) {
                    }
                    $item = $e ?? null;',
                'assertions' => [
                    '$item===' => "array{k: 'item'}|int<0, 9>|null",
                    '$loop===' => "'loop'|int<0, 9>|null",
                    '$switch===' => "'switch'|int<0, 9>|null",
                    '$and===' => 'int<0, 9>|null',
                ],
            ],
            'valueAssignedInAnElseIfConditionIsNotKeptWhenItsBodyLeaves' => [
                'code' => '<?php
                    function f(int $n): void {
                        $i = 5;
                        if ($n) {
                        } elseif ($i = rand(0, 1) ? 3 : 0) {
                            return;
                        }

                        /** @psalm-check-type-exact $i = 0|5 */
                        echo $i;
                    }',
            ],
            'ifNotEqualsFalse' => [
                'code' => '<?php
                    if (($row = rand(0,10) ? [1] : false) !== false) {
                       echo $row[0];
                    }',
            ],
            'ifNotEqualsNull' => [
                'code' => '<?php
                    if (($row = rand(0,10) ? [1] : null) !== null) {
                       echo $row[0];
                    }',
            ],
            'ifNullNotEquals' => [
                'code' => '<?php
                    if (null !== ($row = rand(0,10) ? [1] : null)) {
                       echo $row[0];
                    }',
            ],
            'ifNullEquals' => [
                'code' => '<?php
                    if (null === ($row = rand(0,10) ? [1] : null)) {

                    } else {
                        echo $row[0];
                    }',
            ],
            'passedByRefInIf' => [
                'code' => '<?php
                    if (preg_match("/bad/", "badger", $matches)) {
                        echo $matches[0];
                    }',
            ],
            'passByRefInIfCheckAfter' => [
                'code' => '<?php
                    if (!preg_match("/bad/", "badger", $matches)) {
                        exit();
                    }
                    echo $matches[0];',
            ],
            'passByRefInIfWithBoolean' => [
                'code' => '<?php
                    $a = (bool)rand(0, 1);
                    if ($a && preg_match("/bad/", "badger", $matches)) {
                        echo $matches[0];
                    }',
            ],
            'bleedElseifAssignedVarsIntoElseScope' => [
                'code' => '<?php
                    if (rand(0, 1) === 0) {
                        $foo = 0;
                    } elseif ($foo = rand(0, 10)) {}

                    echo substr("banana", $foo);',
            ],
            'repeatedSet' => [
                'code' => '<?php
                    function foo(): void {
                        if ($a = rand(0, 1) ? "1" : null) {
                            return;
                        }

                        if (rand(0, 1)) {
                            $a = rand(0, 1) ? "hello" : null;

                            if ($a) {

                            }
                        }
                    }',
            ],
            'repeatedSetInsideWhile' => [
                'code' => '<?php
                    function foo(): void {
                        if ($a = rand(0, 1) ? "1" : null) {
                            return;
                        } else {
                            while (rand(0, 1)) {
                                $a = rand(0, 1) ? "hello" : null;
                            }

                            if ($a) {

                            }
                        }
                    }',
            ],
            'propertyFetchAfterNotNullCheckInElseif' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;
                    }

                    if (rand(0, 10) > 5) {
                    } elseif (($a = rand(0, 1) ? new A : null) && is_string($a->foo)) {}',
            ],
            'noParadoxAfterConditionalAssignment' => [
                'code' => '<?php
                    if ($a = rand(0, 5)) {
                        echo $a;
                    } elseif ($a = rand(0, 5)) {
                        echo $a;
                    }',
            ],
            'assignmentInBranchWithReference' => [
                'code' => '<?php
                    class A {}

                    function getAOrFalse(bool $b) : A|false {
                        return false;
                    }

                    function foo(A|false $a): void
                    {
                        if ($a instanceof A
                            || ($a = getAOrFalse($a))
                        ) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentForComparison' => [
                'code' => '<?php
                    function foo(int $b): void {
                        if ($a = $b > 1) {}
                        if ($a) {}
                    }',
            ],
            'assignmentInRightOperandOfAndOfAnElseifOrALogicalAndKeepsThePreviousValueWhereTheLeftOneIsFalse' => [
                'code' => '<?php
                    function fresh(): ?string {
                        return null;
                    }

                    function elseifBranch(bool $flag, ?string $name): void {
                        if ($flag) {
                            echo "flag";
                        } elseif (null === $name && null !== ($name = fresh())) {
                            echo "assigned";
                        } else {
                            /** @psalm-check-type-exact $name = null|string */
                            echo "else";
                        }
                    }

                    function logicalAnd(?string $name): void {
                        if (null === $name and null !== ($name = fresh())) {
                            return;
                        }

                        /** @psalm-check-type-exact $name = null|string */
                        echo "after";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.1',
            ],
            'assignmentInRightOperandOfAndKeepsThePreviousValueWhereTheLeftOneIsFalse' => [
                'code' => '<?php
                    function fresh(): ?string {
                        return null;
                    }

                    function elseBranch(?string $name): void {
                        if (null === $name && null !== $name = fresh()) {
                            echo "assigned";
                        } else {
                            /** @psalm-check-type-exact $name = null|string */
                            echo "else";
                        }
                    }

                    function afterIf(?string $name): void {
                        if (null === $name && null !== $name = fresh()) {
                            return;
                        }

                        /** @psalm-check-type-exact $name = null|string */
                        echo "after";
                    }

                    function ternary(?string $name): string {
                        $result = null === $name && null !== ($name = fresh()) ? "assigned" : $name;
                        /** @psalm-check-type-exact $name = null|string */

                        return (string) $result;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.1',
            ],
            'assignmentInRightOperandOfAndForgetsWhatTheLeftOneTestedOfThePreviousValue' => [
                'code' => '<?php
                    function fresh(): ?string {
                        return null;
                    }

                    function f(?string $name): string {
                        if (null === $name && null !== $name = fresh()) {
                            return $name;
                        }

                        return "none";
                    }

                    function g(?string $name): int {
                        return $name !== null && ($name = trim($name)) !== "" ? strlen($name) : 0;
                    }

                    function other(): ?array {
                        return null;
                    }

                    /** @param array{k?: int}|null $a */
                    function h(?array $a): int {
                        return isset($a["k"]) && ($a = other()) !== null ? count($a) : 0;
                    }',
            ],
            'laterOperandNarrowingAnAssignedOffsetDoesNotMakeTheFirstOperandRedundant' => [
                'code' => '<?php
                    function d(?array $t): bool {
                        if ($t !== null && ($p = $t["k"]) && $p === "x") {
                            return true;
                        }

                        return false;
                    }

                    /** @param array|null $t */
                    function docblock($t): bool {
                        if ($t !== null && ($p = $t["k"]) && $p === "x") {
                            return true;
                        }

                        return false;
                    }

                    /** @param array{k: non-empty-string}|null $t */
                    function shape(?array $t): bool {
                        if ($t !== null && ($p = $t["k"]) && $p === "x") {
                            return true;
                        }

                        return false;
                    }

                    function negated(?array $t): bool {
                        if (!($t !== null && ($p = $t["k"]) && $p === "x")) {
                            return false;
                        }

                        return true;
                    }

                    function orred(?array $t): bool {
                        if ($t === null || !($p = $t["k"]) || $p !== "x") {
                            return false;
                        }

                        return true;
                    }

                    function outsideIf(?array $t): bool {
                        return $t !== null && ($p = $t["k"]) && $p === "x";
                    }

                    function alias(?string $t): bool {
                        return $t !== null && ($p = $t) && $p === "x";
                    }

                    /** @param array{k: string|null}|null $t */
                    function checkedOffset(?array $t): bool {
                        return $t !== null && $t["k"] !== null && ($p = $t["k"]) && $p === "x";
                    }

                    /** @param array<int, string|null> $t */
                    function checkedIndex(array $t, int $i): bool {
                        return $i > 0 && $t[$i] !== null && ($p = $t[$i]) && $p === "x";
                    }

                    /** @param array<int, string|null> $t */
                    function checkedIndexLaterName(array $t, int $i): bool {
                        return $i > 0 && $t[$i] !== null && ($z = $t[$i]) && $z === "x";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'firstOperandAssigningACheckIsNotRedundantAfterALaterOneNarrows' => [
                'code' => '<?php
                    /** @param int|string $x */
                    function f($x, bool $gate): bool {
                        return ($b = is_int($x)) && $x === 1 && $gate;
                    }',
            ],
            'offsetCheckedUnderAnAssignedIndexKeepsItsTypeInLaterOperands' => [
                'code' => '<?php
                    function takesString(string $s): bool {
                        return $s !== "";
                    }

                    /** @param array{0: int, ...<int, int|string>} $a */
                    function f(int $k, array $a): bool {
                        return ($p = $k) && is_string($a[$p]) && $p > 1 && takesString($a[$p]);
                    }',
            ],
            'elseifConditionAssigningAMixedVariableInALoopDefinesItInTheElse' => [
                'code' => '<?php
                    /**
                     * @param list<bool> $l
                     * @param mixed $inc
                     */
                    function f(array $l, $inc): void {
                        foreach ($l as $a) {
                            if ($a) {
                                $x = 1;
                            } elseif (is_array($x = $inc)) {
                                $x = 2;
                            }
                            echo is_int($x) ? "int" : "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'elseifConditionAssigningAVariableWithTheTypeItHadDefinesItInTheElse' => [
                'code' => '<?php
                    function check(int $i): bool {
                        return $i > 0;
                    }

                    if (rand(0, 1)) {
                        $x = rand(0, 1);
                    }

                    if (rand(0, 1)) {
                        $x = rand(0, 1);
                    } elseif (check($x = rand(0, 1))) {
                        $x = rand(0, 1);
                    }

                    $y = $x;',
                'assertions' => [
                    '$y===' => 'int<0, 1>',
                ],
            ],
            'variableAssignedInCallArgumentOfSecondAndOperandIsSetInThird' => [
                'code' => '<?php
                    function isYmlFile(?string $relativePath): bool {
                        return is_string($relativePath)
                            && file_exists($absolute = "/home/user123/" . $relativePath)
                            && pathinfo($absolute, PATHINFO_EXTENSION) === "yml";
                    }',
            ],
            'variableAssignedByReferenceInSecondAndOperandIsSetInThird' => [
                'code' => '<?php
                    function f(bool $b, string $s): bool {
                        return $b && preg_match("/a/", $s, $m) && $m[0] === "a";
                    }',
            ],
            'variableAssignedInFirstAndOperandIsSetInThird' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, string $s): bool {
                        return check($x = $s) && $b && $x === "a";
                    }',
            ],
            'variableAssignedInAndOperandIsSetInEveryLaterOne' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, bool $c, string $s): bool {
                        return $b && check($x = $s) && $c && $x === "a";
                    }',
            ],
            'variableReassignedInSecondAndOperandHasItsNewTypeInThird' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b): bool {
                        $x = null;
                        return $b && check($x = "a") && strlen($x) > 0;
                    }',
            ],
            'variableAssignedInParenthesizedAndOperandIsSetInNextOne' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, bool $c, string $s): bool {
                        return $b && ($c && check($x = $s)) && $x === "a";
                    }

                    function g(bool $b, bool $c, string $s): bool {
                        return ($b && check($x = $s) && $c) && $x === "a";
                    }',
            ],
            'variableAssignedInLogicalAndOperandIsSetInNextOne' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, string $s): bool {
                        return ($b and check($x = $s)) and $x === "a";
                    }',
            ],
            'variableAssignedInAndOperandIsNarrowedByItsAssertionInNextOne' => [
                'code' => '<?php
                    function f(bool $b, int|string $s): bool {
                        return $b && is_string($x = $s) && strlen($x) > 0;
                    }

                    function g(int|string $s, bool $b): bool {
                        return is_string($x = $s) && $b && strlen($x) > 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInTheLeftOfNegatedAndIsDefinedInNextAndOperand' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, bool $c, string $s): bool {
                        return $b && !(check($x = $s) && $c) && $x === "a";
                    }',
            ],
            'variableAssignedInTheLeftOfDoubleNegatedAndIsDefinedInNextAndOperand' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, bool $c, string $s): bool {
                        return $b && !!(check($x = $s) && $c) && $x === "a";
                    }',
            ],
            'variableAssignedInTheLeftOfAndInsideNegatedAndIsDefinedInNextAndOperand' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, bool $c, string $s): bool {
                        return $b && !(!check($x = $s) && $c) && $x === "a";
                    }',
            ],
            'variableAssignedInRightXorOperandIsSetInIf' => [
                'code' => '<?php
                    function f(?string $s, bool $c): void {
                        if ($c xor ($t = $s) !== null) {
                            /** @psalm-check-type-exact $t = string|null */
                            echo $t;
                        }
                    }',
            ],
            'variableAssignedInXorOperandsIsSetInElseAndAfterIf' => [
                'code' => '<?php
                    function f(?string $s, ?int $i, bool $c): void {
                        if ($c xor ($t = $s) !== null) {
                        } else {
                            /** @psalm-check-type-exact $t = string|null */
                        }

                        if (($a = $s) === null xor ($b = $i) === null) {
                        } elseif ($c xor ($u = $s) !== null) {
                            /** @psalm-check-type-exact $u = string|null */
                        }

                        /** @psalm-check-type-exact $t = string|null */
                        /** @psalm-check-type-exact $a = string|null */
                        /** @psalm-check-type-exact $b = int|null */
                    }',
            ],
            'variableAssignedInXorOperandOfTernaryIsSetInBothBranches' => [
                'code' => '<?php
                    function f(?string $s, bool $c): string {
                        return ($c xor ($t = $s) !== null) ? ($t ?? "a") : ($t ?? "b");
                    }',
            ],
            'variableReassignedInXorOperandHasItsNewTypeInIf' => [
                'code' => '<?php
                    function f(?string $s, bool $c): void {
                        $t = 1;

                        if ($c xor ($t = $s) !== null) {
                            /** @psalm-check-type-exact $t = string|null */
                        }

                        /** @psalm-check-type-exact $t = string|null */
                    }',
            ],
            'variablesAssignedInXorOperandsAreNotNarrowedAfterAnIfThatLeaves' => [
                'code' => '<?php
                    function f(?string $s, bool $c): void {
                        if ($c xor ($t = $s) !== null) {
                            return;
                        }

                        /** @psalm-check-type-exact $t = string|null */
                    }

                    function g(?string $s, ?int $i): void {
                        if (($a = $s) === null xor ($b = $i) === null) {
                            return;
                        }

                        /** @psalm-check-type-exact $a = string|null */
                        /** @psalm-check-type-exact $b = int|null */
                    }',
            ],
            'variableReassignedAfterTheSameCheckInAnOrIsNarrowedInNextAndOperand' => [
                'code' => '<?php
                    function get(): ?string { return rand(0, 1) ? "a" : null; }

                    function f(?string $a, bool $z): void {
                        if ($a === null || ((($a = get()) !== null && strlen($a) > 0) || $z)) {
                        }
                    }',
            ],
            'propertyAssignedByAnOperandNeverEvaluatedKeepsItsTypeInNegatedCondition' => [
                'code' => '<?php
                    final class A {
                        public string $p = "";
                    }
                    function s(): string {
                        return "s";
                    }
                    function f(A $a, bool $b, bool $c): void {
                        echo strlen($a->p);
                        if (!((($a instanceof A || ($a->p = s())) && $b) || $c) || $b) {
                            echo strlen($a->p);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType', 'NoValue', 'RiskyTruthyFalsyComparison'],
            ],
            'variableCheckedByANestedOrThatExitsOtherwiseIsNarrowedInIf' => [
                'code' => '<?php
                    function f(?string $a, bool $b): void {
                        if ((is_string($a) || exit()) || $b) {
                            echo strlen($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'offsetAssignedInRightOperandOfOrHasItsNewTypeInIf' => [
                'code' => '<?php
                    /** @return int|string|null */
                    function get() { return [1, "a", null][rand(0, 2)]; }

                    /** @var array{k: string|null} $l */
                    $l = ["k" => null];
                    $in_if = null;

                    if (rand(0, 1) === 1 || ($l["k"] = get()) !== null) {
                        $in_if = $l;
                    }',
                'assertions' => [
                    '$in_if' => 'array{k: int|null|string}|null',
                ],
            ],
            'variableAssignedInAMiddleOperandOfALogicalOrChainIsTypedInTheNextOperands' => [
                'code' => '<?php
                    final class User {
                        public function isActive(): bool {
                            return true;
                        }
                    }

                    function find(int $id): ?User {
                        return $id > 0 ? new User() : null;
                    }

                    function chain(?int $id): string {
                        if ($id === null or !($user = find($id)) or !$user->isActive()) {
                            return "no";
                        }

                        return "yes";
                    }

                    function innerOr(?int $id): string {
                        if (($id === null or !($user = find($id))) || !$user->isActive()) {
                            return "no";
                        }

                        return "yes";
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
            'elseifConditionAssignmentIsNotMadeInTheBranchesBeforeIt' => [
                'code' => '<?php
                    function check(int $i): bool {
                        return $i > 0;
                    }

                    function f(bool $a, bool $b): void {
                        if (rand(0, 1)) {
                            $x = rand(0, 1);
                        }

                        if ($a) {
                            $x = rand(0, 1);
                        } elseif ($b) {
                        } elseif (check($x = rand(0, 1))) {
                        }

                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:30',
            ],
            'operandContradictedByAnEarlierConditionBeforeTheConditionAssignsItIsStillReported' => [
                'code' => '<?php
                    final class A {}

                    function f(?A $a, ?A $b): void {
                        if ($a && $b) {
                            return;
                        }

                        if ($b && $a && ($b = new A())) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:35',
            ],
            'elseifTestsAgainAVariableNoOperandAssigns' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    /** @param-out non-empty-string|null $value */
                    function fill(?string &$value): bool {
                        $value = get("b");
                        return true;
                    }

                    function f(bool $w, bool $x, bool $z): void {
                        $tag = get("a");

                        if ($tag === null && $w) {
                            echo 1;
                        } elseif ($w && ($x ? ($other = get("b")) === null : $z) && $tag === null) {
                            echo 2;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableOnlyAnIssetInABranchMentionsIsUndefined' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        if (isset($missing)) {}
                    }

                    $copy = $missing;',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'variableAnExtractInABranchDefinesIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(bool $flag): void {
                        if ($flag) {
                            extract(["a" => 1]);
                        }

                        echo $a;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30',
            ],
            'possiblyUndefinedVariableReadInACastIsReported' => [
                'code' => '<?php
                    function f(bool $flag): string {
                        if ($flag) {
                            $a = 1;
                        }

                        $b = (string) $a;

                        return $b;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:39',
            ],
            'assignedVariableIsFalsyOnTheRightOfOr' => [
                'code' => '<?php
                    function takesObject(object $o): bool {
                        return true;
                    }

                    function check(?object $q): bool {
                        return ($proxy = $q) || takesObject($proxy);
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:61',
            ],
            'assignmentInABranchOfATernaryInAnIfMayBeSkipped' => [
                'code' => '<?php
                    function label(): string {
                        return rand(0, 1) ? "a" : "";
                    }

                    function check(bool $flag, bool $other): int {
                        $value = new stdClass();

                        if ($flag ? ($value = label()) : $other) {
                            return strlen($value);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentInATernaryComparedWithTrueMayBeSkipped' => [
                'code' => '<?php
                    function label(): string {
                        return rand(0, 1) ? "a" : "";
                    }

                    function check(bool $flag, bool $other): int {
                        $value = new stdClass();

                        if (($flag ? ($value = label()) : $other) == true) {
                            return strlen($value);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignmentInAnAndInsideACastMayBeSkipped' => [
                'code' => '<?php
                    function label(): string {
                        return rand(0, 1) ? "a" : "";
                    }

                    function check(bool $flag): int {
                        $value = new stdClass();

                        if ((int) ($flag && ($value = label())) === 1) {
                            return strlen($value);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignmentInTheRightOfACoalesceInsideAComparisonMayBeSkipped' => [
                'code' => '<?php
                    function label(): string {
                        return rand(0, 1) ? "a" : "";
                    }

                    function check(?string $name): int {
                        $value = new stdClass();

                        if (($name ?? ($value = label())) !== "q") {
                            return strlen($value);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignmentInAMatchArmMayBeSkipped' => [
                'code' => '<?php
                    function label(): string {
                        return rand(0, 1) ? "a" : "";
                    }

                    function check(bool $flag): int {
                        $value = new stdClass();

                        if (match ($flag) { true => ($value = label()), default => false } !== false) {
                            return strlen($value);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignmentInAnArgumentOfANullsafeCallMayBeSkipped' => [
                'code' => '<?php
                    final class Reader {
                        public function read(string $label): ?int {
                            return null;
                        }
                    }

                    function label(): string {
                        return rand(0, 1) ? "a" : "";
                    }

                    function check(?Reader $reader): int {
                        $value = new stdClass();

                        if ($reader?->read($value = label()) !== null) {
                            return strlen($value);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'php_version' => '8.0',
            ],
            'assignmentInTheRightOperandOfAndFollowedByAnOrMayBeNullInTheBody' => [
                'code' => '<?php
                    final class Tagged {
                        public function name(): string {
                            return "tagged";
                        }
                    }

                    function getTagged(): ?Tagged {
                        return null;
                    }

                    function dump(bool $enabled, bool $fallback): string {
                        $tag = new Tagged();

                        if (($enabled && ($tag = getTagged())) || $fallback) {
                            return $tag->name();
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'assignmentInBranchOfAnd' => [
                'code' => '<?php
                    function foo(string $str): ?int {
                        $pos = 5;

                        if (rand(0, 1) && !($pos = $str)) {
                            return null;
                        }

                        return $pos;
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement',
            ],
            'assignmentInBranchOfOr' => [
                'code' => '<?php
                    function getPath(): string|object {
                        return rand(0, 1) ? "a" : new stdClass();
                    }

                    function foo(string $s) : string {
                        if (($path = $s) || ($path = getPath())) {
                            return $path;
                        }

                        return "b";
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentInBranchOfAndReferencedAfterIf' => [
                'code' => '<?php
                    function bar(bool $result): bool {
                        if ($result && ($result = rand(0, 1))) {
                            return true;
                        }

                        return $result;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'assignmentInBranchOfAndReferencedInElse' => [
                'code' => '<?php
                    function bar(bool $result): bool {
                        if ($result && ($result = rand(0, 1))) {
                            return true;
                        } else {
                            return $result;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'assignmentInBranchOfAndReferencedInElseIf' => [
                'code' => '<?php
                    function bar(bool $result): bool {
                        if ($result && ($result = rand(0, 1))) {
                            return true;
                        } elseif (rand(0, 1)) {
                            return $result;
                        } else {
                            return true;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'variableAssignedInSecondAndOperandKeepsItsTypeInThird' => [
                'code' => '<?php
                    function check(int $i): bool {
                        return $i > 0;
                    }

                    function takesString(string $s): bool {
                        return $s === "";
                    }

                    function f(bool $b): bool {
                        return $b && check($x = 1) && takesString($x);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'firstOperandRedundantBeforeALaterOneNarrowsAnAssignedOffsetIsReported' => [
                'code' => '<?php
                    function d(array $t): bool {
                        return $t !== null && ($p = $t["k"]) && $p === "x";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - array<array-key, mixed> can never be null',
                'error_levels' => ['MixedAssignment'],
            ],
            'negatedAssignedCheckThatAlwaysHoldsIsReported' => [
                'code' => '<?php
                    function f(string $s): void {
                        if (!($b = is_string($s))) {
                            echo "no";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:31 - Type string for $s is always string, so its negation can never be true',
            ],
            'variableAssignedInSkippedOperandOfOrIsPossiblyUndefinedInNextAndOperand' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, string $s): bool {
                        return ($b || check($x = $s)) && $x === "a";
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedInTheFourthOperandOfFiveIsPossiblyUndefinedAfterThem' => [
                'code' => '<?php
                    function f(bool $a, bool $b, bool $c, bool $d): void {
                        $_ok = $a || $b || $c || ($i = rand(0, 5)) || $d;
                        echo $i;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'arrayItemMayBeGoneAfterAnOrWhoseRightSideReassignsTheArray' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a, bool $b): int {
                        $a["k"] = 1;
                        $_ok = $b || ($a = []) === [];
                        return $a["k"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'functionCheckedInAnOrMayBeMissingInTheElse' => [
                'code' => '<?php
                    function f(bool $a): void {
                        if ($a || function_exists("maybe_a")) {
                        } else {
                            maybe_a();
                        }
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'variableDefinedByTheRightOfAnOrAndInPartOfTheIfIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @return int|false */
                    function get() {
                        return rand(0, 3) ?: false;
                    }

                    function f(bool $t): void {
                        if ($t || ($x = get()) === false) {
                            if (rand(0, 1)) {
                                $x = 1;
                            }
                        }

                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableDefinedByTheRightOfAnOrAndUnsetInTheElseIfIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @return int|false */
                    function get() {
                        return rand(0, 3) ?: false;
                    }

                    function f(bool $t): void {
                        if ($t || ($x = get()) === false) {
                            $x = 1;
                        } elseif (rand(0, 1)) {
                            unset($x);
                        }

                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableDefinedByTheRightOfAnOrAndUnsetInALoopOfTheElseIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @return int|false */
                    function get() {
                        return rand(0, 3) ?: false;
                    }

                    function f(bool $t): void {
                        if ($t || ($x = get()) === false) {
                            $x = 1;
                        } else {
                            foreach ([1, 2] as $_) {
                                unset($x);
                            }
                        }

                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableDefinedByATrueRightOfAnOrIsPossiblyUndefinedAfterTheIf' => [
                'code' => '<?php
                    function f(bool $t): void {
                        if ($t || !($x = new stdClass())) {
                            echo 1;
                        }

                        echo gettype($x);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'functionMissingRightOfAnOrIsUndefinedInTheLoopBody' => [
                'code' => '<?php
                    function f(bool $a): void {
                        while ($a || !function_exists("maybe_a")) {
                            maybe_a();
                        }
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'functionMissingRightOfAnOrIsUndefinedAfterTheIf' => [
                'code' => '<?php
                    function f(bool $a): void {
                        if ($a || !function_exists("maybe_a")) {
                            echo 1;
                        }

                        maybe_a();
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'variableAssignedInSkippedPartOfOrOperandOfElseIfIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function find(string $k): ?string {
                        return $k === "" ? null : $k;
                    }

                    function f(string $k, bool $skip, bool $b): string {
                        if ($skip) {
                            return "";
                        } elseif ($k === "" || ($b && ($v = find($k)) === null)) {
                            return "";
                        }

                        return $v;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedInSkippedOperandOfOrInMiddleAndOperandIsPossiblyUndefinedInNextOne' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, bool $d, string $s): bool {
                        return $b && ($d || check($x = $s)) && $x === "a";
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedInSkippedOperandOfOrInFirstAndOperandIsPossiblyUndefinedInThird' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, bool $d, string $s): bool {
                        return ($d || check($x = $s)) && $b && $x === "a";
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'checkKeptInAVariableASkippedOperandOfOrReassignsSaysNothingInNextAndOperand' => [
                'code' => '<?php
                    function f(?string $c, bool $z): void {
                        $has_c = $c !== null;

                        if (($z || ($has_c = rand(0, 1) === 1)) && $has_c && strlen($c) > 0) {
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'variableCheckedByANegatedOrThatSkipsItIsNotNarrowedAfterIf' => [
                'code' => '<?php
                    function f(?string $a, bool $b, bool $c): void {
                        if (!(($a !== null && rand(0, 1)) || $b) || $c) {
                            echo 1;
                        }
                        echo strlen($a);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'variableCheckedByANegatedOrThatSkipsItIsNotNarrowedInElse' => [
                'code' => '<?php
                    function f(?string $a, bool $b, bool $c): void {
                        if (!(($a !== null && rand(0, 1)) || $b) || $c) {
                            echo 1;
                        } else {
                            echo strlen($a);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'variableCheckedByASkippedOrThatExitsOtherwiseIsNotNarrowedInIf' => [
                'code' => '<?php
                    function f(?string $a, bool $b, bool $c): void {
                        if (($b && (is_string($a) || exit())) || $c) {
                            echo strlen($a);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'variableAssignedInRightAndOperandIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function f(bool $b, string $s): bool {
                        $r = $b && check($x = $s);
                        echo $x;
                        return $r;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedInAndNestedInArgumentIsPossiblyUndefinedInNextAndOperand' => [
                'code' => '<?php
                    function check(bool $b): bool {
                        return $b;
                    }

                    function f(bool $b, string $s): bool {
                        return check($b && ($x = $s) === "b") && $x === "a";
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedInAndOperandHasTheTypeAByRefArgumentOfALaterOneGivesIt' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    /** @param-out null $r */
                    function nullRef(mixed &$r): bool {
                        $r = null;
                        return true;
                    }

                    function takesInt(int $i): bool {
                        return $i > 0;
                    }

                    function f(): bool {
                        return check($x = "a") && nullRef($x) && takesInt($x);
                    }',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyAssignedInAndOperandHasTheTypeAMethodCallOfALaterOneGivesIt' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    final class A {
                        public ?string $p = null;

                        public function reset(): bool {
                            $this->p = null;
                            return true;
                        }

                        public function f(bool $a, string $s): bool {
                            return $a && check($this->p = $s) && $this->reset() && strlen($this->p) > 0;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'arrayKeyAssignedInAndOperandIsForgottenWhenALaterOneReassignsTheArray' => [
                'code' => '<?php
                    function check(mixed $s): bool {
                        return (bool) $s;
                    }

                    /** @param array{k?: string} $a */
                    function f(array $a): bool {
                        return check($a["k"] = "s") && check($a = ["other" => 1]) && strlen($a["k"]) > 0;
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInAndOperandKeepsItsReferenceInLaterOnes' => [
                'code' => '<?php
                    function check(string $s): bool {
                        return $s === "b";
                    }

                    function gate(): bool {
                        return true;
                    }

                    function probe(int $i, string $s): bool {
                        return $i > 0 && $s !== "";
                    }

                    function f(): bool {
                        $x = null;
                        $y =& $x;
                        return check($x = "a") && gate() && probe($y = 1, $x);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'variableAssignedInNegatedAndIsPossiblyUndefinedInNextAndOperand' => [
                'code' => '<?php
                    function f(bool $b, bool $c, string $s): bool {
                        return $b && !($c && ($x = $s) === "b") && $x === "a";
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedInAMiddleOperandOfALogicalOrChainIsCheckedInTheNextOperands' => [
                'code' => '<?php
                    final class User {}

                    function find(int $id): ?User {
                        return $id > 0 ? new User() : null;
                    }

                    function chain(?int $id): string {
                        if ($id === null or !($user = find($id)) or $user->nope()) {
                            return "no";
                        }

                        return "yes";
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'clauseOfAVarTheConditionDoesNotAssignIsKeptInTheElseif' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $x): void {
                        $tag = get("a");
                        $has = $tag !== null;
                        if ($x) {
                            echo 1;
                        } elseif ($has && $tag === null) {
                            echo 2;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:43',
            ],
            'clauseOfAnotherVarIsKeptInTheElseifOfAConditionThatAssigns' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $x, ?string $z): void {
                        $has_z = $z !== null;
                        if ($x && ($tag = get("b")) === "b") {
                            echo 1;
                        } elseif ($has_z && $z === null) {
                            echo 2;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:45',
            ],
        ];
    }
}
