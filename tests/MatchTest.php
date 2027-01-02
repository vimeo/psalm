<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\Variable;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_fill;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function implode;
use function range;

use const DIRECTORY_SEPARATOR;

final class MatchTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'matchFalseNarrowsTheVariablesOfItsConditions' => [
                'code' => '<?php
                    function narrowed(int|string $x): int {
                        return match (false) {
                            is_string($x) => $x,
                            default => 0,
                        };
                    }

                    function narrowedByTheArmBeforeIt(int|string $x): int {
                        return match (false) {
                            is_int($x) => 1,
                            default => $x,
                        };
                    }

                    function comparison(int $i): string {
                        return match (false) {
                            $i > 3 => "small",
                            default => "big",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOnTrueOrFalseInAnyCaseNarrowsTheVariablesOfItsConditions' => [
                'code' => '<?php
                    final class A {
                        public function foo(): int {
                            return 1;
                        }
                    }

                    function upperTrue(?A $x): int {
                        return match (TRUE) {
                            $x instanceof A => $x->foo(),
                            default => 0,
                        };
                    }

                    function mixedCaseTrue(int|string $v): string {
                        return match (\\True) {
                            is_int($v) => "num",
                            default => strlen($v) > 0 ? "s" : "e",
                        };
                    }

                    function upperFalse(?A $x): int {
                        return match (FALSE) {
                            $x === null => $x->foo(),
                            default => 0,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchFalseOverExhaustiveTypeChecksHasNoImpossibleArm' => [
                'code' => '<?php
                    function f(int|string $x): int|string {
                        return match (false) {
                            is_string($x) => $x,
                            is_int($x) => $x,
                        };
                    }

                    function g(int|string $x): int|string {
                        return match (true) {
                            !is_string($x) => $x,
                            !is_int($x) => $x,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverEveryClassOfTheSubjectIsExhaustive' => [
                'code' => '<?php
                    final class Circle {}
                    final class Square {}

                    function name(Circle|Square $shape): string {
                        return match (true) {
                            $shape instanceof Circle => "circle",
                            $shape instanceof Square => "square",
                        };
                    }

                    function sign(int $i): string {
                        return match (true) {
                            $i > 0 => "positive",
                            $i <= 0 => "not positive",
                        };
                    }

                    final class Setting {
                        public function __construct(public bool $hidden) {}
                    }

                    function visibility(Setting $setting, ?bool $b): string {
                        return match ($setting->hidden) {
                            true => "hidden",
                            false => "shown",
                        } . match ($b) {
                            true => "yes",
                            false => "no",
                            null => "unknown",
                        };
                    }

                    /**
                     * @template T of bool
                     * @param T $preserveKeys
                     */
                    function chunk(bool $preserveKeys): string {
                        return match ($preserveKeys) {
                            true => "keys",
                            false => "list",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueWithAnArmThatAlwaysHoldsIsExhaustive' => [
                'code' => '<?php
                    function a(int $i): int {
                        return match (true) {
                            $i > 10 => 1,
                            true => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverEveryClassOfAPropertyIsExhaustive' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    final class Holder {
                        public function __construct(public A|B $v) {}
                    }

                    function b(Holder $m): int {
                        return match (true) {
                            $m->v instanceof A => 1,
                            $m->v instanceof B => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverAClassAndItsNegationIsExhaustive' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    function c(A|B $x): int {
                        return match (true) {
                            $x instanceof A => 1,
                            !$x instanceof A => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverAnEmptyStringAndItsNegationIsExhaustive' => [
                'code' => '<?php
                    function d(string $s): int {
                        return match (true) {
                            $s === "" => 1,
                            $s !== "" => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverAnIntAndItsNegationIsExhaustive' => [
                'code' => '<?php
                    function e(int $x): int {
                        return match (true) {
                            $x === 5 => 1,
                            $x !== 5 => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverWhatAnEarlierReturnLeftIsExhaustive' => [
                'code' => '<?php
                    function f(?int $a, ?int $b): int {
                        if ($a === null && $b === null) {
                            return 0;
                        }

                        return match (true) {
                            $a !== null => 1,
                            $b !== null => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOfAMixedOrNullSubjectWithoutADefaultArmIsNotReported' => [
                'code' => '<?php
                    /** @param array<string, mixed> $form */
                    function g(array $form): int {
                        $op = $form["#op"] ?? null;

                        return match ($op) {
                            "edit" => 1,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'matchTrueWhoseConditionBindsAReferenceIsNotReported' => [
                'code' => '<?php
                    function first(int|string $a): int {
                        return match (true) {
                            ($r = &$undefined) === null && is_int($a) => 1,
                            is_string($a) => 2,
                        };
                    }

                    function rebound(int|string $a, int|string $b): int {
                        $ref = &$b;

                        return match (true) {
                            is_int($ref = &$a) => 1,
                            is_string($a) => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'redundantConditionOfAMatchTrueWithoutADefaultArmIsNotReported' => [
                'code' => '<?php
                    function kind(int|string $a): int {
                        return match (true) {
                            $a !== null && is_int($a) => 1,
                            is_string($a) => 2,
                        };
                    }

                    /** @param int|string $a */
                    function docblockKind($a): int {
                        return match (true) {
                            $a !== null && is_int($a) => 1,
                            is_string($a) => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOfAMixedSubjectWithoutADefaultArmIsNotReported' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function describe($value): string {
                        return match ($value) {
                            1 => "one",
                            2 => "two",
                        };
                    }

                    /** @param mixed $value */
                    function kind($value): string {
                        return match (true) {
                            is_int($value) => "int",
                            is_string($value) => "string",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchFalseArmWithSeveralConditions' => [
                'code' => '<?php
                    function f(int $a, int $b): int {
                        return match (false) {
                            $a > 0, $b > 0 => 1,
                            default => 2,
                        };
                    }

                    /** @param int|string $x */
                    function g($x, bool $flag): string {
                        return match (false) {
                            is_int($x), $flag => (string) $x,
                            default => "",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'exhaustiveMatchOverAnEnumWithMoreCasesThanTheMaximumShapedArraySize' => [
                'code' => '<?php
                    enum Id: string {
                        ' . implode("\n", array_map(static fn(int $i): string => "case ID_$i = \"$i\";", range(1, 105))) . '
                    }

                    function label(Id $id): string {
                        return match ($id) {
                            ' . implode("\n", array_map(static fn(int $i): string => "Id::ID_$i => \"label $i\",", range(1, 105))) . '
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchAssignsVarInEveryArm' => [
                'code' => '<?php
                    $case = rand(0, 2);

                    match ($case) {
                        0 => $o = 1,
                        1 => $o = 2,
                        default => $o = 3,
                    };

                    $r = $o;',
                'assertions' => [
                    '$r===' => '1|2|3',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchWithAThrowingArmIsExhaustive' => [
                'code' => '<?php
                    /** @param 1|2|3 $i */
                    function f(int $i): int {
                        return match ($i) {
                            1 => throw new Exception(),
                            2, 3 => $i,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOnAnEnumWithAThrowingArmIsExhaustive' => [
                'code' => '<?php
                    enum E {
                        case A;
                        case B;
                        case C;
                    }

                    function f(E $e): string {
                        return match ($e) {
                            E::A => throw new Exception(),
                            E::B, E::C => \'x\',
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchAssignsVarWithThrowingDefault' => [
                'code' => '<?php
                    $case = rand(0, 2);

                    match ($case) {
                        0 => $o = 1,
                        1 => $o = 2,
                        default => throw new RuntimeException("x"),
                    };

                    $r = $o;',
                'assertions' => [
                    '$r===' => '1|2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'manyArmsLeaveTheOtherValuesToTheDefault' => [
                'code' => '<?php
                    $s = ["a", "b", "c", "d", "e", "f"][rand(0, 5)];

                    $r = match ($s) {
                        "a" => 1,
                        "b" => 2,
                        "c" => 3,
                        "d" => 4,
                        default => $s,
                    };',
                'assertions' => [
                    '$r===' => '\'e\'|\'f\'|1|2|3|4',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchArmOfACallOfSeveralLiteralsLeavesTheSharedOneToTheDefault' => [
                'code' => '<?php
                    /** @return "draft"|"sent" */
                    function lastStatus(): string {
                        return random_int(0, 1) ? "draft" : "sent";
                    }

                    /** @param "draft"|"paid" $status */
                    function f(string $status): int {
                        return match ($status) {
                            lastStatus() => 0,
                            default => $status === "draft" ? 1 : 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedTernaryWithAThrowingBranchAssignsVarInTheParent' => [
                'code' => '<?php
                    function pick(bool $a, bool $b): int {
                        $a ? ($value = 1) : ($b ? ($value = 2) : throw new RuntimeException("none"));

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedTernaryAssignsVarInEveryBranch' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);
                    $d = (bool) rand(0, 1);

                    $c ? $o = 1 : ($d ? $o = 2 : $o = 3);

                    $r = $o;',
                'assertions' => [
                    '$r===' => '1|2|3',
                ],
            ],
            'ternaryAssignsVarWithThrowingBranch' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);

                    $c ? $o = 1 : throw new RuntimeException("x");

                    $r = $o;',
                'assertions' => [
                    '$r===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'subjectIsOneOfTheArmValuesAfterAMatchWithoutDefault' => [
                'code' => '<?php
                    function f(string $type): int {
                        $id = match ($type) {
                            "organization" => 1,
                            "prof", "masterprice" => 2,
                        };

                        return $id;
                    }

                    function g(string $type): string {
                        $id = match ($type) {
                            "organization" => 1,
                            "prof" => 2,
                        };

                        return $type;
                    }

                    function getOwnerType(): string {
                        return "";
                    }

                    $type = getOwnerType();
                    match ($type) {
                        "organization" => 1,
                        "prof", "masterprice" => 2,
                    };
                    $kept = $type;

                    $other = getOwnerType();
                    match ($other) {
                        "organization" => 1,
                        default => 2,
                    };
                    $unchanged = $other;',
                'assertions' => [
                    '$kept===' => "'masterprice'|'organization'|'prof'",
                    '$unchanged===' => 'string',
                ],
                'ignored_issues' => ['PossiblyUnhandledMatchCondition'],
                'php_version' => '8.0',
            ],
            'armOfAMatchWithoutDefaultAssignsTheSubject' => [
                'code' => '<?php
                    function assigned(int $x): int {
                        echo match ($x) { 1 => $x = 3, 2 => 0 };
                        return $x;
                    }

                    function incremented(int $x): int {
                        echo match ($x) { 1 => ++$x, 5 => 0 };
                        return $x;
                    }

                    final class Counter {
                        public int $count = 0;

                        public function set(int $count): int {
                            return $this->count = $count;
                        }

                        public function assigned(): int {
                            echo match ($this->count) { 1 => $this->count = 7, 2 => 0 };
                            return $this->count;
                        }

                        public function assignedByACall(): int {
                            echo match ($this->count) { 1 => $this->set(7), 2 => 0 };
                            return $this->count;
                        }
                    }

                    $x = random_int(0, 9);
                    echo match ($x) { 1 => $x = 3, 2 => 0 };
                    $y = random_int(0, 9);
                    echo match ($y) { 1 => ++$y, 5 => 0 };',
                'assertions' => [
                    '$x===' => '2|3',
                    '$y===' => '2|5',
                ],
                'ignored_issues' => ['PossiblyUnhandledMatchCondition'],
                'php_version' => '8.0',
            ],
            'armOfAMatchWithoutDefaultUnsetsWhatAConditionReads' => [
                'code' => '<?php
                    final class Box {
                        public int $value = 1;
                    }

                    function f(int $x, ?Box $box): int {
                        if ($box === null) {
                            return 0;
                        }

                        return match ($x) {
                            $box->value => ($box = null) === null ? 1 : 2,
                            7 => 3,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnhandledMatchCondition'],
                'php_version' => '8.0',
            ],
            'conditionOfAMatchWithoutDefaultReadsWhatThoseBeforeLeave' => [
                'code' => '<?php
                    final class Box {
                        public int $value = 1;
                    }

                    function thrown(?Box $x, Box $y): int {
                        return match ($x) { null => throw new Exception(), $x->value > 1 ? $x : $y => 2 };
                    }

                    function returned(?int $x): int {
                        return match ($x) { null => 0, $x + 1 => 1, abs($x) => 2 };
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnhandledMatchCondition'],
                'php_version' => '8.0',
            ],
            'subjectBoundByReferenceIsOneOfTheArmValuesAfterAMatchWithoutDefault' => [
                'code' => '<?php
                    /** @param 1|2 $x */
                    function oneOrTwo(int $x): int {
                        return $x;
                    }

                    final class Box {
                        public int $value = 1;
                    }

                    function variable(int $x): int {
                        $y = &$x;
                        echo match ($x) { 1 => "a", 2 => "b" };
                        echo $y;
                        return oneOrTwo($x);
                    }

                    function reference(int $x): int {
                        $y = &$x;
                        echo match ($y) { 1 => "a", 2 => "b" };
                        return oneOrTwo($y);
                    }

                    function ternary(int $x): int {
                        $y = &$x;
                        echo $x === 1 ? "a" : ($x === 2 ? "b" : throw new Exception());
                        return oneOrTwo($y);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnhandledMatchCondition'],
                'php_version' => '8.0',
            ],
            'matchSubjectIsWrittenOnce' => [
                'code' => '<?php
                    /** @return 1|2|3|4 */
                    function number(): int {
                        return random_int(1, 4);
                    }

                    /** @param 3|4 $x */
                    function threeOrFour(int $x): int {
                        return $x;
                    }

                    final class Counter {
                        /** @var 1|2|3|4 */
                        public int $count = 1;
                    }

                    function assigned(): int {
                        return match ($x = number()) { 1, 2 => 0, default => threeOrFour($x) };
                    }

                    function assignedInTwoArms(): int {
                        return match ($x = number()) { 1 => 0, 2 => 0, default => threeOrFour($x) };
                    }

                    function assignedToAProperty(Counter $counter): int {
                        return match ($counter->count = number()) {
                            1 => 0,
                            2 => 0,
                            default => threeOrFour($counter->count),
                        };
                    }

                    final class Shared {
                        /** @var 1|2|3|4 */
                        public static int $count = 1;

                        public static function assigned(): int {
                            return match (self::$count = number()) {
                                1 => 0,
                                2 => 0,
                                default => threeOrFour(self::$count),
                            };
                        }
                    }

                    function assignedIfNull(?int $x): int {
                        return match ($x ??= number()) { 1 => 0, 2 => 0, default => $x };
                    }

                    /** @param array{int, int, int, int} $numbers */
                    function shifted(array $numbers): void {
                        echo match ($x = array_shift($numbers)) { 1 => 0, 2 => 0, default => $x };
                        echo $numbers[2];
                    }

                    $i = random_int(1, 2);
                    echo match ($i += 2) { 3 => "a", default => "b" };
                    $j = number();
                    echo match (++$j) { 2 => "a", 3 => "b", 4 => "c", default => "d" };',
                'assertions' => [
                    '$i===' => 'int<3, 4>',
                    '$j===' => '2|3|4|5',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchSubjectWritesAnOffsetOnce' => [
                'code' => '<?php
                    /** @return array{int|string, int|string} */
                    function values(): array {
                        return [random_int(0, 9), "x"];
                    }

                    /** @return list<list<int>> */
                    function lists(): array {
                        return random_int(0, 1) ? [[1]] : [];
                    }

                    $values = values();
                    $i = 0;
                    $a = match (gettype($values[$i++])) { "integer" => 1, default => 2 };
                    $j = 0;
                    $b = match ($values[$j++]) { 1 => 1, default => 2 };
                    $mode = 0;
                    $c = match (count(lists(), $mode++)) { 1 => 1, default => 3 };',
                'assertions' => [
                    '$i===' => '1',
                    '$j===' => '1',
                    '$mode===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchSubjectAssignedWhereTheValueReadMayDiffer' => [
                'code' => '<?php
                    /** @property-write int $written */
                    final class Magic {
                        public function __set(string $name, mixed $value): void {}
                    }

                    /** @return 1|2 */
                    function number(): int {
                        return random_int(1, 2);
                    }

                    /**
                     * @property-write int $value
                     * @property-read string $value
                     */
                    final class Different {
                        public function __get(string $name): string {
                            return $name;
                        }

                        public function __set(string $name, mixed $value): void {}
                    }

                    function different(Different $different): int {
                        return match ($different->value = number()) { 1 => 0, 2 => 1 };
                    }

                    function magic(Magic $magic): int {
                        return match ($magic->written = number()) { 1 => 0, 2 => 1 };
                    }

                    /** @param ArrayObject<string, int|string> $object */
                    function offset(ArrayObject $object): int {
                        return match ($object["a"] = number()) { 1 => 0, 2 => 1 };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchTruthy' => [
                'code' => '<?php
                    class A {
                       public ?string $a = null;
                       public ?string $b = null;
                    }

                    function f(A $obj): string {
                        return match (true) {
                            $obj->a !== null => $obj->a,
                            $obj->b !== null => $obj->b,
                            default => throw new \InvalidArgumentException("$obj->a or $obj->b must be set"),
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'defaultAboveCase' => [
                'code' => '<?php
                    function foo(string $a) : string {
                        return match ($a) {
                            "a" => "hello",
                            default => "yellow",
                            "b" => "goodbye",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'allMatchedNoRedundantCondition' => [
                'code' => '<?php
                    function foo() : string {
                        $a = rand(0, 1) ? "a" : "b";
                        return match ($a) {
                            "a" => "hello",
                            "b" => "goodbye",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getClassWithMethod' => [
                'code' => '<?php
                    interface Foo {}

                    class Bar implements Foo
                    {
                        public function hello(): string
                        {
                            return "a";
                        }
                    }

                    function foo(Foo $value): string {
                        return match (get_class($value)) {
                            Bar::class => $value->hello(),
                            default => "b",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchWithBuiltinsImportedUnderAnotherName' => [
                'code' => '<?php
                    namespace App;

                    use function count as size;
                    use function gettype as typeName;

                    function double(int|string $value): int {
                        return match (typeName($value)) {
                            "integer" => $value * 2,
                            "string" => \strlen($value),
                        };
                    }

                    /**
                     * @param list<int> $values
                     * @return non-empty-list<int>
                     */
                    function filled(array $values): array {
                        return match (size($values)) {
                            0 => [1],
                            default => $values,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOnTheTypeOfAVariableKeptInAnother' => [
                'code' => '<?php
                    final class A { public int $a = 1; }
                    final class B { public string $b = ""; }

                    function viaGettype(int|string|null $value): string {
                        $type = gettype($value);

                        return match ($type) {
                            "string" => $value,
                            "integer" => str_repeat("a", $value),
                            default => "",
                        };
                    }

                    function viaGetDebugType(int|string|null $value): string {
                        $type = get_debug_type($value);

                        return match ($type) {
                            "string" => $value,
                            "int" => str_repeat("a", $value),
                            default => "",
                        };
                    }

                    function viaGetClass(A|B $value): int|string {
                        $class = get_class($value);

                        return match ($class) {
                            A::class => $value->a,
                            B::class => $value->b,
                        };
                    }

                    function ofSeveralTypes(int|string|array $value): int|string {
                        $type = gettype($value);

                        return match ($type) {
                            "integer", "string" => $value,
                            default => count($value),
                        };
                    }

                    /** @return "string"|null */
                    function keepsTheName(int|string $value): ?string {
                        $type = gettype($value);

                        return match ($type) {
                            "string" => $type,
                            default => null,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'exhaustiveMatchOnTheTypeOfAVariableKeptInAnother' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    function a(A|B $v): int {
                        $class = get_class($v);
                        return match ($class) { A::class => 1, B::class => 2 };
                    }

                    function b(A|B $v): int {
                        $class = $v::class;
                        return match ($class) { A::class => 1, B::class => 2 };
                    }

                    function c(int|string $v): int {
                        $type = gettype($v);
                        return match ($type) { "integer" => 1, "string" => 2 };
                    }

                    function d(int|string|null $v): int {
                        $type = get_debug_type($v);
                        return match ($type) { "int" => 1, "string" => 2, "null" => 3 };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchWithAFunctionOfTheNamespaceNamedAsABuiltin' => [
                'code' => '<?php
                    namespace App;

                    function gettype(int|string $value): bool { return $value === 1; }

                    function f(int|string $value): int {
                        return match (gettype($value)) {
                            true => 1,
                            false => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'MatchWithCount' => [
                'code' => '<?php
                    /**
                     * @return non-empty-array
                     */
                    function test(array $array): array
                    {
                        return match (\count($array)) {
                            0 => throw new \InvalidArgumentException,
                            default => $array,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchWithRecursiveCountOfAProperty' => [
                'code' => '<?php
                    final class Lists {
                        /** @var array{list<int>} */
                        public array $lists = [[1]];
                    }

                    function f(Lists $lists): int {
                        return match (count($lists->lists, COUNT_RECURSIVE)) { 1 => 1, 2 => 2, default => 3 };
                    }

                    /** @return array{list<int>} */
                    function lists(): array {
                        return [[1]];
                    }

                    function g(): int {
                        return match (count(lists(), COUNT_RECURSIVE)) { 1 => 1, 2 => 2, default => 3 };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOfTheTypeOfAPropertyOrAnOffsetNarrowsIt' => [
                'code' => '<?php
                    final class C { public function c(): int { return 1; } }
                    final class D { public function d(): int { return 1; } }

                    final class Holder {
                        public function __construct(public int|string $value, public C|D $object) {}
                    }

                    function type(Holder $holder): string {
                        return match (gettype($holder->value)) { "integer" => "", "string" => $holder->value };
                    }

                    function debugType(Holder $holder): string {
                        return match (get_debug_type($holder->value)) { "int" => "", "string" => $holder->value };
                    }

                    function class_(Holder $holder): int {
                        return match (get_class($holder->object)) {
                            C::class => $holder->object->c(),
                            D::class => $holder->object->d(),
                        };
                    }

                    /** @param array{a: int|string} $array */
                    function offset(array $array): string {
                        return match (gettype($array["a"])) { "integer" => "", default => $array["a"] };
                    }

                    function assigned(Holder $holder): string {
                        return match (GetType($value = $holder->value)) { "integer" => "", default => $value };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOnANullsafeChainNarrowsItsReceivers' => [
                'code' => '<?php
                    final class Node {
                        public ?int $value = null;
                        public int $size = 1;
                        public ?Node $next = null;

                        public function next(): ?Node {
                            return rand(0, 1) ? $this : null;
                        }
                    }

                    function fetch(?Node $node): int {
                        return match ($node?->value) { null => 0, default => $node->size + $node->value };
                    }

                    function fetches(?Node $node): int {
                        return match ($node?->next?->value) { null => 0, default => $node->size + $node->next->size };
                    }

                    function call(?Node $node): int {
                        return match ($node?->next()?->value) { null => 0, 1 => $node->size, default => -$node->size };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchArmOfANonNullValueNarrowsTheReceiverOfANullsafeFetch' => [
                'code' => '<?php
                    final class Node {
                        public ?int $value = null;
                        public int $size = 1;
                    }

                    function f(?Node $node): int {
                        return match ($node?->value) { 1 => $node->size, 2, 3 => -$node->size, default => 0 };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOnTheTypeOfANullsafeFetchNarrowsItsReceiver' => [
                'code' => '<?php
                    final class Node {
                        public ?int $value = null;
                        public int $size = 1;
                    }

                    function f(?Node $node): int {
                        return match (gettype($node?->value)) { "integer" => $node->size, default => 0 };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'multipleIdenticalChecksInOneArm' => [
                'code' => '<?php
                    function foo(?string $t1, string $t2): string
                    {
                        return match ($t1 ?? $t2) {
                            "type1", "type2", "type3" => "1 or 2 or 3",
                            "type4", "type5", "type6" => "4 or 5 or 6",
                            default => "rest",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'multipleInstanceOfConditionsInOneArm' => [
                'code' => '<?php
                    interface Foo {}
                    class A implements Foo {}
                    class B implements Foo {}
                    class C {}

                    function baz(A|B $_): int {
                        return 1;
                    }

                    function bar(Foo $foo): int {
                        return match (true) {
                            $foo instanceof A, $foo instanceof B => baz($foo),
                            $foo instanceof C => 3,
                            default => 0,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'multipleTypeCheckConditionsInOneArm' => [
                'code' => '<?php
                    function baz(int|string $_): int {
                        return 1;
                    }

                    function bar(mixed $foo): int {
                        return match (true) {
                            is_string($foo), is_int($foo) => baz($foo),
                            default => 0,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOnConstClassFetch' => [
                'code' => '<?php
                    final class Obj1 {
                        public string $propFromObj1 = "str";
                    }
                    final class Obj2 {
                        public int $propFromObj2 = 42;
                    }

                    function process(Obj1|Obj2 $obj): int|string
                    {
                        return match ($obj::class) {
                            Obj1::class => $obj->propFromObj1,
                            Obj2::class => $obj->propFromObj2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullCoalesce' => [
                'code' => <<<'PHP'
                    <?php
                    function foo(): bool { return false; }
                    $match = match (foo()) {
                        false => null,
                        true => 1,
                    } ?? 2;
                    PHP,
                'assertions' => [
                    '$match' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueArmWithSeveralConditionsHasNoRedundantCast' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string|\Stringable $level): string {
                        return match (true) {
                            \is_string($level),
                            $level instanceof \Stringable => (string) $level,
                        };
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueArmWithSeveralConditionsUnionType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string|\Stringable|int $level */
                    $level = $_GET['a'];
                    $a = match (true) {
                        \is_string($level),
                        $level instanceof \Stringable => $level,
                        default => null,
                    };
                    $b = match (true) {
                        $level instanceof \Stringable, \is_int($level), \is_string($level) => $level,
                    };
                    $c = match (true) {
                        \is_string($level), \is_int($level) => $level,
                    };
                    PHP,
                'assertions' => [
                    '$a' => 'Stringable[impure]|null|string',
                    '$b' => 'Stringable[impure]|int|string',
                    '$c' => 'int|string',
                ],
                'ignored_issues' => ['PossiblyUnhandledMatchCondition'],
                'php_version' => '8.0',
            ],
            'matchTrueArmWithSeveralMethodCalls' => [
                'code' => '<?php
                    interface Environment {
                        public function isProduction(): bool;
                        public function isBackup(): bool;
                        public function isAcceptance(): bool;
                    }

                    function baseUrl(Environment $environment): string {
                        return match (true) {
                            $environment->isProduction(),
                            $environment->isBackup(),
                            $environment->isAcceptance() => "https://x.example",
                            default => "https://y.example",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchArmWithSeveralEnumCasesComparesTheSubjectAgain' => [
                'code' => <<<'PHP'
                    <?php
                    enum Mode { case Record; case Replay; case Missing; }

                    function f(Mode $mode): string {
                        return match ($mode) {
                            Mode::Record => 'record',
                            Mode::Replay, Mode::Missing => $mode === Mode::Missing ? 'missing' : 'replay',
                        };
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchArmWithSeveralStringsComparesTheSubjectAgain' => [
                'code' => <<<'PHP'
                    <?php
                    function level(string $name): int {
                        return match ($name) {
                            'low', 'medium', 'high' => $name === 'high' ? 2 : 1,
                            default => 0,
                        };
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchArmWithSeveralValuesOfAPropertyComparesItAgain' => [
                'code' => <<<'PHP'
                    <?php
                    final class Request {
                        public function __construct(public readonly string $method) {}
                    }

                    function f(Request $request): int {
                        return match ($request->method) {
                            'GET', 'HEAD' => $request->method === 'HEAD' ? 0 : 1,
                            default => 2,
                        };
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchArmWithSeveralClassesComparesTheObjectAgain' => [
                'code' => <<<'PHP'
                    <?php
                    interface Shape {}
                    final class Circle implements Shape {}
                    final class Square implements Shape {}

                    function viaGetClass(Shape $shape): int {
                        return match (get_class($shape)) {
                            Circle::class, Square::class => $shape instanceof Circle ? 0 : 4,
                            default => -1,
                        };
                    }

                    function viaClassConstant(Shape $shape): int {
                        return match ($shape::class) {
                            Circle::class, Square::class => $shape instanceof Circle ? 0 : 4,
                            default => -1,
                        };
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchArmWithSeveralValuesNarrowsTheSubjectToAllOfThem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $name */
                    $name = $_GET['name'];
                    $a = match ($name) {
                        'a', 'b', 'c', 'd', 'e', 'f' => [$name],
                        default => null,
                    };
                    PHP,
                'assertions' => [
                    '$a===' => "list{'a'|'b'|'c'|'d'|'e'|'f'}|null",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallableInMatchSubject' => [
                'code' => <<<'PHP'
                    <?php
                    echo match (count(...)) { default => 0 };
                    echo match (gettype(...)) { default => 0 };
                    echo match (get_class(...)) { default => 0 };
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchOverNullAndBooleansIsExhaustive' => [
                'code' => '<?php
                    function f(bool $a, ?bool $b, ?string $c, float|bool $d): void {
                        echo match ($a) { true => 1, false => 2 };
                        echo match ($a) { true, false => 1 };
                        echo match ($b) { true => 1, false => 2, null => 3 };
                        echo match ($c) { "a" => 1, "b" => 2 };
                        echo match ($d) { true => 1, false => 2 };
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnhandledMatchCondition'],
                'php_version' => '8.0',
            ],
            'matchLeavingOnlyNullOrBooleansIsNotPossiblyUnhandled' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function rarelyNull(): ?bool {
                        return random_int(0, 1) ? true : null;
                    }

                    /**
                     * @return 1|false
                     * @psalm-ignore-falsable-return
                     */
                    function rarelyFalse(): int|false {
                        return random_int(0, 1) ? 1 : false;
                    }

                    function f(bool $a, ?string $c): void {
                        echo match (rarelyNull()) { true => 1, false => 2 };
                        echo match (rarelyFalse()) { 1 => 1 };
                        echo match ($a) { $c === "a" => 1, $c !== "a" => 2 };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOfATestWithTrueAndFalseArmsNarrowsInEachArm' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $list */
                    function getHead(array $list): int {
                        return $list[0];
                    }

                    /** @param list<int> $list */
                    function viaEmpty(array $list): ?int {
                        return match (empty($list)) {
                            true => null,
                            false => getHead($list),
                        };
                    }

                    function viaComparison(?string $s): int {
                        return match ($s === null) {
                            false => strlen($s),
                            true => 0,
                        };
                    }

                    function viaInstanceofWithDefault(object $o): int {
                        return match ($o instanceof Countable) {
                            true => count($o),
                            default => 0,
                        };
                    }

                    function viaFunctionCall(int|string $u): int {
                        return match (is_int($u)) {
                            true => $u,
                            false => strlen($u),
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOfATestIsAnalysedOnceAndNarrowsThroughAnyCallAndDefaultArm' => [
                'code' => '<?php
                    final class Check {
                        /** @psalm-assert-if-true string $s */
                        public static function isString(mixed $s): bool {
                            return is_string($s);
                        }
                    }

                    function viaStaticCall(mixed $s): int {
                        return match (Check::isString($s)) {
                            true => strlen($s),
                            false => 0,
                        };
                    }

                    function viaComparisonWithDefault(?string $s): int {
                        return match ($s === null) {
                            false => strlen($s),
                            default => 0,
                        };
                    }

                    /** @template T of string */
                    final class App {
                        /**
                         * @psalm-if-this-is App<"idle">
                         * @psalm-this-out App<"started">
                         */
                        public function start(): bool {
                            return true;
                        }
                    }

                    /** @var App<"idle"> */
                    $app = new App();
                    $x = match (!$app->start()) { true => 1, default => 0 };',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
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
            'matchOfANonBooleanTestKeepsTheExhaustivenessCheck' => [
                'code' => '<?php
                    function f(?bool $v): int {
                        return match ($v ?? 1) { false => 0 };
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOfABoolWithoutAFalseArmIsNotExhaustive' => [
                'code' => '<?php
                    function f(bool $b): int {
                        return match ($b) {
                            true => 1,
                        };
                    }',
                'error_message' => 'UnhandledMatchCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:39 - This match expression is not exhaustive - consider values false',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOnTheClassOfAnObjectOfANonFinalClassMayNotBeExhaustive' => [
                'code' => '<?php
                    class A {}
                    final class B {}

                    function f(A|B $v): int {
                        $class = $v::class;
                        return match ($class) { A::class => 1, B::class => 2 };
                    }',
                'error_message' => 'PossiblyUnhandledMatchCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:39',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOfAnIntWithoutADefaultArmMayNotBeExhaustive' => [
                'code' => '<?php
                    function describe(int $code): string {
                        return match ($code) {
                            200 => "OK",
                            404 => "Not Found",
                        };
                    }',
                'error_message' => 'PossiblyUnhandledMatchCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:39 - This match expression may not be exhaustive - consider values int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverSomeClassesOfTheSubjectMayNotBeExhaustive' => [
                'code' => '<?php
                    function kind(Exception $e): string {
                        return match (true) {
                            $e instanceof InvalidArgumentException => "argument",
                        };
                    }',
                'error_message' => 'PossiblyUnhandledMatchCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:39 - This match expression may not be exhaustive - all its conditions may be false',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverSomeIntsMayNotBeExhaustive' => [
                'code' => '<?php
                    function sign(?int $i): string {
                        return match (true) {
                            $i === null => "none",
                            $i > 0 => "positive",
                        };
                    }',
                'error_message' => 'PossiblyUnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchTrueOverATruthyValueThatIsNotTrueMayNotBeExhaustive' => [
                'code' => '<?php
                    /** @param int|true $x */
                    function f($x): string {
                        return match (true) {
                            $x => "a",
                            !$x => "b",
                        };
                    }',
                'error_message' => 'PossiblyUnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOfATemplateLeavingAValueOfItsBoundIsNotExhaustive' => [
                'code' => '<?php
                    /**
                     * @template T of "a"|"b"
                     * @param T $v
                     */
                    function f(string $v): int {
                        return match ($v) {
                            "a" => 1,
                        };
                    }',
                'error_message' => 'UnhandledMatchCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:39 - This match expression is not exhaustive - consider values \'b',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOfAStaticPropertyOfSelfLeavingAValueIsNotExhaustive' => [
                'code' => '<?php
                    final class Api {
                        /** @var "none"|"analyze"|"report" */
                        public static string $mode = "none";

                        public static function run(): int {
                            return match (self::$mode) {
                                "none" => 0,
                                "analyze" => 1,
                            };
                        }
                    }',
                'error_message' => 'UnhandledMatchCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:43 - This match expression is not exhaustive - consider values \'report',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchFalseArmDoesNotNarrowTheOtherCases' => [
                'code' => '<?php
                    function f(int|string $x): int {
                        return match (false) {
                            is_string($x) => $x,
                            default => $x,
                        };
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseComparedToACallOutsideAConditionReportsTheCall' => [
                'code' => '<?php
                    function f(int $x): void {
                        $ok = false === is_int($x);
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseComparedToAnImpossibleCallOutsideAConditionReportsTheCall' => [
                'code' => '<?php
                    function g(string $x): void {
                        $ok = false === is_int($x);
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchFalseImpossibleArmIsReported' => [
                'code' => '<?php
                    function f(int $x): int {
                        return match (false) {
                            is_int($x) => $x,
                            default => 0,
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOverAnEnumWithMoreCasesThanTheMaximumShapedArraySizeMissingOne' => [
                'code' => '<?php
                    enum Id: string {
                        ' . implode("\n", array_map(static fn(int $i): string => "case ID_$i = \"$i\";", range(1, 105))) . '
                    }

                    function label(Id $id): string {
                        return match ($id) {
                            ' . implode("\n", array_map(static fn(int $i): string => "Id::ID_$i => \"label $i\",", range(1, 104))) . '
                        };
                    }',
                'error_message' => 'values enum(Id::ID_105',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nestedTernaryAssignsVarInOnlySomeBranches' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);
                    $d = (bool) rand(0, 1);

                    $c ? $o = 1 : ($d ? $o = 2 : 3);

                    echo $o;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'matchAssignsVarInOnlySomeArms' => [
                'code' => '<?php
                    $case = rand(0, 2);

                    match ($case) {
                        0 => $o = 1,
                        1 => 2,
                        default => $o = 3,
                    };

                    echo $o;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getClassArgWrongClass' => [
                'code' => '<?php
                    class A {}

                    class B {}

                    $a = rand(0, 10) ? new A() : new B();

                    $a = match (get_class($a)) {
                        A::class => $a->barBar(),
                    };',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getClassMissingClass' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    $a = rand(0, 10) ? new A() : new B();

                    $a = match (get_class($a)) {
                        C::class => 5,
                    };',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'allMatchedDefaultImpossible' => [
                'code' => '<?php
                    function foo() : string {
                        $a = rand(0, 1) ? "a" : "b";
                        return match ($a) {
                            "a" => "hello",
                            "b" => "goodbye",
                            default => "impossible",
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'allMatchedAnotherImpossible' => [
                'code' => '<?php
                    function foo() : string {
                        $a = rand(0, 1) ? "a" : "b";
                        return match ($a) {
                            "a" => "hello",
                            "b" => "goodbye",
                            "c" => "impossible",
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'notAllEnumsMet' => [
                'code' => '<?php
                    /**
                     * @param "foo"|"bar" $foo
                     */
                    function foo(string $foo): string {
                        return match ($foo) {
                            "foo" => "foo",
                        };
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'notAllLiteralsMetAfterManyArms' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b"|"c"|"d"|"e"|"f" $s
                     */
                    function foo(string $s): int {
                        return match ($s) {
                            "a" => 1,
                            "b" => 2,
                            "c" => 3,
                            "d" => 4,
                            "f" => 6,
                        };
                    }',
                'error_message' => 'UnhandledMatchCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:39 - This match expression is not exhaustive - consider values \'e',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'notAllConstEnumsMet' => [
                'code' => '<?php
                    class Airport {
                        const JFK = "jfk";
                        const LHR = "lhr";
                        const LGA = "lga";

                        /**
                         * @param self::* $airport
                         */
                        public static function getName(string $airport): string {
                            return match ($airport) {
                                self::JFK => "John F Kennedy Airport",
                                self::LHR => "London Heathrow",
                            };
                        }
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchAfterACallOfSeveralEnumCasesDoesNotExcludeTheSharedCase' => [
                'code' => '<?php
                    enum Status { case Draft; case Paid; }

                    /** @return Status::Draft|null */
                    function lastStatus(): ?Status {
                        return random_int(0, 1) ? Status::Draft : null;
                    }

                    function f(Status $status): int {
                        if ($status === lastStatus()) {
                            return 0;
                        }

                        return match ($status) {
                            Status::Paid => 1,
                        };
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumMatchForgetsNull' => [
                'code' => '<?php
                    enum Suit { case Hearts; case Spades; }

                    function f(?Suit $suit): int {
                        return match ($suit) { Suit::Hearts => 1, Suit::Spades => 2 };
                    }',
                'error_message' => 'This match expression is not exhaustive - consider values null',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'boolMatchForgetsFalse' => [
                'code' => '<?php
                    function f(bool $a): int {
                        return match ($a) { true => 1 };
                    }',
                'error_message' => 'This match expression is not exhaustive - consider values false',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullableBoolMatchForgetsNull' => [
                'code' => '<?php
                    function f(?bool $a): int {
                        return match ($a) { true => 1, false => 2 };
                    }',
                'error_message' => 'This match expression is not exhaustive - consider values null',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'testMatchForgetsFalse' => [
                'code' => '<?php
                    function f(array $a): int {
                        return match (empty($a)) { true => 1 };
                    }',
                'error_message' => 'This match expression is not exhaustive - consider values false',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeOfAPropertyMatchForgetsAValue' => [
                'code' => '<?php
                    final class Holder {
                        /** @var "a"|"b"|int */
                        public int|string $value = 1;
                    }

                    function f(Holder $holder): int {
                        return match (gettype($holder->value)) { "integer" => 1 };
                    }',
                'error_message' => 'This match expression is not exhaustive',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOnTheTypeOfAVariableReassignedSince' => [
                'code' => '<?php
                    function f(int|string $value, int|string $other): string {
                        $type = gettype($value);
                        $value = $other;

                        return match ($type) {
                            "string" => $value,
                            default => "",
                        };
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOnATypeReassignedSince' => [
                'code' => '<?php
                    function f(int|string $value, int|string $other): string {
                        $type = gettype($value);
                        $type = gettype($other);

                        return match ($type) {
                            "string" => $value,
                            default => "",
                        };
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyMatchForgetsAValue' => [
                'code' => '<?php
                    final class Holder {
                        /** @var 1|2|3 */
                        public static int $value = 1;

                        public static function f(): int {
                            return match (self::$value) { 1 => 0, 2 => 0 };
                        }
                    }',
                'error_message' => 'This match expression is not exhaustive - consider values 3',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeOfAStaticPropertyMatchForgetsAValue' => [
                'code' => '<?php
                    final class Holder {
                        /** @var "a"|"b"|int */
                        public static int|string $value = 1;

                        public static function f(): int {
                            return match (gettype(self::$value)) { "integer" => 1 };
                        }
                    }',
                'error_message' => 'This match expression is not exhaustive',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchArmAfterANonNullValueKeepsTheReceiverOfANullsafeFetchNullable' => [
                'code' => '<?php
                    final class Node {
                        public ?int $value = null;
                        public int $size = 1;
                    }

                    function f(?Node $node): int {
                        return match ($node?->value) {
                            1 => $node->size,
                            default => $node->size,
                        };
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:40',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOnANullsafeCallThatEmptiesTheReceiverDoesNotNarrowIt' => [
                'code' => '<?php
                    final class Node {
                        public int $size = 1;

                        public function drop(?Node &$other): int {
                            $other = null;
                            return 1;
                        }
                    }

                    function dropsAnother(?Node $node, ?Node $other): int {
                        return match ($node?->drop($other)) { null => 0, default => $node->size };
                    }

                    function drops(?Node $node): int {
                        return match ($node?->drop($node)) { null => 0, default => $node->size };
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:84',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignedSubjectForgetsAValue' => [
                'code' => '<?php
                    /** @return 1|2|3 */
                    function number(): int {
                        return random_int(1, 3);
                    }

                    echo match ($x = number()) { 1 => "a", 2 => "b" };
                    echo $x;',
                'error_message' => 'This match expression is not exhaustive - consider values 3',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'paradoxWithDuplicateValue' => [
                'code' => '<?php
                    function foo(int $i) : void {
                        echo match ($i) {
                            1 => 0,
                            1 => 1,
                        };
                    };',
                'error_message' => 'ParadoxicalCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'paradoxWithARepeatedConditionOfAMatchTrueArm' => [
                'code' => '<?php
                    function foo(string $s): int {
                        return match (true) {
                            $s === "a", $s === "a" => 1,
                            default => 2,
                        };
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:41',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'paradoxWithDuplicateValueAfterManyArms' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        echo match ($s) {
                            "a" => 0,
                            "b" => 1,
                            "c" => 2,
                            "d" => 3,
                            "b" => 4,
                            default => 5,
                        };
                    };',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchArmConditionIssueIsLocatedAtTheCondition' => [
                'code' => '<?php
                    function f(int $i): int {
                        return match ($i) {
                            1 => 1,
                            2, "b" => 2,
                            default => 3,
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchArmWithManyValuesListsOneOfAnEarlierArm' => [
                'code' => '<?php
                    function f(string $name): int {
                        return match ($name) {
                            "a" => 1,
                            "b", "c", "d", "e", "f", "g", "h", "i", "j",
                            "a" => 2,
                            default => 0,
                        };
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchArmWithSeveralValuesComparesTheSubjectWithAnother' => [
                'code' => '<?php
                    function f(string $name): int {
                        return match ($name) {
                            "low", "medium" => $name === "high" ? 2 : 1,
                            default => 0,
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:48',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchArmWithSeveralEnumCasesMissingOne' => [
                'code' => '<?php
                    enum Mode { case Record; case Replay; case Missing; }

                    function f(Mode $mode): int {
                        return match ($mode) {
                            Mode::Record, Mode::Replay => 1,
                        };
                    }',
                'error_message' => 'This match expression is not exhaustive - consider values enum(Mode::Missing',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'noCrashWithEmptyMatch' => [
                'code' => '<?php
                    function foo(int $i) {
                        match ($i) {

                        };
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'exitIsLikeThrow' => [
                'code' => '<?php
                    /**
                     * @param 1|2|3 $i
                     */
                    function foo(int $i): void {
                        $a = match ($i) {
                            1 => exit(),
                            2, 3 => $i,
                        };
                        $a === "aaa";
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchTrueImpossible' => [
                'code' => '<?php
                    $foo = new \stdClass();
                    $a = match (true) {
                        $foo instanceof \stdClass => 1,
                        $foo instanceof \Exception => 1,
                    };',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'multipleInstanceOfConditionsNotMetInOneArm' => [
                'code' => '<?php
                    interface Foo {}
                    class A implements Foo {}
                    class B implements Foo {}
                    class C {}

                    function baz(C $_): int {
                        return 1;
                    }

                    function bar(Foo $foo): int {
                        return match (true) {
                            $foo instanceof A, $foo instanceof B => baz($foo),
                            $foo instanceof C => 3,
                            default => 0,
                        };
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOfATestWithTrueAndFalseArmsNarrowsTheTrueArmToo' => [
                'code' => '<?php
                    function f(?string $s): int {
                        return match ($s === null) {
                            true => strlen($s),
                            false => 0,
                        };
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:44',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    public function testMatchTrueArmConditionIssueIsReportedOnceAtTheCondition(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(int $i): int {
                    return match (true) {
                        $i > 0,
                        is_string($i) => 1,
                        default => 2,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [[5, 25, 'TypeDoesNotContainType']],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testOnlyValueOfTheSubjectRepeatedInAMatchArmIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                enum One { case Only; }

                function f(One $one): int {
                    return match ($one) {
                        One::Only,
                        One::Only => 1,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [[7, 'ParadoxicalCondition']],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testValueRepeatedInAMatchArmIsReportedAtTheRepetition(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                enum Suit { case Hearts; case Spades; case Clubs; }

                function f(string $s, int $i, object $o, Suit $suit): void {
                    echo match ($s) { "a", "b", "a" => 1, default => 2 };
                    echo match ($i) { 1, 2, 1 => 1, default => 2 };
                    echo match ($o::class) { ArrayObject::class, ArrayObject::class => 1, default => 2 };
                    echo match (trim($s)) { "a", "a" => 1, default => 2 };
                    echo match ($suit) { Suit::Hearts, Suit::Hearts => 1, default => 2 };
                    echo match ($s) { "1", "2" => 1, "3" => 3, default => 2 };
                    echo match ($i) { rand(0, 5), rand(0, 5) => 1, default => 2 };
                }

                /** @param "a"|"b"|"c" $s */
                function g(string $s): void {
                    echo match ($s) { "a", "a" => 1, default => 2 };
                }

                function h(mixed $m, ?string $n, bool $b): void {
                    echo match ($m) { null, null => 1, default => 2 };
                    echo match ($m) { false, true, false => 1, default => 2 };
                    echo match ($m) { Suit::Hearts, Suit::Spades, Suit::Hearts => 1, default => 2 };
                    echo match ($n) { null, "a", null => 1, default => 2 };
                    echo match ($b) { true, true => 1, default => 2 };
                }

                /**
                 * @param int<0, 5> $i
                 * @param "a" $a
                 */
                function i(int $i, string $s, bool $b, string $a): void {
                    echo match ($i) { 0, 1, 0 => 1, default => 2 };
                    $x = $b ? "a" : "b";
                    echo match ($s) { "a", $x => 1, default => 2 };
                    echo match ($s) { "a", $a => 1, default => 2 };
                    echo match (true) { $s === "a", $s === "b" => 1, default => 2 };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                '5:49 ParadoxicalCondition',
                '6:45 ParadoxicalCondition',
                '7:66 ParadoxicalCondition',
                '8:50 ParadoxicalCondition',
                '9:56 TypeDoesNotContainType',
                '16:44 DocblockTypeContradiction',
                '20:45 ParadoxicalCondition',
                '21:52 ParadoxicalCondition',
                '22:67 ParadoxicalCondition',
                '23:50 TypeDoesNotContainNull',
                '24:45 TypeDoesNotContainType',
                '32:45 DocblockTypeContradiction',
            ],
            array_values(array_unique(array_map(
                static fn(IssueData $issue): string => "$issue->line_from:$issue->column_from $issue->type",
                IssueBuffer::getIssuesDataForFile($file_path),
            ))),
        );
    }

    public function testMatchArmWithMoreValuesThanTheMaximumShapedArraySizeMissingOne(): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->max_shaped_array_size = 10;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                enum Id: int {
                    ' . implode("\n", array_map(static fn(int $i): string => "case ID_$i = $i;", range(1, 20))) . '
                }

                function label(Id $id): bool {
                    return match ($id) {
                        ' . implode(",\n", array_map(static fn(int $i): string => "Id::ID_$i", range(1, 19))) . '
                            => $id === Id::ID_1,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['This match expression is not exhaustive - consider values enum(Id::ID_20)'],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testConditionOfAMatchWithMoreArmsThanTheMaximumShapedArraySizeIsNotNarrowedByThoseBefore(): void
    {
        // narrowing the subject of each condition by every condition before it takes cubic time in the number of arms
        $hook = new class implements AfterExpressionAnalysisInterface {
            /** @var list<string> */
            public static array $subject_types = [];

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof Identical && $expr->left instanceof Variable && $expr->left->name === 'id') {
                    $type = $event->getStatementsSource()->getNodeTypeProvider()->getType($expr->left);
                    self::$subject_types[] = $type ? $type->getId() : 'unknown';
                }

                return null;
            }
        };

        $hook::$subject_types = [];

        $this->testConfig->throw_exception = false;
        $this->testConfig->max_shaped_array_size = 2;
        $this->testConfig->eventDispatcher->after_expression_checks[] = $hook::class;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                enum Id: int {
                    case ID_1 = 1;
                    case ID_2 = 2;
                    case ID_3 = 3;
                    case ID_4 = 4;
                    case ID_5 = 5;
                }

                function label(Id $id): int {
                    return match ($id) {
                        Id::ID_1 => 1,
                        Id::ID_2 => 2,
                        Id::ID_3 => 3,
                        Id::ID_4 => 4,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['UnhandledMatchCondition'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
        // the conditions of all arms are analysed last, with the type the subject has before the arms
        self::assertSame(
            array_fill(0, 4, 'Id'),
            array_slice($hook::$subject_types, -4),
        );
    }
}
