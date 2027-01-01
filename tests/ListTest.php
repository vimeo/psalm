<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ListTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testNestedDestructuringUnderStringKeysNeedsNoIntOffsetToExist(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array{known: array{id: int}, ...<string, array{id: int}>} $data
                 * @param "one"|"two" $key
                 */
                function f(array $data, string $key): int {
                    [$key => ["id" => $id]] = $data;

                    return $id;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNestedDestructuringUnderANumericStringKeyNeedsTheIntOffsetToExist(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array{label: array{k: string}, ...<int, array{k: int}>} $data
                 * @param "1"|"label" $key
                 */
                function f(array $data, string $key): void {
                    [$key => ["k" => $k]] = $data;
                    echo $k;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDestructuringUnderAStringKeyNeedsTheStringOffsetToExist(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array{known: int, ...<string, int>} $arr */
                function f(array $arr, string $key): int {
                    [$key => $value] = $arr;

                    return $value;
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
            'destructuredNullableListGivesNullToTheOffsetAndItsArray' => [
                'code' => '<?php
                    /** @var list{int}|null $s */
                    $s = rand(0, 1) ? [1] : null;
                    $a = [];
                    [$a["x"]] = $s;
                    $t = $a["x"];',
                'assertions' => [
                    '$a===' => 'array{x: int|null}',
                    '$t===' => 'int|null',
                ],
            ],
            'destructuredNullableShapeGivesNullToTheKeyedOffsetAndItsArray' => [
                'code' => '<?php
                    /** @var array{k: int}|null $s */
                    $s = rand(0, 1) ? ["k" => 1] : null;
                    $a = [];
                    ["k" => $a["x"]] = $s;',
                'assertions' => [
                    '$a===' => 'array{x: int|null}',
                ],
            ],
            'suppressedDestructuringGivesNullToTheOffsetAndItsArray' => [
                'code' => '<?php
                    /** @var list{int, int} $s */
                    $s = [1, 2];
                    $a = [];
                    @[$a["x"], $a["y"]] = $s;
                    $y = $a["y"];

                    /** @var array<string, int> $m */
                    $m = ["p" => 1, "q" => 2];
                    $b = [];
                    @["p" => $b["x"], "q" => $b["y"]] = $m;
                    $by = $b["y"];',
                'assertions' => [
                    '$a===' => 'array{x: int, y: int|null}',
                    '$y===' => 'int|null',
                    '$b===' => 'array{x: int|null, y: int|null}',
                    '$by===' => 'int|null',
                ],
            ],
            'nestedSuppressionKeepsTheOuterSuppressionOfADestructuring' => [
                'code' => '<?php
                    /** @return array<int> */
                    function f(): array { return []; }

                    @[$a] = f();
                    @[$b] = @f();',
                'assertions' => [
                    '$a===' => 'int|null',
                    '$b===' => 'int|null',
                ],
            ],
            'destructuredNonNullListKeepsTheTypeOfTheOffsetsArray' => [
                'code' => '<?php
                    /** @var list{int} $s */
                    $s = [1];
                    $a = [];
                    [$a["x"]] = $s;',
                'assertions' => [
                    '$a===' => 'array{x: int}',
                ],
            ],
            'keyedDestructuringIntoAnOffsetUpdatesTheArray' => [
                'code' => '<?php
                    $users = [];
                    [
                        "user" => $users[],
                        "name" => $name,
                    ] = ["user" => "test@user.com", "name" => "Test User"];

                    $named = [];
                    ["user" => $named["u"]] = ["user" => "a"];

                    /** @param list<array{id: int}> $rows */
                    function ids(array $rows): array {
                        $ids = [];
                        foreach ($rows as ["id" => $ids[]]) {}

                        return $ids;
                    }',
                'assertions' => [
                    '$users===' => 'list{\'test@user.com\'}',
                    '$named===' => 'array{u: \'a\'}',
                ],
            ],
            'keyedDestructuringIntoAReferenceToAnOffsetUpdatesTheArray' => [
                'code' => '<?php
                    /** @var array{k: string} $row */
                    $row = ["k" => "a"];
                    $arr = ["n" => 1];
                    $item = &$arr["n"];
                    ["k" => $item] = $row;',
                'assertions' => [
                    '$arr===' => 'array{n: string}',
                ],
            ],
            'destructuringByReferenceIntoAReferenceLeavesWhatItWasBoundTo' => [
                'code' => '<?php
                    /** @var array{k: string} $row */
                    $row = ["k" => "a"];
                    $arr = ["n" => 1];
                    $item = &$arr["n"];
                    ["k" => &$item] = $row;

                    /** @var array{string} $list */
                    $list = ["a"];
                    $other = ["n" => 1];
                    $otherItem = &$other["n"];
                    [&$otherItem] = $list;',
                'assertions' => [
                    '$arr===' => 'array{n: 1}',
                    '$item===' => 'string',
                    '$other===' => 'array{n: 1}',
                    '$otherItem===' => 'string',
                ],
            ],
            'destructuringByReferenceIntoAByReferenceParameterIsPure' => [
                'code' => '<?php
                    /**
                     * @param array{a: int} $row
                     * @psalm-pure
                     */
                    function byKey(int &$x, array $row): int {
                        ["a" => &$x] = $row;
                        return $x;
                    }
                    /**
                     * @param array{int} $row
                     * @psalm-pure
                     */
                    function byPosition(int &$x, array $row): int {
                        [&$x] = $row;
                        return $x;
                    }',
            ],
            'varOfADestructuredOffsetKeepsTheNullOfANullValueInTheArray' => [
                'code' => '<?php
                    /** @var array{a: string}|null $row */
                    $row = null;
                    $arr = [];
                    /** @var string $arr[\'x\'] */
                    ["a" => $arr[\'x\']] = $row;',
                'assertions' => [
                    '$arr===' => 'array{x: null|string}',
                ],
            ],
            'suppressedDestructuringGivesNullToANestedOptionalItem' => [
                'code' => '<?php
                    /** @var array{0: int, 1?: array{int}, k?: array{int}} $s */
                    $s = [1];
                    /** @psalm-suppress PossiblyUndefinedArrayOffset */
                    @[$a, [$b]] = $s;
                    /** @psalm-suppress PossiblyUndefinedArrayOffset */
                    @["k" => [$c]] = $s;',
                'assertions' => [
                    '$b===' => 'int|null',
                    '$c===' => 'int|null',
                ],
            ],
            'destructuringIntoAnOffsetInALoopTakesTheValueOfEachPass' => [
                'code' => '<?php
                    $arr = ["x" => 0];
                    $i = 0;
                    while (rand(0, 1)) {
                        [$arr["x"]] = [$i];
                        $i = "a";
                    }',
                'assertions' => [
                    '$arr===' => "array{x: 'a'|0}",
                ],
            ],
            'keyedDestructuringIntoAnOffsetWithAnIncrementedKeyEvaluatesTheKeyOnce' => [
                'code' => '<?php
                    $i = 0;
                    $a = [];
                    ["k" => $a[$i++]] = ["k" => 5];',
                'assertions' => [
                    '$i===' => '1',
                    '$a===' => 'array{0: 5}',
                ],
            ],
            'keyedDestructuringByReferenceIntoAnOffsetUpdatesTheArray' => [
                'code' => '<?php
                    /** @var array<array-key, mixed> $source */
                    $source = [];
                    $a = ["x" => 0];
                    ["k" => &$a["x"]] = $source;',
                'assertions' => [
                    '$a===' => 'array{x: mixed}',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'destructuringWithTrailingEmptyEntries' => [
                'code' => '<?php
                    ["a" => $a, ] = ["a" => 1];
                    list("b" => $b, ) = ["b" => 2];
                    [$c, , ] = [3, 4];',
                'assertions' => [
                    '$a===' => '1',
                    '$b===' => '2',
                    '$c===' => '3',
                ],
            ],
            'destructuringInAConditionLeavesOutTheNullOfANullValue' => [
                'code' => '<?php
                    /** @return list{int, int}|null */
                    function pair(int $c): ?array {
                        return $c ? [$c, $c] : null;
                    }

                    /** @return array{x: int}|null */
                    function point(int $c): ?array {
                        return $c ? ["x" => $c] : null;
                    }

                    if ([$a, $b] = pair(1)) {
                        echo $a + $b;
                    }

                    if (["x" => $x] = point(1)) {
                        echo $x + 1;
                    }

                    while ([$c, $d] = pair(rand(0, 1))) {
                        echo $c + $d;
                    }',
            ],
            'keyedDestructuringOfATypedValueIsNotAMixedAssignment' => [
                'code' => '<?php
                    /** @return array{name: string, tags: list<string>} */
                    function row(): array {
                        return ["name" => "x", "tags" => []];
                    }

                    ["name" => $name, "tags" => $tags] = row();

                    /** @var mixed $mixed */
                    $mixed = 1;
                    /** @psalm-suppress MixedAssignment */
                    ["a" => $suppressed] = ["a" => $mixed];

                    echo $name . implode(",", $tags);',
            ],
            'keyedDestructuringWithVariableKeys' => [
                'code' => '<?php
                    final class K {
                        const B = "b";
                    }

                    /** @var array{a: int, b: string, 1: float} $arr */
                    $arr = ["a" => 1, "b" => "x", 1 => 1.0];
                    $ak = "a";
                    $one = "1";
                    [$ak => $a, K::B => $b, $one => $c] = $arr;

                    /** @var string $any */
                    $any = "a";
                    [$any => $d] = $arr;

                    /** @var "a"|"b" $ab */
                    $ab = "a";
                    [$ab => $g] = $arr;

                    /** @var array{label: string, ...<int, int>} $open */
                    $open = ["label" => "x"];
                    /** @var int $n */
                    $n = 0;
                    [$n => $h] = $open;

                    ["k" => $k, $k => $v] = ["k" => "x", "x" => 5];

                    $i = 0;
                    [$i++ => $e] = [7];',
                'assertions' => [
                    '$e===' => '7',
                    '$i===' => '1',
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'float',
                    '$d===' => 'float|int|string',
                    '$g===' => 'int|string',
                    '$h===' => 'int',
                    '$v===' => '5',
                ],
            ],
            'keyedDestructuringWithAnIntKeyReadsTheIntKeysAFallbackOfStringKeysMayHide' => [
                'code' => '<?php
                    /** @param array{0: string, ...<string, int>} $s */
                    function isIntValue(array $s, int $i): bool {
                        [$i => $v] = $s;
                        /** @psalm-check-type-exact $v = int|string */;
                        return is_int($v);
                    }

                    /**
                     * @template I of int
                     * @param array{0: string, ...<string, int>} $s
                     * @param I $i
                     */
                    function templateOffset(array $s, int $i): void {
                        [$i => $v] = $s;
                        /** @psalm-check-type-exact $v = int|string */;
                    }

                    /** @param array{0: string, ...<non-decimal-int-string, int>} $s */
                    function neverAnIntKey(array $s, int $i): void {
                        [$i => $v] = $s;
                        /** @psalm-check-type-exact $v = string */;
                    }

                    /**
                     * @param array{0: string, 1: string, ...<string, int>} $s
                     * @param int<0, 1> $i
                     */
                    function rangeOfListedKeys(array $s, int $i): void {
                        [$i => $v] = $s;
                        /** @psalm-check-type-exact $v = string */;
                    }',
            ],
            'foreachKeyedDestructuringWithAVariableKey' => [
                'code' => '<?php
                    /** @param list<array{id: int, name: string}> $rows */
                    function ids(array $rows): int {
                        $key = "id";
                        $sum = 0;
                        foreach ($rows as [$key => $id]) {
                            $sum += $id;
                        }

                        return $sum;
                    }',
            ],
            'foreachKeyedDestructuringWithAKeyTheLoopChanges' => [
                'code' => '<?php
                    /** @var list<array{a: int, b: string}> $rows */
                    $rows = [];
                    $k = "a";
                    $x_items = [];
                    foreach ($rows as [$k => $x]) {
                        $x_items[] = $x;
                        $k = "b";
                    }

                    /** @var list<list{int, string}> $pairs */
                    $pairs = [];
                    $i = 0;
                    $v_items = [];
                    foreach ($pairs as [$i++ => $v]) {
                        $v_items[] = $v;
                    }

                    final class Keys {
                        public static string $k = "a";
                    }

                    Keys::$k = "a";
                    $p_items = [];
                    foreach ($rows as [Keys::$k => $p]) {
                        $p_items[] = $p;
                        Keys::$k = "b";
                    }

                    $rk = "a";
                    $alias = &$rk;
                    $r_items = [];
                    foreach ($rows as [$rk => $r]) {
                        $r_items[] = $r;
                        $alias = "b";
                    }

                    $ek = "a";
                    $e_items = [];
                    foreach ($rows as [$ek => $e]) {
                        $e_items[] = $e;
                        extract(["ek" => "b"]);
                    }',
                'assertions' => [
                    '$x_items===' => 'list<int|string>',
                    '$v_items===' => 'list<int|string>',
                    '$p_items===' => 'list<int|string>',
                    '$r_items===' => 'list<int|string>',
                    '$e_items===' => 'list<int|string>',
                ],
            ],
            'foreachKeyedDestructuringWithAKeyEvaluatedCodeMayChange' => [
                'code' => '<?php
                    /** @var list<array{a: int, b: string}> $rows */
                    $rows = [];
                    $k = "a";
                    $x_items = [];
                    foreach ($rows as [$k => $x]) {
                        $x_items[] = $x;
                        eval("\$k = \"b\";");
                    }',
                'assertions' => [
                    '$x_items===' => 'list<int|string>',
                ],
            ],
            'destructuringWithAVariableKeyInAConditionLeavesOutTheNullOfANullValue' => [
                'code' => '<?php
                    /** @return array{x: int}|null */
                    function point(int $c): ?array {
                        return $c ? ["x" => $c] : null;
                    }

                    $key = "x";
                    if ([$key => $x] = point(1)) {
                        echo $x + 1;
                    }',
            ],
            'destructureAKeyFromEachTypeOfAUnion' => [
                'code' => '<?php
                    /** @return array{author: int}|ArrayObject<string, string> */
                    function getComment() {
                        return ["author" => 1];
                    }

                    ["author" => $author] = getComment();',
                'assertions' => [
                    '$author' => 'int|string',
                ],
            ],
            'destructureAKeyFromTheFallbackOfAShape' => [
                'code' => '<?php
                    /** @return array{author: int, ...<string, string>} */
                    function getComment(): array {
                        return ["author" => 1];
                    }

                    ["author" => $author, "text" => $text] = getComment();',
                'assertions' => [
                    '$author' => 'int',
                    '$text' => 'string',
                ],
            ],
            'simpleVars' => [
                'code' => '<?php
                    list($a, $b) = ["a", "b"];',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'string',
                ],
            ],
            'simpleVarsWithSeparateTypes' => [
                'code' => '<?php
                    list($a, $b) = ["a", 2];',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'simpleVarsWithSeparateTypesInVar' => [
                'code' => '<?php
                    $bar = ["a", 2];
                    list($a, $b) = $bar;',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'varWithoutANameIsTheTypeOfTheWholeDestructuredValue' => [
                'code' => '<?php
                    /** @return array<mixed> */
                    function g(): array { return []; }

                    /** @var array{int, array{string, bool}} */
                    [$a, [$b, $c]] = g();

                    /** @var list<array{int, string}> $rows */
                    $rows = [];
                    /** @var array{float, string} */
                    foreach ($rows as [$d, $e]) {}',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'bool',
                    '$d===' => 'float',
                    '$e===' => 'string',
                ],
                'ignored_issues' => ['PossiblyUndefinedGlobalVariable'],
            ],
            'thisVar' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $a = "";

                        /** @var string */
                        public $b = "";

                        public function fooFoo(): string
                        {
                            list($this->a, $this->b) = ["a", "b"];

                            return $this->a;
                        }
                    }',
            ],
            'mixedNestedAssignment' => [
                'code' => '<?php
                    /** @psalm-suppress MissingReturnType */
                    function getMixed() {}

                    /**
                     * @psalm-suppress MixedArrayAccess
                     * @psalm-suppress MixedAssignment
                     */
                    list($a, list($b, $c)) = getMixed();',
                'assertions' => [
                    '$a' => 'mixed',
                    '$b' => 'mixed',
                    '$c' => 'mixed',
                ],
            ],
            'nestedDestructuringOfANullableShapeGivesNullToTheInnerItems' => [
                'code' => '<?php
                    /** @var list{list<int>}|null $s */
                    $s = rand(0, 1) ? [[1]] : null;
                    [[$a]] = $s;

                    /** @var list{list{int, string}}|null $t */
                    $t = rand(0, 1) ? [[1, "x"]] : null;
                    [[$b, $c]] = $t;

                    /** @var array{k: list{int}}|null $u */
                    $u = rand(0, 1) ? ["k" => [1]] : null;
                    ["k" => [$d]] = $u;',
                'assertions' => [
                    '$a===' => 'int|null',
                    '$b===' => 'int|null',
                    '$c===' => 'null|string',
                    '$d===' => 'int|null',
                ],
                'ignored_issues' => ['PossiblyUndefinedArrayOffset'],
            ],
            'destructuringARequiredKeyOfAShapeStaysWithoutNull' => [
                'code' => '<?php
                    /** @var array{a: 1, 0: 2} $shape */
                    $shape = ["a" => 1, 0 => 2];
                    ["a" => $fromKey, 0 => $fromIndex] = $shape;',
                'assertions' => [
                    '$fromKey===' => '1',
                    '$fromIndex===' => '2',
                ],
            ],
            'nestedDestructuringOfANullableListGivesNullToTheInnerItems' => [
                'code' => '<?php
                    /** @var list<list<int>>|null $s */
                    $s = rand(0, 1) ? [[1]] : null;
                    [[$a]] = $s;',
                'assertions' => [
                    '$a===' => 'int|null',
                ],
                'ignored_issues' => ['PossiblyUndefinedArrayOffset'],
            ],
            'nestedDestructuringOfAShapeOrFalseGivesNullToTheInnerItems' => [
                'code' => '<?php
                    /** @var list{list{int}}|false $s */
                    $s = rand(0, 1) ? [[1]] : false;
                    [[$a]] = $s;',
                'assertions' => [
                    '$a===' => 'int|null',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'nestedDestructuringOfANullableUntypedArray' => [
                'code' => '<?php
                    /** @var ?array $s */
                    $s = rand(0, 1) ? [[1]] : null;
                    [[$a]] = $s;

                    /** @var list{mixed}|null $t */
                    $t = rand(0, 1) ? [[1]] : null;
                    [[$b]] = $t;',
                'assertions' => [
                    '$a===' => 'mixed',
                    '$b===' => 'mixed',
                ],
                'ignored_issues' => [
                    'MixedArrayAccess',
                    'MixedAssignment',
                    'PossiblyNullArrayAccess',
                    'PossiblyUndefinedArrayOffset',
                ],
            ],
            'nestedDestructuringOfAShapeOrObjectGivesMixedToTheInnerItems' => [
                'code' => '<?php
                    /** @var list{list{int}}|object $s */
                    $s = rand(0, 1) ? [[1]] : new stdClass();
                    [[$a]] = $s;',
                'assertions' => [
                    '$a===' => 'mixed',
                ],
                'ignored_issues' => [
                    'MixedArrayAccess',
                    'MixedAssignment',
                    'PossiblyInvalidArrayAccess',
                ],
            ],
            'nestedDestructuringOfAnArrayAccessTakesWhatOffsetGetGives' => [
                'code' => '<?php
                    /** @var ArrayIterator<int, list{string}> $s */
                    $s = new ArrayIterator([["x"]]);
                    [[$a]] = $s;

                    /** @var list{list{int}}|ArrayIterator<int, list{string}> $t */
                    $t = rand(0, 1) ? [[1]] : new ArrayIterator([["x"]]);
                    [[$b]] = $t;',
                'assertions' => [
                    '$a===' => 'null|string',
                    '$b===' => 'int|null|string',
                ],
            ],
            'destructuringTakesTheItemOfTheShapeAndOfTheArrayAccess' => [
                'code' => '<?php
                    /** @var array{int}|ArrayAccess<int, string> $source */
                    $source = [1];
                    [$a] = $source;',
                'assertions' => [
                    '$a===' => 'int|null|string',
                ],
            ],
            'destructuringOfAShapeOrMixedKeepsTheMixedPart' => [
                'code' => '<?php
                    /** @param mixed $r */
                    function f($r): void {
                        $v = is_string($r) ? [$r, ""] : $r;
                        [, $b] = $v;

                        if ($b !== "") {
                            echo "reached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedAssignment'],
            ],
            'destructuringOfANonEmptyMixedItemOrMixedKeepsTheMixedPart' => [
                'code' => '<?php
                    /** @param array{non-empty-mixed}|mixed $v */
                    function f($v): void {
                        [$a] = $v;

                        if (!$a) {
                            echo "reached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedAssignment'],
            ],
            'destructuringOfAShapeOrMixedIntoAPropertyIsLikeADirectRead' => [
                'code' => '<?php
                    final class A {
                        /** @var int */
                        public $p = 0;
                    }
                    /** @param array{"a"}|mixed $v */
                    function f($v, A $a): void {
                        $a->p = $v[0];
                        [$a->p] = $v;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedAssignment'],
            ],
            'destructuringOfAnArrayOrMixedGivesWhatADirectReadGives' => [
                'code' => '<?php
                    /** @return mixed */
                    function value() {
                        return [];
                    }

                    $s = rand(0, 1) ? ["k" => 1, "n" => [""]] : value();
                    ["k" => $keyed, "n" => [$nested]] = $s;

                    /** @var array<string, int> $m */
                    $m = [];
                    $t = rand(0, 1) ? $m : value();
                    ["k" => $of_map] = $t;

                    foreach ([rand(0, 1) ? [1] : value()] as [$looped]) {}

                    $n = rand(0, 1) ? [1] : (rand(0, 1) ? null : value());
                    [$nullable] = $n;
                    $read = $n[0];',
                'assertions' => [
                    '$keyed===' => '1|mixed',
                    '$nested===' => 'mixed',
                    '$of_map===' => 'int|mixed',
                    '$looped===' => '1|mixed',
                    '$nullable===' => '1|mixed|null',
                    '$read===' => '1|mixed|null',
                ],
                'ignored_issues' => ['MixedArrayAccess', 'MixedAssignment', 'PossiblyNullArrayAccess'],
            ],
            'nestedDestructuringUnderAKeyTakesTheItemOfTheShapeAtTheKey' => [
                'code' => '<?php
                    /** @var array{user: array{id: int, name: string}, ok: bool} $data */
                    $data = ["user" => ["id" => 1, "name" => "x"], "ok" => true];
                    ["user" => ["id" => $id]] = $data;

                    /** @var array{a: array{k: int}, b: array{k: string}} $v */
                    $v = ["a" => ["k" => 1], "b" => ["k" => "x"]];
                    ["a" => ["k" => $k]] = $v;

                    /** @var array{a: array{k: int}, b: array{k: string}, c: bool} $w */
                    $w = ["a" => ["k" => 1], "b" => ["k" => "x"], "c" => true];
                    /** @var "a"|"b" $key */
                    $key = rand(0, 1) ? "a" : "b";
                    [$key => ["k" => $l]] = $w;

                    /** @var list{array{k: int}, bool} $s */
                    $s = [["k" => 1], true];
                    [0 => ["k" => $m]] = $s;

                    /** @var array{a: array{k: int}, b: bool}|array{a: array{k: string}} $u */
                    $u = rand(0, 1) ? ["a" => ["k" => 1], "b" => true] : ["a" => ["k" => "x"]];
                    ["a" => ["k" => $n]] = $u;',
                'assertions' => [
                    '$id===' => 'int',
                    '$k===' => 'int',
                    '$l===' => 'int|string',
                    '$m===' => 'int',
                    '$n===' => 'int|string',
                ],
            ],
            'destructuringUnderANumericStringKeyTakesTheItemsOfTheShapeAndOfItsIntFallback' => [
                'code' => '<?php
                    /**
                     * @param array{label: string, ...<int, int>} $data
                     * @param "1"|"label" $key
                     */
                    function f(array $data, string $key): void {
                        [$key => $value] = $data;

                        /** @psalm-check-type-exact $value = int|string */
                    }',
            ],
            'nestedDestructuringUnderANumericStringKeyAlsoTakesTheItemOfAnIntFallback' => [
                'code' => '<?php
                    /** @var array{label: array{k: string}, ...<int, array{k: int}>} $data */
                    $data = ["label" => ["k" => "x"]];
                    /** @var "1"|"label" $key */
                    $key = rand(0, 1) ? "1" : "label";
                    [$key => ["k" => $k]] = $data;',
                'assertions' => [
                    '$k===' => 'int|string',
                ],
            ],
            'explicitLiteralKey' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function takesList($a): void {}

                    $a = [1, 1 => 2, 3];
                    takesList($a);',
            ],
            'simpleTypeInfererNonEmptyList' => [
                'code' => '<?php

                    class Foo {
                        public const VARS = [
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "x",
                            "y",
                        ];
                    }

                    /** @param list<string> $vars */
                    function foo(array $vars): void {
                        print_r($vars);
                    }

                    foo(Foo::VARS);
                    ',
            ],
            'destructuringIntoOffsetsOfUndefinedVariable' => [
                'code' => '<?php
                    if (!isset($ticket[\'custid\']) || !$ticket[\'custid\']) {
                        [$ticket[\'requestor\'], $ticket[\'requestor_mail\']] = sscanf($ticket[\'req\'], "%[^<]<%[^>]");
                    } else {
                        [$ticket[\'requestor_mail\']] = sscanf($ticket[\'req\'], "<%[^>]");
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'PossiblyUndefinedGlobalVariable',
                    'UndefinedGlobalVariable',
                    'PossiblyUndefinedArrayOffset',
                    'PossiblyNullArrayAccess',
                    'MixedArrayAccess',
                    'MixedArrayAssignment',
                    'MixedAssignment',
                    'PossiblyInvalidArrayAccess',
                    'InvalidArrayOffset',
                    'MixedArgument',
                ],
            ],
            'destructuringIntoOffsetsOfUndefinedVariableWithUserFunction' => [
                'code' => '<?php
                    /** @return list{string, string}|null */
                    function parse(string $s) { return null; }

                    if (!isset($t[\'id\'])) {
                        [$t[\'a\'], $t[\'b\']] = parse(\'x\');
                    } else {
                        [$t[\'b\']] = parse(\'x\');
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'PossiblyUndefinedGlobalVariable',
                    'UndefinedGlobalVariable',
                    'PossiblyUndefinedArrayOffset',
                    'PossiblyNullArrayAccess',
                    'PossiblyInvalidArrayAccess',
                ],
            ],
            'unsealedShapeWithOneArgumentIsTheValueType' => [
                'code' => '<?php
                    /** @var array{a: int, ...<string>} $a */
                    $a = ["a" => 1];',
                'assertions' => [
                    '$a===' => 'array{a: int, ...<array-key, string>}',
                ],
            ],
            'shapesWithoutFieldsCanBeOpen' => [
                'code' => '<?php
                    /** @var array{...} $a */
                    $a = [];
                    /** @var list{...} $b */
                    $b = [];
                    /** @var array{...<int, string>} $c */
                    $c = [];
                    /** @var list{...<string>} $d */
                    $d = [];',
                'assertions' => [
                    '$a===' => 'array<array-key, mixed>',
                    '$b===' => 'list<mixed>',
                    '$c===' => 'array<int, string>',
                    '$d===' => 'list<string>',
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
            'arrayOfOtherValuesGivenToAListIsInvalid' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function loadByIds(array $ids): void {}

                    /** @param array<int, string> $names */
                    function test(array $names): void {
                        loadByIds($names);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayWithStringKeysGivenToAListIsInvalid' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function loadByIds(array $ids): void {}

                    /** @param non-empty-array<string, int> $ids */
                    function test(array $ids): void {
                        loadByIds($ids);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'shapeWithStringKeysGivenToAListIsInvalid' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function loadByIds(array $ids): void {}

                    function test(): void {
                        loadByIds(["first" => 1, "second" => 2]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'shapeWithAStringKeyAmongIntKeysGivenToAListIsInvalid' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function loadByIds(array $ids): void {}

                    /** @param array{0: int, a: int} $ids */
                    function test(array $ids): void {
                        loadByIds($ids);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayOfTheValuesOfAListGivenToItIsACoercion' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function loadByIds(array $ids): void {}

                    /** @param array<int, int> $ids */
                    function test(array $ids): void {
                        loadByIds($ids);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayWithAnyKeysAndTheValuesOfAListGivenToItIsACoercion' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function loadByIds(array $ids): void {}

                    /** @param array<array-key, int> $ids */
                    function test(array $ids): void {
                        loadByIds($ids);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'shapeWithIntKeysOutOfOrderGivenToAListIsACoercion' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function loadByIds(array $ids): void {}

                    /** @param array{1: int, 0: int} $ids */
                    function test(array $ids): void {
                        loadByIds($ids);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayWithKeysThatMayBeIntsGivenToAListIsACoercion' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function loadByIds(array $ids): void {}

                    /** @param array<""|int, int> $ids */
                    function test(array $ids): void {
                        loadByIds($ids);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'listGivenToAListShapeIsACoercion' => [
                'code' => '<?php
                    /** @param list{int, int} $pair */
                    function takesPair(array $pair): void {}

                    /** @param non-empty-list<int> $ids */
                    function test(array $ids): void {
                        takesPair($ids);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayOfOtherValuesGivenToANonEmptyListIsInvalid' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $ids */
                    function loadByIds(array $ids): void {}

                    /** @param array<int, string> $names */
                    function test(array $names): void {
                        loadByIds($names);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'shapeWithStringKeysReturnedAsAListIsInvalid' => [
                'code' => '<?php
                    /** @return list<int> */
                    function ids(): array {
                        return ["first" => 1, "second" => 2];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'destructuredNullableListIntoATypedProperty' => [
                'code' => '<?php
                    final class P {
                        public int $p = 0;
                    }

                    /** @param list{int}|null $s */
                    function f(?array $s, P $o): void {
                        [$o->p] = $s;
                    }',
                'error_message' => 'PossiblyNullPropertyAssignmentValue',
            ],
            'keyedDestructuringIntoAPropertyChecksItsType' => [
                'code' => '<?php
                    final class O {
                        public int $p = 0;
                    }

                    function f(O $o): void {
                        ["k" => $o->p] = ["k" => "str"];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'destructuringAMixedPositionOfAShapeIntoAPropertyIsAMixedAssignment' => [
                'code' => '<?php
                    class A {
                        private string $s = "";

                        /** @param array{mixed} $shape */
                        public function set(array $shape): void {
                            [$this->s] = $shape;
                        }
                    }',
                'error_message' => 'MixedAssignment',
            ],
            'keyedDestructuringOfANullValueIntoAPropertyWithAVar' => [
                'code' => '<?php
                    class A {
                        private string $s = "";

                        /** @param array{a: string}|null $row */
                        public function set(?array $row): void {
                            /** @var string $this->s */
                            ["a" => $this->s] = $row;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyAssignmentValue',
            ],
            'keyedDestructuringIntoThis' => [
                'code' => '<?php
                    final class A {
                        /** @param array{a: A} $row */
                        public function f(array $row): void {
                            ["a" => $this] = $row;
                        }
                    }',
                'error_message' => 'InvalidScope',
            ],
            'keyedDestructuringIntoTheVariableOfTheLoop' => [
                'code' => '<?php
                    for ($i = 0; $i < 10; $i++) {
                        ["a" => $i] = ["a" => 1];
                    }',
                'error_message' => 'LoopInvalidation',
            ],
            'keyedDestructuringIntoAByReferenceParameterIsImpure' => [
                'code' => '<?php
                    /**
                     * @param array{a: int} $row
                     * @psalm-pure
                     */
                    function f(int &$x, array $row): int {
                        ["a" => $x] = $row;
                        return 1;
                    }',
                'error_message' => 'ImpureByReferenceAssignment',
            ],
            'destructuringWithKeyedAndUnkeyedEntries' => [
                'code' => '<?php
                    /** @param array<int, float> $source */
                    function f(array $source): float {
                        [0 => $a, $b] = $source;
                        return $a + $b;
                    }',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - Cannot mix keyed and unkeyed array entries in assignments',
            ],
            'destructuringWithAnEmptyKeyedEntry' => [
                'code' => '<?php
                    /** @param array<int, float> $source */
                    function f(array $source): float {
                        [0 => $a, , 2 => $b] = $source;
                        return $a + $b;
                    }',
                'error_message' => 'Cannot use empty array entries in keyed array assignment',
            ],
            'destructuringWithAnEmptyKeyedEntryBeforeATrailingComma' => [
                'code' => '<?php
                    ["a" => $a, , ] = ["a" => 1];',
                'error_message' => 'Cannot use empty array entries in keyed array assignment',
            ],
            'listWithAnEmptyKeyedEntryBeforeATrailingComma' => [
                'code' => '<?php
                    list("a" => $a, , ) = ["a" => 1];',
                'error_message' => 'Cannot use empty array entries in keyed array assignment',
            ],
            'destructuringIntoAnEmptyList' => [
                'code' => '<?php
                    [, ] = [1];',
                'error_message' => 'Cannot use empty list',
            ],
            'destructuringWithASpread' => [
                'code' => '<?php
                    [...$a] = [1];',
                'error_message' => 'Spread operator is not supported in assignments',
            ],
            'destructuringAMixedVariableNamesTheSource' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): void {
                        [$a] = $m;
                    }',
                'error_levels' => ['MixedAssignment'],
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Cannot access array value on mixed variable $m',
            ],
            'destructuredMixedOrIntIsPossiblyInvalid' => [
                'code' => '<?php
                    function f(mixed $m, bool $b): void {
                        if ($b) {
                            $m = 5;
                        }

                        [$_a] = $m;
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess',
                'error_levels' => ['MixedArrayAccess', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'destructuringAPossiblyNonArrayVariableNamesTheSource' => [
                'code' => '<?php
                    /** @param array<int, int>|Countable $b */
                    function f($b): void {
                        [$a] = $b;
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Cannot access array value on non-array variable $b of type Countable',
            ],
            'destructuringANonArrayVariableNamesTheSource' => [
                'code' => '<?php
                    /** @param string $s */
                    function f($s): void {
                        [$a] = $s;
                    }',
                'error_levels' => ['InvalidArrayOffset'],
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Cannot access array value on non-array variable $s of type string',
            ],
            'destructuringANullVariableNamesTheSource' => [
                'code' => '<?php
                    /** @param null $source */
                    function f($source): void {
                        list($a) = $source;
                    }',
                'error_levels' => ['InvalidArrayOffset'],
                'error_message' => 'PossiblyNullArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30 - Cannot access array value on null variable $source',
            ],
            'foreachDestructuringWithKeyedAndUnkeyedEntries' => [
                'code' => '<?php
                    foreach ([[1, 2]] as [0 => $a, $b]) {
                        echo $a + $b;
                    }',
                'error_message' => 'Cannot mix keyed and unkeyed array entries in assignments',
            ],
            'destructuringAKeyMissingFromASealedShape' => [
                'code' => '<?php
                    $source = ["a" => 1, "b" => 2];
                    ["a" => $a, "c" => $c] = $source;',
                'error_message' => "InvalidArrayOffset - src" . DIRECTORY_SEPARATOR . "somefile.php:3:40 - Cannot access value with offset",
            ],
            'destructuringAVariableKeyMissingFromASealedShape' => [
                'code' => '<?php
                    $source = ["a" => 1, "b" => 2];
                    $ck = "c";
                    ["a" => $a, $ck => $c] = $source;',
                'error_message' => "InvalidArrayOffset - src" . DIRECTORY_SEPARATOR . "somefile.php:4:40 - Cannot access value with offset 'c",
            ],
            'destructuringWithAnUndefinedKey' => [
                'code' => '<?php
                    ["a" => $a, $undefined => $b] = ["a" => 1];',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'destructuringAnEmptyArray' => [
                'code' => '<?php
                    /** @return array{} */
                    function none(): array {
                        return [];
                    }

                    [$p] = none();',
                'error_message' => "InvalidArrayOffset - src" . DIRECTORY_SEPARATOR . "somefile.php:7:22 - Cannot access value with offset 0",
            ],
            'destructuringAKeyOfAnEmptyArray' => [
                'code' => '<?php
                    $e = [];
                    ["a" => $p] = $e;',
                'error_message' => "InvalidArrayOffset - src" . DIRECTORY_SEPARATOR . "somefile.php:3:29 - Cannot access value with offset",
            ],
            'nestedDestructuringUnderAnOptionalKey' => [
                'code' => '<?php
                    /** @param array{user?: array{id: int}} $data */
                    function f(array $data): int {
                        ["user" => ["id" => $id]] = $data;
                        return $id;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36',
            ],
            'nestedDestructuringUnderAKeyOnlyTheFallbackOfTheShapeHas' => [
                'code' => '<?php
                    /** @param array{user: array{id: int}, ...<string, string>} $data */
                    function f(array $data): void {
                        ["other" => [$x]] = $data;
                        echo $x;
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:37 - Cannot destructure non-array of type string',
            ],
            'destructuringAPositionMissingFromSomeOfTheTypes' => [
                'code' => '<?php
                    /** @param list{int, int}|ArrayObject<int, int> $source */
                    function f($source): void {
                        [$a, $b, $c] = $source;
                        echo $a, $b, $c;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34 - Cannot access value with offset 2',
            ],
            'destructuringAKeyMissingFromSomeOfTheTypes' => [
                'code' => '<?php
                    /** @param array{a: int}|ArrayObject<string, int> $source */
                    function f($source): void {
                        ["c" => $c] = $source;
                        echo $c;
                    }',
                'error_message' => "PossiblyInvalidArrayOffset - src" . DIRECTORY_SEPARATOR . "somefile.php:4:33 - Cannot access value with offset",
            ],
            'destructuringInAConditionKeepsTheNullOfANullableItem' => [
                'code' => '<?php
                    /** @return list{?int, int}|null */
                    function pair(int $c): ?array {
                        return $c ? [null, $c] : null;
                    }

                    if ([$a, $b] = pair(1)) {
                        echo $a + $b;
                    }',
                'error_message' => 'PossiblyNullOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:30 - Left operand',
            ],
            'keyedDestructuringOfAMixedValueIsAMixedAssignment' => [
                'code' => '<?php
                    /** @return array{name: mixed} */
                    function row(): array {
                        return ["name" => "x"];
                    }

                    ["name" => $name] = row();

                    echo strlen((string) $name);',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Unable to determine the type that $name is being assigned to',
            ],
            'keyedDestructuringOfAMixedValueFromAMapIsAMixedAssignment' => [
                'code' => '<?php
                    /** @return array<string, mixed> */
                    function row(): array {
                        return [];
                    }

                    ["name" => $name] = row();

                    echo strlen((string) $name);',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Unable to determine the type that $name is being assigned to',
            ],
            'thisVarWithBadType' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a = 0;

                        /** @var string */
                        public $b = "";

                        public function fooFoo(): string
                        {
                            list($this->a, $this->b) = ["a", "b"];

                            return $this->a;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:11',
            ],
            'explicitVariableKey' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function takesList($a): void {}

                    /** @return array-key */
                    function getKey() {
                        return 0;
                    }

                    $a = [getKey() => 1];
                    takesList($a);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
        ];
    }

    public function testDestructuringAShapeOrMixedIsOneMixedAssignment(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param mixed $r */
                function f($r): void {
                    /** @psalm-suppress MixedAssignment */
                    $v = is_string($r) ? [$r, ""] : $r;
                    /** @psalm-suppress MixedArrayAccess */
                    [$a, $b] = $v;
                    /** @psalm-trace $a, $b */;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ' ' . $issue->type . ' ' . $issue->message;
        }

        self::assertSame(
            [
                '7 MixedAssignment Unable to determine the type of this assignment',
                '8 Trace $a: mixed|string',
                '8 Trace $b: \'\'|mixed',
            ],
            $issues,
        );
    }

    public function testDestructuringAnOptionalKeyGivesNullLikeADirectRead(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array{a?: 1} $shape */
                function byKey(array $shape): void {
                    ["a" => $fromKey] = $shape;
                    /** @psalm-trace $fromKey */;
                    $read = $shape["a"];
                    /** @psalm-trace $read */;
                    if ($fromKey === null) {
                        echo "missing";
                    }
                }
                /** @param array{0?: 1} $list */
                function index(array $list): void {
                    [$fromIndex] = $list;
                    /** @psalm-trace $fromIndex */;
                }
                /** @param list<array{a?: 1}> $rows */
                function rows(array $rows): void {
                    foreach ($rows as ["a" => $z]) {
                        /** @psalm-trace $z */;
                    }
                }
                /** @param array{a?: 1} $shape */
                function suppressed(array $shape): void {
                    /** @psalm-suppress PossiblyUndefinedArrayOffset */
                    ["a" => $fromKey] = $shape;
                    /** @psalm-trace $fromKey */;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ' ' . $issue->type . ' ' . $issue->message;
        }

        self::assertSame(
            [
                '4 PossiblyUndefinedArrayOffset Possibly undefined array key',
                '5 Trace $fromKey: 1|null',
                '6 PossiblyUndefinedArrayOffset Possibly undefined array key $shape[\'a\'] on array{a?: 1}',
                '7 Trace $read: 1|null',
                '14 PossiblyUndefinedArrayOffset Possibly undefined array key',
                '15 Trace $fromIndex: 1|null',
                '19 PossiblyUndefinedArrayOffset Possibly undefined array key',
                '20 Trace $z: 1|null',
                '27 Trace $fromKey: 1',
            ],
            $issues,
        );
    }

    public function testDestructuringTheFirstItemOfAGenericListGivesItsValueType(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<int> $list */
                function unkeyed(array $list): void {
                    [$fromIndex] = $list;
                    /** @psalm-trace $fromIndex */;
                    $read = $list[0];
                    /** @psalm-trace $read */;
                }
                /** @param list<int> $list */
                function keyed(array $list): void {
                    [0 => $fromKey] = $list;
                    /** @psalm-trace $fromKey */;
                }
                /** @param array<string, int> $data */
                function keys(array $data): void {
                    [$first] = array_keys($data);
                    /** @psalm-trace $first */;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ' ' . $issue->type . ' ' . $issue->message;
        }

        self::assertSame(
            [
                '4 PossiblyUndefinedArrayOffset Possibly undefined array key',
                '5 Trace $fromIndex: int',
                '7 Trace $read: int',
                '11 PossiblyUndefinedArrayOffset Possibly undefined array key',
                '12 Trace $fromKey: int',
                '16 PossiblyUndefinedArrayOffset Possibly undefined array key',
                '17 Trace $first: string',
            ],
            $issues,
        );
    }
}
