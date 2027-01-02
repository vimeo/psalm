<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;

use const DIRECTORY_SEPARATOR;

final class ReferenceTest extends TestCase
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
            'referenceToAPossiblyMissingOffsetCreatesItInTheShape' => [
                'code' => '<?php
                    /** @return array{x?: int} */
                    function getArr(): array {
                        return [];
                    }

                    $arr = getArr();
                    $b = &$arr["x"];',
                'assertions' => [
                    '$arr===' => 'array{x: int|null}',
                ],
            ],
            'referenceToAPossiblyMissingIntOffsetCreatesItInTheShape' => [
                'code' => '<?php
                    /** @return array{0?: int} */
                    function getArr(): array {
                        return [];
                    }

                    $arr = getArr();
                    $b = &$arr[0];',
                'assertions' => [
                    '$arr===' => 'array{0: int|null}',
                ],
            ],
            'referenceToAnOffsetOfAnEmptyArrayCreatesItInTheShape' => [
                'code' => '<?php
                    $arr = [];
                    $b = &$arr["x"];',
                'assertions' => [
                    '$arr===' => 'array{x: null}',
                ],
            ],
            'referenceToAnOffsetOfANullableArrayCreatesItInTheShape' => [
                'code' => '<?php
                    /** @return array{x?: int}|null */
                    function getArr(): ?array {
                        return null;
                    }

                    /** @return list{int}|null */
                    function getList(): ?array {
                        return null;
                    }

                    $arr = getArr();
                    $b = &$arr["x"];

                    $list = getList();
                    $c = &$list[0];',
                'assertions' => [
                    '$arr===' => 'array{x: int|null}',
                    '$list===' => 'list{int|null}',
                ],
            ],
            'referenceToAnOffsetThreeLevelsDeepOfAnEmptyArrayCreatesTheArraysAboveIt' => [
                'code' => '<?php
                    $index = [];
                    $entry = &$index["a"]["b"]["c"];
                    $entry = "x";
                    unset($entry);',
                'assertions' => [
                    '$index===' => 'array{a: array{b: array{c: \'x\'}}}',
                ],
            ],
            'referenceToAnOffsetUnderANullItemTurnsItIntoAnArray' => [
                'code' => '<?php
                    /** @param array{a: array{b: array{z: int}}|null} $index */
                    function f(array $index): void {
                        $entry = &$index["a"]["b"]["c"];
                        /** @psalm-check-type-exact $index = array{a: array{b: array{c: null, z?: int}}} */
                    }',
            ],
            'referenceToAnOffsetUnderANullItemOfAMagicPropertyLeavesTheItem' => [
                'code' => '<?php
                    /** @property array{a: array{b: array{z: int}}|null} $magic */
                    final class Magic {
                        public function __get(string $n): mixed {
                            return null;
                        }

                        public function __set(string $n, mixed $v): void {}
                    }

                    function f(Magic $m): void {
                        $e = &$m->magic["a"]["b"]["c"];
                        /** @psalm-check-type-exact $t = array{b: array{z: int}}|null */
                        $t = $m->magic["a"];
                        echo $t === null ? "n" : "a";
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedPropertyReferenceUsage'],
                'php_version' => '8.0',
            ],
            'referenceToAnOffsetUnderANullItemOfAReadonlyPropertyLeavesTheItem' => [
                'code' => '<?php
                    final class Config {
                        /** @param array{a: array{b: array{z: int}}|null} $p */
                        public function __construct(public readonly array $p) {}
                    }

                    function f(Config $c): void {
                        $e = &$c->p["a"]["b"]["c"];
                        /** @psalm-check-type-exact $t = array{b: array{z: int}}|null */
                        $t = $c->p["a"];
                        echo $t === null ? "n" : "a";
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedPropertyReferenceUsage'],
                'php_version' => '8.1',
            ],
            'referenceToAnOffsetMissingInOneShapeOfAUnionCreatesItInTheShape' => [
                'code' => '<?php
                    /** @return array{x?: int}|array{y: string} */
                    function getArr(): array {
                        return [];
                    }

                    $arr = getArr();
                    $b = &$arr["x"];',
                'assertions' => [
                    '$arr===' => 'array{x: int|null, y?: string}',
                ],
            ],
            'referenceToAnOffsetAnUnsealedShapeDoesNotNameKeepsTheShape' => [
                'code' => '<?php
                    /** @return array{x: int, ...<string, int>} */
                    function getArr(): array {
                        return ["x" => 1];
                    }

                    $arr = getArr();
                    $b = &$arr["y"];',
                'assertions' => [
                    '$arr===' => 'array{x: int, ...<string, int>}',
                ],
            ],
            'referenceToAnOptionalKeyAnUnsealedShapeNamesCreatesItInTheShape' => [
                'code' => '<?php
                    /** @return array{x?: int, ...<string, int>} */
                    function getArr(): array {
                        return [];
                    }

                    $arr = getArr();
                    $b = &$arr["x"];',
                'assertions' => [
                    '$arr===' => 'array{x: int|null, ...<string, int>}',
                ],
            ],
            'referenceToAnOptionalIntKeyOfAnUnsealedShapeCreatesItInTheShape' => [
                'code' => '<?php
                    /** @return array{0?: int, ...<int, int>} */
                    function getArr(): array {
                        return [];
                    }

                    $arr = getArr();
                    $b = &$arr[0];',
                'assertions' => [
                    '$arr===' => 'array{0: int|null, ...<int, int>}',
                ],
            ],
            'referenceToTheFirstItemOfAListKeepsItsType' => [
                'code' => '<?php
                    /** @return list{0?: int, ...<int>} */
                    function getList(): array {
                        return [];
                    }

                    $arr = getList();
                    $b = &$arr[0];',
                'assertions' => [
                    '$arr===' => 'list<int>',
                ],
            ],
            'referenceToAnOffsetWithASideEffectEvaluatesItOnce' => [
                'code' => '<?php
                    $i = 0;
                    $arr = ["a" => 1];
                    $r = &$arr[$i++];',
                'assertions' => [
                    '$i===' => '1',
                    '$arr===' => 'array{a: 1}',
                ],
            ],
            'referenceToANestedOffsetWithASideEffectEvaluatesItOnce' => [
                'code' => '<?php
                    $i = 0;
                    $arr = ["a" => ["b" => 1]];
                    $r = &$arr["a"][$i++];',
                'assertions' => [
                    '$i===' => '1',
                    '$arr===' => 'array{a: array{b: 1}}',
                ],
            ],
            'referenceToAMissingOffsetNamedByAVariableCreatesItInTheShape' => [
                'code' => '<?php
                    $key = "x";
                    $arr = ["a" => 1];
                    $r = &$arr[$key];',
                'assertions' => [
                    '$arr===' => 'array{a: 1, x: null}',
                ],
            ],
            'referenceToADefinedOffsetKeepsTheShape' => [
                'code' => '<?php
                    /** @return array{x: int} */
                    function getArr(): array {
                        return ["x" => 1];
                    }

                    $arr = getArr();
                    $b = &$arr["x"];',
                'assertions' => [
                    '$arr===' => 'array{x: int}',
                ],
            ],
            'referenceToAnOffsetOfAGenericArrayKeepsItsType' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getArr(): array {
                        return [];
                    }

                    $arr = getArr();
                    $b = &$arr["x"];',
                'assertions' => [
                    '$arr===' => 'array<string, int>',
                ],
            ],
            'itemOfAMissingVariableGivenByReferenceCreatesTheArray' => [
                'code' => '<?php
                    function set(?string &$e): void {
                        $e = "x";
                    }

                    function passed(): array {
                        set($errors["a"]["b"]);

                        return $errors;
                    }

                    function matched(string $s): array {
                        preg_match("/a/", $s, $m["first"]);

                        return $m;
                    }

                    function bound(): array {
                        $r = &$z["k"];
                        $r = 5;

                        return $z;
                    }

                    function types(): void {
                        set($item["k"]);
                        /** @psalm-check-type-exact $item = array{k: null|string} */;
                        set($appended[]);
                        /** @psalm-check-type-exact $appended = list{null|string} */;
                        $r = &$referenced["k"];
                        /** @psalm-check-type-exact $referenced = array{k: null} */;
                    }',
            ],
            'itemOfAPartlyDefinedVariableGivenByReferenceCreatesTheArray' => [
                'code' => '<?php
                    function set(?string &$e): void {
                        $e = "x";
                    }

                    function branch(bool $c): array {
                        if ($c) {
                            $m = ["z" => 1];
                        }
                        set($m["x"]);
                        /** @psalm-check-type-exact $m = array{x: null|string, z?: 1} */;

                        return $m;
                    }

                    function bound(bool $c): array {
                        if ($c) {
                            $m = [];
                        }
                        $r = &$m["x"];
                        $r = 1;

                        return $m;
                    }

                    /** @param list<int> $list */
                    function loop(array $list): void {
                        foreach ($list as $_) {
                            set($errors["a"]["b"]);
                        }
                    }

                    function caught(): array {
                        try {
                            $m = [random_int(0, 1)];
                        } catch (Exception $_) {
                        }
                        set($m["x"]);

                        return $m;
                    }',
            ],
            'itemUnderAVariableKeyOfAPartlyDefinedVariableBoundByReferenceCreatesTheArray' => [
                'code' => '<?php
                    function branch(string $k, bool $c): array {
                        if ($c) {
                            $m = ["z" => 1];
                        }
                        $r = &$m[$k]["x"];
                        /** @psalm-check-type-exact $m = array{z?: 1} */;
                        $r = 1;

                        return $m;
                    }

                    function maybeNull(string $k, bool $c, stdClass $o): void {
                        if ($c) {
                            $m = null;
                        }
                        $o->item = &$m[$k];
                        /** @psalm-check-type-exact $m = non-empty-array<array-key, mixed> */;
                    }

                    function maybeMixed(string $k, bool $c, mixed $value): void {
                        if ($c) {
                            $m = $value;
                        }
                        $r = &$m[$k];
                        /** @psalm-check-type-exact $m = mixed */;
                        $r = 1;
                    }

                    function caught(int $k): array {
                        try {
                            $m = [random_int(0, 1)];
                        } catch (Exception $_) {
                        }
                        $r = &$m[$k];
                        $r = 1;

                        return $m;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidArrayAccess', 'InvalidArrayOffset', 'MixedArrayAccess', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'arrayCreatedByAnItemPassedByReferenceInAnIfIsReadInACoalesce' => [
                'code' => '<?php
                    function f(string $s): string {
                        if (rand(0, 1)) {
                            preg_match("/(.*)/", $s, $out["m"]);
                        }
                        return $out["m"][1] ?? "";
                    }',
            ],
            'arrayHoldingAReferenceToAVariableMayWriteItWhenPassedToACall' => [
                'code' => '<?php
                    /** @param array<string, mixed> $context */
                    function sink(array $context): void {}

                    $context = [];
                    $errors = [];
                    $context["errors"] = &$errors;
                    sink($context);
                    $after = $errors;',
                'assertions' => [
                    '$after===' => 'array<array-key, mixed>',
                ],
            ],
            'arrayPossiblyHoldingAReferenceToAVariableMayWriteItWhenPassedToACall' => [
                'code' => '<?php
                    /** @param array<string, mixed> $context */
                    function sink(array $context): void {}

                    $context = [];
                    $errors = [];
                    if (rand(0, 1)) {
                        $context["errors"] = &$errors;
                    }
                    sink($context);
                    $after = $errors;',
                'assertions' => [
                    '$after===' => 'array<array-key, mixed>',
                ],
            ],
            'variableBoundIntoAnArrayKeepsItsTypeWhenAnotherArrayIsPassedToACall' => [
                'code' => '<?php
                    /** @param array<string, mixed> $context */
                    function sink(array $context): void {}

                    $context = [];
                    $errors = [];
                    $other = [];
                    $context["errors"] = &$errors;
                    sink($other);
                    $after = $errors;',
                'assertions' => [
                    '$after===' => 'array<never, never>',
                ],
            ],
            'variableBoundIntoAnArrayKeepsItsTypeWhenTheArrayIsPassedToABuiltin' => [
                'code' => '<?php
                    $context = [];
                    $errors = [];
                    $context["errors"] = &$errors;
                    $count = count($context);
                    $after = $errors;',
                'assertions' => [
                    '$after===' => 'array<never, never>',
                ],
            ],
            'variableBoundToAnItemOfAnArrayMayBeWrittenWhenTheArrayIsPassedToACall' => [
                'code' => '<?php
                    /** @param array<string, mixed> $context */
                    function sink(array $context): void {}

                    $context = ["errors" => []];
                    $errors = &$context["errors"];
                    sink($context);
                    $after = $errors;',
                'assertions' => [
                    '$after===' => 'array<array-key, mixed>',
                ],
            ],
            'variableBoundToANestedItemOfAnArrayMayBeWrittenWhenTheArrayIsPassedToACall' => [
                'code' => '<?php
                    /** @param array<string, mixed> $context */
                    function sink(array $context): void {}

                    $context = [];
                    $errors = [];
                    $context["a"]["b"] = &$errors;
                    sink($context);
                    $after = $errors;',
                'assertions' => [
                    '$after===' => 'array<array-key, mixed>',
                ],
            ],
            'itemBoundToAVariableIsNotWidenedWhenTheArrayIsPassedByReference' => [
                'code' => '<?php
                    /** @param array<int, array<string, int>> $byHash */
                    function fill(array &$byHash): void {}

                    /** @param array<int, array<string, int>> $byHash */
                    function writeBackPossibly(bool $c, array &$byHash): void
                    {
                        $out = ["a" => 1];
                        if ($c) {
                            $out = &$byHash[1];
                        }
                        fill($byHash);
                        $out["b"] = 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'arrayItemPassedByReferenceHoldsWhatTheCallLeavesInIt' => [
                'code' => '<?php
                    function read_value(string &$value): void {
                        $value = (string) rand(0, 1);
                    }

                    $values = ["read" => ""];
                    read_value($values["read"]);
                    $read = $values["read"];

                    $nested = ["a" => ["b" => "1"]];
                    read_value($nested["a"]["b"]);

                    $key = "z";
                    $dynamic = ["z" => "1"];
                    read_value($dynamic[$key]);',
                'assertions' => [
                    '$values===' => 'array{read: string}',
                    '$read===' => 'string',
                    '$nested===' => 'array{a: array{b: string}}',
                    '$dynamic===' => 'array{z: string}',
                ],
            ],
            'arrayItemPassedByReferenceIsCheckedWithTheTypeItIsPassedWith' => [
                'code' => '<?php
                    function run(string $command): void {
                        $process = proc_open($command, [0 => ["pipe", "r"], 1 => ["pipe", "w"]], $pipes);
                        if (!is_resource($process)) {
                            return;
                        }

                        fclose($pipes[0]);

                        if (isset($pipes[1])) {
                            echo (string) stream_get_contents($pipes[1]);
                            fclose($pipes[1]);
                        }

                        proc_close($process);
                    }',
            ],
            'arrayItemPassedByReferenceHasItsKeyEvaluatedOnce' => [
                'code' => '<?php
                    $a = [[3, 1], [2, 4]];
                    $i = 0;
                    sort($a[$i++]);
                    $j = $i;',
                'assertions' => [
                    '$j===' => '1',
                    '$a===' => 'list{non-empty-list<1|3>, list{2, 4}}',
                ],
            ],
            'arrayItemPassedByReferenceHasItsNestedKeysEvaluatedOnce' => [
                'code' => '<?php
                    $a = [[[3, 1]], [[2, 4]]];
                    $i = 0;
                    $j = 0;
                    sort($a[$i++][$j++]);
                    $k = $i;
                    $l = $j;',
                'assertions' => [
                    '$k===' => '1',
                    '$l===' => '1',
                ],
            ],
            'propertyItemPassedByReferenceHasItsKeyEvaluatedOnce' => [
                'code' => '<?php
                    final class Box {
                        /** @var list<list<int>> */
                        public array $items = [[2, 1]];

                        /** @var list<list<int>> */
                        public static array $all = [[2, 1]];
                    }

                    $b = new Box();
                    $i = 0;
                    sort($b->items[$i++]);
                    $j = $i;

                    $k = 0;
                    sort(Box::$all[$k++]);
                    $l = $k;',
                'assertions' => [
                    '$j===' => '1',
                    '$l===' => '1',
                ],
            ],
            'objectOfAPropertyPassedByReferenceIsEvaluatedOnce' => [
                'code' => '<?php
                    final class Box {
                        /** @var list<int> */
                        public array $items = [2, 1];
                    }

                    /** @param list<int> $items */
                    function clear(array &$items): void {
                        $items = [];
                    }

                    $boxes = [new Box(), new Box(), new Box()];
                    $i = 0;
                    sort($boxes[$i++]->items);

                    $j = 0;
                    clear($boxes[$j++]->items);',
                'assertions' => [
                    '$i===' => '1',
                    '$j===' => '1',
                ],
            ],
            'keyAssignedInAnArrayItemPassedByReferenceIsAssignedOnce' => [
                'code' => '<?php
                    $a = [[3, 1], [2, 4], [6, 5]];
                    $x = 0;
                    sort($a[$x = $x + 1]);',
                'assertions' => [
                    '$x===' => '1',
                ],
            ],
            'arrayItemPassedByReferenceIsWrittenUnderTheKeyItWasPassedWith' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @param-out int $value
                     */
                    function set_int(&$value, int $next): void {
                        $value = $next;
                    }

                    $a = ["a", "b"];
                    $k = 0;
                    set_int($a[$k], $k = 1);',
                'assertions' => [
                    '$a===' => "list{int, 'b'}",
                ],
            ],
            'arrayItemPushedToHasItsKeyEvaluatedOnce' => [
                'code' => '<?php
                    $a = [[1], [2]];
                    $i = 0;
                    array_push($a[$i++], 5, 6);
                    $j = $i;',
                'assertions' => [
                    '$j===' => '1',
                ],
            ],
            'arrayItemPassedByReferenceToAnArrayFunctionHasItsKeyEvaluatedOnce' => [
                'code' => '<?php
                    $a = [[3, 1], [2, 4]];
                    $i = 0;
                    natsort($a[$i++]);
                    $k = 0;
                    array_splice($a[$k++], 0, 1);
                    $m = 0;
                    usort($a[$m++], fn(int $x, int $y): int => $x <=> $y);',
                'assertions' => [
                    '$i===' => '1',
                    '$k===' => '1',
                    '$m===' => '1',
                ],
            ],
            'arrayItemPassedByReferenceUnderAnIntOrNumericStringKeyIsReplaced' => [
                'code' => '<?php
                    function f(): array {
                        $a = ["old"];
                        $k = rand(0, 1) ? 0 : "0";
                        preg_match("/x/", "x", $a[$k]);
                        $copy = $a;
                        return $copy[0];
                    }',
            ],
            'arrayItemAppendedByReference' => [
                'code' => '<?php
                    $a = [];
                    preg_match("/x/", "x", $a[]);
                    $b = $a;

                    $n = [[]];
                    preg_match("/x/", "x", $n[0][]);',
                'assertions' => [
                    '$a===' => 'list{array<array-key, string>}',
                    '$b===' => 'list{array<array-key, string>}',
                    '$n===' => 'list{non-empty-list<array<array-key, string>>}',
                ],
            ],
            'arrayItemsPassedByReferenceToOneCall' => [
                'code' => '<?php
                    $o = [];
                    exec("ls", $o["l"], $o["c"]);',
                'assertions' => [
                    '$o===' => 'array{c: int, l: list<string>}',
                ],
            ],
            'listItemPassedByReferenceUnderItsKeyKeepsTheList' => [
                'code' => '<?php
                    /** @param list<list<int>> $lists */
                    function sort_each(array $lists): void {
                        foreach ($lists as $i => $_) {
                            sort($lists[$i]);
                        }

                        takes_lists($lists);
                    }

                    /** @param list<list<int>> $lists */
                    function sort_each_counted(array $lists): void {
                        for ($i = 0; $i < count($lists); $i++) {
                            sort($lists[$i]);
                        }

                        takes_lists($lists);
                    }

                    /** @param list<list<int>> $lists */
                    function takes_lists(array $lists): void {}',
            ],
            'newItemPassedByReferenceKeepsTheOtherItemsDefined' => [
                'code' => '<?php
                    function first_match(string $s): string {
                        $o = ["x" => "y"];
                        preg_match("/a/", $s, $o["m"]);
                        return $o["x"];
                    }

                    function nested_match(string $s): string {
                        $o = ["x" => ["y" => "z"]];
                        preg_match("/a/", $s, $o["x"]["m"]);
                        return $o["x"]["y"];
                    }',
            ],
            'itemsPassedByReferenceInALoopOverTheirKeysAreDefined' => [
                'code' => '<?php
                    $m = [];
                    foreach (["a", "b"] as $k) {
                        preg_match("/a/", "s", $m[$k]);
                    }',
                'assertions' => [
                    '$m===' => 'array{a: array<array-key, string>, b: array<array-key, string>}',
                ],
            ],
            'itemPassedByReferenceIntoANullableArrayKeepsItsItems' => [
                'code' => '<?php
                    /** @param array{y: int}|null $a */
                    function keyed(?array $a): int {
                        settype($a["x"], "int");
                        return $a["y"] ?? 0;
                    }

                    /** @param array<string, int>|null $a */
                    function generic(?array $a): int {
                        settype($a["x"], "int");
                        return $a["z"] ?? 0;
                    }',
            ],
            'itemOfArrayAccessPassedByReferenceIsNotSet' => [
                'code' => '<?php
                    /** @param ArrayObject<int, list<int>> $o */
                    function sort_first(ArrayObject $o): void {
                        sort($o[0]);
                    }',
            ],
            'itemAppendedByReferenceToAnArrayObject' => [
                'code' => '<?php
                    /** @param ArrayObject<int, string> $o */
                    function matchInto(ArrayObject $o): void {
                        preg_match("/x/", "s", $o[]);
                    }',
            ],
            'itemOfAnArrayAccessReadAsMixedPassedByReference' => [
                'code' => '<?php
                    final class Box implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        public function offsetGet(mixed $offset): mixed {
                            return "";
                        }

                        /** @param string $value */
                        public function offsetSet(mixed $offset, mixed $value): void {}

                        public function offsetUnset(mixed $offset): void {}
                    }

                    function cast(Box $b): void {
                        settype($b[0], "string");
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'itemOfAUnionOfArrayAccessesPassedByReference' => [
                'code' => '<?php
                    /** @param ArrayAccess<int, list<int>|null>|array<int, list<string>> $o */
                    function sortObjectOrArray($o): void {
                        sort($o[0]);
                    }

                    /** @param ArrayObject<int, list<int>>|ArrayIterator<int, list<string>> $o */
                    function sortEitherObject($o): void {
                        sort($o[0]);
                    }',
            ],
            'nullItemOfAnArrayAccessPassedByReference' => [
                'code' => '<?php
                    /** @param ArrayAccess<int, array<array-key, string>> $o */
                    function fillMissing(ArrayAccess $o): void {
                        if ($o[0] !== null) {
                            return;
                        }

                        preg_match("/x/", "x", $o[0]);
                    }',
            ],
            'itemOfAnArrayObjectOfNeverPassedByReference' => [
                'code' => '<?php
                    /** @param ArrayObject<int, never> $o */
                    function fill(ArrayObject $o): void {
                        preg_match("/x/", "x", $o[0]);
                    }',
            ],
            'itemOfAnArrayObjectPushedTo' => [
                'code' => '<?php
                    /** @param ArrayObject<int, list<int>> $o */
                    function push(ArrayObject $o): void {
                        array_push($o[0], 3);
                    }',
            ],
            'itemOfAnArrayObjectAssignedInto' => [
                'code' => '<?php
                    /** @param ArrayObject<int, list<int>> $o */
                    function append(ArrayObject $o): void {
                        $o[0][] = 3;
                    }',
            ],
            'itemOfMixedPassedByReferenceIsNotAssigned' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function sort_item($m): void {
                        /** @psalm-suppress MixedArrayAccess, MixedArgument */
                        sort($m["k"]);
                    }',
            ],
            'referenceAssignmentToNonReferenceCountsAsUse' => [
                'code' => '<?php
                    $b = &$a;
                    $b = 2;
                    echo $a;
                ',
                'assertions' => [
                    '$b===' => '2',
                    '$a===' => '2',
                ],
            ],
            'updateReferencedTypes' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    $b = 2;
                    $c = 3;
                    $b = &$c;
                    $b = 4;
                ',
                'assertions' => [
                    '$a===' => '2',
                    '$b===' => '4',
                    '$c===' => '4',
                ],
            ],
            'changingReferencedVariableChangesReference' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    $a = 2;
                ',
                'assertions' => [
                    '$a===' => '2',
                    '$b===' => '2',
                ],
            ],
            'unsetReference' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    $b = 2;
                    unset($b);
                    $b = 3;
                ',
                'assertions' => [
                    '$a===' => '2',
                    '$b===' => '3',
                ],
            ],
            'unsetOfALiteralKeyDetachesTheItemReference' => [
                'code' => '<?php
                    /**
                     * @param array{x: int, y: int} $a
                     * @return array{x: int, y: int}
                     */
                    function f(array $a): array {
                        $r = &$a["x"];
                        unset($a["x"]);
                        $a["x"] = 3;
                        $r = "bad";
                        return $a;
                    }',
            ],
            'unsetOfAKnownKeyDetachesAPreviouslyPossibleItemReference' => [
                'code' => '<?php
                    /**
                     * @param array{x: int, y: int} $a
                     * @param "x"|"y" $key
                     * @return array{x: int, y?: int}
                     */
                    function f(array $a, string $key): array {
                        $r = &$a["x"];
                        unset($a[$key]);
                        $known_key = "x";
                        unset($a[$known_key]);
                        $a["x"] = 3;
                        $r = "bad";
                        return $a;
                    }',
            ],
            'unsetThroughOneOfSeveralKeysKeepsOtherReferencesBoundToEachOther' => [
                'code' => '<?php
                    /**
                     * @param array{x: int, y: int} $a
                     * @param "x"|"y" $key
                     */
                    function f(array $a, string $key): string {
                        $r = &$a["x"];
                        $peer = &$r;
                        unset($a[$key]);
                        $r = "good";
                        return $peer;
                    }',
            ],
            'recursiveReference' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    $a = &$b;
                    $b = 2;
                ',
                'assertions' => [
                    '$a===' => '2',
                    '$b===' => '2',
                ],
            ],
            'referenceToArrayItemChangesArrayType' => [ // #13918
                'code' => '<?php
                    /** @var list<int> */
                    $arr = [];

                    assert(isset($arr[0]));
                    $int = &$arr[0];
                    $int = (string) $int;
                ',
                'assertions' => [
                    '$arr===' => 'list{decimal-int-string, ...<int>}',
                ],
            ],
            'itemOfNestedItemBoundByReferenceIsNarrowedByIssetInAnElseif' => [
                'code' => '<?php
                    /**
                     * @param list<string> $cols
                     * @param int|string $value
                     */
                    function f(array $cols, $value): void {
                        $rows = [];
                        foreach ($cols as $col) {
                            $ref = &$rows["r"][$col];
                            if (!isset($ref["attributes"])) {
                                $ref["attributes"] = $value;
                            } elseif (!is_int($ref["attributes"])) {
                                /** @psalm-check-type-exact $ref = array{attributes: string} */;
                                $ref["attributes"] = 2;
                            }
                        }
                    }
                ',
            ],
            'itemOfNestedItemOfANonEmptyArrayBoundByReferenceIsNarrowedByIssetInAnElseif' => [
                'code' => '<?php
                    /**
                     * @param list<string> $cols
                     * @param int|string $value
                     */
                    function f(array $cols, $value): void {
                        $rows = [];
                        foreach ($cols as $col) {
                            $rows["r"]["z"] = null;
                            $ref = &$rows["r"][$col];
                            if (!isset($ref["attributes"])) {
                                $ref["attributes"] = $value;
                            } elseif (!is_int($ref["attributes"])) {
                                /** @psalm-check-type-exact $ref = array{attributes: string} */;
                                $ref["attributes"] = 2;
                            }
                        }
                    }
                ',
            ],
            'itemOfNestedItemBoundByReferenceIsNarrowedByInstanceofInAnElseif' => [
                'code' => '<?php
                    /**
                     * @param list<string> $cols
                     * @param object $value
                     */
                    function f(array $cols, $value): void {
                        $rows = [];
                        foreach ($cols as $col) {
                            $ref = &$rows["r"][$col];
                            if (!isset($ref["attributes"])) {
                                $ref["attributes"] = $value;
                            } elseif (!($ref["attributes"] instanceof ArrayObject)) {
                                /** @psalm-check-type-exact $ref = array{attributes: object} */;
                                $ref["attributes"] = new ArrayObject();
                            }
                        }
                    }
                ',
            ],
            'itemBoundByReferenceTakesACountableValue' => [
                'code' => '<?php
                    /** @param mixed $v */
                    function f(string $k, $v): string {
                        $a = [];
                        $r = &$a[$k];
                        if (is_countable($v)) {
                            $r = $v;
                            /** @psalm-check-type-exact $a = array<string, Countable|array<array-key, mixed>> */;
                            if ($a) {
                                return "filled";
                            }
                        }
                        return "empty";
                    }
                ',
            ],
            'itemBoundByReferenceTakesAnArrayOrAnObject' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param mixed $v */
                    function f(string $k, $v): string {
                        $a = [];
                        $r = &$a[$k];
                        if (is_array($v) || $v instanceof Foo) {
                            $r = $v;
                            /** @psalm-check-type-exact $a = array<string, Foo|array<array-key, mixed>> */;
                            if ($a) {
                                return "filled";
                            }
                        }
                        return "empty";
                    }
                ',
            ],
            'nestedItemBoundByReferenceTakesACountableValue' => [
                'code' => '<?php
                    /** @param mixed $v */
                    function f(string $k, $v): void {
                        $a = [];
                        $r = &$a["r"][$k];
                        if (is_countable($v)) {
                            $r = $v;
                            /** @psalm-check-type-exact $a = array{r: array<string, Countable|array<array-key, mixed>>} */;
                        }
                    }
                ',
            ],
            'writeThroughReferenceToOffsetChangesArrayType' => [ // #13965
                'code' => '<?php
                    /** @return array{x: string} */
                    function f(): array {
                        $a = ["x" => 1];
                        $r = &$a["x"];
                        $r = "changed";
                        return $a;
                    }
                ',
            ],
            'writeThroughReferenceReboundInLoopIsSeenOnNextIteration' => [ // #13965
                'code' => '<?php
                    /** @param list<string> $names */
                    function g(array $names): void {
                        $rows = ["k" => ["seen" => false]];
                        foreach ($names as $name) {
                            $row = &$rows["k"];
                            if ($row["seen"]) {
                                echo $name;
                            }
                            $row["seen"] = true;
                        }
                    }
                ',
            ],
            'writeThroughReferenceToNestedOffsetChangesEveryArrayHoldingIt' => [
                'code' => '<?php
                    $a = ["k" => ["x" => 1]];
                    $r = &$a["k"]["x"];
                    $r = "s";
                ',
                'assertions' => [
                    '$a===' => 'array{k: array{x: \'s\'}}',
                ],
            ],
            'writeToOffsetOfReferenceToOffsetChangesArrayType' => [
                'code' => '<?php
                    $rows = ["k" => ["seen" => false]];
                    $row = &$rows["k"];
                    $row["seen"] = true;
                    $row["new"] = 1;
                ',
                'assertions' => [
                    '$rows===' => 'array{k: array{new: 1, seen: true}}',
                ],
            ],
            'writeThroughReferenceToOffsetOfUnknownKeyWidensArrayValue' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $arr = [];
                    $k = k();

                    function k(): string {
                        return "k";
                    }
                    $r = &$arr[$k];
                    $r = "s";
                ',
                'assertions' => [
                    '$arr===' => 'array<string, \'s\'|int>',
                ],
            ],
            'writeThroughReferenceToOffsetOfUnknownKeyKeepsTheKeysOfTheArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, bool>> $form
                     * @param string|false $id_key
                     * @return array<array-key, array<string, bool>>
                     */
                    function f(array $form, $id_key): array {
                        $element = &$form[$id_key];
                        $element["#disabled"] = true;
                        return $form;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'writeThroughReferenceToReferenceToOffsetChangesArrayType' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];
                    $s = &$r;
                    $s = "s";
                ',
                'assertions' => [
                    '$a===' => 'array{x: \'s\'}',
                ],
            ],
            'writeThroughReferenceToListItemKeepsList' => [
                'code' => '<?php
                    $l = [1, 2, 3];
                    $r = &$l[1];
                    $r = "two";
                ',
                'assertions' => [
                    '$l===' => 'list{1, \'two\', 3}',
                ],
            ],
            'compoundAssignmentAndIncrementThroughReferenceToOffsetChangeArrayType' => [
                'code' => '<?php
                    $a = ["x" => "a", "y" => 1];
                    $r = &$a["x"];
                    $r .= "b";
                    $s = &$a["y"];
                    $s++;
                ',
                'assertions' => [
                    '$a===' => 'array{x: \'ab\', y: 2}',
                ],
            ],
            'referenceToOffsetPassedByReferenceChangesArrayType' => [
                'code' => '<?php
                    /**
                     * @param mixed $p
                     * @param-out string $p
                     */
                    function setString(&$p): void {
                        $p = "s";
                    }

                    $a = ["x" => 1];
                    $r = &$a["x"];
                    setString($r);
                ',
                'assertions' => [
                    '$a===' => 'array{x: string}',
                ],
            ],
            'conditionalWriteThroughReferenceToOffset' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];
                    if (rand(0, 1)) {
                        $r = "s";
                    }
                ',
                'assertions' => [
                    '$a===' => 'array{x: \'s\'|1}',
                ],
            ],
            'writeThroughReferenceToOffsetAfterArrayIsReassigned' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];
                    $a = ["x" => 2];
                    $r = "s";
                ',
                'assertions' => [
                    '$a===' => 'array{x: 2}',
                    '$r===' => '\'s\'',
                ],
            ],
            'writeThroughReferenceToOffsetHoldingAnArrayAccess' => [
                'code' => '<?php
                    $a = ["o" => new ArrayObject([1])];
                    $r = &$a["o"];
                    $r = 5;
                ',
                'assertions' => [
                    '$a===' => 'array{o: 5}',
                ],
            ],
            'referenceAssignedToArrayItemAddsTheKey' => [ // #14112
                'code' => '<?php
                    /** @var array<string, int|null> */
                    $arr = [];
                    $k = k();

                    function k(): string {
                        return "k";
                    }
                    $out = [];
                    $out["a"] = &$arr[$k];
                ',
                'assertions' => [
                    '$out===' => 'array{a: int|null}',
                ],
            ],
            'writeToArrayItemBoundByReferenceChangesBothArrays' => [
                'code' => '<?php
                    $x = 1;
                    $out = [];
                    $out["a"] = &$x;
                    $out["a"] = "s";
                ',
                'assertions' => [
                    '$x===' => '\'s\'',
                    '$out===' => 'array{a: \'s\'}',
                ],
            ],
            'rebindingArrayItemDoesNotWriteWhatItWasBoundTo' => [
                'code' => '<?php
                    $x = 1;
                    $y = 2;
                    $out = [];
                    $out["a"] = &$x;
                    $out["a"] = &$y;
                    $out["a"] = "s";
                ',
                'assertions' => [
                    '$x===' => '1',
                    '$y===' => '\'s\'',
                    '$out===' => 'array{a: \'s\'}',
                ],
            ],
            'arrayItemBoundToItselfKeepsItsType' => [ // #18406
                'code' => '<?php
                    $data = ["total" => 1];
                    $data["total"] = &$data["total"];
                ',
                'assertions' => [
                    '$data===' => 'array{total: 1}',
                ],
            ],
            'arrayItemOfUnknownKeyBoundToItselfKeepsTheArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $a
                     * @return array<string, int>
                     */
                    function f(array $a, string $k): array {
                        $a[$k] = &$a[$k];
                        return $a;
                    }
                ',
            ],
            'propertyItemBoundToItselfKeepsTheProperty' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, int> */
                        public array $a = ["x" => 1];

                        /** @return array<string, int> */
                        public function f(): array {
                            $this->a["x"] = &$this->a["x"];
                            return $this->a;
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedPropertyReferenceUsage'],
            ],
            'missingArrayItemBoundToItselfIsCreatedAsNull' => [
                'code' => '<?php
                    $a = [];
                    $a["x"] = &$a["x"];
                ',
                'assertions' => [
                    '$a===' => 'array{x: null}',
                ],
            ],
            'arrayItemBoundToItselfInABranchMayBeCreatedAsNull' => [
                'code' => '<?php
                    /** @return array{x?: int} */
                    function f(): array {
                        return [];
                    }

                    $a = f();
                    if (rand(0, 1) === 1) {
                        $a["x"] = &$a["x"];
                    }
                ',
                'assertions' => [
                    '$a===' => 'array{x?: int|null}',
                ],
            ],
            'missingArrayItemBoundToItselfIsKnownToExist' => [
                'code' => '<?php
                    /** @param array{x?: int} $a */
                    function f(array $a): void {
                        if (!array_key_exists("x", $a)) {
                            $a["x"] = &$a["x"];
                            if (array_key_exists("x", $a)) {
                                echo "yes";
                            }
                        }
                    }
                ',
            ],
            'missingArrayItemAVariableIsBoundToIsKnownToExist' => [
                'code' => '<?php
                    /** @param array{x?: int} $a */
                    function f(array $a): void {
                        if (!array_key_exists("x", $a)) {
                            $b = &$a["x"];
                            if (array_key_exists("x", $a)) {
                                echo "yes";
                            }
                        }
                    }
                ',
            ],
            'missingArrayItemOfUnknownKeyAVariableIsBoundToIsKnownToExist' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a, string $k): void {
                        if (!array_key_exists($k, $a)) {
                            $b = &$a[$k];
                            if (array_key_exists($k, $a)) {
                                echo "yes";
                            }
                        }
                    }
                ',
            ],
            'arrayItemBoundToItselfIsStillWrittenThroughItsReference' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $b = &$a["x"];
                    $a["x"] = &$a["x"];
                    $b = "s";
                ',
                'assertions' => [
                    '$a===' => 'array{x: \'s\'}',
                ],
            ],
            'arrayItemBoundToItselfStillWritesTheVariableItIsBoundTo' => [
                'code' => '<?php
                    $b = 1;
                    $a = [];
                    $a["x"] = &$b;
                    $a["x"] = &$a["x"];
                    $a["x"] = "s";
                ',
                'assertions' => [
                    '$a===' => 'array{x: \'s\'}',
                    '$b===' => '\'s\'',
                ],
            ],
            'arrayItemBoundToItselfIsTheValueOfTheAssignment' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $b = ($a["x"] = &$a["x"]);
                ',
                'assertions' => [
                    '$b===' => '1',
                ],
            ],
            'itemOfUnknownKeyBoundToItemOfTheSameArray' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a, string $k, string $l): int {
                        $a[$k] = 1;
                        $a[$l] = &$a[$k];
                        return $a[$k];
                    }
                ',
            ],
            'arrayItemBoundToTheArray' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $a["self"] = &$a;
                ',
                'assertions' => [
                    '$a===' => 'array{self: array{x: 1}, x: 1}',
                ],
            ],
            'offsetsOfVariablesBoundByReferenceAreNarrowedTogether' => [ // #14111
                'code' => '<?php
                    /** @param array{a?: int|string} $w */
                    function viaReference(array $w): void {
                        $v = &$w;
                        if (isset($w["a"]) && is_int($v["a"])) {
                            echo 1;
                        }
                    }

                    /** @param array{a?: int|string} $w */
                    function viaReferencedVariable(array $w): void {
                        $v = &$w;
                        if (isset($v["a"]) && is_int($w["a"])) {
                            echo 1;
                        }
                    }

                    /** @param array{a?: int|string} $w */
                    function inNestedCondition(array $w): void {
                        $v = &$w;
                        if (isset($w["a"])) {
                            if (is_int($w["a"])) {
                                echo 1;
                            }
                        }
                    }
                ',
            ],
            'globalDetachesVariableFromWhatItWasBoundTo' => [ // #14110
                'code' => '<?php
                    function assignAfterGlobal(int|string $w): int|string {
                        $v = &$w;
                        global $v;
                        $v = 1.5;
                        return $w;
                    }

                    function narrowAfterGlobal(int|string $w): int|string {
                        $v = &$w;
                        global $v;
                        if (is_int($v)) {}
                        return $w;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalInANestedBlockIsTheVariableOfTheFileScope' => [
                'code' => '<?php
                    $conf = 5;

                    function f(int $i): void {
                        if ($i > 0) {
                            global $conf;
                            /** @psalm-check-type-exact $conf = int */;
                        }

                        foreach ([$i] as $_) {
                            global $conf;
                            /** @psalm-check-type-exact $conf = int */;
                        }

                        switch ($i) {
                            case 1:
                                global $conf;
                                /** @psalm-check-type-exact $conf = int */;
                        }

                        try {
                            global $conf;
                            /** @psalm-check-type-exact $conf = int */;
                        } finally {
                        }
                    }

                    final class C {
                        public function m(int $i): void {
                            if ($i > 0) {
                                global $conf;
                                /** @psalm-check-type-exact $conf = int */;
                            }
                        }
                    }

                    $g = function (int $i): void {
                        if ($i > 0) {
                            global $conf;
                            /** @psalm-check-type-exact $conf = int */;
                        }
                    };',
            ],
            'globalMayHoldAnotherValueWhenTheFunctionIsCalled' => [
                'code' => '<?php
                    $debug = false;
                    $count = 0;
                    $config = ["debug" => false];

                    function f(): string {
                        global $debug, $count, $config;

                        if ($debug) {
                            return "debug";
                        }

                        if ($count > 3) {
                            return "many";
                        }

                        return $config["debug"] ? "config" : "";
                    }

                    $debug = true;
                    $count = 5;
                    $config["debug"] = true;
                    echo f();',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'globalMayBeWrittenByTheHandlersOfAnXmlParser' => [
                'code' => '<?php
                    function parse(XMLParser $parser, string $data): string {
                        global $result;
                        $result = ["errors" => 0];
                        xml_parse($parser, $data, true);

                        return $result["errors"] > 0 ? "error" : (string) $result["value"];
                    }

                    function parseIntoStruct(XMLParser $parser, string $data): string {
                        global $result;
                        $result = ["errors" => 0];
                        \XML_Parse_Into_Struct($parser, $data, $values);

                        return $result["errors"] > 0 ? "error" : (string) $result["value"];
                    }

                    function parseOrFail(XMLParser $parser, string $data): string {
                        global $result;
                        $result = ["errors" => 0];
                        if (!xml_parse($parser, $data, true)) {
                            throw new RuntimeException("Bad XML");
                        }

                        return $result["errors"] > 0 ? "error" : (string) $result["value"];
                    }

                    function parseChunks(XMLParser $parser): void {
                        global $errors;
                        $errors = 0;
                        foreach (["<a>", "</a>"] as $chunk) {
                            if ($errors > 0) {
                                echo "error";
                            }
                            xml_parse($parser, $chunk);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedOperand'],
                'php_version' => '8.0',
            ],
            'globalOfTheFileScopeMayBeWrittenByTheHandlersOfAnXmlParser' => [
                'code' => '<?php
                    function startElement(XMLParser $parser, string $name, array $attributes): void {
                        global $errors;
                        $errors = 1;
                    }

                    $errors = 0;
                    define("_errors", 5);
                    $parser = xml_parser_create();
                    xml_set_element_handler($parser, "startElement", null);
                    xml_parse($parser, "<a/>", true);
                    $constant = _errors;
                    /** @psalm-check-type-exact $constant = 5 */;
                    if ($errors > 0) {
                        echo "error";
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidArgument', 'NullArgument'],
                'php_version' => '8.0',
            ],
            'globalMayBeWrittenWhenAFunctionRunsTheHandlersOfAnXmlParser' => [
                'code' => '<?php
                    function run(XMLParser $parser): void {
                        xml_parse($parser, "<a/>", true);
                    }

                    function runLater(XMLParser $parser): void {
                        run($parser);
                    }

                    function parse(XMLParser $parser): string {
                        global $errors;
                        $errors = 0;
                        run($parser);

                        return $errors > 0 ? "error" : "";
                    }

                    function parseLater(): string {
                        global $errors, $parser;
                        $errors = 0;
                        $parser = xml_parser_create();
                        runLater($parser);
                        echo xml_get_error_code($parser);

                        return $errors > 0 ? "error" : "";
                    }

                    $errors = 0;
                    run(xml_parser_create());
                    if ($errors > 0) {
                        echo "error";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalMayBeWrittenWhenAMethodRunsTheHandlersOfAnXmlParser' => [
                'code' => '<?php
                    final class Runner {
                        public function __construct(XMLParser $parser) {
                            xml_parse($parser, "<a>");
                        }

                        public function run(XMLParser $parser): void {
                            xml_parse($parser, "</a>", true);
                        }

                        public static function runStatically(XMLParser $parser): void {
                            xml_parse($parser, "<a/>", true);
                        }
                    }

                    function parse(XMLParser $parser): void {
                        global $errors;
                        $errors = 0;
                        $runner = new Runner($parser);
                        if ($errors > 0) {
                            echo "error";
                        }
                        $errors = 0;
                        $runner->run($parser);
                        if ($errors > 0) {
                            echo "error";
                        }
                        $errors = 0;
                        Runner::runStatically($parser);
                        if ($errors > 0) {
                            echo "error";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalOfTheFileScopeMayBeWrittenWhileAFiberIsSuspended' => [
                'code' => '<?php
                    function f(): void {
                        global $count;
                        $count = 1;
                    }

                    $count = 0;
                    Fiber::suspend();
                    if ($count > 0) {
                        echo "changed";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'globalsGivenToAnXmlParserAreNotWrittenByItsHandlers' => [
                'code' => '<?php
                    function parse(string $data): int {
                        global $parser, $values, $index;
                        $parser = xml_parser_create();
                        xml_parse_into_struct($parser, $data, $values, $index);
                        echo xml_get_error_code($parser);

                        return count($values) + count($index);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'itemOfAGlobalMayHoldAnotherValueWhenTheFunctionIsCalled' => [
                'code' => '<?php
                    $config = ["user" => null, "plugins" => [], "db" => ["port" => null], "name" => "a"];
                    $rows = array_fill_keys(range(1, random_int(1, 9)), null);
                    $list = [];
                    foreach (range(1, random_int(1, 9)) as $_) {
                        $list[] = null;
                    }

                    function f(): string {
                        global $config, $rows, $list;
                        /** @psalm-check-type-exact $config = array{user: mixed, plugins: mixed, db: array{port: mixed}, name: string} */;
                        /** @psalm-check-type-exact $list = non-empty-list<mixed> */;

                        if ($config["user"] !== null) {
                            return "user";
                        }

                        if ($config["plugins"] !== []) {
                            return "plugins";
                        }

                        if ($config["db"]["port"] !== null) {
                            return "port";
                        }

                        return isset($rows[1]) ? "row" : "";
                    }

                    $config["user"] = "me";
                    $config["plugins"][] = "p";
                    $config["db"]["port"] = 3306;
                    $rows[1] = "r";
                    echo f();',
            ],
            'globalReplacesAReferenceBoundInABranch' => [
                'code' => '<?php
                    function f(bool $b, int $i): int {
                        if ($b) {
                            $v = &$i;
                        }
                        global $v;
                        $v = 1;
                        return $i;
                    }',
            ],
            'globalDetachesVariableFromTheReferencesBoundToIt' => [
                'code' => '<?php
                    function assignReferencedAfterGlobal(int|string $v): int|string {
                        $w = &$v;
                        global $v;
                        $v = 1.5;
                        return $w;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticDetachesVariableFromWhatItWasBoundTo' => [
                'code' => '<?php
                    function assignAfterStatic(int|string $w): int|string {
                        $v = &$w;
                        static $v;
                        $v = 1.5;
                        return $w;
                    }

                    function assignReferencedAfterStatic(int|string $v): int|string {
                        $w = &$v;
                        static $v;
                        $v = 1.5;
                        return $w;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeThroughReferenceToItemOfArrayOfMixedKeepsItMixed' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $_a */
                    function children(array &$_a): void {}

                    /** @var array<array-key, mixed> */
                    $e = [];
                    $n = k();
                    $row = &$e[$n];
                    children($row);

                    function k(): string {
                        return "k";
                    }
                ',
                'assertions' => [
                    '$e===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['MixedArgument'],
            ],
            'writeThroughReferenceToKnownItemOfArrayHoldingMixedKeepsItsType' => [
                'code' => '<?php
                    /** @var array{x: int, y: mixed} */
                    $a = ["x" => 1, "y" => 2];
                    $r = &$a["x"];
                    $r = "s";
                ',
                'assertions' => [
                    '$a===' => 'array{x: \'s\', y: mixed}',
                ],
            ],
            'writeThroughReferenceToNewKeyKeepsTheOtherKeys' => [
                'code' => '<?php
                    /** @var array{grouping: true} */
                    $variables = ["grouping" => true];
                    $form = &$variables["form"];
                    $form = 1;
                ',
                'assertions' => [
                    '$variables===' => 'array{form: 1, grouping: true}',
                ],
            ],
            'writeToItemsOfReferenceToNewKeyKeepsTheOtherKeysSet' => [
                'code' => '<?php
                    /** @var array<array-key, mixed> */
                    $variables = [];
                    $form = &$variables["form"];
                    $variables["grouping"] = true;
                    $form["a"] = 1;
                ',
                'assertions' => [
                    '$variables===' => 'array{form: mixed, grouping: true, ...<array-key, mixed>}',
                ],
                'ignored_issues' => ['MixedArrayAssignment'],
            ],
            'writeThroughReferenceToOffsetOfNullableKeyUsesTheEmptyStringKey' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, bool>> $form
                     * @param string|null $k
                     * @return array<string, array<string, bool>>
                     */
                    function f(array $form, $k): array {
                        $element = &$form[$k];
                        $element["#d"] = true;
                        return $form;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayOffset'],
            ],
            'writeToVariableAnArrayItemIsBoundToChangesTheArray' => [
                'code' => '<?php
                    /** @return array{a: string} */
                    function f(): array {
                        $x = 1;
                        $out = [];
                        $out["a"] = &$x;
                        $x = "z";
                        return $out;
                    }
                ',
            ],
            'writeToVariableNestedArrayItemsAreBoundToChangesTheArrays' => [
                'code' => '<?php
                    $x = 1;
                    $out = [];
                    $out["a"]["b"] = &$x;
                    $y = &$x;
                    $y = "z";
                ',
                'assertions' => [
                    '$out===' => 'array{a: array{b: \'z\'}}',
                ],
            ],
            'unsetThroughAReferenceToAnArrayItemChangesTheArray' => [
                'code' => '<?php
                    $a = ["k" => ["x" => 1, "y" => 2]];
                    $r = &$a["k"];
                    unset($r["x"]);

                    $b = ["k" => ["l" => ["x" => 1, "y" => 2]]];
                    $s = &$b["k"];
                    unset($s["l"]["x"]);

                    $c = ["k" => ["l" => ["x" => 1, "y" => 2]]];
                    $t = &$c["k"]["l"];
                    unset($t["x"]);

                    $u = ["x" => 1, "y" => 2];
                    $d = [];
                    $d["k"] = &$u;
                    unset($u["x"]);

                    $e = ["k" => ["x" => 1, "y" => 2]];
                    $v = &$e["k"];
                    unset($e["k"]);
                    unset($v["x"]);',
                'assertions' => [
                    '$a===' => 'array{k: array{y: 2}}',
                    '$b===' => 'array{k: array{l: array{y: 2}}}',
                    '$c===' => 'array{k: array{l: array{y: 2}}}',
                    '$d===' => 'array{k: array{y: 2}}',
                    '$e===' => 'array<never, never>',
                    '$v===' => 'array{y: 2}',
                ],
            ],
            'unsetThroughAPossibleReferenceMayChangeTheArray' => [
                'code' => '<?php
                    $a = ["x" => 1, "y" => 2];
                    $b = ["k" => ["x" => 1, "y" => 2]];
                    $r = ["x" => 1, "y" => 2];
                    $s = ["x" => 1, "y" => 2];
                    if (rand(0, 1)) {
                        $r = &$a;
                        $s = &$b["k"];
                    }
                    unset($r["x"], $s["x"]);',
                'assertions' => [
                    '$a===' => 'array{x?: 1, y: 2}',
                    '$b===' => 'array{k: array{x?: 1, y: 2}}',
                ],
            ],
            'unsetThroughAPossibleReferenceGivesTheArrayNoItemOfTheOther' => [
                'code' => '<?php
                    $a = ["x" => 1, "y" => 2];
                    $b = ["k" => ["x" => 1, "y" => 2]];
                    $r = ["x" => "s", "z" => "q"];
                    $s = ["x" => "s", "z" => "q"];
                    if (rand(0, 1)) {
                        $r = &$a;
                        $s = &$b["k"];
                    }
                    unset($r["x"], $s["x"]);
                    echo $a["y"], $b["k"]["y"];',
                'assertions' => [
                    '$a===' => 'array{x?: 1, y: 2}',
                    '$b===' => 'array{k: array{x?: 1, y: 2}}',
                ],
            ],
            'unsetThroughAReferenceToAListItemKeepsTheList' => [
                'code' => '<?php
                    /**
                     * @param list<array<string, string>> $data
                     * @return list<array<string, string>>
                     */
                    function f(array $data): array {
                        foreach ($data as $k => $_) {
                            $row = &$data[$k];
                            unset($row["city"]);
                            unset($row);
                        }
                        return $data;
                    }
                    /** @var list<array{x: int, y: int}> $rows */
                    $rows = [];
                    /** @var int<0, max> $i */
                    $i = 0;
                    if (isset($rows[$i])) {
                        $row = &$rows[$i];
                        unset($row["x"]);
                    }',
                'assertions' => [
                    '$rows===' => 'list<array{x?: int, y: int}>',
                ],
            ],
            'catchIntoReferenceToOffsetChangesArrayType' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];
                    try {
                        throw new Exception();
                    } catch (Exception $r) {}
                ',
                'assertions' => [
                    '$a===' => 'array{x: Exception}',
                ],
            ],
            'referenceToReference' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    $c = &$b;
                    $c = 2;
                    $d = 3;
                    $b = &$d;
                ',
                'assertions' => [
                    '$a===' => '2',
                    '$b===' => '3',
                    '$c===' => '2',
                    '$d===' => '3',
                ],
            ],
            'referenceToSubsequentCatch' => [
                'code' => '<?php
                    $a = null;
                    $b = &$a;

                    try {
                        throw new \Exception();
                    } catch (\Exception $a) {
                        takesException($b);
                    }
                    function takesException(\Exception $e): void {}
                ',
            ],
            'referenceAsSubsequentCatch' => [
                'code' => '<?php
                    $a = null;
                    $b = &$a;

                    try {
                        throw new \Exception();
                    } catch (\Exception $b) {
                        takesException($a);
                    }
                    function takesException(\Exception $e): void {}
                ',
            ],
            'referenceToNewVariableInitializesNull' => [
                'code' => '<?php
                    $b = &$a;
                ',
                'assertions' => [
                    '$a===' => 'null',
                    '$b===' => 'null',
                ],
            ],
            'referenceShadowedByGlobal' => [
                'code' => '<?php
                    /** @var string */
                    $a = 0;
                    function foo(): void
                    {
                        $b = 1;
                        $a = &$b;
                        global $a;
                        takesString($a);
                    }

                    function takesString(string $str): void {}
                ',
            ],
            'unsetPreventsReferenceConfusion' => [
                'code' => '<?php
                    $arr = [1, 2, 3];
                    foreach ($arr as &$i) {
                        ++$i;
                    }
                    unset($i);

                    for ($i = 0; $i < 10; ++$i) {
                        echo $i;
                    }
                ',
            ],
            'assignmentAsReferencePreventsReferenceConfusion' => [
                'code' => '<?php
                    $arr = [1, 2, 3];
                    foreach ($arr as &$i) {
                        ++$i;
                    }

                    $i = &$foo;

                    for ($i = 0; $i < 10; ++$i) {
                        echo $i;
                    }
                ',
            ],
            'assignmentAsReferenceInForeachPreventsReferenceConfusion' => [
                'code' => '<?php
                    $arr = [1, 2, 3];
                    foreach ($arr as &$i) {
                        ++$i;
                    }
                    foreach ($arr as &$i) {
                        ++$i;
                    }
                ',
            ],
            'writeThroughAReferenceBoundInTheConditionOfAnElseifThatReturns' => [
                'code' => '<?php
                    /** @return list{string, int} */
                    function f(bool $b): array {
                        $v = 1;
                        $r = 0;
                        if ($b) {
                            echo "b";
                        } elseif (($r = &$v) > rand(0, 5)) {
                            return ["", $r];
                        }
                        /** @psalm-suppress ReferenceReusedFromConfusingScope */
                        $r = "a";
                        /** @psalm-check-type-exact $v = "a"|1 */
                        return [$r, 1];
                    }',
            ],
            'referenceBoundInABranchThatEndsIsNotReused' => [
                'code' => '<?php
                    function boundInIf(bool $b, int $v): int {
                        if ($b) {
                            $r = &$v;
                            return $r;
                        }
                        $r = 2;
                        return $r;
                    }

                    function boundAndWrittenInElseif(bool $b, int $v): int {
                        if ($b) {
                            echo $v;
                        } elseif ($v > 1) {
                            $r = &$v;
                            $r++;
                            throw new Exception((string) $r);
                        }
                        $r = 2;
                        return $r;
                    }

                    function boundAndWrittenInElse(bool $b, int $v): int {
                        if ($b) {
                            echo $v;
                        } else {
                            $r = &$v;
                            $r++;
                            return $r;
                        }
                        $r = 2;
                        return $r;
                    }',
            ],
            'referenceToProperty' => [
                'code' => '<?php
                    class Foo
                    {
                        public string $bar = "";
                    }

                    $foo = new Foo();
                    $bar = &$foo->bar;

                    $foo->bar = "bar";
                ',
                'assertions' => [
                    '$bar===' => "'bar'",
                ],
                'ignored_issues' => ['UnsupportedPropertyReferenceUsage'],
            ],
            'referenceReassignedInLoop' => [
                'code' => '<?php
                    /** @psalm-param list<string> $keys */
                    function &ensure_array(array &$what, array $keys): array
                    {
                        $arr = & $what;
                        while ($key = array_shift($keys)) {
                            if (!isset($arr[$key]) || !is_array($arr[$key])) {
                                $arr[$key] = array();
                            }
                            $arr = & $arr[$key];
                        }
                        return $arr;
                    }
                ',
            ],
            'referenceReboundToANestedItemInALoopDoesNotWriteToTheArrayItWasBoundTo' => [
                'code' => '<?php
                    /**
                     * @param array<mixed> $data
                     * @param array<mixed> $path
                     * @psalm-suppress MixedAssignment, MixedArgument, PossiblyInvalidArgument, MixedArrayOffset
                     */
                    function setPath(array &$data, array $path, string $value): void {
                        $cursor = &$data;
                        $last = array_key_last($path);
                        foreach ($path as $k => $key) {
                            if ($last === $k) {
                                if (array_key_exists($key, $cursor) && !is_string($cursor[$key])) {
                                    throw new RuntimeException("not a string");
                                } else {
                                    $cursor[$key] = $value;
                                }
                            } else {
                                if (!array_key_exists($key, $cursor)) {
                                    $cursor[$key] = [];
                                } elseif (!is_array($cursor[$key])) {
                                    throw new RuntimeException("not an array");
                                }
                            }
                            $cursor = &$cursor[$key];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAReferenceIsBoundToKeepsItsTypeWhenTheVariableIsReboundInALoop' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function accessible($value): bool {
                        return is_array($value) || $value instanceof ArrayAccess;
                    }

                    /**
                     * @param array<array-key, mixed> $array
                     * @param list<string> $keys
                     */
                    function forget(array &$array, array $keys): void {
                        $original = &$array;

                        foreach ($keys as $key) {
                            $array = &$original;
                            /** @psalm-check-type-exact $array = array<array-key, mixed> */

                            $parts = explode(".", $key);

                            while (count($parts) > 1) {
                                $part = array_shift($parts);

                                if (isset($array[$part]) && accessible($array[$part])) {
                                    $array = &$array[$part];
                                } else {
                                    continue 2;
                                }
                            }

                            /** @psalm-check-type-exact $original = array<array-key, mixed> */
                            unset($array[(string) array_shift($parts)]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'referenceThatWasOneBeforeTheLoopIsReboundAndUsedInTheLoop' => [
                'code' => '<?php
                    /** @param list<string> $chunks */
                    function encode(array $chunks, int $max): string {
                        $lines = [];
                        $lNo = 0;
                        $lines[$lNo] = "";
                        $currentLine = &$lines[$lNo++];
                        $lineLen = 0;
                        foreach ($chunks as $enc) {
                            if ($lineLen + strlen($enc) >= $max) {
                                $lines[$lNo] = "";
                                $currentLine = &$lines[$lNo++];
                                $lineLen = 0;
                            }
                            $currentLine .= $enc;
                            $lineLen += strlen($enc);
                        }
                        return implode("=\r\n", $lines);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedReferenceUsage'],
                'php_version' => '8.0',
            ],
            'referenceThatWasOneBeforeTheLoopIsReboundInAnIfAndAssignedInTheLoop' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function sumWithRef(array $items): int {
                        $total = 0;
                        $sub = 0;
                        $acc = &$total;
                        foreach ($items as $i) {
                            if ($i < 0) {
                                $acc = &$sub;
                            }
                            $acc = $acc + $i;
                        }
                        return $total + $sub;
                    }',
            ],
            'referenceThatWasOneBeforeTheLoopIsReboundInAnotherLoopAfterTheVariableItWasBoundToIsReleased' => [
                'code' => '<?php
                    /** @param list<int> $keys */
                    function f(array $keys): int {
                        $a = 1;
                        $b = 2;
                        $c = 3;
                        $x = 0;
                        $x = &$a;
                        foreach ($keys as $_) {
                            $x = &$b;
                        }
                        unset($a);
                        foreach ($keys as $_k) {
                            $x = &$c;
                        }
                        $x = 4;
                        return $b + $c;
                    }',
            ],
            'referenceThatWasOneBeforeTheLoopIsReboundInAnotherLoopAfterTheVariableItWasBoundToIsRebound' => [
                'code' => '<?php
                    /** @param list<int> $keys */
                    function f(array $keys): int {
                        $a = 1;
                        $b = 2;
                        $c = 3;
                        $o = 5;
                        $x = 0;
                        $x = &$a;
                        foreach ($keys as $_) {
                            $x = &$b;
                        }
                        $a = &$o;
                        foreach ($keys as $_k) {
                            $x = &$c;
                        }
                        $x = 4;
                        return $b + $c + $o;
                    }',
            ],
            'referenceThatWasOneBeforeTheLoopIsReboundInAnIfAfterTheVariableItWasBoundToIsReleased' => [
                'code' => '<?php
                    /** @param list<int> $keys */
                    function f(array $keys): int {
                        $a = 1;
                        $b = 2;
                        $c = 3;
                        $x = 0;
                        $x = &$a;
                        foreach ($keys as $_) {
                            $x = &$b;
                        }
                        unset($a);
                        if (rand(0, 1)) {
                            $x = &$c;
                        }
                        $x = 4;
                        return $b + $c;
                    }',
            ],
            'referenceThatWasOneBeforeTheIfIsReboundToTheSameTargetInBothBranches' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function both(array &$a, bool $c): void {
                        $r = &$a["x"];
                        if ($c) {
                            $r = &$a["y"];
                        } else {
                            $r = &$a["y"];
                        }
                        $r = 5;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceWalkingDownATreeInALoopThatAlwaysRunsDoesNotWriteToTheRoot' => [ // #17187
                'code' => '<?php
                    /**
                     * @param array<string, string> $flat
                     * @return array<array-key, mixed>
                     */
                    function unflatten(array $flat): array {
                        $tree = [];
                        foreach ($flat as $path => $value) {
                            $node = &$tree;
                            foreach (explode(".", $path) as $key) {
                                $node = &$node[$key];
                            }
                            $node = $value;
                            unset($node);
                        }

                        return $tree;
                    }',
            ],
            'aReferenceWalkingDownAnArrayInAForeachMayHoldSomethingElseThanAnArray' => [
                'code' => '<?php
                    /**
                     * @param array{message: string, context: array<mixed>} $record
                     * @param list<string> $keys
                     */
                    function remove(array $record, array $keys): array {
                        $node = &$record;
                        $last_key = end($keys);
                        foreach ($keys as $key) {
                            if (!is_array($node) || !isset($node[$key])) {
                                break;
                            }
                            if ($last_key === $key) {
                                unset($node[$key]);
                                break;
                            }
                            $node = &$node[$key];
                        }
                        return $record;
                    }',
            ],
            'aReferenceWalkingDownAnArrayInAWhileMayHoldSomethingElseThanAnArray' => [
                'code' => '<?php
                    /**
                     * @param array{message: string, context: array<mixed>} $record
                     * @param list<string> $keys
                     */
                    function walk(array $record, array $keys): void {
                        $node = &$record;
                        while ($key = array_shift($keys)) {
                            if (!is_array($node)) {
                                break;
                            }
                            $node = &$node[$key];
                        }
                    }',
            ],
            'aReferenceWalkingDownAnArrayMayHoldSomethingElseThanAnArrayInATernary' => [
                'code' => '<?php
                    /**
                     * @param array{message: string, context: array<mixed>} $record
                     * @param list<string> $keys
                     */
                    function walk(array $record, array $keys): void {
                        $node = &$record;
                        foreach ($keys as $key) {
                            echo is_array($node) ? "array" : "other";
                            $node = &$node[$key];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'aReferenceUnsetInATryDoesNotShareWhatTheFinallyChecks' => [
                'code' => '<?php
                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    function f(int|string|null $record): void {
                        $node = &$record;
                        try {
                            unset($node);
                            mayThrow();
                        } finally {
                            if (is_int($record)) {
                                echo "int";
                            }
                            if (is_string($record)) {
                                echo "string";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aReferenceReboundInATryWithAFinallyKeepsWhatACatchChecks' => [
                'code' => '<?php
                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    function f(int|string $record, ?int $other): int {
                        $node = &$record;
                        try {
                            if (rand(0, 1)) {
                                $node = &$other;
                            }
                            mayThrow();
                        } catch (Exception $e) {
                            if (is_int($record)) {
                                return 0;
                            }
                            return strlen($record);
                        } finally {
                            echo "done";
                        }
                        return 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceReboundInEveryBranchDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                    } elseif (rand(0, 1)) {
                        unset($r);
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundInTheOnlyBranchThatGoesOnDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        exit;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundInEveryNestedBranchDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $r = &$b;
                        } else {
                            $r = &$b;
                        }
                    } else {
                        foreach ([1, 2] as $_) {
                            $r = &$b;
                        }
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundInEveryBranchAfterAnIfThatReboundItDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                    }
                    if (rand(0, 1)) {
                        $r = &$b;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundInEveryCaseDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    switch (rand(0, 3)) {
                        case 1:
                            if (rand(0, 1)) {
                                $r = &$b;
                                break;
                            }
                            $r = &$b;
                            break;
                        default:
                            $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundInBothSidesOfATernaryDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    rand(0, 1) ? ($r = &$b) : ($r = &$b);
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundOnEveryPathOfAForeachThatAlwaysRunsDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) {
                            $r = &$b;
                            continue;
                        }
                        if (rand(0, 1)) {
                            $r = &$b;
                            break;
                        }
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundInAForThatAlwaysRunsDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    for ($i = 0; $i < 3; $i++) {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundInAWhileTrueDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    while (true) {
                        $r = &$b;
                        if (rand(0, 1)) {
                            break;
                        }
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundInADoWhileDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    do {
                        $r = &$b;
                    } while (rand(0, 1));
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
            ],
            'referenceReboundAndBoundBackInABranchWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        $r = &$a;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundAndBoundBackThroughAnotherReferenceInABranchWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        $q = &$a;
                        $r = &$q;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundAndPossiblyBoundBackByAnAndWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        rand(0, 1) && ($r = &$a);
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundAndPossiblyBoundBackByAnOrWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        rand(0, 1) || ($r = &$a);
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundInEveryBranchThenPossiblyBoundBackWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                    } else {
                        $r = &$b;
                    }
                    if (rand(0, 1)) {
                        $r = &$a;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referencePossiblyNotReboundInATryWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        try {
                            echo random_int(0, 1);
                            $r = &$b;
                        } catch (Exception $_) {
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundInATryAndBoundBackInItsFinallyWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        try {
                            $r = &$b;
                        } finally {
                            $r = &$a;
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundInEveryCaseOfASwitchWithoutDefaultWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    switch (rand(0, 3)) {
                        case 1:
                            $r = &$b;
                            break;
                        case 2:
                            $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceNotReboundBeforeABreakOfACaseWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    switch (rand(0, 3)) {
                        case 1:
                            if (rand(0, 1)) {
                                break;
                            }
                            $r = &$b;
                            break;
                        default:
                            $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceNotReboundBeforeAContinueWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) {
                            continue;
                        }
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceNotReboundBeforeABreakWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) {
                            break;
                        }
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundInTheOnlySideOfATernaryThatGoesOnDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    rand(0, 1) ? throw new Exception() : ($r = &$b);
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => '1'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceBoundBackBeforeABreakWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $r = &$b;
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) {
                            $r = &$a;
                            break;
                        }
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackBeforeAContinueWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $r = &$b;
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) {
                            $r = &$a;
                            continue;
                        }
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackInAnElseThatBreaksWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $r = &$b;
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) {
                            echo 1;
                        } else {
                            $r = &$a;
                            break;
                        }
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackInAnElseifThatBreaksWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $r = &$b;
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) {
                            echo 1;
                        } elseif (rand(0, 1)) {
                            $r = &$a;
                            break;
                        }
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackBeforeTheBreakOfACaseWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $r = &$b;
                    switch (rand(0, 3)) {
                        case 1:
                            if (rand(0, 1)) {
                                $r = &$a;
                                break;
                            }
                            break;
                        default:
                            echo 1;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackInACaseThatContinuesALoopWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $r = &$b;
                    foreach ([1, 2] as $_) {
                        switch (rand(0, 3)) {
                            case 1:
                                $r = &$a;
                                continue 2;
                            default:
                                echo 1;
                        }
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackBeforeACaughtThrowWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $r = &$b;
                    try {
                        if (rand(0, 1)) {
                            $r = &$a;
                            throw new Exception();
                        }
                    } catch (Exception $_) {
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackForAWhileInATryWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        try {
                            $r = &$a;
                            echo random_int(0, 1);
                            $r = &$b;
                        } catch (Exception $_) {
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackInTheFinallyABreakGoesThroughWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    foreach ([1, 2] as $_) {
                        try {
                            $r = &$b;
                            break;
                        } finally {
                            $r = &$a;
                        }
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackInTheFinallyTheBreakOfACaseGoesThroughWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    switch (rand(0, 1)) {
                        case 1:
                            try {
                                $r = &$b;
                                break;
                            } finally {
                                $r = &$a;
                            }
                        default:
                            $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackInTheConditionOfAnIfWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        if (rand(0, 1) && ($r = &$a)) {
                            echo 1;
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|int<0, 1>"],
            ],
            'referenceBoundBackInTheLeftOperandOfAnAndWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        rand(0, 1) && ($r = &$a) && rand(0, 1);
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|int<0, 1>"],
            ],
            'referenceBoundBackInTheLeftOperandOfAnOrWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        rand(0, 1) || ($r = &$a) || rand(0, 1);
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|int<0, 1>"],
            ],
            'referenceBoundBackInTheConditionOfAnIfWithAnOrWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        if (rand(0, 1) || ($r = &$a)) {
                            echo 1;
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|int<0, 1>"],
            ],
            'referenceBoundBackThroughAPossibleReferenceWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        if (rand(0, 1)) {
                            $q = &$a;
                        } else {
                            $q = &$b;
                        }
                        $r = &$q;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundFromTheSecondIterationWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $n = &$a;
                    do {
                        $r = &$n;
                        $n = &$b;
                    } while (rand(0, 1));
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackInTheLoopExpressionOfAForWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        for ($i = 0; $i < 2; $i++, $r = &$a) {
                            $r = &$b;
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundToTheReturnOfACallWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    function &same(int &$i): int {
                        return $i;
                    }
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &same($a);
                    } else {
                        $r = &same($a);
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|int"],
            ],
            'referenceReboundInTheLeftOperandOfAnAndDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = rand(0, 1);
                    $r = &$a;
                    if (rand(0, 1)) {
                        $c = ($r = &$b) && rand(0, 1);
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "int<0, 1>"],
            ],
            'referenceReboundInTheFirstOperandOfALongOrDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = rand(0, 1);
                    $r = &$a;
                    if (rand(0, 1)) {
                        $c = rand(0, $r = &$b) || rand(0, 1) || rand(0, 1) || rand(0, 1) || rand(0, 1);
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "int<0, 1>"],
            ],
            'referenceBoundBackInTheConditionOfADoWhileWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = rand(0, 1);
                    $r = &$a;
                    if (rand(0, 1)) {
                        do {
                            $r = &$b;
                        } while (rand(0, 1) && ($r = &$a));
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|int<0, 1>"],
            ],
            'referenceBoundBackInTheConditionOfAWhileWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = rand(0, 1);
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        while (($r = &$a) && rand(0, 1)) {
                            $r = &$b;
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|int<0, 1>"],
            ],
            'referenceBoundBackInTheFinallyTheBreakOfACaseThatEndsGoesThroughWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = rand(0, 1);
                    $b = rand(0, 1);
                    $r = &$a;
                    switch (rand(0, 1)) {
                        case 1:
                            if (rand(0, 1)) {
                                try {
                                    $r = &$b;
                                    break;
                                } finally {
                                    $r = &$a;
                                }
                            }
                            exit;
                        default:
                            $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|int<0, 1>"],
            ],
            'referenceBoundBackInTheFinallyOfATryThatIsTheWholeCaseWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = "a";
                    $b = "b";
                    $r = &$a;
                    switch (rand(0, 1)) {
                        default:
                            try {
                                $r = &$b;
                                if (rand(0, 1)) {
                                    break;
                                }
                            } finally {
                                $r = &$a;
                            }
                            exit;
                    }
                    $r = 5;
                    echo $b;',
                'assertions' => ['$a===' => '5'],
            ],
            'referenceSwappedTwiceInALoopWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $q = &$b;
                    while (rand(0, 1)) {
                        $t = &$r;
                        $r = &$q;
                        $q = &$t;
                        unset($t);
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1|2"],
            ],
            'referenceBoundToAnotherOneThatTheLoopRebindsWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $q = &$b;
                    foreach ([1, 2] as $_) {
                        $r = &$q;
                        $q = &$a;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1|2"],
            ],
            'referenceBoundToAnotherOneThatTheLoopRebindsWritesToTheVariableOfTheSameTypeItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 1;
                    $r = &$a;
                    $q = &$b;
                    foreach ([1, 2] as $_) {
                        $r = &$q;
                        $q = &$a;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceSwappedInADoWhileWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    $q = &$b;
                    do {
                        $t = &$r;
                        $r = &$q;
                        $q = &$t;
                        unset($t);
                    } while (rand(0, 1));
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1|2"],
            ],
            'referencesRotatedInALoopWriteToTheVariableTheyWereBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $c = 3;
                    $r = &$a;
                    $q = &$b;
                    $s = &$c;
                    foreach ([1, 2, 3] as $_) {
                        $t = &$r;
                        $r = &$q;
                        $q = &$s;
                        $s = &$t;
                        unset($t);
                    }
                    $r = "x";
                    echo $b . $c;',
                'assertions' => ['$a===' => "'x'|1|2|3"],
            ],
            'referenceBoundToAnotherOneThatAContinueRebindsWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        $q = &$b;
                        while (rand(0, 1)) {
                            $r = &$q;
                            if (rand(0, 1)) {
                                $q = &$a;
                                continue;
                            }
                            $q = &$b;
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackThroughAReferenceWhoseTargetWasUnsetWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        $q = &$a;
                        $s = &$q;
                        unset($q);
                        $r = &$s;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackThroughAReferenceWhoseTargetWasReboundWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        $q = &$a;
                        $s = &$q;
                        $q = &$b;
                        $r = &$s;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundBackThroughAReferenceWhoseTargetWasBoundToACallWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    function &same(int &$i): int {
                        return $i;
                    }
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        $q = &$a;
                        $s = &$q;
                        $q = &same($b);
                        $r = &$s;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceBoundToTheItemsOfAForeachWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        $l = [1];
                        $l[0] = &$a;
                        foreach ($l as &$r) {
                            echo 1;
                        }
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'foreachByReferenceDoesNotWriteToTheVariableItsValueWasBoundTo' => [
                'code' => '<?php
                    $a = "a";
                    $r = &$a;
                    foreach ([1, 2] as &$r) {
                        $r = 3;
                        $in_the_loop = $a;
                    }

                    $b = "b";
                    $s = &$b;
                    /** @var list<int> $list */
                    $list = [];
                    foreach ($list as &$s) {
                        $s = 3;
                    }
                    unset($s);

                    $t = "t";
                    $c = &$t;
                    foreach ([1, 2] as &$t) {
                        $t = 3;
                    }',
                'assertions' => [
                    '$a===' => "'a'",
                    '$in_the_loop===' => "'a'",
                    '$b===' => "'b'",
                    '$c===' => "'t'",
                ],
            ],
            'referenceBoundToADestructuredItemWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $r = &$b;
                        $l = [1];
                        $l[0] = &$a;
                        [&$r] = $l;
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'variableReboundInEveryBranchIsNotWrittenToThroughTheReferencesToIt' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $a = &$b;
                    } else {
                        $a = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "2"],
            ],
            'referenceReboundInTheLeftOperandOfAnOrDoesNotWriteToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    if (rand(0, 1)) {
                        $c = rand(0, $r = &$b) || rand(0, 1);
                    } else {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "1"],
            ],
            'referenceReboundInALoopThatMayNotRunWritesToTheVariableItWasBoundTo' => [
                'code' => '<?php
                    $a = 1;
                    $b = 2;
                    $r = &$a;
                    while (rand(0, 1)) {
                        $r = &$b;
                    }
                    $r = "x";
                    echo $b;',
                'assertions' => ['$a===' => "'x'|1"],
            ],
            'referenceReboundToAnItemInATryDoesNotWriteToTheArrayItWasBoundTo' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, string $value): void {
                        $cursor = &$data;

                        try {
                            $cursor = &$cursor[$key];
                            $cursor = $value;
                        } catch (Exception $e) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceReboundToAnItemInATernaryDoesNotWriteToTheArrayItWasBoundTo' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, string $value, bool $nested): void {
                        $cursor = &$data;
                        $nested ? [$cursor = &$cursor[$key], $cursor = $value] : null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceThatWasOneBeforeTheIfIsReboundAndWrittenToAfterItWithACompatibleType' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, bool $nested): void {
                        $cursor = &$data;

                        if ($nested) {
                            $cursor = &$cursor[$key];
                        }

                        $cursor = ["x" => 1];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceReboundAfterTheIfThatReboundItIsNoLongerBoundToTheVariableBefore' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, string $value, bool $nested): void {
                        $cursor = &$data;

                        if ($nested) {
                            $cursor = &$cursor[$key];
                        }

                        $other = [];
                        $cursor = &$other;
                        $cursor = $value;
                        echo $other;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceReboundToAnItemInAnIfDoesNotWriteToTheArrayItWasBoundTo' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, string $value, bool $nested): void {
                        $cursor = &$data;

                        if ($nested) {
                            $cursor = &$cursor[$key];
                            $cursor = $value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceReboundToAnItemBeforeABreakDoesNotWriteToTheArrayItWasBoundTo' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $data
                     * @param list<string> $path
                     */
                    function rebindThenBreak(array &$data, array $path, string $value): void {
                        $cursor = &$data;

                        foreach ($path as $key) {
                            if ($key === "stop") {
                                $cursor = &$cursor[$key];
                                $cursor = $value;
                                break;
                            }
                        }
                    }

                    /**
                     * @param array<string, mixed> $data
                     * @param list<list<string>> $paths
                     */
                    function rebindThenBreakTwoLoops(array &$data, array $paths, string $value): void {
                        $cursor = &$data;

                        foreach ($paths as $path) {
                            foreach ($path as $key) {
                                $cursor = &$cursor[$key];
                                $cursor = $value;
                                break 2;
                            }
                        }
                    }

                    /**
                     * @param array<string, mixed> $data
                     * @param list<string> $path
                     */
                    function rebindThenBreakOutOfASwitchAndALoop(array &$data, array $path, string $value): void {
                        $cursor = &$data;

                        foreach ($path as $key) {
                            switch ($key) {
                                case "stop":
                                    $cursor = &$cursor[$key];
                                    $cursor = $value;
                                    break 2;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceReboundToAnItemInASwitchCaseDoesNotWriteToTheArrayItWasBoundTo' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function inACase(array &$data, string $key, string $value): void {
                        $cursor = &$data;

                        switch ($key) {
                            case "nested":
                                $cursor = &$cursor[$key];
                                $cursor = $value;
                                break;
                        }
                    }

                    /** @param array<string, mixed> $data */
                    function beforeABreakInACase(array &$data, string $key, string $value, bool $nested): void {
                        $cursor = &$data;

                        switch ($key) {
                            case "nested":
                                if ($nested) {
                                    $cursor = &$cursor[$key];
                                    $cursor = $value;
                                    break;
                                }

                                echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceReboundToAnItemInAnElseDoesNotWriteToTheArrayItWasBoundTo' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, string $value, bool $flat): void {
                        $cursor = &$data;

                        if ($flat) {
                            echo 1;
                        } else {
                            $cursor = &$cursor[$key];
                            $cursor = $value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'referenceToAnOffsetForgottenInABranchStaysBound' => [
                'code' => '<?php
                    function f(bool $c, string $k, string $j): int {
                        $a = [$k => ["links" => []]];
                        $r = &$a[$k]["links"];
                        if ($c) {
                            $k = $j;
                        }
                        if ($c) {
                            return count($r);
                        }
                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentThroughAReferenceForgetsTheOffsetsOfTheReferencedArray' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function f(array $a, string $k): void {
                        $r = &$a;
                        if (is_int($a[$k])) {
                            $r = [$k => "s"];
                            $u = $a[$k];
                            /** @psalm-check-type-exact $u = \'s\' */
                        }
                    }

                    final class O {
                        public ?int $p = null;
                    }

                    function g(O $o, bool $c): void {
                        $r = &$o;
                        if ($o->p !== null) {
                            if ($c) {
                                $r = new O();
                            }
                            $t = $o->p;
                            /** @psalm-check-type-exact $t = int|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
                'php_version' => '8.0',
            ],
            'referenceToAnItemStaysBoundAfterAnIfAssertingOnTheArray' => [
                'code' => '<?php
                    $a = rand(0, 1) ? ["x" => 1] : ["x" => 1, "y" => 2];
                    $r = &$a["x"];

                    if (isset($a["y"])) {
                        echo 1;
                    }

                    $r = "s";',
                'assertions' => [
                    '$a[\'x\']===' => '\'s\'',
                ],
            ],
            'referenceToAnItemStaysBoundAfterAnElseifAssertingOnTheArray' => [
                'code' => '<?php
                    $a = rand(0, 1) ? ["x" => 1] : ["x" => 1, "y" => 2];
                    $r = &$a["x"];

                    if (rand(0, 1)) {
                        echo 1;
                    } elseif (isset($a["y"])) {
                        echo 2;
                    }

                    $r = "s";',
                'assertions' => [
                    '$a[\'x\']===' => '\'s\'',
                ],
            ],
            'referenceToAnItemStaysBoundAfterAnElseAssertingOnTheArray' => [
                'code' => '<?php
                    $a = rand(0, 1) ? ["x" => 1] : ["x" => 1, "y" => 2];
                    $r = &$a["x"];

                    if (!isset($a["y"])) {
                        echo 1;
                    } else {
                        echo 2;
                    }

                    $r = "s";',
                'assertions' => [
                    '$a[\'x\']===' => '\'s\'',
                ],
            ],
            'writeThroughAReferenceToTheItemUnderAKeyThatIsAnArrayItemChangesTheItem' => [
                'code' => '<?php
                    /**
                     * @param array<string, int|string> $a
                     * @param array{k: string} $d
                     */
                    function f(array $a, array $d): int {
                        $r = &$a[$d["k"]];
                        $r = 1;
                        return $a[$d["k"]];
                    }',
            ],
            'dynamicArrayOffsetReferenceCanBeConditionallySet' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $form */
                    function hasReference(array &$form, string $identifier): bool {
                        if (isset($form[$identifier])) {
                            $field = &$form[$identifier];
                        } elseif (isset($form[$identifier . '_wrapper'])) {
                            $field = &$form[$identifier . '_wrapper'];
                        }

                        if (isset($field)) {
                            return true;
                        }

                        return false;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnsupportedReferenceUsage'],
            ],
            'returnedReferenceAssignmentFromInstanceMethod' => [
                'code' => <<<'PHP'
                    <?php
                    final class InstanceReferenceStore {
                        public string $value = '';

                        /** @psalm-suppress MissingReturnType */
                        public function &getReference() {
                            return $this->value;
                        }
                    }

                    function assignThroughInstanceReference(InstanceReferenceStore $store, string $value): void {
                        $reference = &$store->getReference();
                        $reference = $value;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'UnsupportedPropertyReferenceUsage'],
            ],
            'returnedReferenceAssignmentFromStaticMethod' => [
                'code' => <<<'PHP'
                    <?php
                    final class StaticReferenceStore {
                        public static string $value = '';

                        /** @psalm-suppress MissingReturnType */
                        public static function &getReference() {
                            return self::$value;
                        }
                    }

                    function assignThroughStaticReference(string $value): void {
                        $reference = &StaticReferenceStore::getReference();
                        $reference = $value;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'returnedReferenceAssignmentRespectsNamedVarAnnotation' => [
                'code' => <<<'PHP'
                    <?php
                    function &getUnionReference(): int|string {
                        /** @var string $value */
                        static $value = 'text';
                        return $value;
                    }

                    function useNarrowedReturnedReference(): void {
                        /** @var string $reference */
                        $reference = &getUnionReference();
                        /** @psalm-check-type-exact $reference = string */
                        echo strlen($reference);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnedReferenceAssignmentInvalidatesCachedOffsets' => [
                'code' => <<<'PHP'
                    <?php
                    final class ReferenceArray {
                        /** @var array{key: string} */
                        public static array $values = ['key' => 'text'];
                    }

                    /** @return array{key: string} */
                    function &arrayReference(): array {
                        return ReferenceArray::$values;
                    }

                    function getReferenceValue(): string {
                        $values = ['key' => 42];
                        $previousValue = $values['key'];
                        $values = &arrayReference();
                        return $values['key'];
                    }
                    PHP,
            ],
            'dontCrashOnReferenceToMixedVariableArrayOffset' => [
                'code' => '<?php
                    function func(&$a): void
                    {
                        $_ = &$a["f"];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MissingParamType'],
            ],
            'dontCrashOnReferenceToArrayUnknownOffset' => [
                'code' => '<?php
                    function func(array &$a): void
                    {
                        $_ = &$a["f"];
                    }
                ',
                'assertions' => [],
            ],
            'dontCrashOnReferenceToArrayMixedOffset' => [
                'code' => '<?php
                    /** @param array{f: mixed} $a */
                    function func(array &$a): void
                    {
                        $_ = &$a["f"];
                    }
                ',
                'assertions' => [],
            ],
            'allowDocblockTypingOtherVariable' => [
                'code' => '<?php
                    $a = 1;
                    /** @var string $a */
                    $b = &$a;
                ',
                'assertions' => [
                    '$b' => 'string',
                ],
            ],
            'referenceToArrayVariableOffsetDoesntCrashWhenOffsetVariableChangesDueToReconciliation' => [
                'code' => '<?php
                    $a = "a";
                    $b = false;
                    $doesNotMatter = ["a" => ["id" => 1]];
                    $reference = &$doesNotMatter[$a];
                    /** @psalm-suppress TypeDoesNotContainType */
                    $result = ($a === "not-a" && ($b || false));
                ',
                'assertions' => [
                    '$reference===' => 'array{id: 1}',
                ],
            ],
            'multipleReferencesToArrayVariableOffsetThatChangesDueToReconciliation' => [
                'code' => '<?php
                    $a = "a";
                    $b = false;
                    $doesNotMatter = ["a" => ["id" => 1]];
                    $reference1 = &$doesNotMatter[$a];
                    $reference2 = &$doesNotMatter[$a];
                    /** @psalm-suppress TypeDoesNotContainType */
                    $result = ($a === "not-a" && ($b || false));
                    $reference1["id"] = 2;
                ',
                'assertions' => [
                    '$reference1===' => 'array{id: 2}',
                    '$reference2===' => 'array{id: 2}',
                ],
            ],
            'parameterBoundToASuperglobalInABranchIsDefined' => [
                'code' => '<?php
                    function f(?array $session = null): void {
                        if (null === $session) {
                            $session = &$_SESSION;
                        }
                        $session["a"] = 1;
                    }',
            ],
            'referenceToAPossiblyUndefinedVariableDefinesBothAsNull' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $a = 1;
                    }
                    $b = &$a;
                    $c = $a;
                    $d = $b;',
                'assertions' => [
                    '$c===' => '1|null',
                    '$d===' => '1|null',
                ],
            ],
            'referenceToAVariableDefinedInATryDefinesIt' => [
                'code' => '<?php
                    function f(): string {
                        try {
                            $a = (string) rand(0, 1);
                        } catch (Exception $e) {
                        }
                        $b = &$a;
                        return (string) $a;
                    }',
            ],
            'referenceReboundBeforeABreakInALoopIsDefined' => [
                'code' => '<?php
                    /** @param list<string> $parts */
                    function f(array &$tree, array $parts): void {
                        $elem = &$tree;
                        foreach ($parts as $part) {
                            if (isset($elem[$part])) {
                                $elem = &$elem["x"];
                                break;
                            }
                            $elem = &$elem[$part];
                        }
                        if (is_string($elem)) {
                            echo $elem;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedArrayOffset', 'MixedArrayAccess', 'PossiblyNullArrayAccess'],
            ],
            'referenceToOffsetOfPossiblyNullArrayCreatesTheArray' => [
                'code' => '<?php
                    function f(?array $a): array {
                        $r = &$a["k"];
                        $r = 1;
                        return $a;
                    }',
            ],
            'referenceToOffsetOfPossiblyNullArrayInATree' => [
                'code' => '<?php
                    /** @param array<string, array<string, int>|null> $tree */
                    function f(array $tree, string $a, string $b): void {
                        $elem = &$tree[$a];
                        $leaf = &$elem[$b];
                        $leaf = 1;
                    }',
            ],
            'referenceToOffsetOfPossiblyNullTypedArray' => [
                'code' => '<?php
                    /** @return array<string, int>|null */
                    function get(): ?array {
                        return rand(0, 1) ? ["a" => 1] : null;
                    }

                    $a = get();
                    $r = &$a["k"];',
                'assertions' => [
                    '$a===' => 'array<string, int>',
                    '$r===' => 'int|null',
                ],
            ],
            'referenceToOffsetOfNullCreatesTheArray' => [
                'code' => '<?php
                    $a = null;
                    $r = &$a["k"];',
                'assertions' => [
                    '$a===' => 'array{k: null, ...<array-key, mixed>}',
                ],
            ],
            'referenceToOffsetOfPossiblyNullArrayWrittenThrough' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|null $a
                     * @return array<string, int>
                     */
                    function f(?array $a, string $k): array {
                        $r = &$a[$k];
                        $r = 1;
                        return $a;
                    }',
            ],
            'referenceToOffsetOfEmptyArrayGroupsItems' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $items
                     * @return array<string, list<int>>
                     */
                    function group(array $items): array {
                        $groups = [];
                        foreach ($items as $key => $item) {
                            $group = &$groups[$key];
                            $group[] = $item;
                        }
                        return $groups;
                    }',
            ],
            'referenceToOffsetOfEmptyArrayWithComputedKey' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $items
                     * @return array<string, list<int>>
                     */
                    function group(array $items): array {
                        $groups = [];
                        foreach ($items as $key => $item) {
                            $group = &$groups[strtolower($key)];
                            $group[] = $item;
                        }
                        return $groups;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedReferenceUsage'],
            ],
            'referenceToMissingKeyOfShape' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["y"];',
                'assertions' => [
                    '$r===' => 'null',
                ],
            ],
            'referenceToOptionalKeyIsCreatedAsNull' => [
                'code' => '<?php
                    /** @return array{x?: int} */
                    function get(): array {
                        return rand(0, 1) ? ["x" => 1] : [];
                    }

                    $a = get();
                    $r = &$a["x"];',
                'assertions' => [
                    '$r===' => 'int|null',
                ],
            ],
            'referenceToNestedOffsetOfPossiblyNullItem' => [
                'code' => '<?php
                    /** @return array{k?: array{l: int}|null} */
                    function get(): array {
                        return [];
                    }

                    $a = get();
                    $r = &$a["k"]["l"];',
                'assertions' => [
                    '$r===' => 'int|null',
                ],
            ],
            'referenceToOffsetOfPossiblyNullProperty' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, int>|null */
                        public ?array $p = null;

                        public function m(): void {
                            $r = &$this->p["x"];
                            $r = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidPropertyAssignmentValue'],
            ],
            'itemOfAReferenceToAPropertyIsForgottenByACallWritingTheProperty' => [
                'code' => '<?php
                    final class T {
                        /** @var array<string, list<int>> */
                        public array $own = [];

                        public function read(): void {
                            $this->own["ifd"][] = 1;
                        }

                        public function sameMethod(): void {
                            $own = &$this->own;
                            $own["ifd"] = [];
                            $this->read();

                            if ($own["ifd"]) {
                                echo "filled";
                            }
                        }

                        public function possibleCall(bool $b): void {
                            $own = &$this->own;
                            $own["ifd"] = [];

                            if ($b) {
                                $this->read();
                            }

                            if ($own["ifd"]) {
                                echo "filled";
                            }
                        }
                    }

                    $t = new T();
                    $own = &$t->own;
                    $own["ifd"] = [];
                    $t->read();

                    if ($own["ifd"]) {
                        echo "filled";
                    }',
            ],
            'itemOfAReferenceToAStaticPropertyIsForgottenByACallWritingTheProperty' => [
                'code' => '<?php
                    final class T {
                        /** @var array<string, list<int>> */
                        public static array $own = [];

                        public static function read(): void {
                            self::$own["ifd"][] = 1;
                        }

                        public static function run(): void {
                            $own = &self::$own;
                            $own["ifd"] = [];
                            self::read();

                            if ($own["ifd"]) {
                                echo "filled";
                            }
                        }
                    }',
            ],
            'itemOfAReferenceToAPropertyStaysBoundToAnotherVariableAfterACall' => [
                'code' => '<?php
                    final class T {
                        /** @var array<string, list<int>> */
                        public array $own = [];

                        public function read(): void {
                            $this->own["ifd"][] = 1;
                        }

                        /** @return list<int> */
                        public function variableBoundToTheItem(): array {
                            $own = &$this->own;
                            $own["ifd"] = [1];
                            $ifd = &$own["ifd"];
                            $this->read();

                            return $ifd;
                        }

                        public function itemBoundToTheVariable(): void {
                            $own = &$this->own;
                            $bound = [];
                            $own["x"] = &$bound;
                            $this->read();
                            $own["x"] = [2];
                            /** @psalm-check-type-exact $bound = list{2} */;
                        }
                    }',
            ],
            'walkOfAPropertyByReferenceWithCallsWritingIt' => [
                'code' => '<?php
                    final class Node {
                        public ?Node $next = null;

                        public function cut(): void {
                            $this->next = null;
                        }

                        public function walk(): void {
                            $node = &$this->next;

                            while ($node !== null) {
                                $node = &$node->next;
                                $this->cut();
                            }
                        }
                    }',
            ],
            'referenceToOffsetOfNullPropertyMakesItAnArray' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, int|null>|null */
                        public ?array $p = null;
                        /** @var array<string, int|null>|null */
                        public static ?array $s = null;

                        public function m(): int {
                            $r = &$this->p["x"];
                            $r = 1;
                            $t = &self::$s["x"];
                            $t = 1;
                            return count($this->p) + count(self::$s);
                        }
                    }',
            ],
            'referenceToDefinedKeyKeepsTheShape' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];',
                'assertions' => [
                    '$a===' => 'array{x: 1}',
                ],
            ],
            'referenceToListItemKeepsTheList' => [
                'code' => '<?php
                    /** @return list<int> */
                    function get(): array {
                        return [];
                    }

                    $l = get();
                    $r = &$l[0];',
                'assertions' => [
                    '$l===' => 'list<int>',
                ],
            ],
            'referenceToOffsetOfPossiblyNullArrayInABranch' => [
                'code' => '<?php
                    /** @return array<string, int>|null */
                    function get(): ?array {
                        return null;
                    }

                    $a = get();
                    if (rand(0, 1)) {
                        $r = &$a["k"];
                    }',
                'assertions' => [
                    '$a===' => 'array<string, int>|null',
                ],
            ],
            'writeThroughAReferenceInAnIfIsCombinedAfterIt' => [
                'code' => '<?php
                    $w = 1;
                    $v = &$w;
                    if (rand(0, 1)) {
                        $v = "a";
                    }',
                'assertions' => [
                    '$w===' => "'a'|1",
                ],
            ],
            'writeThroughAReferenceInALoopIsCombinedAfterIt' => [
                'code' => '<?php
                    $w = 1;
                    $v = &$w;
                    while (rand(0, 1)) {
                        if ($v === 1) {
                            continue;
                        }
                        $v = "a";
                    }',
                'assertions' => [
                    '$w===' => "'a'|1",
                ],
            ],
            'referenceBoundInConditionToAnOffsetOfUnknownKeyMayBeNull' => [
                'code' => '<?php
                    /** @param null $n */
                    function takesNull($n): void {}

                    /** @param array<string, int> $cache */
                    function f(array $cache, string $k): int {
                        if (null === $x = &$cache[$k]) {
                            takesNull($x);
                            $x = 5;
                        }
                        return $x;
                    }',
            ],
            'referenceToStaticPropertyItemOfUnknownKeyBoundInConditionMayBeNull' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, list<int>> */
                        private static array $cache = [];

                        /** @return list<int> */
                        public static function get(string $k): array {
                            if (null === $x = &self::$cache[$k]) {
                                $x = [1, 2];
                            }
                            return $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidPropertyAssignmentValue'],
            ],
            'referenceBoundInConditionToAnOffsetKnownToBeUnsetMayBeNull' => [
                'code' => '<?php
                    /** @param null $n */
                    function takesNull($n): void {}

                    /** @param array<string, int> $a */
                    function f(array $a, string $k): int {
                        if (!isset($a[$k])) {
                            if (null === $x = &$a[$k]) {
                                takesNull($x);
                                $x = 1;
                            }
                            return $x;
                        }
                        return 0;
                    }',
            ],
            'referenceBoundInAStatementToAnOffsetKnownToBeUnsetMayBeNull' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a, string $k): int {
                        if (!array_key_exists($k, $a)) {
                            $x = &$a[$k];
                            if (null === $x) {
                                $x = 1;
                            }
                            return $x;
                        }
                        return 0;
                    }',
            ],
            'referenceBoundInConditionToAnOffsetOfRequiredLiteralKeysIsSet' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: int} $s
                     * @param "a"|"b" $k
                     */
                    function f(array $s, string $k): int {
                        if (($x = &$s[$k]) > 0) {
                            return $x;
                        }
                        return $x;
                    }',
            ],
            'referenceBoundToAnOffsetOfUnknownKeyOutsideAConditionIsTakenAsSet' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a, string $k): int {
                        return $x = &$a[$k];
                    }',
            ],
            'referenceBoundInAStatementToAnOffsetOfUnknownKeyMayBeComparedToNull' => [
                'code' => '<?php
                    /** @param array<string, int> $cache */
                    function local(array $cache, string $k): int {
                        $x = &$cache[$k];
                        if (null === $x) {
                            $x = 5;
                        }
                        return $x;
                    }

                    /** @param array<string, array<string, int>> $cache */
                    function nested(array $cache, string $k, string $j): int {
                        $x = &$cache[$k][$j];
                        if (null === $x) {
                            $x = 5;
                        }
                        return $x;
                    }',
            ],
            'referenceBoundInAStatementToAPropertyItemOfUnknownKeyMayBeComparedToNull' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, int> */
                        private array $cache = [];

                        public function get(string $k): int {
                            $x = &$this->cache[$k];
                            if (null === $x) {
                                $x = 5;
                            }
                            return $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidPropertyAssignmentValue'],
            ],
            'referenceBoundToAnArrayAccessOffsetTakesWhatOffsetGetReturns' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class C implements ArrayAccess {
                        private int $v = 1;

                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        public function &offsetGet(mixed $offset): int {
                            return $this->v;
                        }

                        public function offsetSet(mixed $offset, mixed $value): void {}

                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(C $c): int {
                        $r = &$c["x"];
                        /** @psalm-check-type-exact $r = int */
                        return $r;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'referenceBoundInAStatementToAnOffsetOfUnknownKeyIsTakenAsSet' => [
                'code' => '<?php
                    /** @param array<string, int> $arr */
                    function f(array $arr): array {
                        foreach ($arr as $k => $_) {
                            $r = &$arr[$k];
                            $r += 1;
                        }
                        return $arr;
                    }',
            ],
            'referenceBoundInAStatementToAnOffsetOfUnknownKeyIsNotARiskyTruthyOperand' => [
                'code' => '<?php
                    /** @param array<string, string> $arr */
                    function f(array $arr): int {
                        $n = 0;
                        foreach ($arr as $k => $_) {
                            $r = &$arr[$k];
                            if ($r) {
                                $n++;
                            }
                        }
                        return $n;
                    }

                    /** @param array<string, string> $arr */
                    function g(array $arr, string $k): bool {
                        $r = &$arr[$k];
                        return !$r;
                    }

                    /** @param array<string, string> $arr */
                    function h(array $arr, string $k): bool {
                        $r = &$arr[$k];
                        return empty($r);
                    }

                    /** @param array<string, string> $arr */
                    function i(array $arr, string $k): bool {
                        $r = &$arr[$k];
                        $s = &$r;
                        return !$s;
                    }',
            ],
            'referenceBoundInConditionIsNarrowedByNotIdenticalNull' => [
                'code' => '<?php
                    /** @param array<string, list<int>|null> $arr */
                    function f(array $arr, string $k): int {
                        if (null !== $v = &$arr[$k]) {
                            return count($v);
                        }
                        return 0;
                    }',
            ],
            'referenceBoundInConditionIsNarrowedAfterAnIdenticalNullThatReturns' => [
                'code' => '<?php
                    /** @param array<string, list<int>|null> $arr */
                    function f(array $arr, string $k): int {
                        $v = null;
                        if (null === $v = &$arr[$k]) {
                            return 0;
                        }
                        return count($v);
                    }',
            ],
            'referenceBoundInConditionIsNullInTheElse' => [
                'code' => '<?php
                    /** @param null $n */
                    function takesNull($n): void {}

                    /** @param array<string, list<int>|null> $arr */
                    function f(array $arr, string $k): int {
                        $v = 5;
                        if (null !== $v = &$arr[$k]) {
                            return count($v);
                        } else {
                            takesNull($v);
                            return 0;
                        }
                    }',
            ],
            'referenceBoundInConditionIsNarrowedByTruthiness' => [
                'code' => '<?php
                    /** @param array<string, non-empty-list<int>|null> $arr */
                    function f(array $arr, string $k): int {
                        if ($v = &$arr[$k]) {
                            return count($v);
                        }
                        return 0;
                    }',
            ],
            'referenceBoundInConditionIsNarrowedAfterAFalsinessThatReturns' => [
                'code' => '<?php
                    /** @param array<string, non-empty-list<int>|null> $arr */
                    function f(array $arr, string $k): int {
                        if (!$v = &$arr[$k]) {
                            return 0;
                        }
                        return count($v);
                    }',
            ],
            'referenceNarrowedInAnIfIsNotNarrowedInTheElse' => [
                'code' => '<?php
                    function f(?int $w): int {
                        $v = &$w;
                        if ($v) {
                            return 1;
                        } else {
                            if ($v === 0) {
                                return 2;
                            }
                            return 3;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'referenceNarrowedInAnIfThatReturnsIsNotNarrowedAfterIt' => [
                'code' => '<?php
                    /** @param list<int>|null $w */
                    function f($w): int {
                        $v = &$w;
                        if (!$v) {
                            return 0;
                        }
                        return count($v);
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'referenceBoundInConditionIsNarrowedByAnAssertingFunction' => [
                'code' => '<?php
                    /** @param array<string, int|string> $arr */
                    function f(array $arr, string $k): int {
                        if (is_int($v = &$arr[$k])) {
                            return $v;
                        }
                        return 0;
                    }',
            ],
            'referenceBoundInConditionIsNarrowedByAComparison' => [
                'code' => '<?php
                    /** @param array<string, int|null> $arr */
                    function f(array $arr, string $k): int {
                        if (($v = &$arr[$k]) > 0) {
                            return $v;
                        }
                        return 0;
                    }',
            ],
            'referenceBoundInConditionIsNarrowedInTheRightOperandOfAnd' => [
                'code' => '<?php
                    /** @param array<string, list<int>|null> $arr */
                    function f(array $arr, string $k): int {
                        if (null !== ($v = &$arr[$k]) && [] !== $v) {
                            return count($v);
                        }
                        return 0;
                    }',
            ],
            'referenceBoundInConditionIsNarrowedInATernary' => [
                'code' => '<?php
                    /** @param array<string, int|null> $arr */
                    function f(array $arr, string $k): int {
                        return ($v = &$arr[$k]) !== null ? $v : 0;
                    }',
            ],
            'referenceBoundInLoopConditionIsNarrowedInTheBody' => [
                'code' => '<?php
                    /** @param array<string, int|null> $arr */
                    function f(array $arr, string $k): int {
                        $t = 0;
                        while (null !== $v = &$arr[$k]) {
                            $t += $v;
                            $arr[$k] = null;
                        }
                        return $t;
                    }',
            ],
            'referenceToStaticPropertyItemBoundInConditionIsNarrowed' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, list<int>|null> */
                        private static array $cache = [];

                        /** @return list<int> */
                        public static function get(string $k): array {
                            if (null === $x = &self::$cache[$k]) {
                                $x = [1, 2];
                            }
                            return $x;
                        }

                        public static function count(string $k): int {
                            if (null !== $x = &self::$cache[$k]) {
                                return count($x);
                            }
                            return 0;
                        }
                    }',
            ],
            'writeAfterLoopReachesItemsBoundUnderLoopKey' => [ // #14206
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $out = [];
                    foreach ($keys as $k) {
                        $out[$k] = &$x;
                    }
                    $x = "z";
                ',
                'assertions' => [
                    '$out===' => 'array<string, \'z\'|1>',
                ],
            ],
            'writeAfterIfReachesItemBoundInIt' => [
                'code' => '<?php
                    $x = 1;
                    $out = ["b" => true];
                    if (rand(0, 1)) {
                        $out["a"] = &$x;
                    }
                    $x = "z";
                ',
                'assertions' => [
                    '$out===' => 'array{a?: \'z\'|1, b: true}',
                ],
            ],
            'writeAfterSwitchReachesItemBoundInACase' => [
                'code' => '<?php
                    /** @var string */
                    $k = "";
                    $x = 1;
                    $out = [];
                    switch (rand(0, 2)) {
                        case 1:
                            $out[$k] = &$x;
                            break;
                        default:
                            echo "d";
                    }
                    $x = "z";
                ',
                'assertions' => [
                    '$out===' => 'array<string, \'z\'|1>',
                ],
            ],
            'writeAfterTernaryReachesVariableBoundInABranch' => [
                'code' => '<?php
                    $x = 1;
                    $r = 0;
                    rand(0, 1) ? ($r = &$x) : null;
                    $x = "z";
                ',
                'assertions' => [
                    '$r===' => '\'z\'|0|1',
                ],
            ],
            'writeAfterMatchReachesVariableBoundInAnArm' => [
                'code' => '<?php
                    $x = 1;
                    $r = 0;
                    match (rand(0, 2)) {
                        1 => $r = &$x,
                        default => null,
                    };
                    $x = "z";
                ',
                'assertions' => [
                    '$r===' => '\'z\'|0|1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeAfterSwitchReachesVariableBoundBeforeTheBreakOfACase' => [
                'code' => '<?php
                    $x = 1;
                    $r = 0;
                    switch (rand(0, 2)) {
                        case 1:
                            if (rand(0, 1)) {
                                $r = &$x;
                                break;
                            }
                            return;
                        default:
                            echo "d";
                    }
                    $x = "z";
                ',
                'assertions' => [
                    '$r===' => '\'z\'|0|1',
                ],
            ],
            'writeAfterTernaryReachesVariableBoundInTheOnlyBranchThatCompletes' => [
                'code' => '<?php
                    $x = 1;
                    $r = 0;
                    $v = rand(0, 1) ? ($r = &$x) : throw new Exception();
                    $x = "z";
                ',
                'assertions' => [
                    '$r===' => '\'z\'|1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeAfterMatchReachesVariableBoundInTheOnlyArmThatCompletes' => [
                'code' => '<?php
                    $x = 1;
                    $r = 0;
                    $v = match (rand(0, 2)) {
                        1 => ($r = &$x),
                        default => throw new Exception(),
                    };
                    $x = "z";
                ',
                'assertions' => [
                    '$r===' => '\'z\'|1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeAfterLoopReachesVariableBoundInIt' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $r = 0;
                    foreach ($keys as $_k) {
                        $r = &$x;
                    }
                    $x = "z";
                ',
                'assertions' => [
                    '$r===' => '\'z\'|0|1',
                ],
            ],
            'writeAfterIfElseReachesVariableBoundInBothBranches' => [
                'code' => '<?php
                    $x = 1;
                    $y = 2;
                    if (rand(0, 1)) {
                        $r = &$x;
                    } else {
                        $r = &$y;
                    }
                    $x = "z";
                ',
                'assertions' => [
                    '$r===' => '\'z\'|1|2',
                ],
            ],
            'writeToItemAfterLoopReachesVariableBoundToIt' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $out = [];
                    foreach ($keys as $_k) {
                        $out["a"] = &$x;
                    }
                    $out["a"] = "z";
                ',
                'assertions' => [
                    '$x===' => '\'z\'|1',
                ],
            ],
            'writeAfterLoopReachesItemBoundToVariableInIt' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $out = ["a" => 1];
                    $r = 0;
                    foreach ($keys as $_k) {
                        $r = &$out["a"];
                    }
                    /** @psalm-suppress ReferenceReusedFromConfusingScope */
                    $r = "z";
                ',
                'assertions' => [
                    '$out===' => 'array{a: \'z\'|1}',
                ],
            ],
            'writeAfterLoopReachesNestedItemsBoundUnderLoopKey' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $out = ["n" => ["m" => true]];
                    foreach ($keys as $k) {
                        $out["n"][$k] = &$x;
                    }
                    $x = "z";
                ',
                'assertions' => [
                    '$out===' => 'array{n: array{m: \'z\'|1|true, ...<string, \'z\'|1>}}',
                ],
            ],
            'writeAfterLoopReachesItemsBoundInNestedIf' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $out = [];
                    foreach ($keys as $k) {
                        if (rand(0, 1)) {
                            $out[$k] = &$x;
                        }
                    }
                    $x = "z";
                ',
                'assertions' => [
                    '$out===' => 'array<string, \'z\'|1>',
                ],
            ],
            'writeAfterLoopReachesKnownItemsOfArrayHoldingItemsOfUnknownKey' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $out = [];
                    $out["b"] = 1;
                    foreach ($keys as $k) {
                        $out[$k] = &$x;
                    }
                    echo $out["b"];
                    $x = "z";
                    $b = $out["b"];
                ',
                'assertions' => [
                    '$b===' => '\'z\'|1',
                ],
            ],
            'writeAfterLoopKeepsItemOfArrayHoldingItemsOfUnknownKeyBoundSince' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $elements = [];
                    /** @var string */
                    $key = "";
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    foreach ($keys as $k) {
                        if (rand(0, 1)) {
                            $elements[$k] = &$x;
                        }
                    }
                    $r = &$elements[$key];
                    $x = 2;
                    $r = "s";
                ',
                'assertions' => [
                    '$elements===' => 'array<string, \'s\'|int>',
                ],
            ],
            'writeAfterLoopReachesItemsBoundUnderLoopKeyOfArrayUnitedSince' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $out = [];
                    foreach ($keys as $k) {
                        $out[$k] = &$x;
                    }
                    $out += ["q" => 3];
                    $x = "z";
                ',
                'assertions' => [
                    '$out===' => 'array{q: \'z\'|1|3, ...<string, \'z\'|1>}',
                ],
            ],
            'writeAfterLoopLeavesArrayAssignedSinceUnchanged' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $out = [];
                    foreach ($keys as $k) {
                        $out[$k] = &$x;
                    }
                    $out = ["a" => 5];
                    $x = "z";
                ',
                'assertions' => [
                    '$out===' => 'array{a: 5}',
                ],
            ],
            'writeAfterLoopLeavesArrayUnsetAndAssignedSinceUnchanged' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $x = 1;
                    $out = [];
                    foreach ($keys as $k) {
                        $out[$k] = &$x;
                    }
                    unset($out);
                    $out = ["b" => 5];
                    $x = "z";
                ',
                'assertions' => [
                    '$out===' => 'array{b: 5}',
                ],
            ],
            'writeAfterLoopToVariableBoundToItemLeavesArrayAssignedSinceUnchanged' => [
                'code' => '<?php
                    /** @var list<string> */
                    $keys = [];
                    $out = ["a" => 1];
                    $r = 0;
                    foreach ($keys as $_k) {
                        $r = &$out["a"];
                    }
                    $out = ["a" => 7];
                    /** @psalm-suppress ReferenceReusedFromConfusingScope */
                    $r = "z";
                ',
                'assertions' => [
                    '$out===' => 'array{a: 7}',
                ],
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
            'itemOfATemplatedMixinArrayObjectNextToArrayAccessIsTheItemOfTheArrayAccess' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @mixin ArrayObject<int, T>
                     */
                    abstract class Wrapper {
                        public function __call(string $name, array $args): mixed {
                            return [];
                        }
                    }

                    /** @param Wrapper<list<int>>&ArrayAccess<int, mixed> $w */
                    function sortWrapped(Wrapper $w): void {
                        sort($w[0]);
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:30 - Argument 1 of sort cannot be mixed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'itemOfAMixinArrayObjectPassedByReference' => [
                'code' => '<?php
                    /** @mixin ArrayObject<int, list<int>> */
                    final class Lists {
                        public function __call(string $name, array $args): mixed {
                            return [];
                        }
                    }

                    function sortFirst(Lists $o): bool {
                        return sort($o[0]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:37 - Cannot access array value on non-array variable $o of type Lists',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'itemOfATemplatedMixinArrayObjectPassedByReference' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @mixin ArrayObject<int, T>
                     */
                    final class Lists {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Lists<list<int>> $o */
                    function sortFirst(Lists $o): void {
                        sort($o[0]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:30 - Cannot access array value on non-array variable $o of type Lists',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'itemOfAMissingVariableGivenByValueIsUndefined' => [
                'code' => '<?php
                    function show(?string $e): void {
                        echo (string) $e;
                    }

                    function f(): void {
                        show($errors["a"]);
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30',
            ],
            'missingGlobalVariableOfAnItemGivenByReferenceMayBeDefinedByAnotherFile' => [
                'code' => '<?php
                    $user = &$config["user"];
                    if ($user !== null) {
                        echo "logged in";
                    }',
                'error_message' => 'UndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:30',
            ],
            'missingGlobalVariableOfAnItemGivenByReferenceInALoopMayBeDefinedByAnotherFile' => [
                'code' => '<?php
                    function set(?string &$e): void {
                        $e = "x";
                    }

                    foreach ([1, 2] as $_) {
                        set($config["user"]);
                    }',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'missingVariableInTheKeyOfAnItemGivenByReferenceIsUndefined' => [
                'code' => '<?php
                    function set(?string &$e): void {
                        $e = "x";
                    }

                    function f(): void {
                        set($errors[$key]);
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37',
            ],
            'missingObjectOfAPropertyItemGivenByReferenceIsUndefined' => [
                'code' => '<?php
                    function set(?string &$e): void {
                        $e = "x";
                    }

                    function f(): void {
                        set($o->errors["a"]);
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'itemOfAnObjectWithAPseudoOffsetSetPassedByReference' => [
                'code' => '<?php
                    /** @method void offsetSet(int $key, list<int> $value) */
                    final class Box {
                        /** @return list<int> */
                        public function offsetGet(int $key): array {
                            return [];
                        }

                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    function sortFirst(Box $b): void {
                        sort($b[0]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:30 - Cannot access array value on non-array variable $b of type Box',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'globalIsNotWrittenByAnXmlFunctionThatParsesNothing' => [
                'code' => '<?php
                    function parse(XMLParser $parser): string {
                        global $result;
                        $result = ["errors" => 0];
                        xml_get_error_code($parser);

                        return $result["errors"] > 0 ? "error" : "";
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableThatNoFunctionBindsIsNotWrittenByTheHandlersOfAnXmlParser' => [
                'code' => '<?php
                    function startElement(XMLParser $parser, string $name, array $attributes): void {
                        global $depth;
                        $depth = 1;
                    }

                    $errors = 0;
                    xml_parse(xml_parser_create(), "<a/>", true);
                    if ($errors > 0) {
                        echo "error";
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'localIsNotWrittenByTheHandlersOfAnXmlParser' => [
                'code' => '<?php
                    function parse(XMLParser $parser, string $data): string {
                        $result = ["errors" => 0];
                        xml_parse($parser, $data, true);

                        return $result["errors"] > 0 ? "error" : "";
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceBoundInConditionIsNullWhereTheConditionIsFalse' => [
                'code' => '<?php
                    /** @param array<string, list<int>|null> $arr */
                    function f(array $arr, string $k): int {
                        if (null !== $v = &$arr[$k]) {
                            return 0;
                        }
                        return count($v);
                    }',
                'error_message' => 'Argument 1 of count cannot be null, null value provided',
            ],
            'referenceBoundInConditionIsCheckedForRiskyTruthiness' => [
                'code' => '<?php
                    /** @param array<string, list<int>|null> $arr */
                    function f(array $arr, string $k): int {
                        if ($v = &$arr[$k]) {
                            return count($v);
                        }
                        return 0;
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'referenceToOffsetOfMagicPropertyKeepsItsNull' => [
                'code' => '<?php
                    /**
                     * @property ?array<string, int> $magic
                     */
                    final class M {
                        /** @return mixed */
                        public function __get(string $name) {
                            return null;
                        }

                        public function f(): int {
                            $r = &$this->magic["x"];
                            return count($this->magic);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['UnsupportedPropertyReferenceUsage'],
            ],
            'referenceThatWasOneBeforeTheIfIsReboundAndWrittenToAfterIt' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, string $value, bool $nested): void {
                        $cursor = &$data;

                        if ($nested) {
                            $cursor = &$cursor[$key];
                        }

                        $cursor = $value;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:41 - '
                    . 'Variable $data is limited to values of type array<string, mixed> because it is passed by '
                    . 'reference, array<string, mixed>|string type found',
            ],
            'referenceThatWasOneBeforeTheElseIsReboundAndWrittenToAfterIt' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, string $value, bool $flat): void {
                        $cursor = &$data;

                        if ($flat) {
                            echo 1;
                        } else {
                            $cursor = &$cursor[$key];
                        }

                        $cursor = $value;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:41 - '
                    . 'Variable $data is limited to values of type array<string, mixed> because it is passed by '
                    . 'reference, array<string, mixed>|string type found',
            ],
            'referenceThatWasOneBeforeTheLoopIsReboundAndWrittenToAfterIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $data
                     * @param list<string> $path
                     */
                    function set(array &$data, array $path, string $value): void {
                        $cursor = &$data;

                        foreach ($path as $key) {
                            $cursor = &$cursor[$key];
                        }

                        $cursor = $value;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41 - '
                    . 'Variable $data is limited to values of type array<string, mixed> because it is passed by '
                    . 'reference, array<string, mixed>|string type found',
                'error_levels' => ['MixedArrayAccess'],
            ],
            'aVariableWhoseReferenceIsUnsetInALoopStaysAnArray' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function walk(array $record, array $keys): void {
                        foreach ($keys as $_) {
                            $node = &$record;
                            unset($node);
                            if (!is_array($record)) {
                                break;
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'referenceThatWasOneBeforeTheLoopIsReboundBeforeABreakAndWrittenToAfterIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $data
                     * @param list<string> $path
                     */
                    function set(array &$data, array $path, string $value): void {
                        $cursor = &$data;

                        foreach ($path as $key) {
                            if ($key === "stop") {
                                $cursor = &$cursor[$key];
                                break;
                            }
                        }

                        $cursor = $value;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41 - '
                    . 'Variable $data is limited to values of type array<string, mixed> because it is passed by '
                    . 'reference, array<string, mixed>|string type found',
            ],
            'referenceThatWasOneBeforeATernaryIsReboundAndWrittenToAfterIt' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, string $value, bool $nested): void {
                        $cursor = &$data;
                        $nested ? $cursor = &$cursor[$key] : null;
                        $cursor = $value;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:41 - '
                    . 'Variable $data is limited to values of type array<string, mixed> because it is passed by '
                    . 'reference, array<string, mixed>|string type found',
            ],
            'referenceThatWasOneBeforeTheIfIsReboundAndPassedByReferenceAfterIt' => [
                'code' => '<?php
                    /**
                     * @param mixed $x
                     * @param-out string $x
                     */
                    function setStr(&$x): void {
                        $x = "a";
                    }

                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, bool $nested): void {
                        $cursor = &$data;

                        if ($nested) {
                            $cursor = &$cursor[$key];
                        }

                        setStr($cursor);
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:41 - '
                    . 'Variable $data is limited to values of type array<string, mixed> because it is passed by '
                    . 'reference, array<string, mixed>|string type found',
            ],
            'referenceThatWasOneBeforeTheIfIsReboundAndPassedByReferenceInAConditionAfterIt' => [
                'code' => '<?php
                    /**
                     * @param mixed $x
                     * @param-out string $x
                     */
                    function trySetStr(&$x): bool {
                        $x = "a";
                        return true;
                    }

                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, bool $nested): void {
                        $cursor = &$data;

                        if ($nested) {
                            $cursor = &$cursor[$key];
                        }

                        if (trySetStr($cursor)) {
                            echo "set";
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:41 - '
                    . 'Variable $data is limited to values of type array<string, mixed> because it is passed by '
                    . 'reference, array<string, mixed>|string type found',
            ],
            'referenceThatWasOneBeforeTheIfIsReboundAndHasAnOffsetWrittenAfterIt' => [
                'code' => '<?php
                    /** @param array<string, string> $data */
                    function set(array &$data, bool $nested): void {
                        $other = [];
                        $cursor = &$data;

                        if ($nested) {
                            $cursor = &$other;
                        }

                        $cursor["k"] = 5;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:41 - '
                    . 'Variable $data is limited to values of type array<string, string> because it is passed by '
                    . 'reference, array<string, 5|string> type found',
            ],
            'referenceToTheResponseHeaderVariableIsNullWhenItIsNotSet' => [
                'code' => '<?php
                    function f(): array {
                        $h = &$http_response_header;
                        return $h;
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'issueInTheKeyOfAnArrayItemPassedByReference' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $a
                     * @param array{k?: string} $b
                     */
                    function f(array $a, array $b): void {
                        sort($a[$b["k"]]);
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33',
            ],
            'emptyArrayAccessInTheKeyOfAnArrayItemPassedByReference' => [
                'code' => '<?php
                    /** @param array<string, list<int>> $a */
                    function f(array $a): void {
                        $e = [];
                        sort($a[$e[0]]);
                    }',
                'error_message' => 'EmptyArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'itemOfAnEmptyArrayPassedToAParameterPhpDoesNotTakeByReference' => [
                'code' => '<?php
                    $pipes = [];
                    fclose($pipes[0]);',
                'error_message' => 'EmptyArrayAccess',
            ],
            'arrayItemPassedByReferenceIntoATemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T of array{x: int}
                     * @param T $a
                     */
                    function f(array $a): int {
                        preg_match("/x/", "x", $a["x"]);
                        $copy = $a;
                        return $copy["x"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'propertyItemPassedByReferenceIsCheckedAgainstThePropertyType' => [
                'code' => '<?php
                    final class Box {
                        /** @var array{x: int} */
                        public array $items = ["x" => 1];

                        public function run(): void {
                            preg_match("/x/", "x", $this->items["x"]);
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'itemOfAReferenceToAPropertyIsKeptByACallThatDoesNotWriteTheProperty' => [
                'code' => '<?php
                    final class T {
                        /** @var array<string, list<int>> */
                        public array $own = [];

                        public function count(): int {
                            return count($this->own);
                        }

                        public function run(): void {
                            $own = &$this->own;
                            $own["ifd"] = [];
                            echo $this->count();

                            if ($own["ifd"]) {
                                echo "filled";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'staticPropertyItemPassedByReferenceIsCheckedAgainstThePropertyType' => [
                'code' => '<?php
                    final class Box {
                        /** @var array{x: int} */
                        public static array $items = ["x" => 1];

                        public static function run(): void {
                            preg_match("/x/", "x", self::$items["x"]);
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'itemOfAReadonlyPropertyOfACallResultPassedByReference' => [
                'code' => '<?php
                    final class Box {
                        /** @param array{x: list<int>} $items */
                        public function __construct(public readonly array $items) {}
                    }

                    /** @psalm-pure */
                    function same(Box $b): Box {
                        return $b;
                    }

                    function change(Box $b): void {
                        sort(same($b)->items["x"]);
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'itemOfReadonlyPropertyPassedByReference' => [
                'code' => '<?php
                    final class A {
                        /** @param array{x: list<int>} $items */
                        public function __construct(public readonly array $items) {}

                        public function run(): void {
                            sort($this->items["x"]);
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayCreatedByAnItemPassedByReferenceInALoopIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param list<string> $s */
                    function f(array $s): string {
                        foreach ($s as $str) {
                            /** @psalm-suppress PossiblyUndefinedVariable */
                            preg_match("/(.*)/", $str, $out["m"]);
                        }
                        return (string) $out["m"][1];
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
            ],
            'arrayCreatedByAnItemPassedByReferenceInAnIfIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(string $s): void {
                        if (rand(0, 1)) {
                            preg_match("/(.*)/", $s, $out["m"]);
                        }
                        echo $out["m"][1];
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6',
            ],
            'itemOfAnArrayObjectAssignedIsChecked' => [
                'code' => '<?php
                    /** @param ArrayObject<int, list<int>> $o */
                    function set(ArrayObject $o): void {
                        $o[0] = "x";
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33 - Argument 2 of ArrayObject::offsetSet expects list<int>, but \'x\' provided',
            ],
            'itemOfAnArrayObjectInAnArrayObjectAssignedIsChecked' => [
                'code' => '<?php
                    /** @param ArrayObject<string, ArrayObject<int, string>> $o */
                    function set(ArrayObject $o): void {
                        $o["a"][0] = 5;
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:38 - Argument 2 of ArrayObject::offsetSet expects string, but 5 provided',
            ],
            'referenceReuseForeachValue' => [
                'code' => '<?php
                    /** @var array<int> */
                    $arr = [];

                    foreach ($arr as &$var) {
                        $var += 1;
                    }

                    $var = "foo";
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseDeclaredInForeach' => [
                'code' => '<?php
                    /** @var array<int> */
                    $arr = [];

                    foreach ($arr as $val) {
                        $var = &$val;
                        $var += 1;
                    }

                    $var = "foo";
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseDeclaredInFor' => [
                'code' => '<?php
                    /** @var list<int> */
                    $arr = [];

                    for ($i = 0; $i < count($arr); ++$i) {
                        $var = &$arr[$i];
                        $var += 1;
                    }

                    $var = "foo";
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseDeclaredInIf' => [
                'code' => '<?php
                    /** @var array<int> */
                    $arr = [];

                    if (isset($arr[0])) {
                        $var = &$arr[0];
                        $var += 1;
                    }

                    $var = "foo";
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseOfAVariableOnlyBoundInIf' => [
                'code' => '<?php
                    function f(bool $b, int $v): int {
                        if ($b) {
                            $var = &$v;
                        }

                        $var = 2;

                        return $v + $var;
                    }
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseOnTheNextIterationAfterAContinue' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, int $v): int {
                        foreach ($l as $i) {
                            if ($i > 1) {
                                $r = &$v;
                                continue;
                            }
                            $r = 2;
                            echo $r;
                        }
                        return $v;
                    }
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseBoundInTheConditionOfAnElseifThatReturns' => [
                'code' => '<?php
                    function f(bool $b, int $v): int {
                        $r = 0;
                        if ($b) {
                            echo $v;
                        } elseif (($r = &$v) > 5) {
                            return $r;
                        }
                        $r = 2;
                        return $r;
                    }
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseInTheFinallyOfATryThatReturns' => [
                'code' => '<?php
                    function f(bool $b, int $v): int {
                        try {
                            if ($b) {
                                $r = &$v;
                                return $r;
                            }
                        } finally {
                            $r = 2;
                            echo $r, $v;
                        }
                        return $v;
                    }
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceNotReboundBeforeABreakStillWritesToTheParameter' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $data
                     * @param list<string> $path
                     */
                    function set(array &$data, array $path, string $value): void {
                        $cursor = &$data;

                        foreach ($path as $key) {
                            if ($key === "stop") {
                                $cursor = $value;
                                break;
                            }
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'referenceReboundInASwitchCaseThatFallsThroughIsStillWrittenToInTheNextCase' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function fallthroughThenWrite(array &$data, string $key, string $value): void {
                        $cursor = &$data;

                        switch ($key) {
                            case "a":
                                $cursor = &$cursor["x"];
                                // no break
                            case "b":
                                $cursor = $value;
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'referenceReuseDeclaredInElseif' => [
                'code' => '<?php
                    /** @var array<int> */
                    $arr = [];

                    if (random_int(0, 1)) {
                    } elseif (isset($arr[0])) {
                        $var = &$arr[0];
                        $var += 1;
                    }

                    $var = "foo";
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseDeclaredInElse' => [
                'code' => '<?php
                    /** @var array<int> */
                    $arr = [];

                    if (!isset($arr[0])) {
                    } else {
                        $var = &$arr[0];
                        $var += 1;
                    }

                    $var = "foo";
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referenceReuseDeeplyNested' => [
                'code' => '<?php
                    /** @var list<list<list<int>>> */
                    $arr = [];

                    for ($i = 0; $i < count($arr); ++$i) {
                        foreach ($arr[$i] as $inner_arr) {
                            if (isset($inner_arr[0])) {
                                $var = &$inner_arr[0];
                                $var += 1;
                            }
                        }
                    }

                    $var = "foo";
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'referencesIgnoreVarAnnotation' => [
                'code' => '<?php
                    $a = 1;
                    /** @var int */
                    $b = &$a;
                ',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:21 - Docblock type cannot be used for reference assignment',
            ],
            'unsetOnlyPreventsReferenceConfusionAfterCall' => [
                'code' => '<?php
                    $arr = [1, 2, 3];
                    foreach ($arr as &$i) {
                        ++$i;
                    }

                    for ($i = 0; $i < 10; ++$i) {
                        echo $i;
                    }

                    unset($i);
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'assignmentAsReferenceOnlyPreventsReferenceConfusionAfterAssignment' => [
                'code' => '<?php
                    $arr = [1, 2, 3];
                    foreach ($arr as &$i) {
                        ++$i;
                    }

                    for ($i = 0; $i < 10; ++$i) {
                        echo $i;
                    }

                    $i = &$foo;
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope',
            ],
            'keyThatIsAnArrayItemChangedAfterAReferenceToTheItemUnderIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, int|string> $a
                     * @param array{k: string} $d
                     */
                    function f(array $a, array $d, string $s): int {
                        $r = &$a[$d["k"]];
                        $r = 1;
                        $d["k"] = $s;
                        return $a[$d["k"]];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsetThroughAReferenceToAnArrayItemOfTheReturnedArray' => [
                'code' => '<?php
                    /**
                     * @param array{k: array{x: int, y: int}} $a
                     * @return array{k: array{x: int, y: int}}
                     */
                    function f(array $a): array {
                        $r = &$a["k"];
                        unset($r["x"]);
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsetThroughAReferenceToAReferenceToAnArrayItemOfTheReturnedArray' => [
                'code' => '<?php
                    /**
                     * @param array{k: array{x: int, y: int}} $a
                     * @return array{k: array{x: int, y: int}}
                     */
                    function f(array $a): array {
                        $r = &$a["k"];
                        $s = &$r;
                        unset($s["x"]);
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsetThroughAPossibleReferenceForgetsTheCheckedItem' => [
                'code' => '<?php
                    /** @param array{x?: int, y: int} $a */
                    function f(array $a): int {
                        $r = ["x" => 1, "y" => 2];
                        if (rand(0, 1)) {
                            $r = &$a;
                        }
                        if (isset($a["x"])) {
                            unset($r["x"]);
                            return $a["x"];
                        }
                        return 0;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'unsetThroughAPossibleReferenceToAnArrayItemForgetsTheCheckedItem' => [
                'code' => '<?php
                    /** @param array{k: array{x?: int, y: int}} $a */
                    function f(array $a): int {
                        $r = ["x" => 1, "y" => 2];
                        if (rand(0, 1)) {
                            $r = &$a["k"];
                        }
                        if (isset($a["k"]["x"])) {
                            unset($r["x"]);
                            return $a["k"]["x"];
                        }
                        return 0;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'unsetThroughOneOfSeveralKeysMayKeepTheItemBoundByReference' => [
                'code' => '<?php
                    /**
                     * @param array{x: int, y: int} $a
                     * @param "x"|"y" $key
                     */
                    function f(array $a, string $key): int {
                        $r = &$a["x"];
                        unset($a[$key]);
                        $r = "bad";
                        return $a["x"] ?? 0;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsetThroughOneOfSeveralKeysMayKeepADescendantBoundByReference' => [
                'code' => '<?php
                    /**
                     * @param array{x: array{n: int}, y: int} $a
                     * @param "x"|"y" $key
                     */
                    function f(array $a, string $key): int {
                        $r = &$a["x"]["n"];
                        unset($a[$key]);
                        $r = "bad";
                        return $a["x"]["n"] ?? 0;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsetOfAComputedKeyMayKeepTheSeparateArrayItemBoundByReference' => [
                'code' => '<?php
                    /**
                     * @param array{one: int, two: int} $a
                     * @param array{x: "one"|"two", y: string} $keys
                     * @param "x"|"y" $key
                     */
                    function f(array $a, array $keys, string $key): int {
                        $r = &$a[$keys["x"]];
                        unset($keys[$key]);
                        $r = "bad";
                        return $a["one"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsetThroughAPossibleReferenceKeepsTheItemBoundByReference' => [
                'code' => '<?php
                    /**
                     * @param array{x: int, y: int} $a
                     * @return array{x?: int, y: int}
                     */
                    function f(array $a): array {
                        $e = &$a["x"];
                        $r = ["x" => 1, "y" => 2];
                        if (rand(0, 1)) {
                            $r = &$a;
                        }
                        unset($r["x"]);
                        $e = "str";
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsetOfANestedOffsetThroughAPossibleReferenceForgetsTheCheckedItem' => [
                'code' => '<?php
                    /**
                     * @param array{k: array{x?: int, y: int}} $a
                     * @return array{x: int, y: int}
                     */
                    function f(array $a): array {
                        $q = ["k" => ["x" => 1, "y" => 2]];
                        if (rand(0, 1)) {
                            $q = &$a;
                        }
                        if (isset($a["k"]["x"])) {
                            unset($q["k"]["x"]);
                            return $a["k"];
                        }
                        return ["x" => 1, "y" => 1];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsetThroughAReferenceToAnArrayItemForgetsTheCheckedItem' => [
                'code' => '<?php
                    /** @param array{k: array{x?: int, y: int}} $a */
                    function f(array $a): int {
                        $r = &$a["k"];
                        if (isset($a["k"]["x"])) {
                            unset($r["x"]);
                            return $a["k"]["x"];
                        }
                        return 0;
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'emptyArrayWhoseItemABoundReferenceTakesACountableValueIsNoLongerEmpty' => [
                'code' => '<?php
                    /**
                     * @param mixed $v
                     * @return array<never, never>
                     */
                    function f(string $k, $v): array {
                        $a = [];
                        $r = &$a[$k];
                        if (is_countable($v)) {
                            $r = $v;
                        }
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsupportedReferenceUsageWithReferenceToArrayOffsetOfCall' => [
                'code' => '<?php
                    /** @var array<string, string> */
                    $arr = [];

                    $bar = &$arr[strrev((string) getenv("A"))];
                ',
                'error_message' => 'UnsupportedReferenceUsage',
            ],
            'unsupportedReferenceUsageContinuesAnalysis' => [
                'code' => '<?php
                    /** @var array<string, string> */
                    $arr = [];

                    /** @psalm-suppress UnsupportedReferenceUsage */
                    $bar = &$arr[strrev((string) getenv("A"))];

                    /** @psalm-trace $bar */;
                ',
                'error_message' => ' - $bar: string',
            ],
            'referenceReuseOfVariableBoundToArrayItemsInPreviousLoop' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): array {
                        $x = 1;
                        $z = 2;
                        $out = [];
                        foreach ($keys as $k) {
                            $out[$k] = &$x;
                        }
                        foreach ($keys as $_k) {
                            $x = &$z;
                        }
                        $x = "z";
                        return [$out, $z];
                    }
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25',
            ],
            'referenceReuseOfVariableReleasedSinceALoopRebindingItDetachedIt' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): array {
                        $a = 0;
                        $x = &$a;
                        foreach ($keys as $_) {
                            $x = &$keys;
                        }
                        unset($x);
                        $x = 1;
                        $z = 2;
                        $out = [];
                        foreach ($keys as $k) {
                            $out[$k] = &$x;
                        }
                        foreach ($keys as $_k) {
                            $x = &$z;
                        }
                        $x = "z";
                        return [$out, $z, $a];
                    }
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:25',
            ],
            'referenceReuseOfVariableMadeStaticSinceALoopRebindingItDetachedIt' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): array {
                        $a = 0;
                        $x = &$a;
                        foreach ($keys as $_) {
                            $x = &$keys;
                        }
                        static $x;
                        $x = 1;
                        $z = 2;
                        $out = [];
                        foreach ($keys as $k) {
                            $out[$k] = &$x;
                        }
                        foreach ($keys as $_k) {
                            $x = &$z;
                        }
                        $x = "z";
                        return [$out, $z, $a];
                    }
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:25',
            ],
            'referenceReuseOfVariableBoundByAForeachAndReleasedSinceALoopRebindingItDetachedIt' => [
                'code' => '<?php
                    /**
                     * @param list<string> $keys
                     * @param non-empty-list<int> $arr
                     */
                    function f(array $keys, array $arr): array {
                        $a = $m = 0;
                        $x = &$a;
                        foreach ($keys as $_) {
                            $x = &$m;
                        }
                        foreach ($arr as &$x) {}
                        unset($x);
                        $x = 1;
                        $z = 2;
                        $out = [];
                        foreach ($keys as $k) {
                            $out[$k] = &$x;
                        }
                        foreach ($keys as $_k) {
                            $x = &$z;
                        }
                        $x = "z";
                        return [$out, $z, $a, $m, $arr];
                    }
                ',
                'error_message' => 'ReferenceReusedFromConfusingScope - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:25',
            ],
        ];
    }

    public function testItemOfAnArrayOrArrayAccessPassedByReferenceIsOnlyWrittenToTheArray(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array{x: int}|ArrayObject<string, int> $a */
                function f($a): int {
                    preg_match("/x/", "x", $a["x"]);
                    $copy = $a;
                    return $copy["x"];
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [6, 'InvalidReturnStatement'],
                [3, 'InvalidReturnType'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testItemOfAReferenceToAPropertyIsForgottenByAnyCallWhenAssignmentsAreNotRemembered(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            <<<'PHP'
                <?php
                final class T {
                    /** @var array<string, list<int>> */
                    public array $own = [];

                    public static ?T $last = null;
                }

                function fillLast(): void {
                    if (T::$last) {
                        T::$last->own["ifd"][] = 1;
                    }
                }

                function run(T $t): void {
                    $own = &$t->own;
                    $own["ifd"] = [];
                    fillLast();

                    if ($own["ifd"]) {
                        echo "filled";
                    }
                }
                PHP,
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testIssueInTheKeyOfAnArrayItemPassedByReferenceIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<string, list<int>> $a */
                function f(array $a): void {
                    $n = null;
                    sort($a[$n["x"]]);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [[5, 29]],
            array_values(array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from],
                array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => $issue->type === 'NullArrayAccess',
                ),
            )),
        );
    }

    public function testIssueInTheKeyOfAnOffsetBoundByReferenceIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<string, int> $a */
                function f(array $a): void {
                    $n = null;
                    $r = &$a[$n["x"]];
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [[5, 30]],
            array_values(array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from],
                array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => $issue->type === 'NullArrayAccess',
                ),
            )),
        );
    }

    public function testReferenceToOffsetOfScalarIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(int $i, string $s): void {
                    $r = &$i["k"];
                    $q = &$s["k"];
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [3, 'InvalidArrayAccess'],
                [4, 'InvalidArrayOffset'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }
}
