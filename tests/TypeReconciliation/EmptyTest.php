<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;

use const DIRECTORY_SEPARATOR;

final class EmptyTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerImpossibleComparisonWithEmptyArray')]
    public function testAnImpossibleComparisonWithAnEmptyArrayIsReportedOnce(string $code, array $expected): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        self::assertSame($expected, array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerImpossibleComparisonWithEmptyArray(): iterable
    {
        yield 'a non-empty array or null' => [
            '<?php
                function f(): void {
                    $x = rand(0, 1) ? [1] : null;
                    if ($x === []) {}
                }',
            ['TypeDoesNotContainType'],
        ];

        yield 'a non-empty array or an object' => [
            '<?php
                final class Data {}

                function f(): void {
                    $x = rand(0, 1) ? [1] : new Data();
                    if ($x === []) {}
                }',
            ['TypeDoesNotContainType'],
        ];
    }

    public function testArrayKeyExistsOfAMixedVariableLeavesItSetOutsideTheCondition(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return mixed */
                function mixedValue() {
                    return json_decode("{}", true);
                }

                /** @param mixed $_m */
                function takesMixed($_m): void {}

                function inWhile(): void {
                    if (rand(0, 1)) {
                        $a = mixedValue();
                    }

                    while (!array_key_exists("k", $a)) {
                        $a = mixedValue();
                    }

                    takesMixed($a);
                }

                function inIf(): void {
                    if (rand(0, 1)) {
                        $a = mixedValue();
                    }

                    if (!array_key_exists("k", $a)) {
                        return;
                    }

                    takesMixed($a);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $lines = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'PossiblyUndefinedVariable') {
                $lines[] = $issue->line_from;
            }
        }

        // the condition reads the variable; once it is false, the variable is set
        self::assertSame([15, 27], $lines);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'nonEmptyOffsetOfAGenericArrayIsAKeyOfTheArray' => [
                'code' => '<?php
                    /** @param array{id: int, ...} $row */
                    function getId(array $row): int {
                        return $row["id"];
                    }

                    /** @param array<string, int> $a */
                    function f(array $a): int {
                        return !empty($a["id"]) ? getId($a) : 0;
                    }

                    /** @var array<string, int> $a */
                    $a = [];

                    $checked = !empty($a["id"]) ? $a : null;',
                'assertions' => [
                    '$checked===' => 'array{id: int, ...<string, int>}|null',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'emptyOfAPossiblyUndefinedTemplateBoundedByANeverEmptyTypeIsPossible' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param array{handler?: T} $options
                     */
                    function optionalOffset(array $options): void {
                        if (empty($options["handler"])) {
                            echo "no handler";
                        }
                    }

                    /**
                     * @template T of non-empty-list<int>
                     * @param array{list?: T} $options
                     */
                    function optionalList(array $options): void {
                        if (empty($options["list"])) {
                            echo "no list";
                        }
                    }

                    /** @template T of object */
                    interface Loader {
                        /**
                         * @return T
                         * @throws RuntimeException
                         */
                        public function load(int $id): object;
                    }

                    /**
                     * @template T of object
                     * @param Loader<T> $loader
                     */
                    function exists(Loader $loader, int $id): bool {
                        try {
                            $entity = $loader->load($id);
                        } catch (RuntimeException) {
                        }

                        if (empty($entity)) {
                            return false;
                        }

                        return true;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nonEmptyNestedOffsetOfGenericArraysIsAKeyOfBoth' => [
                'code' => '<?php
                    /** @var array<string, array<string, int>> $a */
                    $a = [];

                    $checked = !empty($a["x"]["y"]) ? $a : null;',
                'assertions' => [
                    '$checked===' => 'array{x: array{y: int, ...<string, int>}, ...<string, array<string, int>>}|null',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'truthyOffsetOfAListKeepsTheList' => [
                'code' => '<?php
                    /** @var list<int> $l */
                    $l = [];

                    /** @var array<string, int> $a */
                    $a = [];

                    /** @var string $k */
                    $k = "";

                    $checked_list = $l[0] ? $l : null;
                    $checked_variable_offset = $a[$k] ? $a : null;',
                'assertions' => [
                    '$checked_list===' => 'list<int>|null',
                    '$checked_variable_offset===' => 'array<string, int>|null',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'PossiblyUndefinedArrayOffset', 'PossiblyUndefinedIntArrayOffset'],
            ],
            'whileLeftOnceAnOffsetOfAMixedVariableIsSetLeavesTheVariableSet' => [
                'code' => '<?php
                    /** @return mixed */
                    function mixedValue() {
                        return json_decode("{}", true);
                    }

                    /** @param mixed $_m */
                    function takesMixed($_m): void {}

                    function f(): void {
                        if (rand(0, 1)) {
                            $a = mixedValue();
                        }

                        while (!isset($a["k"])) {
                            $a = mixedValue();
                        }

                        takesMixed($a);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'forLeftOnceAnOffsetOfAMixedVariableIsSetLeavesTheVariableSet' => [
                'code' => '<?php
                    /** @return mixed */
                    function mixedValue() {
                        return json_decode("{}", true);
                    }

                    /** @param mixed $_m */
                    function takesMixed($_m): void {}

                    function f(): void {
                        if (rand(0, 1)) {
                            $a = mixedValue();
                        }

                        for (; !isset($a["k"]); ) {
                            $a = mixedValue();
                        }

                        takesMixed($a);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'whileLeftOnceAPropertyOfAMixedVariableIsSetLeavesTheVariableSet' => [
                'code' => '<?php
                    /** @return mixed */
                    function mixedValue() {
                        return json_decode("{}", true);
                    }

                    /** @param mixed $_m */
                    function takesMixed($_m): void {}

                    function f(): void {
                        if (rand(0, 1)) {
                            $p = mixedValue();
                        }

                        while (!isset($p->a)) {
                            $p = mixedValue();
                        }

                        takesMixed($p);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedPropertyFetch'],
            ],
            'offsetOfAMixedVariableInAnAndConditionOfAWhileOrAssertNarrowsItAsInAnIf' => [
                'code' => '<?php
                    function g(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $p, mixed $q, mixed $r): void {
                        if (!empty($p["a"]) && rand(0, 1)) {
                            g($p["b"]);
                        }

                        while (!empty($q["a"]) && rand(0, 1)) {
                            g($q["b"]);
                            break;
                        }

                        assert(!empty($r["a"]) && rand(0, 1));
                        g($r["b"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAVariableTheConditionAlsoNarrowsIsKnownInAWhileAndAndAssert' => [
                'code' => '<?php
                    function g(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $p, mixed $q, mixed $r): void {
                        while (is_array($p) && !empty($p["a"])) {
                            g($p["a"]);
                            break;
                        }

                        $_ = is_array($q) && !empty($q["a"]) && g($q["a"]);

                        assert(is_array($r) && !empty($r["a"]));
                        g($r["a"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyOnRequiredKeyOfANestedShape' => [
                'code' => '<?php
                    /**
                     * @param array{foo: array{bar: string}} $a
                     */
                    function f(array $a): bool {
                        return empty($a["foo"]["bar"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'emptyOnKeyOfAShapeUnderAnOffsetThatMayBeMissing' => [
                'code' => '<?php
                    /** @param array<string, array{b: stdClass}> $a */
                    function genericParent(array $a): void {
                        if (empty($a["x"]["b"])) {
                            echo "no x.b";
                        }
                    }

                    /** @param array{a: int, ...<string, array{b: stdClass}>} $a */
                    function unsealedParent(array $a): void {
                        if (empty($a["x"]["b"])) {
                            echo "no x.b";
                        }
                    }',
            ],
            'emptyOnAnOffsetOfAVariableThatMayBeUnset' => [
                'code' => '<?php
                    /** @param array{x: array{b: stdClass}} $v */
                    function nested(array $v): void {
                        if (rand(0, 1)) {
                            $a = $v;
                        }
                        if (empty($a["x"]["b"])) {
                            echo "a may be unset";
                        }
                    }

                    /** @param list{stdClass} $v */
                    function listItem(array $v): void {
                        if (rand(0, 1)) {
                            $a = $v;
                        }
                        if (empty($a[0])) {
                            echo "a may be unset";
                        }
                    }',
            ],
            'propertyOfAnObjectThatMayBeUnsetMayBeMissing' => [
                'code' => '<?php
                    final class C {
                        public stdClass $p;

                        public function __construct() {
                            $this->p = new stdClass();
                        }
                    }

                    function emptyProperty(): void {
                        if (rand(0, 1)) {
                            $o = new C();
                        }
                        if (empty($o->p)) {
                            echo "o may be unset";
                        }
                    }

                    function issetProperty(): void {
                        if (rand(0, 1)) {
                            $o = new C();
                        }
                        if (isset($o->p)) {
                            echo "o is set";
                        }
                    }

                    function coalesceProperty(): ?stdClass {
                        if (rand(0, 1)) {
                            $o = new C();
                        }
                        return $o->p ?? null;
                    }',
            ],
            'emptyOnKeyOfAShapeUnderAnOptionalKey' => [
                'code' => '<?php
                    /** @param array{x?: array{b: stdClass}} $a */
                    function optionalParent(array $a): void {
                        if (empty($a["x"]["b"])) {
                            echo "no x.b";
                        }
                    }

                    /** @param array{x: array{b?: array{c: stdClass}}} $a */
                    function optionalMiddle(array $a): void {
                        if (empty($a["x"]["b"]["c"])) {
                            echo "no x.b.c";
                        }
                    }',
            ],
            'emptyOnDeeperKeyUnderAnOffsetThatMayBeMissing' => [
                'code' => '<?php
                    /** @param array<string, array{b: array{c: stdClass}}> $a */
                    function missingFirst(array $a): void {
                        if (empty($a["x"]["b"]["c"])) {
                            echo "no x.b.c";
                        }
                    }

                    /** @param array{x: array<string, array{c: stdClass}>} $a */
                    function missingMiddle(array $a): void {
                        if (empty($a["x"]["y"]["c"])) {
                            echo "no x.y.c";
                        }
                    }',
            ],
            'emptyOnKeyAnUnsealedShapeDoesNotListUnderAKeyTheShapeAlwaysHas' => [
                'code' => '<?php
                    /** @param array{x: array{known: int, ...<string, stdClass>}} $a */
                    function f(array $a): void {
                        if (empty($a["x"]["b"])) {
                            echo "no x.b";
                        }
                    }',
            ],
            'emptyOnKeyOfAShapeUnderAnOffsetOfAPropertyThatMayBeMissing' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, array{b: stdClass}> */
                        public array $a = [];

                        /** @var array<string, array{b: stdClass}> */
                        public static array $s = [];

                        public function f(): void {
                            if (empty($this->a["x"]["b"])) {
                                echo "no x.b";
                            }

                            if (empty(self::$s["x"]["b"])) {
                                echo "no x.b";
                            }
                        }
                    }',
            ],
            'emptyOnTwoKeysOfAShapeUnderAnOffsetThatMayBeMissing' => [
                'code' => '<?php
                    /** @param array<string, array{b: stdClass, c: stdClass}> $a */
                    function inOneCondition(array $a): void {
                        if (empty($a["x"]["b"]) && empty($a["x"]["c"])) {
                            echo "no x";
                        }
                    }

                    /** @param array<string, array{b: stdClass, c: stdClass}> $a */
                    function nested(array $a): void {
                        if (empty($a["x"]["b"])) {
                            if (empty($a["x"]["c"])) {
                                echo "no x";
                            }
                        }
                    }',
            ],
            'emptyOnKeyOfAShapeUnderAnOffsetThatMayBeMissingNarrowsTheArray' => [
                'code' => '<?php
                    /** @param array<string, array{b: stdClass}> $a */
                    function f(array $a): stdClass {
                        if (empty($a["x"]["b"])) {
                            return new stdClass;
                        }

                        return $a["x"]["b"];
                    }',
            ],
            'emptyOnRequiredShapeKey' => [
                'code' => '<?php
                    /** @param array{foo: string} $arg */
                    function foo(array $arg): bool {
                        return empty($arg["foo"]);
                    }',
            ],
            'emptyOnRequiredKeyOfAnUnsealedShape' => [
                'code' => '<?php
                    /** @param array{foo: array, ...} $arg */
                    function anyRest(array $arg): bool {
                        return empty($arg["foo"]);
                    }

                    /** @param array{foo: array, ...<string, int>} $arg */
                    function typedRest(array $arg): bool {
                        return empty($arg["foo"]);
                    }

                    /** @param array{1: array, ...} $arg */
                    function numericStringKey(array $arg): bool {
                        return empty($arg["1"]);
                    }

                    /** @param array{foo: array{bar: string, ...}, ...} $arg */
                    function nested(array $arg): bool {
                        return empty($arg["foo"]["bar"]);
                    }

                    /** @param non-empty-list<string> $arg */
                    function firstOfANonEmptyList(array $arg): bool {
                        return empty($arg[0]);
                    }',
            ],
            'nonEmptyMixedMayStillBeAnyTruthyValue' => [
                'code' => '<?php
                    /** @var mixed $foo */
                    if (!empty($foo)) {
                        if ($foo === "a") {
                            echo 1;
                        }
                        if ($foo === true) {
                            echo 2;
                        }
                    }',
            ],
            'emptyMixedMayStillBeAnyFalsyValue' => [
                'code' => '<?php
                    /** @var mixed $foo */
                    if (empty($foo)) {
                        if ($foo === 0) {
                            echo 1;
                        }
                        if ($foo === null) {
                            echo 2;
                        }
                        if ($foo === false) {
                            echo 3;
                        }
                    }',
            ],
            'emptyOfAnOffsetWithAKeyThatMayBeAnyString' => [
                'code' => '<?php
                    function f(string $k): void {
                        $a = ["key" => "test"];
                        if (empty($a[$k])) {
                            echo "empty";
                        }
                    }',
            ],
            'emptyOfAnOptionalOffsetWithALiteralKeyVariable' => [
                'code' => '<?php
                    /** @param array{key?: non-empty-string} $a */
                    function f(array $a): void {
                        $k = "key";
                        if (empty($a[$k])) {
                            echo "empty";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'emptyOfAnOffsetOfAnOpenShapeWithALiteralKeyVariable' => [
                'code' => '<?php
                    /** @param array<string, string> $a */
                    function f(array $a): void {
                        $k = "key";
                        if (empty($a[$k])) {
                            echo "empty";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'emptyOnBoolDefinedInSomeBranches' => [
                'code' => '<?php
                    function f(bool $c): bool {
                        if ($c) {
                            $distinct = true;
                        }
                        return empty($distinct);
                    }',
            ],
            'emptyOnBoolDefinedInALoop' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l): bool {
                        foreach ($l as $_) {
                            $seen = true;
                        }
                        return !empty($seen);
                    }',
            ],
            'emptyOnBoolDefinedInATry' => [
                'code' => '<?php
                    function g(): void {}
                    function f(): bool {
                        try {
                            $done = true;
                            g();
                        } catch (Exception $e) {
                        }
                        return empty($done);
                    }',
            ],
            'ifNotUndefinedAndEmpty' => [
                'code' => '<?php
                    $a = !empty($b) ? $b : null;',
                'assertions' => [
                    '$a' => 'non-empty-mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'emptyArrayVar' => [
                'code' => '<?php
                    function a(array $in): void
                    {
                        $r = [];
                        foreach ($in as $entry) {
                            if (!empty($entry["a"])) {
                                $r[] = [];
                            }
                            if (empty($entry["a"])) {
                                $r[] = [];
                            }
                        }
                    }

                    function b(array $in): void
                    {
                        $i = 0;
                        foreach ($in as $entry) {
                            if (!empty($entry["a"])) {
                                $i--;
                            }
                            if (empty($entry["a"])) {
                                $i++;
                            }
                        }
                    }

                    function c(array $in): void
                    {
                        foreach ($in as $entry) {
                            if (!empty($entry["a"])) {}
                        }
                        foreach ($in as $entry) {
                            if (empty($entry["a"])) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'removeEmptyArray' => [
                'code' => '<?php
                    $arr_or_string = [];

                    if (rand(0, 1)) {
                      $arr_or_string = "hello";
                    }

                    /** @return void **/
                    function foo(string $s) {}

                    if (!empty($arr_or_string)) {
                        foo($arr_or_string);
                    }',
            ],
            'emptyArrayReconciliationThenIf' => [
                'code' => '<?php
                    /**
                     * @param string|string[] $a
                     */
                    function foo($a): string {
                        if (is_string($a)) {
                            return $a;
                        } elseif (empty($a)) {
                            return "goodbye";
                        }

                        if (isset($a[0])) {
                            return $a[0];
                        };

                        return "not found";
                    }',
            ],
            'emptyStringReconciliationThenIf' => [
                'code' => '<?php
                    /**
                     * @param Exception|string|string[] $a
                     */
                    function foo($a): string {
                        if (is_array($a)) {
                            return "hello";
                        } elseif (empty($a)) {
                            return "goodbye";
                        }

                        if (is_string($a)) {
                            return $a;
                        };

                        return "an exception";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'emptyExceptionReconciliationAfterIf' => [
                'code' => '<?php
                    /**
                     * @param Exception|null $a
                     */
                    function foo($a): string {
                        if ($a && $a->getMessage() === "hello") {
                            return "hello";
                        } elseif (empty($a)) {
                            return "goodbye";
                        }

                        return $a->getMessage();
                    }',
            ],
            'noFalsyLeak' => [
                'code' => '<?php
                    function foo(string $s): void {
                      if (empty($s) || $s === "hello") {}
                    }',
            ],
            'noRedundantConditionOnMixed' => [
                'code' => '<?php
                    function testarray(array $data): void {
                        foreach ($data as $item) {
                            if (!empty($item["a"]) && !empty($item["b"]["c"])) {
                                echo "Found\n";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'dontBleedEmptyAfterExtract' => [
                'code' => '<?php
                    function foo(array $args): void {
                      extract($args);
                      if ((empty($arr) && empty($a)) || $c === 0) {
                      } else {
                        foreach ($arr as $b) {}
                      }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'emptyTKeyedArray' => [
                'code' => '<?php
                    $arr = [
                        "profile" => [
                            "foo" => "bar",
                        ],
                        "groups" => [
                            "foo" => "bar",
                            "hide"  => rand(0, 5),
                        ],
                    ];

                    foreach ($arr as $item) {
                        if (empty($item["hide"]) || $item["hide"] === 3) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'alwaysBoolResult' => [
                'code' => '<?php
                    function takesBool(bool $p): void {}
                    takesBool(empty($q));',
            ],
            'noRedundantConditionAfterFalsyIntChecks' => [
                'code' => '<?php
                    function foo(int $t) : void {
                        if (!$t) {
                            foreach ([0, 1, 2] as $a) {
                                if (!$t) {
                                    $t = $a;
                                }
                            }
                        }
                    }',
            ],
            'noRedundantConditionAfterEmptyMixedChecks' => [
                'code' => '<?php
                    function foo($t) : void {
                        if (empty($t)) {
                            foreach ($GLOBALS["u"] as $a) {
                                if (empty($t)) {
                                    $t = $a;
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MissingParamType'],
            ],
            'canBeNonEmptyArray' => [
                'code' => '<?php
                    function _processScopes($scopes) : void {
                        if (!is_array($scopes) && !empty($scopes)) {
                            $scopes = explode(" ", trim($scopes));
                        } else {
                            // false is allowed here
                        }

                        if (empty($scopes)){}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MissingParamType', 'MixedArgument', 'RiskyTruthyFalsyComparison'],
            ],
            'multipleEmptiesInCondition' => [
                'code' => '<?php
                    /** @param array<int, int> $o */
                    function foo(array $o) : void {
                        if (empty($o[0]) && empty($o[1])) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'multipleEmptiesInConditionWithMixedOffset' => [
                'code' => '<?php
                    /** @param array $o */
                    function foo(array $o) : void {
                        if (empty($o[0]) && empty($o[1])) {}
                    }',
            ],
            'unsetChangesArrayEmptiness' => [
                'code' => '<?php
                    function foo(array $n): void {
                        if (empty($n)) {
                            return;
                        }
                        while (!empty($n)) {
                            unset($n[rand(0, 10)]);
                        }
                    }',
            ],
            'unsetChangesComplicatedArrayEmptiness' => [
                'code' => '<?php
                    function contains(array $data, array $needle): bool {
                        if (empty($data) || empty($needle)) {
                            return false;
                        }
                        $stack = [];

                        while (!empty($needle)) {
                            $key = key($needle);
                            $val = $needle[$key];
                            unset($needle[$key]);

                            if (array_key_exists($key, $data) && is_array($val)) {
                                $next = $data[$key];
                                unset($data[$key]);

                                if (!empty($val)) {
                                    $stack[] = [$val, $next];
                                }
                            } elseif (!array_key_exists($key, $data) || $data[$key] != $val) {
                                return false;
                            }

                            if (empty($needle) && !empty($stack)) {
                                list($needle, $data) = array_pop($stack);
                            }
                        }

                        return true;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MissingParamType', 'MixedArgument', 'MixedArrayOffset', 'MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'possiblyEmptyIterable' => [
                'code' => '<?php
                    function foo(iterable $i) : void {
                        if (empty($i)) {}
                        if (!empty($i)) {}
                    }',
            ],
            'allowEmptyClassConstantOffsetCheck' => [
                'code' => '<?php
                    class Foo {
                        const BAR = "bar";
                        const ONE = 1;
                    }

                    /**
                     * @param array<string,string> $data
                     */
                    function bat(array $data) : void {
                        if (!empty($data["foo"])) {
                            if (empty($data[Foo::BAR])) {}
                        }
                    }

                    /**
                     * @param array<int,string> $data
                     */
                    function baz(array $data) : void {
                        if (!empty($data[0])) {
                            if (empty($data[Foo::ONE])) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'doubleEmptyCheckTwoArrays' => [
                'code' => '<?php
                    function foo(array $a, array $b) : void {
                        if (empty($a) && empty($b)) {}
                    }',
            ],
            'doubleEmptyCheckOnTKeyedArray' => [
                'code' => '<?php
                    /**
                     * @param array{a: array, b: array} $arr
                     */
                    function foo(array $arr) : void {
                        if (empty($arr["a"]) && empty($arr["b"])) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'doubleEmptyCheckOnTKeyedArrayVariableOffsets' => [
                'code' => '<?php
                    function foo(int $i, int $j) : void {
                        $arr = [];
                        $arr[0] = rand(0, 1);
                        $arr[1] = rand(0, 1);

                        if (empty($arr[$i]) && empty($arr[$j])) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'checkArrayEmptyUnknownRoot' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        if (empty($arr[rand(0, 1)])) {
                            if ($arr) {}
                        }
                    }',
            ],
            'allowEmptyCheckOnPossiblyNullPropertyFetch' => [
                'code' => '<?php
                    class A {
                        public bool $b = false;
                    }

                    function foo(?A $a) : void {
                        if (!empty($a->b)) {}
                    }',
            ],
            'allowNumericEmpty' => [
                'code' => '<?php
                    /**
                     * @param numeric $p
                     */
                    function f($p): bool {
                        if (empty($p)) {
                            return false;
                        }
                        return true;
                    }',
            ],
            'possiblyUndefinedArrayOffset' => [
                'code' => '<?php
                    $d = [];
                    if (!rand(0,1)) {
                        $d[0] = "a";
                    }

                    if (empty($d[0])) {}',
            ],
            'reconcileNonEmptyArrayKey' => [
                'code' => '<?php
                    /**
                     * @param array{a?: string, b: string} $arr
                     */
                    function createFromString(array $arr): void
                    {
                        if (empty($arr["a"])) {
                            return;
                        }

                        echo $arr["a"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'falsyArrayKey' => [
                'code' => '<?php
                    /** @param array-key $key */
                    function check($key): void {
                        if (!$key) {
                            /** @psalm-check-type-exact $key = \'\'|\'0\'|0 */;
                        }
                    }',
                'assertions' => [],
            ],
            'countBelowTheOneOfAGenericArray' => [
                'code' => '<?php
                    /** @param array<string, int> $array */
                    function check(array $array): void {
                        if (count($array) < 1) {
                            /** @psalm-check-type-exact $array = array<never, never> */;
                        } elseif (count($array) < 2) {
                            /** @psalm-check-type-exact $array = non-empty-array<string, int> */;
                        }
                    }',
                'assertions' => [],
            ],
            'reconcileEmptyTwiceWithoutReturn' => [
                'code' => '<?php
                    function foo(array $arr): void {
                        if (!empty($arr["a"])) {
                        } else {
                            if (empty($arr["dontcare"])) {}
                        }

                        if (empty($arr["a"])) {}
                    }',
            ],
            'reconcileEmptyTwiceWithReturn' => [
                'code' => '<?php
                    function foo(array $arr): void {
                        if (!empty($arr["a"])) {
                        } else {
                            if (empty($arr["dontcare"])) {
                                return;
                            }
                        }

                        if (empty($arr["a"])) {}
                    }',
            ],
            'strlenWithGreaterZero' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) > 0 ? $str : "string";
                    }',
            ],
            'strlenRighthandWithGreaterZero' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return 0 < strlen($str) ? $str : "string";
                    }',
            ],
            'strlenWithGreaterEqualsOne' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) >= 1 ? $str : "string";
                    }',
            ],
            'strlenRighthandWithGreaterEqualsOne' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return 1 <= strlen($str) ? $str : "string";
                    }',
            ],
            'strlenWithInequalZero' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) !== 0 ? $str : "string";
                    }',
            ],
            'strlenRighthandWithInequalZero' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return 0 !== strlen($str) ? $str : "string";
                    }',
            ],
            'strlenWithEqualOne' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) === 1 ? $str : "string";
                    }',
            ],
            'strlenRighthandWithEqualOne' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return 1 === strlen($str) ? $str : "string";
                    }',
            ],
            'mb_strlen' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return mb_strlen($str) === 1 ? $str : "string";
                    }',
            ],
            'strlenWithLooseEqualThree' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) == 3 ? $str : "string";
                    }',
            ],
            'strlenWithGreaterTwo' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) > 2 ? $str : "string";
                    }',
            ],
            'strlenRighthandWithGreaterEqualsTwo' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return 2 <= strlen($str) ? $str : "string";
                    }',
            ],
            'strlenWithLessThreeInFalseBranch' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) < 3 ? "string" : $str;
                    }',
            ],
            'strlenRighthandWithGreaterEqualsTwoInFalseBranch' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return 2 >= strlen($str) ? "string" : $str;
                    }',
            ],
            'strlenWithNotIdenticalThreeInFalseBranch' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) !== 3 ? "string" : $str;
                    }',
            ],
            'strlenWithNegatedEqualThreeInFalseBranch' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return !(strlen($str) === 3) ? "string" : $str;
                    }',
            ],
            'strlenWithEqualThreeOrLiteral' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) === 3 || $str === "ab" ? $str : "string";
                    }',
            ],
            'strlenAndMbStrlenComparisonsArentRedundant' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) === 4 && mb_strlen($str, "UTF-8") === 2 ? $str : "string";
                    }',
            ],
            'strlenComparisonOfANonEmptyStringIsNotRedundant' => [
                'code' => '<?php
                    function f(string $s, bool $b): void {
                        $u = $b ? "abc" : "de";
                        if ($s !== "" && strlen($s) === 3) {}
                        if (strlen($u) === 3) {}
                        if (strlen($u) < 3) {}
                    }',
            ],
            'strlenOfAFullyQualifiedBuiltinInANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return \strlen($str) === 3 || strlen($str) > 4 ? $str : "string";
                    }',
            ],
            'strlenComparisonBranches' => [
                'code' => '<?php
                    /** @var string $str */
                    $equal_true = strlen($str) === 3 ? $str : "a";
                    $equal_false = strlen($str) === 3 ? "a" : $str;
                    $less_true = strlen($str) < 3 ? $str : "a";
                    $less_false = strlen($str) < 3 ? "a" : $str;',
                'assertions' => [
                    '$equal_true===' => 'non-empty-string',
                    '$equal_false===' => 'string',
                    '$less_true===' => 'string',
                    '$less_false===' => 'non-empty-string',
                ],
            ],
            'countWithLiteralIntVariable' => [
                'code' => '<?php
                    $c = 1;
                    /** @var list<int> */
                    $arr = [1];
                    assert(count($arr) === $c);
                ',
                'assertions' => ['$arr===' => 'list{int}'],
            ],
            'countWithIntRange' => [
                'code' => '<?php
                    /** @var int<1, max> */
                    $c = 1;
                    /** @var list<int> */
                    $arr = [1];
                    assert(count($arr) === $c);
                ',
                'assertions' => ['$arr===' => 'non-empty-list<int>'],
            ],
            'countEmptyWithIntRange' => [
                'code' => '<?php
                    /** @var int<0, max> */
                    $c = 1;
                    /** @var list<int> */
                    $arr = [1];
                    assert(count($arr) === $c);
                ',
                'assertions' => ['$arr===' => 'list<int>'],
            ],
            'issue-9205-1' => [
                'code' => <<<'PHP'
                    <?php
                        /** @var string $domainCandidate */;

                        $candidateLabels = explode('.', $domainCandidate);

                        $lastLabel = $candidateLabels[0];

                        if (strlen($lastLabel) === 2) {
                            exit;
                        }
                    PHP,
                'assertions' => [
                    '$lastLabel===' => 'string',
                ],
            ],
            'issue-9205-2' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $x */
                    if (strlen($x) > 0) {
                        exit;
                    }
                    PHP,
                'assertions' => [
                    '$x===' => '\'\'',
                ],
            ],
            'issue-9205-3' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $x */
                    if (strlen($x) === 2) {
                        exit;
                    }
                    PHP,
                'assertions' => [
                    '$x===' => 'string', // can't be improved really
                ],
            ],
            'issue-9205-4' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $x */
                    if (strlen($x) < 2 ) {
                        exit;
                    }
                    PHP,
                'assertions' => [
                    '$x===' => 'non-empty-string',
                ],
            ],
            'issue-9349' => [
                'code' => <<<'PHP'
                    <?php

                    $str = $argv[1] ?? '';
                    if (empty($str) || strlen($str) < 3) {
                        exit(1);
                    }

                    echo $str;
                    PHP,
                'assertions' => [
                    '$str===' => 'non-falsy-string', // can't be improved
                ],
            ],
            'issue-9349-2' => [
                'code' => <<<'PHP'
                    <?php
                    function test(string $s): void {
                        if (!$s || strlen($s) !== 9) {
                            throw new Exception();
                        }
                    }
                    PHP,
            ],
            'issue-9349-3' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $a */;
                    if (strlen($a) === 7) {
                        return $a;
                    } elseif (strlen($a) === 10) {
                        return $a;
                    }
                    PHP,
                'assertions' => [
                    '$a===' => 'string', // can't be improved
                ],
            ],
            'issue-9341-1' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string */
                    $GLOBALS['sql_query'] = rand(0,1) ? 'asd' : null;
                    if(!empty($GLOBALS['sql_query']) && mb_strlen($GLOBALS['sql_query']) > 2)
                    {
                        exit;
                    }
                    PHP,
                'assertions' => [
                    '$GLOBALS[\'sql_query\']===' => 'string',
                ],
            ],
            'emptyLiteralTrueFalse' => [
                'code' => '<?php
                    $b = "asdf";
                    $x = !empty($b);',
                'assertions' => [
                    '$x===' => 'true',
                ],
            ],
            'emptyArrayFetch' => [
                'code' => '<?php
                    /** @var array<true> $a */
                    if (empty($a["a"])) {}',
            ],
            'truthyMixedIsStringStaysNonFalsy' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $m = $_GET["a"];
                    /** @var mixed $n */
                    $n = $_GET["b"];
                    /** @var mixed $o */
                    $o = $_GET["c"];
                    /** @var mixed $p */
                    $p = $_GET["d"];
                    if (empty($m) || !is_string($m)) {
                        exit;
                    }
                    $a = $m;
                    if (!is_string($n) || empty($n)) {
                        exit;
                    }
                    $b = $n;
                    if (!$o || !is_array($o)) {
                        exit;
                    }
                    $c = $o;
                    if (!$p || !is_bool($p)) {
                        exit;
                    }
                    $d = $p;',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-falsy-string',
                    '$c===' => 'non-empty-array<array-key, mixed>',
                    '$d===' => 'true',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'undefinedVariableNotEmptyThenIsString' => [
                'code' => '<?php
                    if (empty($s) || !is_string($s)) {
                        exit;
                    }
                    $a = $s;',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                ],
                'ignored_issues' => ['MixedAssignment', 'UndefinedGlobalVariable'],
            ],
            'comparisonWithAnEmptyArrayNarrowsToTheEmptyArray' => [
                'code' => '<?php
                    final class Data {}

                    /** @return array<int, int>|Data */
                    function arrayOrData(): array|Data {
                        return [];
                    }

                    function anything(): mixed {
                        return [];
                    }

                    $array_or_data = arrayOrData();
                    $identical = $array_or_data === [] ? $array_or_data : null;

                    $value = anything();
                    $not_identical_else = $value !== [] ? null : $value;',
                'assertions' => [
                    '$identical===' => 'array<never, never>|null',
                    '$not_identical_else===' => 'array<never, never>|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'identicalToEmptyArrayLeavesOnlyTheEmptyArray' => [
                'code' => '<?php
                    final class Data {}

                    /** @return array<never, never> */
                    function ofAnObject(array|Data $param): array {
                        if ([] === $param) {
                            return $param;
                        }

                        return [];
                    }

                    /**
                     * @param list<int>|false $param
                     * @return array<never, never>
                     */
                    function ofFalse(array|false $param): array {
                        return $param === [] ? $param : [];
                    }

                    /** @return array<never, never> */
                    function ofMixed(mixed $param): array {
                        if ($param === []) {
                            return $param;
                        }

                        return [];
                    }

                    /**
                     * @param list<int>|null $param
                     * @return array<never, never>
                     */
                    function ofNull(?array $param): array {
                        return $param === [] ? $param : [];
                    }

                    /**
                     * @param iterable<int, int> $param
                     * @return array<never, never>
                     */
                    function ofIterable(iterable $param): array {
                        return $param === [] ? $param : [];
                    }

                    /** @return array<never, never> */
                    function elseOfNotIdentical(mixed $param): array {
                        if ($param !== []) {
                            return [];
                        }

                        return $param;
                    }

                    /**
                     * @param ArrayObject<int, int>|array<int, int> $param
                     * @return ArrayObject<int, int>|non-empty-array<int, int>
                     */
                    function notIdentical(ArrayObject|array $param): ArrayObject|array {
                        if ($param !== []) {
                            return $param;
                        }

                        return [1];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notEmptyOffsetWithoutIdDefinesArrayInLoop' => [
                'code' => '<?php
                    /** @var list<array{string, string, string}> $menu */
                    $menu = $GLOBALS["m"];
                    foreach ($menu as $data) {
                        if (empty($submenu[$data[2]])) {
                            continue;
                        }
                        $old_parent = $data[2];
                        $new_parent = $data[1];
                        foreach ($submenu[$old_parent] as $index => $_) {
                            $submenu[$new_parent][$index] = 1;
                        }
                    }',
            ],
            'issetOfAnOffsetUnderAKeyThatIsAnArrayItemDefinesArrayInLoop' => [
                'code' => '<?php
                    /** @param list<array{string, string}> $menu */
                    function f(array $menu): void {
                        foreach ($menu as $data) {
                            if (!isset($submenu[$data[0]])) {
                                continue;
                            }
                            $parent = $data[1];
                            foreach ($submenu[$parent] as $index => $_) {
                                $submenu[$parent][$index] = 1;
                            }
                        }
                    }',
            ],
            'issetOfAnOffsetUnderAVariableKeyDefinesArrayInLoop' => [
                'code' => '<?php
                    /** @param list<array{string, string}> $menu */
                    function f(array $menu): void {
                        foreach ($menu as $data) {
                            $key = $data[0];
                            if (!isset($submenu[$key])) {
                                continue;
                            }
                            $parent = $data[1];
                            foreach ($submenu[$parent] as $index => $_) {
                                $submenu[$parent][$index] = 1;
                            }
                        }
                    }',
            ],
            'emptyStringOffsetUnderAVariableKeyDefinesArrayInLoop' => [
                'code' => '<?php
                    /** @param list<array{string}> $rows */
                    function f(array $rows): void {
                        foreach ($rows as $row) {
                            $key = $row[0];
                            if (empty($counts[$key]["x"])) {
                                $counts[$key] = ["x" => 1];
                                continue;
                            }
                            $counts[$key]["x"]++;
                            echo $counts[$key]["x"];
                        }
                    }',
            ],
            'emptyStringOffsetUnderAKeyThatIsAnArrayItemDefinesArrayInLoop' => [
                'code' => '<?php
                    /** @param list<array{string}> $rows */
                    function f(array $rows): void {
                        foreach ($rows as $row) {
                            if (empty($counts[$row[0]]["x"])) {
                                $counts[$row[0]] = ["x" => 1];
                                continue;
                            }
                            $counts[$row[0]]["x"]++;
                            echo $counts[$row[0]]["x"];
                        }
                    }',
            ],
            'literalOffsetUnsetInLoopKeepsArray' => [
                'code' => '<?php
                    /** @param list<string> $values */
                    function f(array $values): void {
                        foreach ($values as $value) {
                            if (isset($last["k"])) {
                                unset($last["k"]);
                            }
                            $last["k"] = $value;
                        }
                    }',
            ],
            'offsetsUpdatedInElseOfIssetInLoopKeepTheOtherOnes' => [
                'code' => '<?php
                    /** @param list<array{string, bool}> $rows */
                    function f(array $rows): int {
                        $counts = [];
                        foreach ($rows as $row) {
                            $key = $row[0];
                            if (!isset($counts[$key])) {
                                $counts[$key] = ["x" => 1, "y" => 0];
                            } elseif ($row[1]) {
                                $counts[$key]["x"]++;
                            } else {
                                $counts[$key]["y"]++;
                            }
                        }
                        $total = 0;
                        foreach ($counts as $count) {
                            $total += $count["x"] + $count["y"];
                        }
                        return $total;
                    }',
            ],
            'offsetsUnderAnArrayItemUpdatedInElseOfIssetInLoopKeepTheOtherOnes' => [
                'code' => '<?php
                    /** @param list<array{string, bool}> $rows */
                    function f(array $rows): int {
                        $counts = [];
                        foreach ($rows as $row) {
                            $key = $row[0];
                            if (!isset($counts[$row[0]])) {
                                $counts[$row[0]] = ["x" => 1, "y" => 0];
                            } elseif ($row[1]) {
                                $counts[$row[0]]["x"]++;
                            } else {
                                $counts[$row[0]]["y"]++;
                            }
                        }
                        $total = 0;
                        foreach ($counts as $count) {
                            $total += $count["x"] + $count["y"];
                        }
                        return $total;
                    }',
            ],
            'issetOfAStringOffsetThatIsAnArrayItemKeepsTheString' => [
                'code' => '<?php
                    /** @param array{i: int} $d */
                    function f(string $s, array $d): string {
                        return isset($s[$d["i"]]) ? $s[$d["i"]] : "";
                    }',
            ],
            'notEmptyOffsetUnderAComputedKeyDefinesArray' => [
                'code' => '<?php
                    function f(string $k): int {
                        if (rand(0, 1)) {
                            $a = [$k => [1]];
                        }
                        if (!empty($a[strrev($k)])) {
                            return count($a);
                        }
                        return 0;
                    }',
            ],
            'emptyOffsetWithoutIdThenReturnDefinesArray' => [
                'code' => '<?php
                    /** @param array{string, string} $d */
                    function f(array $d): void {
                        if (rand(0, 1)) {
                            $a = [$d[1] => [1]];
                        }
                        if (empty($a[$d[0]])) {
                            return;
                        }
                        foreach ($a[$d[0]] as $_) {}
                    }',
            ],
            'notEmptyOffsetWithoutIdDefinesArray' => [
                'code' => '<?php
                    /** @param array{string, string} $d */
                    function f(array $d): void {
                        if (rand(0, 1)) {
                            $a = [$d[1] => [1]];
                        }
                        if (!empty($a[$d[0]])) {
                            foreach ($a[$d[0]] as $_) {}
                        }
                    }',
            ],
            'emptyOffsetWithoutIdDefinesArrayInElse' => [
                'code' => '<?php
                    /** @param array{string, string} $d */
                    function f(array $d): void {
                        if (rand(0, 1)) {
                            $a = [$d[1] => [1]];
                        }
                        if (empty($a[$d[0]])) {
                            echo "empty";
                        } else {
                            foreach ($a[$d[0]] as $_) {}
                        }
                    }',
            ],
            'emptyOffsetWithoutIdInOrThenReturnDefinesArray' => [
                'code' => '<?php
                    /** @param array{string, string} $d */
                    function f(array $d, bool $b): void {
                        if (rand(0, 1)) {
                            $a = [$d[1] => [1]];
                        }
                        if (empty($a[$d[0]]) || $b) {
                            return;
                        }
                        foreach ($a[$d[0]] as $_) {}
                    }',
            ],
            'emptyNestedOffsetWithoutIdThenReturnDefinesArrays' => [
                'code' => '<?php
                    /** @param array{string} $d */
                    function f(array $d): int {
                        if (rand(0, 1)) {
                            $a = ["k" => [$d[0] => 1]];
                        }
                        if (empty($a["k"][$d[0]])) {
                            return 0;
                        }
                        return count($a["k"]);
                    }',
            ],
            'notEmptyOffsetWithoutIdOfNullablePropertyDefinesIt' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, true>|null */
                        public ?array $a = null;

                        /** @param array{string} $d */
                        public function f(array $d): int {
                            if (empty($this->a[$d[0]])) {
                                return 0;
                            }
                            return count($this->a);
                        }
                    }',
            ],
            'emptyOffsetWithoutIdIdenticalToFalseDefinesArray' => [
                'code' => '<?php
                    /** @param array{string} $d */
                    function f(array $d): int {
                        if (rand(0, 1)) {
                            $a = [$d[0] => 1];
                        }
                        if (empty($a[$d[0]]) === false) {
                            return count($a);
                        }
                        return 0;
                    }',
            ],
            'falseIdenticalToEmptyOffsetWithoutIdDefinesArray' => [
                'code' => '<?php
                    /** @param array{string} $d */
                    function f(array $d): int {
                        if (rand(0, 1)) {
                            $a = [$d[0] => 1];
                        }
                        if (false === empty($a[$d[0]])) {
                            return count($a);
                        }
                        return 0;
                    }',
            ],
            'emptyOffsetWithoutIdNotIdenticalToTrueDefinesArray' => [
                'code' => '<?php
                    /** @param array{string} $d */
                    function f(array $d): int {
                        if (rand(0, 1)) {
                            $a = [$d[0] => 1];
                        }
                        if (empty($a[$d[0]]) !== true) {
                            return count($a);
                        }
                        return 0;
                    }',
            ],
            'notEmptyOffsetWithoutIdInWhileConditionDefinesArray' => [
                'code' => '<?php
                    /** @param array{string} $d */
                    function f(array $d): void {
                        if (rand(0, 1)) {
                            $a = [$d[0] => [1]];
                        }
                        while (!empty($a[$d[0]])) {
                            foreach ($a[$d[0]] as $_) {}
                            break;
                        }
                    }',
            ],
            'emptyOfANestedOffsetKeepsWhatAnObjectGivesForItsArray' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, mixed> */
                    final class Bag implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): mixed { return "x"; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    /** @param array{k: array{j: int}}|Bag $a */
                    function notEmpty(array|Bag $a): void {
                        if (!empty($a["k"]["j"])) {
                            echo is_string($a["k"]) ? "string" : "array";
                        }
                    }

                    /** @param array{k: array{j: int}}|Bag $a */
                    function isEmpty(array|Bag $a): void {
                        if (empty($a["k"]["j"])) {
                            echo is_string($a["k"]) ? "string" : "array";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'nonEmptyNestedOffsetLeavesOutAnAlternativeThatHasNoOffset' => [
                'code' => '<?php
                    /** @param array{k: array{j: int}}|int $a */
                    function f($a): int {
                        return !empty($a["k"]["j"]) ? $a["k"]["j"] : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess', 'RiskyTruthyFalsyComparison'],
            ],
            'unsealedShapeWithOnlyOptionalKeysIsNonEmptyWhenCountedOrTruthy' => [
                'code' => '<?php
                    /** @return array{a?: int, ...<string, string>} */
                    function f(): array {
                        return [];
                    }

                    $a = f();
                    $b = f();
                    $c = f();
                    $d = f();
                    if (!count($a) || !$b || empty($c) || count($d) < 3) {
                        exit;
                    }
                    $n = count($a);',
                'assertions' => [
                    '$a===' => 'non-empty-array{a?: int, ...<string, string>}',
                    '$b===' => 'non-empty-array{a?: int, ...<string, string>}',
                    '$c===' => 'non-empty-array{a?: int, ...<string, string>}',
                    '$d===' => 'non-empty-array{a?: int, ...<string, string>}',
                    '$n===' => 'int<1, max>',
                ],
            ],
            'countedUnsealedShapeWithOnlyOptionalKeysIsANonEmptyArray' => [
                'code' => '<?php
                    /** @param non-empty-array $x */
                    function test(array $x): array {
                        return $x;
                    }

                    function setup(ReflectionFunction $closure): void {
                        $statics = [];

                        if ($v = $closure->getClosureThis()) {
                            $statics = ["this" => $v];
                        }

                        $statics = $statics + $closure->getStaticVariables();

                        if (\count($statics)) {
                            test($statics);
                        }
                        if ($statics) {
                            test($statics);
                        }
                    }',
            ],
            'unsettingAKeyOfANonEmptyUnsealedShapeMakesItPossiblyEmpty' => [
                'code' => '<?php
                    /** @return non-empty-array{a?: int, b?: int, ...<string, string>} */
                    function f(): array {
                        return ["c" => "c"];
                    }

                    $x = f();
                    unset($x["a"]);',
                'assertions' => [
                    '$x===' => 'array{b?: int, ...<string, string>}',
                ],
            ],
            'notIssetKeyOfANonEmptySealedShapeLeavesTheOtherKey' => [
                'code' => '<?php
                    /** @return non-empty-array{a?: int, b?: int, c?: int} */
                    function f(): array {
                        return ["c" => 1];
                    }

                    $x = f();
                    $y = f();
                    if (isset($x["a"])) {
                        exit;
                    }
                    if (isset($y["a"]) || isset($y["b"])) {
                        exit;
                    }',
                'assertions' => [
                    '$x===' => 'non-empty-array{b?: int, c?: int}',
                    '$y===' => 'array{c: int}',
                ],
            ],
            'appendToAShapeWithOnlyOptionalKeysMadeNonEmptyKeepsItNonEmpty' => [
                'code' => '<?php
                    /** @return array{a?: int, b?: int, ...<string, string>} */
                    function f(): array {
                        return [];
                    }

                    /** @return array{a?: int, b?: int} */
                    function g(): array {
                        return [];
                    }

                    $x = f();
                    $y = g();
                    if (!$x || !$y) {
                        exit;
                    }
                    $x[] = "z";
                    $y[] = "z";',
                'assertions' => [
                    '$x===' => 'non-empty-array<int|string, int|string>',
                    '$y===' => "non-empty-array{a?: int, b?: int, ...<int<0, max>, 'z'>}",
                ],
            ],
            'writeUnderTheLoopKeyOfAShapeWithOnlyOptionalKeysLeavesItsOtherKeys' => [
                'code' => '<?php
                    /**
                     * @param array{imports?: list<string>, services?: array<string, mixed>, ...<string, array{services?: array<string, mixed>}>} $config
                     * @return array{imports?: list<string>, services?: array<string, mixed>, ...<string, array{services?: array<string, mixed>}>}
                     */
                    function f(array $config): array {
                        foreach ($config as $key => $value) {
                            if (str_starts_with($key, "when@") && is_array($value["services"] ?? null)) {
                                $config[$key]["services"] = ["x" => 1];
                            }
                        }
                        return $config;
                    }',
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
            'emptyOfADefinedTemplateBoundedByANeverEmptyTypeIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param array{handler: T} $options
                     */
                    function requiredOffset(array $options): void {
                        if (empty($options["handler"])) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'nonEmptyOffsetInAWhileConditionLeavesAMixedVariableMixed' => [
                'code' => '<?php
                    function g(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $p): void {
                        while (!empty($p["a"])) {
                            g($p["b"]);
                            break;
                        }
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:31 - Cannot access array value on mixed variable $p',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertedNonEmptyOffsetLeavesAMixedVariableMixed' => [
                'code' => '<?php
                    function g(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $p): void {
                        assert(!empty($p["a"]));
                        g($p["b"]);
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:27 - Cannot access array value on mixed variable $p',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'shapeWithOtherKeysThanANonEmptyShapeIsNotOne' => [
                'code' => '<?php
                    /** @param non-empty-array{a?: int, b?: int} $x */
                    function takesNonEmpty(array $x): void {}

                    /** @param array{c?: int} $x */
                    function f(array $x): void {
                        takesNonEmpty($x);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'countOfAShapeWithOnlyOptionalKeysMadeNonEmptyIsRedundant' => [
                'code' => '<?php
                    /** @param array{a?: int, ...<string, string>} $x */
                    function f(array $x): void {
                        if ($x) {
                            if (count($x) > 0) {}
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'unsealedShapeWithOnlyOptionalKeysIsNotANonEmptyOne' => [
                'code' => '<?php
                    /** @param non-empty-array{a?: int, ...<string, string>} $x */
                    function takesNonEmpty(array $x): void {}

                    /** @param array{a?: int, ...<string, string>} $x */
                    function f(array $x): void {
                        takesNonEmpty($x);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'strlenOfALiteralStringComparedToAnotherLengthIsImpossible' => [
                'code' => '<?php
                    function f(): void {
                        $lit = "abc";
                        if (strlen($lit) === 4) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'falsyNonEmptyUnsealedShapeIsImpossible' => [
                'code' => '<?php
                    /** @param non-empty-array{a?: int, ...<string, string>} $x */
                    function f(array $x): void {
                        if (!$x) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'nonEmptyArrayNeverHasLessThanOneItem' => [
                'code' => '<?php
                    /** @param non-empty-array<string, int> $array */
                    function check(array $array): void {
                        if (count($array) < 1) {
                            echo "empty";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'arrayOfAtLeastThreeItemsNeverHasLess' => [
                'code' => '<?php
                    /** @param array<string, int> $array */
                    function check(array $array): void {
                        if (count($array) >= 3 && count($array) < 3) {
                            echo "impossible";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'emptyArrayComparedToANonEmptyShapeWithAClassConstantIsImpossible' => [
                'code' => '<?php
                    final class A {
                        const FOO = 1;

                        /** @param non-empty-array{a?: int, b?: self::FOO} $x */
                        public function f(array $x): void {
                            if ($x === []) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - non-empty-array{a?: int, b?: 1} does not contain an empty array',
            ],
            'emptyArrayComparedToANonEmptyShapeWithStaticIsImpossible' => [
                'code' => '<?php
                    class A {
                        /** @return non-empty-array{a?: static, b?: int} */
                        public function f(): array {
                            return ["b" => 1];
                        }
                    }

                    function g(A $a): void {
                        $x = $a->f();
                        if ($x === []) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - non-empty-array{a?: A, b?: int} does not contain an empty array',
            ],
            'emptyArrayComparedToAShapeOrNonEmptyArrayOfAKeyInItsMixedFallbackIsImpossible' => [
                'code' => '<?php
                    /** @param array{c: string, ...<string, mixed>}|non-empty-array<"a", int> $x */
                    function f(array $x): void {
                        if ($x === []) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - non-empty-array{a?: int|mixed, c?: string, ...<string, mixed>} does not contain an empty array',
            ],
            'emptyOnDefinedBool' => [
                'code' => '<?php
                    function f(bool $c): bool {
                        if ($c) {
                            $distinct = true;
                        } else {
                            $distinct = false;
                        }
                        return empty($distinct);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'emptyOnOptionalShapeKeyIsRisky' => [
                'code' => '<?php
                    /** @param array{foo?: string} $arg */
                    function foo(array $arg): bool {
                        return empty($arg["foo"]);
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'emptyOnNullableShapeKeyIsRisky' => [
                'code' => '<?php
                    /** @param array{foo: ?string} $arg */
                    function foo(array $arg): bool {
                        return empty($arg["foo"]);
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'emptyOnShapeKeyOfAnArrayThatChangesInALoopIsRisky' => [
                'code' => '<?php
                    /**
                     * @param array<string, string> $other
                     */
                    function f(string $s, array $other): void {
                        $a = ["foo" => $s];

                        foreach ([1, 2] as $_) {
                            if (empty($a["foo"])) {
                                echo "empty";
                            }

                            $a = $other;
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'emptyOnKeyOfUnsealedArrayIsRisky' => [
                'code' => '<?php
                    /** @param array<string, string> $arg */
                    function foo(array $arg): bool {
                        return empty($arg["foo"]);
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'emptyOnOptionalKeyOfAnUnsealedShapeIsRisky' => [
                'code' => '<?php
                    /** @param array{foo?: array, ...} $arg */
                    function foo(array $arg): bool {
                        return empty($arg["foo"]);
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'emptyOnFirstItemOfAListIsRisky' => [
                'code' => '<?php
                    /** @param list<string> $arg */
                    function foo(array $arg): bool {
                        return empty($arg[0]);
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'emptyOnUndeclaredKeyOfAnUnsealedShapeIsRisky' => [
                'code' => '<?php
                    /** @param array{bar: string, ...<string, string>} $arg */
                    function foo(array $arg): bool {
                        return empty($arg["foo"]);
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'nonEmptyMixedIsNeverFalse' => [
                'code' => '<?php
                    /** @var mixed $foo */
                    if (!empty($foo)) {
                        if ($foo === false) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - '
                    . 'non-empty-mixed does not contain false',
            ],
            'nonEmptyMixedIsNeverAnEmptyString' => [
                'code' => '<?php
                    /** @var mixed $foo */
                    if (!empty($foo)) {
                        if ($foo === "") {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - '
                    . "'' cannot be identical to non-empty-mixed",
            ],
            'nonEmptyMixedIsNeverNull' => [
                'code' => '<?php
                    /** @var mixed $foo */
                    if (!empty($foo)) {
                        if ($foo === null) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - '
                    . 'non-empty-mixed does not contain null',
            ],
            'nonEmptyMixedIsNeverInAListOfFalsyValues' => [
                'code' => '<?php
                    /** @var mixed $foo */
                    if (!empty($foo)) {
                        if (in_array($foo, [0, "", null], true)) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - '
                    . 'Operand of type false is always falsy',
            ],
            'emptyMixedIsNeverTrue' => [
                'code' => '<?php
                    /** @var mixed $foo */
                    if (empty($foo)) {
                        if ($foo === true) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - '
                    . 'empty-mixed does not contain true',
            ],
            'emptyOfAnOffsetWithALiteralKeyVariable' => [
                'code' => '<?php
                    $a = ["key" => "test"];
                    $k = "key";
                    if (empty($a[$k])) {
                        echo "empty";
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'emptyOfANestedOffsetKeepsTheInvalidAlternativeOfItsArray' => [
                'code' => '<?php
                    /** @param array{x: array{y: int}}|int $a */
                    function f($a): void {
                        if (empty($a["x"]["y"])) {
                            echo count($a["x"]);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:40',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'emptyOnKeyOfAShapeUnderAnOffsetThatIsSet' => [
                'code' => '<?php
                    /** @param array<string, array{b: stdClass}> $a */
                    function f(array $a): void {
                        if (isset($a["x"])) {
                            if (empty($a["x"]["b"])) {
                                echo "no x.b";
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'emptyOnKeyOfAShapeUnderAKeyTheShapeAlwaysHas' => [
                'code' => '<?php
                    /** @param array{x: array{b: array{c: stdClass}}} $a */
                    function f(array $a): void {
                        if (empty($a["x"]["b"]["c"])) {
                            echo "no x.b.c";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'emptyOnKeyOfAShapeInAVariableSetOnEveryPath' => [
                'code' => '<?php
                    /** @param array{x: array{b: stdClass}} $v */
                    function f(array $v): void {
                        if (rand(0, 1)) {
                            $a = $v;
                        } else {
                            $a = $v;
                        }
                        if (empty($a["x"]["b"])) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'emptyOnPropertyOfAnObjectSetOnEveryPath' => [
                'code' => '<?php
                    final class C {
                        public stdClass $p;

                        public function __construct() {
                            $this->p = new stdClass();
                        }
                    }

                    function f(): void {
                        if (rand(0, 1)) {
                            $o = new C();
                        } else {
                            $o = new C();
                        }
                        if (empty($o->p)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'emptyOnKeyOfAShapeUnderALiteralKeyVariableTheShapeAlwaysHas' => [
                'code' => '<?php
                    /** @param array{x: array{b: stdClass}, y: array{b: stdClass}} $a */
                    function f(array $a): void {
                        $k = rand(0, 1) ? "x" : "y";
                        if (empty($a[$k]["b"])) {
                            echo "no b";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventImpossibleEmpty' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        if (empty($ar)) {
                            // do something
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'reconciliationForMixed' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        $a = empty($arr["a"]) ? "" : $arr["a"];

                        if ($a) {
                            if ($a) {}
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => ['MixedAssignment'],
            ],
            'preventEmptyOnBool' => [
                'code' => '<?php
                    function foo(bool $b) : void {
                        if (!empty($b)) {}
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'preventEmptyCreatingArray' => [
                'code' => '<?php
                    /** @return array{a:mixed} */
                    function foo(array $r) {
                        if (!empty($r["a"])) {}
                        return $r;
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'preventEmptyEquivalentCreatingArray' => [
                'code' => '<?php
                    /** @return array{a:mixed} */
                    function foo(array $r) {
                        if (isset($r["a"]) && $r["a"]) {}
                        return $r;
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'preventStrlenGreaterMinusOne' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) > -1 ? $str : "string";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'preventRighthandStrlenGreaterMinusOne' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return -1 < strlen($str) ? $str : "string";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'preventStrlenGreaterEqualsZero' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) >= 0 ? $str : "string";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'preventStrlenEqualsZero' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) === 0 ? $str : "string";
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement',
            ],
            'preventStrlenLessThanOne' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) < 1 ? $str : "string";
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement',
            ],
            'preventStrlenLessEqualsZero' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) <= 0 ? $str : "string";
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement',
            ],
            'preventStrlenWithConcatenatedString' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen("a" . $str . "b") > 2 ? $str : "string";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventStrlenWithEqualThreeInFalseBranch' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) === 3 ? "string" : $str;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventStrlenOfANamespaceFunction' => [
                'code' => '<?php
                    namespace Foo;

                    function strlen(string $str): int {
                        return 3;
                    }

                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) > 0 ? $str : "string";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventStrlenWithEqualThreeOfANamespaceFunction' => [
                'code' => '<?php
                    namespace Foo;

                    function strlen(string $str): int {
                        return 3;
                    }

                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) === 3 ? $str : "string";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventStrlenWithLessThreeInTrueBranch' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) < 3 ? $str : "string";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'impossibleEmptyOnFalsyFunctionCall' => [
                'code' => '<?php
                    /** @return false|null */
                    function bar() {
                        return rand(0, 5) ? null : false;
                    }

                    if (!empty(bar())) {
                        echo "abc";
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'redundantEmptyOnFalsyFunctionCall' => [
                'code' => '<?php
                    /** @return false|null */
                    function bar() {
                        return rand(0, 5) ? null : false;
                    }

                    if (empty(bar())) {
                        echo "abc";
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'redundantEmptyArrayFetch' => [
                'code' => '<?php
                    /** @var array<true> $a */;
                    assert(isset($a["a"]));
                    if (empty($a["a"])) {}',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'notIdenticalToEmptyArrayKeepsTheOtherTypes' => [
                'code' => '<?php
                    final class Data {}

                    function f(array|Data $param): Data {
                        if ($param !== []) {
                            return $param;
                        }

                        return new Data();
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'emptyOffsetWithoutIdKeepsArrayPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{string, string} $d */
                    function f(array $d): int {
                        if (rand(0, 1)) {
                            $a = [$d[1] => 1];
                        }
                        if (empty($a[$d[0]])) {
                            return count($a);
                        }
                        return 0;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
        ];
    }
}
