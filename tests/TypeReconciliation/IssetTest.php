<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function sort;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class IssetTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testIssetOfAnOffsetOfAnOffsetThatMayBeMixedReportsTheWriteAsWithoutIsset(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            function save(array $args, array $values): void {
                $args = array_merge(["data" => []], $args);
                foreach ($args["data"] as $id => $_) {
                }
                foreach ($values as $id => $value) {
                    if (!isset($args["data"][$id])) {
                    }
                    if (!isset($args["data"][$id]["value"])) {
                        $args["data"][$id]["value"] = $value;
                    }
                }
            }');

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MixedArrayAssignment') {
                $issues[] = $issue->line_from . ': ' . $issue->message;
            }
        }

        self::assertSame(
            [
                '10: Cannot access array value on mixed variable $args[\'data\']',
                '10: Cannot access array value on mixed variable $args[\'data\'][$id]',
            ],
            $issues,
        );
    }

    public function testIssetOfANullsafePropertyOffsetOfANonNullableReceiverIsOneRedundantCondition(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Box {
                /** @var array<string, int> */
                public array $items = [];
            }

            function f(Box $box): int {
                if (isset($box?->items["k"])) {
                    return $box->items["k"];
                }

                return 0;
            }');

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' ' . $issue->line_from . ': ' . $issue->message;
        }

        sort($issues);

        self::assertSame(
            [
                'RedundantCondition 8: Type Box for $box is never null',
                'TypeDoesNotContainNull 8: Box does not contain null',
            ],
            $issues,
        );
    }

    public function testNullsafeFetchesOfAnIssetChainAreRedundantOnlyAsFetches(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.2', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Foo {
                public string $bar = "";
                public ?Foo $next = null;
                public null $nothing = null;
                /** @var array<string, int> */
                public array $items = [];
                public function m(): ?Foo {
                    return null;
                }
            }

            function f(): ?Foo {
                return null;
            }

            function inIsset(?Foo $foo): bool {
                return isset($foo?->bar) ? true : false;
            }

            function inCoalesce(?Foo $foo): string {
                return $foo?->bar ?? "d";
            }

            function inEmpty(?Foo $foo): bool {
                return empty($foo?->next);
            }

            function twoLinks(?Foo $foo): string {
                return $foo?->next?->bar ?? "d";
            }

            function afterAFetch(?Foo $foo): bool {
                return isset($foo->next?->bar);
            }

            function afterACall(?Foo $foo): string {
                return $foo?->m()?->bar ?? "d";
            }

            function onACallResult(): string {
                return f()?->bar ?? "d";
            }

            function nullsafeCallAtTheRoot(?Foo $foo): ?Foo {
                return $foo?->m() ?? null;
            }

            function nullsafeCallInTheChain(?Foo $foo): bool {
                return isset($foo?->m()->bar);
            }

            function offsetOfTheChain(?Foo $foo, array $arr): bool {
                return isset($arr[(string) $foo?->bar]);
            }

            function plainFetch(?Foo $foo): ?string {
                return $foo?->bar;
            }

            function nextKey(): string {
                return "k";
            }

            function computedOffsetIsSkipped(?Foo $foo): int {
                return $foo?->items[nextKey()] ?? 0;
            }

            function interpolatedOffsetIsSkipped(?Foo $foo, string $k): int {
                return $foo?->items["{$k}"] ?? 0;
            }

            function variableVariableOffsetIsSkipped(?Foo $foo, string $k): int {
                return $foo?->items[$$k] ?? 0;
            }

            function castBreaksTheChain(?Foo $foo): bool {
                return empty((string) $foo?->bar);
            }

            function nothingIsSet(?Foo $foo): bool {
                return isset($foo?->nothing) ? true : false;
            }

            function rootIsNotAChainLink(?Foo $foo, Foo $d): string {
                $a = ($x = $foo?->next)->bar ?? "d";
                $b = ($foo?->next ?: $d)->bar ?? "d";
                $c = [$foo?->bar][0] ?? "d";

                return $a . $b . $c . isset(($foo?->next ?: $d)->bar);
            }');

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . '-' . $issue->column_to;
        }

        sort($issues);

        self::assertSame(
            [
                'MixedArrayOffset 74:24-41',
                'RedundantNullsafeOperator 18:30-40',
                'RedundantNullsafeOperator 22:24-34',
                'RedundantNullsafeOperator 26:30-41',
                'RedundantNullsafeOperator 30:24-35',
                'RedundantNullsafeOperator 30:24-41',
                'RedundantNullsafeOperator 34:30-46',
                'RedundantNullsafeOperator 38:24-40',
                'RedundantNullsafeOperator 42:24-33',
                'RedundantNullsafeOperator 82:30-44',
                'TypeDoesNotContainType 82:24-45',
            ],
            $issues,
        );
    }

    public function testIssetOfSeveralNonNullableVariablesIsOneRedundantConditionEach(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            function f(int $i, string $s): void {
                if (isset($i, $s)) {
                    echo $i . $s;
                }
            }');

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ': ' . $issue->message;
        }

        sort($issues);

        self::assertSame(
            [
                'RedundantCondition 3:21: Type int for $i is never null',
                'RedundantCondition 3:21: Type string for $s is never null',
            ],
            $issues,
        );
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerCoalesceOfAnOffsetAnEarlierCheckProvedSet')]
    public function testCoalesceOfAnOffsetAnEarlierCheckProvedSetIsRedundant(string $code, array $expected_issues): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ': ' . $issue->message;
        }

        sort($issues);

        self::assertSame($expected_issues, $issues);
    }

    /**
     * @return iterable<string, array{code: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerCoalesceOfAnOffsetAnEarlierCheckProvedSet(): iterable
    {
        yield 'checkedOffsets' => [
            'code' => '<?php
            function afterIsArray(array $a): int {
                if (isset($a["b"]) && is_array($a["b"])) {
                    return count($a["b"] ?? []);
                }

                return 0;
            }

            /** @param array<string, string> $a */
            function comparedWithItsDefault(array $a, bool $b): void {
                if (isset($a["k"]) && ($a["k"] ?? "") !== "") {
                }

                if ($b && isset($a["k"]) && $a["k"] !== "x" && ($a["k"] ?? "") !== "") {
                }

                if (($a["k"] ?? "") !== "" && ($a["k"] ?? "0") !== "0") {
                }
            }

            /** @param array<string, array<string, int>> $a */
            function nested(array $a): int {
                if (!isset($a["k"]["l"])) {
                    return 0;
                }

                return $a["k"]["l"] ?? 0;
            }

            final class Holder {
                /** @var array<string, int> */
                public array $a = [];

                public function get(): int {
                    if (!isset($this->a["k"])) {
                        return 0;
                    }

                    return $this->a["k"] ?? 0;
                }
            }',
            'expected_issues' => [
                'DocblockTypeContradiction 12:51: Docblock-defined type string for $a[\'k\'] is always isset',
                'DocblockTypeContradiction 15:76: Docblock-defined type string for $a[\'k\'] is always isset',
                'DocblockTypeContradiction 18:59: Docblock-defined type non-empty-string for $a[\'k\'] is always isset',
                'DocblockTypeContradiction 28:40: Docblock-defined type int for $a[\'k\'][\'l\'] is always isset',
                'DocblockTypeContradiction 40:45: Docblock-defined type int for $this->a[\'k\'] is always isset',
                'RedundantCondition 4:34: Type array<array-key, mixed> for $a[\'b\'] is always isset',
                'RedundantConditionGivenDocblockType 12:40: Docblock-defined type string for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 15:65: Docblock-defined type string for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 18:48: Docblock-defined type non-empty-string for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 28:24: Docblock-defined type int for $a[\'k\'][\'l\'] is always isset',
                'RedundantConditionGivenDocblockType 40:28: Docblock-defined type int for $this->a[\'k\'] is always isset',
                'TypeDoesNotContainType 4:45: Type array<array-key, mixed> for $a[\'b\'] is always isset, so its negation can never be true',
            ],
        ];

        yield 'comparisonOfACoalesceWithADefaultTheLeftOperandCannotBeIsRedundantAfterAnIsset' => [
            'code' => '<?php
                    /** @param array<string, string> $a */
                    function f(array $a): void
                    {
                        if (isset($a["k"]) && ($a["k"] ?? false) !== false) {
                        }
                    }',
            'expected_issues' => [
                'DocblockTypeContradiction 5:59: Docblock-defined type string for $a[\'k\'] is always isset',
                'RedundantCondition 5:29: $a[\'k\'] is isset has already been asserted',
                'RedundantConditionGivenDocblockType 5:48: Docblock-defined type string for $a[\'k\'] is always isset',
            ],
        ];

        yield 'offsetSetOrMissingKeepsAGenericArrayPossiblyEmpty' => [
            'code' => '<?php
                    /** @param array<string, int> $a */
                    function firstKey(array $a): ?string {
                        if (isset($a["x"]) || !array_key_exists("x", $a)) {
                            /** @psalm-check-type-exact $a = array<string, int> */;
                            $k = array_key_first($a);
                            /** @psalm-check-type-exact $k = null|string */;
                            return $k;
                        }

                        return null;
                    }

                    /** @param array<string, int> $a */
                    function reversed(array $a): ?string {
                        if (!array_key_exists("x", $a) || isset($a["x"])) {
                            /** @psalm-check-type-exact $a = array<string, int> */;
                            return array_key_first($a);
                        }

                        return null;
                    }',
            'expected_issues' => [
                'RedundantConditionGivenDocblockType 16:59: Docblock-defined type int for $a[\'x\'] is always isset',
            ],
        ];

        yield 'coalesceToNullComparedWithNullNarrowsTheCoalescedOffset' => [
            'code' => '<?php
                    final class Item {
                        public function getName(): string {
                            return "x";
                        }
                    }

                    /** @param array<string, Item> $data */
                    function repeated(array $data): string {
                        if (($data["item"] ?? null) !== null) {
                            return ($data["item"] ?? null)->getName();
                        }
                        return "";
                    }

                    /** @param array<string, Item> $data */
                    function negated(array $data): string {
                        if (($data["item"] ?? null) === null) {
                            return "";
                        }
                        return $data["item"]->getName();
                    }

                    /** @var array<string, Item> $data */
                    $data = [];
                    $item = ($data["item"] ?? null) !== null ? ($data["item"] ?? null) : new Item();
                    /** @psalm-check-type-exact $item = Item */;',
            'expected_issues' => [
                'DocblockTypeContradiction 11:54: Docblock-defined type Item for $data[\'item\'] is always isset',
                'DocblockTypeContradiction 26:82: Docblock-defined type Item for $data[\'item\'] is always isset',
                'RedundantConditionGivenDocblockType 11:37: Docblock-defined type Item for $data[\'item\'] is always isset',
                'RedundantConditionGivenDocblockType 26:65: Docblock-defined type Item for $data[\'item\'] is always isset',
            ],
        ];

        yield 'itemThatMayBeMissingIsSetOnceCheckedOrWritten' => [
            'code' => '<?php
                    /** @param array<string, array{port?: int}> $a */
                    function checkedWithIsset(array $a): void {
                        if (!isset($a["k"]["port"])) {
                            if (!isset($a["k"])) {
                                return;
                            }

                            $k = $a["k"] ?? null;
                            /** @psalm-check-type-exact $k = array{port?: int} */;
                        }
                    }

                    /** @param array<string, array{port?: int}> $a */
                    function checkedWithIsArray(array $a): void {
                        if (!isset($a["k"]["port"])) {
                            if (is_array($a["k"] ?? null)) {
                                $k = $a["k"] ?? null;
                                /** @psalm-check-type-exact $k = array{port?: int} */;
                            }
                        }
                    }

                    /** @param array<string, array{port: int}> $a */
                    function checkedWithArrayKeyExists(array $a): void {
                        if (!isset($a["k"]["port"])) {
                            if (array_key_exists("k", $a)) {
                                $k = $a["k"] ?? null;
                                /** @psalm-check-type-exact $k = array{port: int} */;
                            }
                        }
                    }

                    /** @param array<string, array{port: int}> $a */
                    function nestedOffsetWritten(array $a): void {
                        if (!isset($a["k"]["port"])) {
                            $a["k"]["port"] = 80;
                        }

                        $k = $a["k"] ?? null;
                        /** @psalm-check-type-exact $k = array{port: int} */;
                    }

                    /** @param array<string, array{port: int}> $a */
                    function written(array $a): void {
                        if (!isset($a["k"]["port"])) {
                            $a["k"] = ["port" => 80];
                        }

                        $k = $a["k"] ?? null;
                        /** @psalm-check-type-exact $k = array{port: int} */;
                    }',
            'expected_issues' => [
                'DocblockTypeContradiction 18:49: Docblock-defined type array{port?: int} for $a[\'k\'] is always isset',
                'DocblockTypeContradiction 28:49: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'DocblockTypeContradiction 40:41: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'DocblockTypeContradiction 50:41: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'DocblockTypeContradiction 9:45: Docblock-defined type array{port?: int} for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 18:38: Docblock-defined type array{port?: int} for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 28:38: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 40:30: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 50:30: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 9:34: Docblock-defined type array{port?: int} for $a[\'k\'] is always isset',
            ],
        ];

        yield 'itemThatMayBeMissingIsSetWhereItsNestedOffsetIs' => [
            'code' => '<?php
                    /** @param array<string, array{port: int}> $a */
                    function checkedAgain(array $a): void {
                        if (isset($a["k"]["port"])) {
                            echo "set";
                        }

                        if (isset($a["k"]["port"])) {
                            $k = $a["k"] ?? null;
                            /** @psalm-check-type-exact $k = array{port: int} */;
                        }
                    }

                    /** @param array<string, array{port: int}> $a */
                    function leftWhereItIsNot(array $a): int {
                        if (isset($a["k"]["port"])) {
                            echo "set";
                        }

                        if (!isset($a["k"]["port"])) {
                            return 0;
                        }

                        $k = $a["k"] ?? [];

                        return $k["port"];
                    }

                    /** @param list<array{port: int}> $a */
                    function atAVariableKeyOfAList(array $a, int $i): void {
                        if (isset($a[$i]["port"])) {
                            echo "set";
                        }

                        if (isset($a[$i]["port"])) {
                            $k = $a[$i] ?? null;
                            /** @psalm-check-type-exact $k = array{port: int} */;
                        }
                    }',
            'expected_issues' => [
                'DocblockTypeContradiction 24:41: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'DocblockTypeContradiction 9:45: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 24:30: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
                'RedundantConditionGivenDocblockType 9:34: Docblock-defined type array{port: int} for $a[\'k\'] is always isset',
            ],
        ];

        yield 'itemOfAnItemThatMayBeMissingMayBeMissing' => [
            'code' => '<?php
                    /** @param array<string, array{a: array{port: int}}> $a */
                    function ofAGenericArray(array $a): void {
                        if (isset($a["k"]["a"]["port"])) {
                            echo "set";
                        }

                        $inner = $a["k"]["a"] ?? null;
                        /** @psalm-check-type-exact $inner = array{port: int}|null */;
                        $k = $a["k"] ?? null;
                        /** @psalm-check-type-exact $k = array{a: array{port: int}}|null */;
                    }

                    /** @param array{k?: array{a: array{port: int}}} $a */
                    function ofAnOptionalKey(array $a): void {
                        if (isset($a["k"]["a"]["port"])) {
                            echo "set";
                        }

                        $inner = $a["k"]["a"] ?? null;
                        /** @psalm-check-type-exact $inner = array{port: int}|null */;
                    }

                    /** @param array{k: array{a: array{port?: int}}} $a */
                    function ofARequiredKey(array $a): void {
                        if (isset($a["k"]["a"]["port"])) {
                            echo "set";
                        }

                        $inner = $a["k"]["a"] ?? null;
                        /** @psalm-check-type-exact $inner = array{port?: int} */;
                    }',
            'expected_issues' => [
                'DocblockTypeContradiction 30:50: Docblock-defined type array{port?: int} for $a[\'k\'][\'a\'] is always isset',
                'RedundantConditionGivenDocblockType 30:34: Docblock-defined type array{port?: int} for $a[\'k\'][\'a\'] is always isset',
            ],
        ];
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerMixedIssuesOfATracedOffsetOfAMixedValue')]
    public function testMixedIssuesOfATracedOffsetOfAMixedValue(string $code, array $expected_issues): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from;
        }

        sort($issues);

        self::assertSame($expected_issues, $issues);
    }

    /**
     * Only what the mixed value itself gives is reported: the offsets known of it stay known
     *
     * @psalm-pure
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerMixedIssuesOfATracedOffsetOfAMixedValue(): iterable
    {
        yield 'siblingsAfterAConditionOnIt' => [
            '<?php
                    final class R {
                        public function render(array $a): string { return ""; }
                    }

                    function f(array $form, string $key, R $r): void {
                        $module = $form[$key];
                        $module["#requires"] = array_filter((array) $module["#requires"]);
                        $module["#required_by"] = array_filter((array) $module["#required_by"]);

                        if (!empty($module["#requires"])) {
                            $module["requires"] = $r->render(["#items" => $module["#requires"]]);
                        }

                        $rb = $module["#required_by"];
                        /** @psalm-check-type-exact $rb = array<array-key, non-empty-mixed> */;
                    }',
            [
                'MixedArrayAccess 8:69',
                'MixedArrayAccess 9:72',
                'MixedArrayAssignment 8:25',
                'MixedArrayAssignment 9:25',
                'MixedAssignment 7:25',
            ],
        ];

        yield 'siblingsInTheOtherBranches' => [
            '<?php
                    function inAnElseif(array $form, string $key, bool $c): void {
                        $module = $form[$key];
                        $module["#requires"] = array_filter((array) $module["#requires"]);
                        $module["#required_by"] = array_filter((array) $module["#required_by"]);

                        if ($c) {
                        } elseif (!empty($module["#requires"])) {
                            $rb = $module["#required_by"];
                            /** @psalm-check-type-exact $rb = array<array-key, non-empty-mixed> */;
                        }
                    }

                    function inAnElse(array $form, string $key): void {
                        $module = $form[$key];
                        $module["#requires"] = array_filter((array) $module["#requires"]);
                        $module["#required_by"] = array_filter((array) $module["#required_by"]);

                        if (empty($module["#requires"])) {
                        } else {
                            $rb = $module["#required_by"];
                            /** @psalm-check-type-exact $rb = array<array-key, non-empty-mixed> */;
                        }
                    }',
            [
                'MixedArrayAccess 16:69',
                'MixedArrayAccess 17:72',
                'MixedArrayAccess 4:69',
                'MixedArrayAccess 5:72',
                'MixedArrayAssignment 16:25',
                'MixedArrayAssignment 17:25',
                'MixedArrayAssignment 4:25',
                'MixedArrayAssignment 5:25',
                'MixedAssignment 15:25',
                'MixedAssignment 3:25',
            ],
        ];

        yield 'nestedWritesAfterAnIssetOfASiblingOffset' => [
            '<?php
                    function f(array $form, callable $callable, bool $c): void {
                        $element = $form;
                        foreach ($element["#after_build"] ?? [] as $cb) {
                            $element = $callable($element);
                        }

                        if (isset($element["#type"]) && $element["#type"] == "file") {
                            echo 1;
                        }

                        if (isset($element["#type"]) && $element["#type"] == "form") {
                            if ($c) {
                                $element["#attributes"]["enctype"] = "multipart/form-data";
                            }

                            $element["#attached"]["drupalSettings"]["x"] = true;
                        }
                    }',
            [
                'MixedArrayAssignment 14:33',
                'MixedArrayAssignment 17:29',
                'MixedArrayAssignment 17:29',
                'MixedAssignment 4:68',
                'MixedAssignment 5:29',
            ],
        ];
    }

    public function testIssetNarrowingOfObjectShapeIsForgottenAfterACallWhenPropertiesAreForgotten(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param object{bar?: string} $foo */
                function check(object $foo): void {
                    if (isset($foo->bar)) {
                        clearBar($foo);
                        requiresBar($foo);
                    }
                }

                function clearBar(object $foo): void {
                    unset($foo->bar);
                }

                /** @param object{bar: string} $foo */
                function requiresBar(object $foo): void {
                    echo $foo->bar;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidArgument');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNarrowingOfObjectShapeIsForgottenAfterAnAssertedShapeAndACallWhenPropertiesAreForgotten(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Changer {
                    public function change(object $o): void;
                }

                /** @param object{a: ?int, b: ?int} $o */
                function assertThen(object $o, Changer $changer): void {
                    if ($o->a === null) {
                        return;
                    }

                    hasC($o);
                    /** @psalm-check-type-exact $o = object{a: ?int, b: ?int, c: int} */
                    $changer->change($o);

                    if ($o->a === null) {
                        echo 1;
                    }
                }

                /**
                 * @psalm-assert object{c: int} $o
                 * @psalm-pure
                 * @throws Exception
                 */
                function hasC(object $o): void {
                    if (!$o instanceof Countable) {
                        throw new Exception();
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDeclaredPropertyOfObjectShapeIsKeptAfterACallWhenPropertiesAreForgotten(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param object{bar: string} $foo */
                function check(object $foo): void {
                    echo $foo->bar;
                    addOther($foo);
                    requiresBar($foo);
                }

                function addOther(object $foo): void {
                    $foo->other = 1;
                }

                /** @param object{bar: string} $foo */
                function requiresBar(object $foo): void {
                    echo $foo->bar;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testIssetOfANestedFetchAsOneAlternativeDoesNotSetAnOffsetWhoseValueIsNever(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array{id?: never, ...<string, string>} $m */
                function f(array $m): ?string {
                    if (isset($m["id"]["x"]) || $m["id"]["x"] === null) {
                        return $m["id"];
                    }

                    return "none";
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);

        $this->assertContains(
            'PossiblyUndefinedArrayOffset 5:32',
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * Taint analysis tracks an offset the negation of `isset()` removes, which changes only the data flow of the
     * array in the implicit else: the array keeps its type from before the if, as without taint analysis.
     */
    #[DataProvider('providerNarrowingOfAnIssetOffset')]
    public function testArrayTypeAfterNestedNarrowingOfAnIssetOffsetWithTaintAnalysis(string $narrowing): void
    {
        $this->project_analyzer->trackTaintedInputs();
        $this->testValidCode(
            '<?php
                final class Definition {}

                function getService(): array {
                    return [];
                }

                $service = getService();
                $definition = isset($service[0]) && $service[0] instanceof Definition ? array_shift($service) : null;
                if (isset($service["from_callable"])) {
                    $service["class"] = "Closure";
                }
                ' . $narrowing,
            ['$service===' => "array<array-key, 'Closure'|Definition|mixed>"],
            ['MixedAssignment'],
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerNarrowingOfAnIssetOffset(): iterable
    {
        return [
            'if' => [
                'if (isset($service["lazy"])) {
                    if (is_string($service["lazy"])) {}
                }',
            ],
            'ifElseChain' => [
                'if (isset($service["lazy"])) {
                    if (is_string($service["lazy"])) {}
                } elseif (rand(0, 1)) {
                } else {
                }',
            ],
            'inASwitchCase' => [
                'switch (rand(0, 2)) {
                    case 0:
                        if (isset($service["lazy"])) {
                            if (is_string($service["lazy"])) {}
                        }
                        break;
                    default:
                }',
            ],
            'inALoop' => [
                'while (rand(0, 1)) {
                    if (isset($service["lazy"])) {
                        if (is_string($service["lazy"])) {}
                    }
                }',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'coalesceOfAnOptionalOffsetWhoseValueIsNever' => [
                'code' => '<?php
                    /** @param array{id?: never, ...<string, string>} $m */
                    function f(array $m): string {
                        return $m["id"] ?? "none";
                    }

                    /** @param array{id?: never, ...<string, string>} $m */
                    function other(array $m): string {
                        return $m["id"][0] ?? "none";
                    }',
            ],
            'coalesceOfAnOptionalOffsetWhoseValueIsNeverGivesTheDefault' => [
                'code' => '<?php
                    /** @param array{a?: never, b: int} $a */
                    function f(array $a): void {
                        $x = $a["a"] ?? 3;
                        /** @psalm-check-type-exact $x = 3 */
                    }',
            ],
            'coalesceOfAnOffsetACheckDidNotProveSetIsNotRedundant' => [
                'code' => '<?php
                    /** @param array<string, string> $a */
                    function unsetSince(array $a): string {
                        if (!isset($a["b"])) {
                            return "";
                        }
                        unset($a["b"]);
                        return $a["b"] ?? "";
                    }
                    /**
                     * @param array<string, string> $a
                     * @param array<string, string> $other
                     */
                    function replacedSince(array $a, array $other): string {
                        if (!isset($a["b"])) {
                            return "";
                        }
                        $a = $other;
                        return $a["b"] ?? "";
                    }
                    /** @param array<string, string|null> $a */
                    function overwrittenWithNull(array $a, ?string $s): string {
                        if (!isset($a["b"])) {
                            return "";
                        }
                        $a["b"] = $s;
                        return $a["b"] ?? "";
                    }
                    /** @param array<string, string> $a */
                    function inOneBranch(array $a, bool $c): string {
                        if ($c && !isset($a["b"])) {
                            return "";
                        }
                        return $a["b"] ?? "";
                    }
                    /** @param array<string, string> $a */
                    function inOneBranch2(array $a, bool $c): string {
                        if ($c) {
                            if (!isset($a["b"])) {
                                return "";
                            }
                        }
                        return $a["b"] ?? "";
                    }
                    /** @param array<string, string|null> $a */
                    function mayBeNull(array $a): string {
                        if (!array_key_exists("b", $a)) {
                            return "";
                        }
                        return $a["b"] ?? "";
                    }
                    /** @param array<string, string> $a */
                    function inALoopThatChangesIt(array $a, int $n): void {
                        if (!isset($a["b"])) {
                            return;
                        }
                        while ($n-- > 0) {
                            echo $a["b"] ?? "";
                            unset($a["b"]);
                        }
                    }
                    /** @param array<string, string> $a */
                    function byReference(array $a): string {
                        if (!isset($a["b"])) {
                            return "";
                        }
                        $r = &$a;
                        unset($r["b"]);
                        return $a["b"] ?? "";
                    }
                    /** @param array<string, string> $a */
                    function afterACall(array &$a): string {
                        if (!isset($a["b"])) {
                            return "";
                        }
                        clear($a);
                        return $a["b"] ?? "";
                    }
                    /** @param array<string, string> $a */
                    function clear(array &$a): void {
                        $a = [];
                    }

                    final class Holder {
                        /** @var array<string, int> */
                        public array $a = [];
                        /** @var array<string, int> */
                        public static array $s = [];

                        public function afterACall(): int {
                            if (!isset($this->a["k"])) {
                                return 0;
                            }
                            $this->reset();
                            return $this->a["k"] ?? 0;
                        }

                        public function staticAfterACall(): int {
                            if (!isset(self::$s["k"])) {
                                return 0;
                            }
                            self::resetS();
                            return self::$s["k"] ?? 0;
                        }

                        public function reset(): void {
                            $this->a = [];
                        }

                        public static function resetS(): void {
                            self::$s = [];
                        }
                    }',
            ],
            'issetOfAnOffsetOfAVariableTheConditionAssignsIsNotRedundant' => [
                'code' => '<?php
                    /** @param array{k?: int} $x */
                    function a(array $x): int {
                        if (($a = $x) && isset($a["k"])) {
                            return $a["k"];
                        }
                        return 0;
                    }
                    /** @param array{k?: int} $x */
                    function b(array $x, bool $c): int {
                        if ($c && isset($x["k"])) {
                            return $x["k"];
                        }
                        return 0;
                    }
                    /** @param array{k?: int} $x */
                    function c(array $x): int {
                        if (($a = $x) && isset($a["k"]) && $a["k"] > 0) {
                            return $a["k"];
                        }
                        return 0;
                    }
                    /** @param array{k?: int} $x */
                    function d(array $x): int {
                        return (($a = $x) && isset($a["k"])) ? $a["k"] : 0;
                    }
                    /** @param array{k?: int} $x */
                    function e(array $x): int {
                        while (($a = $x) && isset($a["k"])) {
                            return $a["k"];
                        }
                        return 0;
                    }',
            ],
            'issetOfAnOffsetOfAMagicPropertyIsNotRedundant' => [
                'code' => '<?php
                    /** @property-read array{k: int} $data */
                    final class M {
                        public function __get(string $n): array {
                            return ["k" => 1];
                        }

                        public function __isset(string $n): bool {
                            return false;
                        }
                    }

                    function f(M $m): void {
                        echo $m->data["k"];
                        if (isset($m->data["k"])) {}
                    }',
            ],
            'issetOfAnOffsetHoldingAnUnboundedTemplateIsNotRedundant' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{k: T} $a
                     */
                    function afterARead(array $a): void {
                        $v = $a["k"];
                        if (isset($a["k"])) {}
                    }

                    /**
                     * @template T
                     * @param array{k: T} $a
                     */
                    function withoutARead(array $a): void {
                        if (isset($a["k"])) {}
                    }',
            ],
            'variableANullsafeCallIsMadeOnIsReadInIssetMode' => [ // #14999
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array { return null; }
                        public function self(): ?R { return $this; }
                        public static function st(): array { return []; }
                    }

                    function onTheLeftOfACoalesce(): mixed {
                        if (rand(0, 1)) { $r = new R(); }
                        return $r?->info()["k"] ?? [];
                    }

                    function inIsset(): bool {
                        if (rand(0, 1)) { $r = new R(); }
                        return isset($r?->info()["k"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'offsetCheckedBeforeACallOnItInTheSameIssetIsSet' => [ // #14999
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array { return null; }
                        public function self(): ?R { return $this; }
                        public static function st(): array { return []; }
                    }

                    /** @param list<R> $list */
                    function sameIsset(array $list): ?array {
                        if (isset($list[0], $list[0]->info()["k"])) {
                            return $list[0]->info();
                        }

                        return null;
                    }

                    /** @param list<R> $list */
                    function afterACheck(array $list): mixed {
                        if ($list) {
                            return $list[0]->info()["k"] ?? 0;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'offsetOfAnUnsealedShapeSetWhereIssetIsFalseIsDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a: string, ...<array-key, mixed>} $a */
                    function f(array $a): void {
                        if (!isset($a['b'])) {
                            $a['b'] = 'x';
                        }
                        if ($a['b'] === 'z') {}
                    }

                    /** @param array{a: string, ...<array-key, mixed>} $a */
                    function g(array $a): void {
                        if (!isset($a['b'])) {
                            return;
                        }
                        if ($a['b'] === 'z') {}
                    }
                    PHP,
            ],
            'offsetOfAnUnsealedShapeThatExistsWhereIssetIsFalseIsDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array{a: string, ...<array-key, mixed>} */
                    $a = ['a' => 'x'];
                    if (isset($a['b']) || !array_key_exists('b', $a)) {
                        exit;
                    }
                    $b = $a['b'];
                    PHP,
                'assertions' => [
                    '$a===' => 'array{a: string, b: null, ...<array-key, mixed>}',
                    '$b===' => 'null',
                ],
            ],
            'negatedIssetAlternativeKeepsNonEmptyArray' => [
                'code' => '<?php
                    /** @return non-empty-array<string, int|string|null> */
                    function getArray(): array {
                        return ["a" => 1];
                    }

                    $a = getArray();

                    if (isset($a["k"]) && !is_string($a["k"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$a===' => 'non-empty-array<string, int|null|string>',
                ],
            ],
            'negatedIssetAlternativeKeepsLiteralUnionKeys' => [
                'code' => '<?php
                    /** @return array<string, int|string|null> */
                    function getArray(): array {
                        return [];
                    }

                    /** @return "first"|"second" */
                    function getKey(): string {
                        return "first";
                    }

                    $a = getArray();
                    $key = getKey();

                    if (isset($a[$key]) && !is_string($a[$key])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$a===' => 'array<string, int|null|string>',
                ],
            ],
            'negatedIssetAlternativeAddsMixedOffsetWithoutNull' => [
                'code' => '<?php
                    function getArray(): array {
                        return [];
                    }

                    $a = getArray();
                    $a["t"] = "x";

                    if (isset($a["k"]) && is_array($a["k"])) {
                        $a["k"] = "json";
                    }',
                'assertions' => [
                    '$a===' => 'array{k?: \'json\'|mixed, t: \'x\', ...<array-key, mixed>}',
                ],
            ],
            'negatedIssetThenAssignmentOnArrayOrObject' => [
                'code' => '<?php
                    interface Definition {}

                    /** @return Definition|array */
                    function getDefinition() {
                        return [];
                    }

                    $a = getDefinition();

                    if (!isset($a["w"])) {
                        $a["w"] = 0;
                    }',
                'assertions' => [
                    '$a===' => 'Definition|array{w: 0|mixed, ...<array-key, mixed>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayAccess', 'PossiblyInvalidArrayAssignment'],
            ],
            'nullCoalesceOnNullsafePropertyFetch' => [
                'code' => '<?php
                    final class U {
                        /** @var list<int> */
                        public array $parent_nodes = [];
                    }

                    /** @return list<int> */
                    function f(?U $value_type): array {
                        return $value_type?->parent_nodes ?? [];
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsOfAKeyThatReadsAProperty' => [
                'code' => '<?php
                    final class Row {
                        public string $type = "";
                    }

                    /**
                     * @param list<Row> $rows
                     * @return array<string, int>
                     */
                    function countTypes(array $rows): array {
                        $counts = [];

                        foreach ($rows as $row) {
                            if (array_key_exists($row->type, $counts)) {
                                $counts[$row->type]++;
                            } else {
                                $counts[$row->type] = 1;
                            }
                        }

                        return $counts;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedIssetAlternativeAddsOptionalOffset' => [
                'code' => '<?php
                    function getArray(): array {
                        return [];
                    }

                    $bar = getArray();

                    if (!isset($bar["test"]) || !is_string($bar["test"])) {
                        throw new LogicException();
                    }

                    if (isset($bar["optional"]) && !is_string($bar["optional"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$bar===' => 'array{optional?: null|string, test: string, ...<array-key, mixed>}',
                ],
            ],
            'negatedIssetAlternativeNarrowsOptionalMixedOffset' => [
                'code' => '<?php
                    /** @return array{test: string, optional?: mixed} */
                    function getArray(): array {
                        return ["test" => "a"];
                    }

                    $bar = getArray();

                    if (isset($bar["optional"]) && !is_string($bar["optional"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$bar===' => 'array{optional?: null|string, test: string}',
                ],
            ],
            'negatedIssetAlternativeNarrowsOptionalNonNullableOffset' => [
                'code' => '<?php
                    /** @return array{k?: int|string} */
                    function getArray(): array {
                        return [];
                    }

                    $a = getArray();

                    if (isset($a["k"]) && is_int($a["k"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$a===' => 'array{k?: string}',
                ],
            ],
            'negatedIssetAlternativeKeepsRequiredOffset' => [
                'code' => '<?php
                    /** @return array{k: int|string} */
                    function getArray(): array {
                        return ["k" => 1];
                    }

                    $a = getArray();

                    if (isset($a["k"]) && is_int($a["k"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$a===' => 'array{k: string}',
                ],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'negatedIssetKeepsRequiredNullableOffset' => [
                'code' => '<?php
                    /** @return array{k: int|null} */
                    function getArray(): array {
                        return ["k" => 1];
                    }

                    $a = getArray();

                    if (isset($a["k"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$a===' => 'array{k: null}',
                ],
            ],
            'negatedIssetAlternativeAddsNonNullableGenericOffset' => [
                'code' => '<?php
                    /** @return array<string, int|string> */
                    function getArray(): array {
                        return [];
                    }

                    /** @param array<string, int|string> $a */
                    function takesArray(array $a): void {}

                    $a = getArray();

                    if (isset($a["k"]) && is_int($a["k"])) {
                        throw new LogicException();
                    }

                    takesArray($a);',
                'assertions' => [
                    '$a===' => 'array{k?: string, ...<string, int|string>}',
                ],
            ],
            'negatedIssetAlternativeAddsNullableGenericOffset' => [
                'code' => '<?php
                    /** @return array<string, int|string|null> */
                    function getArray(): array {
                        return [];
                    }

                    $a = getArray();

                    if (isset($a["k"]) && is_int($a["k"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$a===' => 'array{k?: null|string, ...<string, int|null|string>}',
                ],
            ],
            'negatedIssetAndEmptyOfAnOffsetKeepsTheObjectOfAUnion' => [
                'code' => '<?php
                    final class Failure {}

                    /** @return array|Failure */
                    function prepare() {
                        return [];
                    }

                    function f(): void {
                        $prepared = prepare();
                        if (isset($prepared["content"]) && empty($prepared["content"])) {
                            return;
                        }
                        /** @psalm-check-type-exact $prepared = Failure|array<array-key, mixed> */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'issetOfAnOffsetOfAnObjectOfAnUnknownClassLikeKeepsTheObject' => [
                'code' => '<?php
                    final class Container extends Vendor\Container {}

                    /** @param array<string, int>|Container $c */
                    function f($c, string $k): void {
                        if (isset($c[$k])) {
                            /** @psalm-check-type-exact $c = Container|non-empty-array<string, int> */
                            echo 1;
                        }
                    }

                    /** @param array<string, int>|Vendor\Unknown $c */
                    function g($c, int $k): void {
                        if (isset($c[$k])) {
                            /** @psalm-check-type-exact $c = Vendor\Unknown|non-empty-array<string, int> */
                            echo 1;
                        }
                    }

                    /** @return array<string, int|null>|Container */
                    function container() {
                        return [];
                    }

                    $c = container();
                    $item = isset($c["k"]) ? $c["k"] : 0;',
                'assertions' => [
                    '$item===' => 'int|mixed',
                ],
                'ignored_issues' => [
                    'UndefinedClass',
                    'UndefinedDocblockClass',
                    'MissingDependency',
                    'UndefinedMethod',
                    'MixedAssignment',
                ],
            ],
            'offsetOfAStringAssertedSetIsReadAgainFromTheString' => [
                'code' => '<?php
                    function ofAString(string $s): void {
                        if (!isset($s[0])) {
                            return;
                        }

                        $c = $s[0];
                        /** @psalm-check-type $c = non-empty-string */
                    }',
            ],
            'negatedIssetAlternativeOnPropertyOffset' => [
                'code' => '<?php
                    final class C {
                        /** @var array{k?: int|string} */
                        public array $q = [];

                        /** @return array{k?: string} */
                        public function f(): array {
                            if (isset($this->q["k"]) && is_int($this->q["k"])) {
                                throw new LogicException();
                            }

                            return $this->q;
                        }
                    }',
            ],
            'negatedIssetKeepsNonNullableArrayValues' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getArray(): array {
                        return [];
                    }

                    $a = getArray();

                    if (isset($a["k"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$a===' => 'array<string, int>',
                ],
            ],
            'negatedIssetKeepsListOffsets' => [
                'code' => '<?php
                    /** @return list<int|string|null> */
                    function getList(): array {
                        return [];
                    }

                    $l = getList();

                    if (isset($l[3]) && is_int($l[3])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$l===' => 'list<int|null|string>',
                ],
            ],
            'negatedIssetKeepsNestedOffsets' => [
                'code' => '<?php
                    /** @return array<string, array<string, mixed>> */
                    function getArray(): array {
                        return [];
                    }

                    $a = getArray();

                    if (isset($a["x"]["k"]) && !is_string($a["x"]["k"])) {
                        throw new LogicException();
                    }',
                'assertions' => [
                    '$a===' => 'array<string, array<string, mixed>>',
                ],
            ],
            'nullCoalesceOnAnyExpression' => [
                'code' => '<?php
                    final class S {
                        public const NOTHING = null;
                    }

                    /** @return int|null */
                    function maybe() {
                        return null;
                    }

                    $from_null = null ?? 1;
                    $from_class_constant = S::NOTHING ?? 2;
                    $from_operation = (rand(0, 1) ? maybe() : null) ?? 3;',
                'assertions' => [
                    '$from_null===' => '1',
                    '$from_class_constant===' => '2',
                    '$from_operation===' => 'int',
                ],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'nullsafeCallOnTheLeftOfCoalesceIsMadeOnAVariableInIssetMode' => [
                'code' => '<?php
                    final class R {
                        public function info(): array {
                            return [];
                        }
                    }

                    function send(): ?R {
                        return rand(0, 1) ? new R() : null;
                    }

                    function assignedInTry(): array {
                        try {
                            $r = send();
                            throw new \RuntimeException("x");
                        } catch (\RuntimeException $e) {
                            return $r?->info() ?? [];
                        }
                    }

                    function assignedInIf(): array {
                        if (rand(0, 1)) {
                            $r = send();
                        }

                        return $r?->info() ?? [];
                    }

                    function thenFetched(): mixed {
                        if (rand(0, 1)) {
                            $r = send();
                        }

                        return $r?->info()["k"] ?? [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeOnTheLeftOfCoalesceOnAPossiblyUndefinedObject' => [
                'code' => '<?php
                    final class R {
                        public ?array $p = null;

                        public function info(): ?array {
                            return null;
                        }
                    }

                    function call(): array {
                        if (rand(0, 1)) {
                            $r = new R();
                        }

                        return $r?->info() ?? [];
                    }

                    function fetch(): array {
                        if (rand(0, 1)) {
                            $r = new R();
                        }

                        return $r?->p ?? [];
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchOnTheLeftOfCoalesceStaysInIssetMode' => [
                'code' => '<?php
                    final class Ext {
                        public int $w = 0;
                    }

                    /** @param array<string, ?Ext> $list */
                    function undefinedProperty(array $list, string $k): mixed {
                        return $list[$k]?->weight ?? -999;
                    }

                    /** @param array<string, ?Ext> $list */
                    function definedProperty(array $list, string $k): int {
                        return $list[$k]?->w ?? -999;
                    }

                    /** @param array{a?: ?Ext} $arr */
                    function optionalOffset(array $arr): int {
                        return $arr["a"]?->w ?? -1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchInIssetModeOnAnItemThatMayBeMissing' => [
                'code' => '<?php
                    final class Ext {
                        public int $w = 0;
                        public ?Ext $parent = null;
                        /** @var "w" */
                        public string $name = "w";
                    }

                    /** @param array<string, Ext> $list */
                    function coalesced(array $list, string $k): int {
                        return $list[$k]?->w ?? -999;
                    }

                    /** @param array<string, Ext> $list */
                    function inIsset(array $list, string $k): bool {
                        return isset($list[$k]?->w);
                    }

                    /** @param array{a?: Ext} $arr */
                    function narrowedByIsset(array $arr): int {
                        if (isset($arr["a"]?->w)) {
                            return $arr["a"]->w;
                        }

                        return 0;
                    }

                    /** @param array{a?: Ext} $arr */
                    function narrowedByEmpty(array $arr): int {
                        return !empty($arr["a"]?->parent) ? $arr["a"]->w : 0;
                    }

                    /** @param array{a: array{b?: Ext}} $arr */
                    function nestedOffset(array $arr): int {
                        return $arr["a"]["b"]?->w ?? -1;
                    }

                    /** @param array<string, ?Ext> $list */
                    function dynamicName(array $list, string $k): int {
                        return $list[$k]?->{$list[$k]->name} ?? -1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchInIssetModeOnAnItemThatIsAlwaysSetNarrowsTheItem' => [
                'code' => '<?php
                    final class Row {
                        /** @var "weight" */
                        public string $name = "weight";
                        public int $weight = 0;
                    }

                    /** @param array{a: ?Row} $rows */
                    function dynamicName(array $rows): int {
                        return $rows["a"]?->{$rows["a"]->name} ?? 0;
                    }

                    /** @param list{Row, ?Row} $rows */
                    function listItem(array $rows): int {
                        return $rows[1]?->{$rows[1]->name} ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'variableAssignedInANestedCoalesceInsideAnIfIsPossiblyDefinedAfterIt' => [
                'code' => '<?php
                    /** @return array<string, string> */
                    function map(): array {
                        return [];
                    }

                    function name(): ?string {
                        return null;
                    }

                    $map = map();
                    $m = (string) name();
                    $n = name();
                    if ($map) {
                        $e = $map[$m] ?? $map[$l = strtolower($m)] ?? null;
                    }
                    if ($m !== "") {
                        $x = $n ?? ($u = strtolower($m));
                    }
                    $lower = $l ?? "a";
                    $upper = $u ?? "a";',
                'assertions' => [
                    '$lower===' => 'lowercase-string',
                    '$upper===' => 'non-empty-lowercase-string',
                ],
            ],
            'coalesceNestedInIssetModeKeepsTheOuterIssetModeOn' => [
                'code' => '<?php
                    final class Obj {
                        public int $w = 0;
                        public ?Obj $next = null;
                    }

                    function firstCharOfEnv(): string {
                        return ($_SERVER["NO_COLOR"] ?? getenv("NO_COLOR"))[0] ?? "";
                    }

                    function firstCharOfEnvIsSet(): bool {
                        return isset(($_SERVER["NO_COLOR"] ?? getenv("NO_COLOR"))[0]);
                    }

                    function weightOfEither(?Obj $a, ?Obj $b): int {
                        return ($a ?? $b)->w ?? -1;
                    }

                    function weightOfEitherIsSet(?Obj $a, ?Obj $b): bool {
                        return isset(($a ?? $b)->w);
                    }

                    function nextOfEitherIsEmpty(?Obj $a, ?Obj $b): bool {
                        return empty(($a ?? $b)->next);
                    }

                    function weightOfTheSetOne(?Obj $a, ?Obj $b): int {
                        return (isset($a) ? $a : $b)->w ?? -1;
                    }',
            ],
            'issetInALoopOverLiteralKeysOfAnIntersectionShape' => [
                'code' => '<?php
                    /**
                     * @psalm-type HttpOptions = array{
                     *   headers?: array<string, string | list<string>>,
                     * }
                     *
                     * @psalm-type SerializedAccount = HttpOptions & array{discoveryUri: string, baseUrl?: ?string}
                     */
                    final class Account {
                        /**
                         * @psalm-param SerializedAccount $props
                         */
                        public static function constructFromArray(array $props): string
                        {
                            $requiredProps = [\'discoveryUri\'];

                            foreach ($requiredProps as $prop) {
                                if (!isset($props[$prop])) {
                                    throw new \\Exception("x");
                                }
                            }

                            return $props["discoveryUri"];
                        }
                    }',
            ],
            'isTypeCheckOfACoalesceToNullNarrowsAPossiblyUndefinedVariable' => [
                'code' => '<?php
                    /** @return int|string */
                    function f() {
                        return 1;
                    }
                    if (rand(0, 1)) {
                        $a = f();
                    }
                    $string = is_string($a ?? null) ? $a : "";',
                'assertions' => [
                    '$string===' => 'string',
                ],
            ],
            'isTypeCheckOfACoalesceToNullNarrowsAPropertyOfANullableProperty' => [
                'code' => '<?php
                    final class X {
                        public ?Y $y = null;
                    }

                    final class Y {
                        /** @var X|array<X>|scalar|null */
                        public $z = [];
                    }

                    /** @return array<X> */
                    function f(X $x): array {
                        if (!is_array($x->y->z ?? null)) {
                            return [];
                        }
                        return $x->y->z;
                    }',
            ],
            'negatedIsTypeCheckOfACoalesceToNullNarrowsTheOffset' => [
                'code' => '<?php
                    /** @param array{k?: int|string} $a */
                    function f(array $a): int {
                        if (!is_int($a["k"] ?? null)) {
                            throw new Exception();
                        }
                        return $a["k"];
                    }',
            ],
            'isTypeCheckOfACoalesceToNullNarrowsTheOffsetOfAMixedValue' => [ // #15749
                'code' => '<?php
                    /** @param mixed $m */
                    function inATernary($m): string {
                        return is_string($m["k"] ?? null) ? $m["k"] : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'isTypeCheckOfACoalesceToNullSavedInAVariableNarrowsTheOffsetOfAMixedValue' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        $ok = is_string($m["k"] ?? null);

                        return $ok ? $m["k"] : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'isTypeCheckOfACoalesceToNullNarrowsTheOffsetOfAMixedValueInAWhileAndAnAssert' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function inAWhile($m): string {
                        while (is_string($m["k"] ?? null)) {
                            return $m["k"];
                        }

                        return "";
                    }

                    /** @param mixed $m */
                    function inAnAssert($m): string {
                        assert(is_string($m["k"] ?? null));

                        return $m["k"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'isTypeCheckOfACoalesceToNullNarrowsANestedOrDynamicOffsetOfAMixedValue' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function nested($m): int {
                        return is_int($m["a"]["b"] ?? null) ? $m["a"]["b"] : 0;
                    }

                    /** @param mixed $m */
                    function dynamic($m, string $k): string {
                        return is_string($m[$k] ?? null) ? $m[$k] : "";
                    }

                    /** @param mixed $m */
                    function twoOffsets($m): string {
                        return is_string($m["k"] ?? null) && is_string($m["j"] ?? null) ? $m["k"] . $m["j"] : "";
                    }

                    /** @param mixed $m */
                    function offsetOfAnOffset($m): int {
                        return is_array($m["k"] ?? null) && is_int($m["k"]["n"] ?? null) ? $m["k"]["n"] : 0;
                    }

                    final class A {
                        /** @var mixed */
                        public $p;

                        public function offsetOfAProperty(): string {
                            return is_string($this->p["k"] ?? null) ? $this->p["k"] : "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'notIssetOfANestedOffsetKeepsAnItemThatMayBeMixed' => [
                'code' => '<?php
                    function f(array $args, string $id): void {
                        $args = array_merge(["data" => []], $args);
                        if (!isset($args["data"][$id]["value"])) {
                            echo is_array($args["data"][$id]) ? "array" : "other";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'instanceofCheckOfACoalesceToNullNarrowsTheOffsetOfAMixedValue' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        return ($m["e"] ?? null) instanceof Exception ? $m["e"]->getMessage() : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'isTypeCheckOfACoalesceToNullNarrowsThePropertyOfAMixedValue' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        return is_string($m->k ?? null) ? $m->k : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedPropertyFetch'],
            ],
            'isTypeCheckOfACoalesceToNullNarrowsTheOffsetOfAnArrayAccess' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, mixed> $o */
                    function f(ArrayAccess $o): string {
                        return is_string($o["k"] ?? null) ? $o["k"] : "";
                    }',
            ],
            'typeCheckOfAnOffsetOfAMixedValueCheckedSetNarrowsTheOffsetForTheNextOperand' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function coalesced($m): bool {
                        return is_string($m["k"] ?? null) && strlen($m["k"]) > 2;
                    }

                    /** @param mixed $m */
                    function isset_($m): bool {
                        return isset($m["k"]) && is_string($m["k"]) && strlen($m["k"]) > 2;
                    }

                    /** @param mixed $m */
                    function asserted($m): int {
                        assert(isset($m["k"]) && is_string($m["k"]));

                        return strlen($m["k"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'typeCheckOfAnOffsetOfAMixedValueNarrowsTheOffset' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @return numeric
                     */
                    function numeric_($value) {
                        if (is_numeric($value["min"])) {
                            return $value["min"];
                        }

                        return 0;
                    }

                    /** @param mixed $m */
                    function string_($m): string {
                        return is_string($m["k"]) ? $m["k"] : "";
                    }

                    /** @param mixed $m */
                    function int_($m): int {
                        return is_int($m["k"]) ? $m["k"] : 0;
                    }

                    /**
                     * @param mixed $m
                     * @return int|string
                     */
                    function oneOfTwoTypes($m) {
                        return is_string($m["k"]) || is_int($m["k"]) ? $m["k"] : 0;
                    }

                    /** @param mixed $m */
                    function instanceof_($m): string {
                        return $m["k"] instanceof Exception ? $m["k"]->getMessage() : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'typeCheckOfANestedOrDynamicOffsetOrAPropertyOfAMixedValueNarrowsIt' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function nested($m): string {
                        return is_string($m["a"]["b"]) ? $m["a"]["b"] : "";
                    }

                    /** @param mixed $m */
                    function dynamic($m, string $k): string {
                        return is_string($m[$k]) ? $m[$k] : "";
                    }

                    /** @param mixed $m */
                    function property($m): string {
                        return is_string($m->k) ? $m->k : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedPropertyFetch'],
            ],
            'typeCheckOfAnOffsetOfAMixedValueNarrowsTheOffsetInAWhileAnAssertAndASavedCondition' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function inAWhile($m): string {
                        while (is_string($m["k"])) {
                            return $m["k"];
                        }

                        return "";
                    }

                    /** @param mixed $m */
                    function inAnAssert($m): string {
                        assert(is_string($m["k"]));

                        return $m["k"];
                    }

                    /** @param mixed $m */
                    function saved($m): string {
                        $ok = is_string($m["k"]);

                        return $ok ? $m["k"] : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'typeCheckOfAnOffsetOfAMixedValueKeepsTheValueMixed' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): void {
                        if (is_string($m["k"])) {
                            /** @psalm-check-type-exact $m = mixed */
                            echo $m["k"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'offsetOfAMixedValueWrittenAfterItsTypeCheckHasTheWrittenType' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): int {
                        if (is_string($m["k"])) {
                            $m["k"] = 1;

                            return $m["k"];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedArrayAssignment'],
            ],
            'itemOfAMixedValueWrittenAfterItsTypeAndNonEmptyChecksHasTheWrittenType' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): int {
                        if (is_array($m["k"]) && !empty($m["k"])) {
                            $m["k"] = count($m["k"]);

                            return $m["k"];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedArrayAssignment'],
            ],
            'itemOfAMixedValueWrittenAfterItsIssetAndNonEmptyChecksHasTheWrittenType' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function sameItem($m): int {
                        if (isset($m["k"]) && is_array($m["k"]) && !empty($m["k"])) {
                            $m["k"] = count($m["k"]);

                            return $m["k"];
                        }

                        return 0;
                    }

                    /** @param mixed $m */
                    function otherItem($m): int {
                        if (isset($m["k"]) && is_array($m["k"]) && !empty($m["k"])) {
                            $m["j"] = 1;

                            return $m["j"];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedArrayAssignment'],
            ],
            'isTypeCheckOfACoalesceToNullInALoopKeepsTheValueTypeOfTheArray' => [
                'code' => '<?php
                    /** @return list<string|true> */
                    function getValues(): array {
                        return ["a", true];
                    }
                    function getKey(): string {
                        return "a";
                    }
                    $key = getKey();
                    $attributes = [];
                    foreach (getValues() as $value) {
                        if (is_array($attributes[$key] ?? null)) {
                            $attributes[$key][] = $value;
                        } else {
                            $attributes[$key] = [$value];
                        }
                    }',
                'assertions' => [
                    '$attributes===' => 'array<string, non-empty-list<string|true>>',
                ],
            ],
            'issetAndIsArrayInALoopKeepsTheValueTypeOfTheArray' => [
                'code' => '<?php
                    /** @return list<string|true> */
                    function getValues(): array {
                        return ["a", true];
                    }
                    function getKey(): string {
                        return "a";
                    }
                    $key = getKey();
                    $attributes = [];
                    foreach (getValues() as $value) {
                        if (isset($attributes[$key]) && \is_array($attributes[$key])) {
                            $attributes[$key][] = $value;
                        } else {
                            $attributes[$key] = [$value];
                        }
                    }',
                'assertions' => [
                    '$attributes===' => 'array<string, non-empty-list<string|true>>',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'issetAndIsArrayOnVariableInALoopKeepsTheValueType' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getValues(): array {
                        return [1, 2];
                    }
                    foreach (getValues() as $value) {
                        if (isset($x) && \is_array($x)) {
                            $x[] = $value;
                        } else {
                            $x = [$value];
                        }
                    }',
                'assertions' => [
                    '$x===' => 'non-empty-list<int>',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'chainedIssetAndIsArrayInALoopKeepsTheValueTypeOfTheArray' => [
                'code' => '<?php
                    /** @return list<string|true> */
                    function getValues(): array {
                        return ["a", true];
                    }
                    function getKey(): string {
                        return "a";
                    }
                    function getFlag(): bool {
                        return true;
                    }
                    $key = getKey();
                    $flag = getFlag();
                    $attributes = [];
                    foreach (getValues() as $value) {
                        if (isset($attributes[$key]) && \is_array($attributes[$key]) && $flag) {
                            $attributes[$key][] = $value;
                        } else {
                            $attributes[$key] = [$value];
                        }
                    }',
                'assertions' => [
                    '$attributes===' => 'array<string, non-empty-list<string|true>>',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'notEmptyAndIsArrayInALoopKeepsTheValueTypeOfTheArray' => [
                'code' => '<?php
                    /** @return list<string|true> */
                    function getValues(): array {
                        return ["a", true];
                    }
                    function getKey(): string {
                        return "a";
                    }
                    $key = getKey();
                    $attributes = [];
                    foreach (getValues() as $value) {
                        if (!empty($attributes[$key]) && \is_array($attributes[$key])) {
                            $attributes[$key][] = $value;
                        } else {
                            $attributes[$key] = [$value];
                        }
                    }',
                'assertions' => [
                    '$attributes===' => 'array<string, non-empty-list<string|true>>',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'issetAndIsArrayInALoopWithoutAssignmentStillNarrowsInBody' => [
                'code' => '<?php
                    /** @param list<int> $values */
                    function f(array $values, string $k): void {
                        $a = [];
                        foreach ($values as $_v) {
                            if (isset($a[$k]) && \is_array($a[$k])) {
                                $y = $a[$k];
                                echo count($y);
                            }
                        }
                    }',
            ],
            'issetAndIsArrayInALoopWithUnsetStillNarrowsInBody' => [
                'code' => '<?php
                    /** @param list<int> $values */
                    function f(array $values, string $k): void {
                        $a = [];
                        foreach ($values as $_v) {
                            if (isset($a[$k]) && \is_array($a[$k])) {
                                $y = $a[$k];
                                echo count($y);
                                unset($a[$k]);
                            }
                        }
                    }',
            ],
            'notEmptyAndCountInALoopOnUndefinedVarStillNarrowsInBody' => [
                'code' => '<?php
                    /** @return list<string> */
                    function getKeys(): array {
                        return ["a"];
                    }
                    foreach (getKeys() as $k) {
                        if (!empty($submenu[$k]) && 1 === count($submenu[$k])) {
                            $x = $submenu[$k];
                            unset($submenu[$k]);
                        }
                    }',
                'assertions' => [
                    '$x===' => 'non-empty-mixed',
                ],
                'ignored_issues' => ['UndefinedGlobalVariable', 'UndefinedVariable', 'MixedAssignment', 'MixedArgument'],
            ],
            'issetOfAVariableAfterAnUnresolvableIncludeIsNotReported' => [
                'code' => '<?php
                    function config(string $file): array {
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;

                        if (!isset($config) || !is_array($config)) {
                            return [];
                        }

                        return $config;
                    }

                    function settings(string $file): mixed {
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;

                        return empty($flag) ? null : ($settings ?? null);
                    }

                    function arrow(string $file): mixed {
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;
                        $f = fn(): mixed => $config ?? null;
                        return $f();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedReturnTypeCoercion'],
                'php_version' => '8.0',
            ],
            'isTypeCheckOfACoalesceToNullAtAPropertyOffsetInALoopKeepsTheValueTypeOfTheArray' => [
                'code' => '<?php
                    final class Item {
                        public int $id = 1;
                        public string $v = "a";
                    }

                    /** @return list<Item> */
                    function getItems(): array {
                        return [new Item()];
                    }
                    $groups = [];
                    foreach (getItems() as $item) {
                        if (is_array($groups[$item->id] ?? null)) {
                            $groups[$item->id][] = $item->v;
                        } else {
                            $groups[$item->id] = [$item->v];
                        }
                    }',
                'assertions' => [
                    '$groups===' => 'array<int, non-empty-list<string>>',
                ],
            ],
            'isStringCheckOfACoalesceToNullInALoopKeepsTheValueTypeOfTheArray' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getValues(): array {
                        return [1];
                    }
                    function getKey(): string {
                        return "a";
                    }
                    $key = getKey();
                    $attributes = [];
                    foreach (getValues() as $_) {
                        if (is_string($attributes[$key] ?? null)) {
                            $previous = $attributes[$key];
                            $attributes[$key] = $previous;
                        } else {
                            $attributes[$key] = "a";
                        }
                    }',
                'assertions' => [
                    '$attributes===' => 'array<string, \'a\'>',
                ],
            ],
            'truthyCheckAfterATypeCheckOfACoalesceToNullInALoopKeepsTheValueType' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getValues(): array {
                        return [1];
                    }
                    function getKey(): string {
                        return "a";
                    }
                    function getString(): string {
                        return "";
                    }
                    $key = getKey();
                    $cache = [];
                    $out = [];
                    foreach (getValues() as $_) {
                        if (is_string($cache[$key] ?? null)) {
                            if ($cache[$key]) {
                                $out[] = $cache[$key];
                            }
                        }
                        $cache[$key] = getString();
                    }',
                'assertions' => [
                    '$out===' => 'list<non-falsy-string>',
                ],
            ],
            'shortTernaryInALoop' => [
                'code' => '<?php
                    function getString(): string {
                        return "";
                    }
                    foreach ([1, 2] as $_) {
                        $s = getString() ?: "d";
                    }',
                'assertions' => [
                    '$s===' => 'non-falsy-string',
                ],
            ],
            'isTypeCheckOfAVariableAssignedAnIssetPropertyOffsetInALoopNarrowsIt' => [
                'code' => '<?php
                    final class A {
                        private array $arguments = [];

                        /** @param list<string> $names */
                        public function f(array $names): void {
                            $this->arguments = [];
                            foreach ($names as $name) {
                                if (!isset($this->arguments[$name])) {
                                    break;
                                }
                                $value = $this->arguments[$name];
                                if (is_array($value)) {
                                    takesArray($value);
                                }
                            }
                        }
                    }

                    function takesArray(array $_a): void {}',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'isTypeCheckOfAnIssetUndeclaredPropertyInALoopNarrowsIt' => [
                'code' => '<?php
                    abstract class Shape {}

                    /** @param list<Shape> $shapes */
                    function f(array $shapes): void {
                        foreach ($shapes as $shape) {
                            if (isset($shape->type) && is_array($shape->type)) {
                                takesArray($shape->type);
                            }
                        }
                    }

                    function takesArray(array $_a): void {}',
            ],
            'negatedIsTypeCheckOfAnIssetUndeclaredPropertyInALoopNarrowsIt' => [
                'code' => '<?php
                    abstract class Shape {}

                    /** @param list<Shape> $shapes */
                    function f(array $shapes): void {
                        foreach ($shapes as $shape) {
                            if (!isset($shape->type) || !is_array($shape->type)) {
                                continue;
                            }
                            takesArray($shape->type);
                        }
                    }

                    function takesArray(array $_a): void {}',
            ],
            'isNullCheckOfACoalesceToNullIsNotIsset' => [
                'code' => '<?php
                    /** @return int|string */
                    function f() {
                        return 1;
                    }
                    if (rand(0, 1)) {
                        $a = f();
                    }
                    $value = is_null($a ?? null) ? 0 : $a;',
                'assertions' => [
                    '$value===' => 'int|string',
                ],
            ],
            'instanceofCheckOfACoalesceToNullNarrowsTheOffset' => [
                'code' => '<?php
                    final class A {}

                    /** @param array<array-key, mixed> $a */
                    function f(array $a): A {
                        if (is_string($a[0] ?? null)) {
                            return new A();
                        } elseif (($a[0] ?? null) instanceof A) {
                            return $a[0];
                        }
                        throw new Exception();
                    }',
            ],
            'instanceofCheckOfACoalesceToNullOfInstancesIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        public ?A $a = null;

                        public function f(): A {
                            return ($this->a ?? null) instanceof A ? $this->a : $this;
                        }
                    }',
            ],
            'isTypeCheckOfACoalesceToNullOfValuesOfTheTypeIsNotRedundant' => [
                'code' => '<?php
                    /** @param array<string, string> $a */
                    function offset(array $a): string {
                        return is_string($a["k"] ?? null) ? $a["k"] : "";
                    }

                    /** @param array{k?: string} $a */
                    function shapeOffset(array $a): string {
                        return is_string($a["k"] ?? null) ? $a["k"] : "";
                    }

                    final class A {
                        public ?string $s = null;

                        public function property(): string {
                            return is_string($this->s ?? null) ? $this->s : "";
                        }
                    }

                    /** @param list<int>|null $l */
                    function nullable(?array $l): int {
                        return is_array($l ?? null) ? count($l) : 0;
                    }

                    function nullableCountable(?array $l): int {
                        return is_countable($l ?? null) ? count($l) : 0;
                    }

                    /** @param array<string, list<int>> $a */
                    function countableOffset(array $a): int {
                        return is_countable($a["k"] ?? null) ? count($a["k"]) : 0;
                    }

                    if (rand(0, 1)) {
                        $b = "x";
                    }
                    $string = is_string($b ?? null) ? $b : "";',
                'assertions' => [
                    '$string===' => '\'\'|\'x\'',
                ],
            ],
            'isFloatCheckOfACoalesceToNullDoesNotTakeAnIntForAFloat' => [
                'code' => '<?php
                    /** @return int|float|null */
                    function number() {
                        return rand(0, 1) ? 1 : null;
                    }

                    /** @param array{price?: int|float} $row */
                    function price(array $row): string {
                        if (is_float($row["price"] ?? null)) {
                            return number_format($row["price"], 2);
                        }

                        return isset($row["price"]) ? (string) $row["price"] : "n/a";
                    }

                    $value = number();
                    $float = is_float($value ?? null) ? $value : 0.0;
                    $notFloat = !is_float($value ?? null) ? $value : 0;',
                'assertions' => [
                    '$float===' => 'float',
                    '$notFloat===' => 'int|null',
                ],
            ],
            'isStringCheckOfACoalesceToNullDoesNotTakeAStringableObjectForAString' => [
                'code' => '<?php
                    final class Money {
                        public function __toString(): string {
                            return "1.00";
                        }
                    }

                    /** @return Money|string|null */
                    function label() {
                        return null;
                    }

                    $value = label();
                    $string = is_string($value ?? null) ? $value : "";
                    $notString = !is_string($value ?? null) ? $value : null;',
                'assertions' => [
                    '$string===' => 'string',
                    '$notString===' => 'Money|null',
                ],
            ],
            'isTypeCheckOfACoalesceToADefaultThatPassesItNarrowsTheOffsetWhereItFails' => [
                'code' => '<?php
                    /** @param array{k?: int|string} $o */
                    function notString(array $o): int {
                        if (!is_string($o["k"] ?? "")) {
                            return $o["k"];
                        }

                        return 0;
                    }

                    /** @return array{k?: int|string} */
                    function shape(): array {
                        return [];
                    }

                    $o = shape();
                    $unsetOrString = is_string($o["k"] ?? "") ? $o : null;',
                'assertions' => [
                    '$unsetOrString===' => 'array{k?: string}|null',
                ],
            ],
            'isTypeCheckOfACoalesceToADefaultThatFailsItNarrowsTheOffsetWhereItPasses' => [
                'code' => '<?php
                    /** @param array{k?: int|string} $o */
                    function isString(array $o): string {
                        if (is_string($o["k"] ?? 0)) {
                            return $o["k"];
                        }

                        return "";
                    }

                    function host(string $url): string {
                        $parsed = parse_url($url);

                        if (is_string($parsed["host"] ?? false)) {
                            return $parsed["host"];
                        }

                        return "";
                    }',
            ],
            'coalescedOffsetsAfterAnAssertionOfASiblingAreNoMixedAccess' => [
                'code' => '<?php
                    function viaIdentity(array $v): bool {
                        return true === ($v["ca"]["tls"] ?? null) || true === ($v["ca"]["self"] ?? null);
                    }

                    function viaDefaultFalse(array $v): bool {
                        return true === ($v["ca"]["tls"] ?? false) || true === ($v["ca"]["self"] ?? false);
                    }

                    function viaTypeCheck(array $v): bool {
                        return is_string($v["ca"]["tls"] ?? 0) || is_string($v["ca"]["self"] ?? 0);
                    }

                    function afterIsset(array $v): mixed {
                        if (isset($v["ca"]["tls"])) {
                            return 1;
                        }

                        return $v["ca"]["self"] ?? null;
                    }

                    function afterIssetInABranch(array $v, bool $b): mixed {
                        if (isset($v["ca"]["tls"])) {
                            return 1;
                        }

                        if ($b) {
                            return $v["ca"]["self"] ?? null;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
                'php_version' => '8.1',
            ],
            'coalescedOffsetsOfAnAssertedItemAreNoMixedAccessInATraitAndInALoop' => [
                'code' => '<?php
                    trait T {
                        /** @param list<int> $xs */
                        public function run(array $xs): mixed {
                            $v = $this->data();

                            if (isset($v["ca"]["tls"])) {
                                return 1;
                            }

                            foreach ($xs as $x) {
                                if ($x > 1) {
                                    return $v["ca"]["self"] ?? null;
                                }
                            }

                            return $v["ca"]["other"] ?? null;
                        }
                    }

                    final class A {
                        use T;

                        private function data(): array {
                            return [];
                        }
                    }

                    final class B {
                        use T;

                        /** @return array<string, mixed> */
                        private function data(): array {
                            return [];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
                'php_version' => '8.1',
            ],
            'isTypeCheckOfACoalesceToADefaultThatPassesItWhereNoSetValueCanPassIsNotSet' => [
                'code' => '<?php
                    function negated(?int $x): string {
                        if (!is_string($x ?? "")) {
                            return (string) $x;
                        }

                        return "unset";
                    }

                    function positive(?int $x): int {
                        if (is_string($x ?? "")) {
                            return 0;
                        }

                        return $x;
                    }',
            ],
            'instanceofCheckOfACoalesceToADefaultThatPassesItNarrowsTheVariableWhereItFails' => [
                'code' => '<?php
                    class A {}
                    final class B extends A {}

                    /** @return A|null */
                    function a() {
                        return null;
                    }

                    $a = a();
                    $notB = !(($a ?? new B()) instanceof B) ? $a : new A();',
                'assertions' => [
                    '$notB===' => 'A',
                ],
            ],
            'coalesceToFalseComparedWithFalseNarrowsAVariableAssignedInALoop' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): string {
                        foreach ($keys as $key) {
                            $x = rand(0, 1) ? $key : false;
                        }

                        if (($x ?? false) === false) {
                            throw new RuntimeException("x");
                        }

                        return $x;
                    }',
            ],
            'coalesceToABoolComparedWithABoolNarrowsTheOffset' => [
                'code' => '<?php
                    /** @return array{k?: bool} */
                    function shape(): array {
                        return [];
                    }

                    $o = shape();
                    $unsetOrTrue = ($o["k"] ?? true) === true ? $o : null;
                    $false = ($o["k"] ?? true) !== true ? $o : null;
                    $true = ($o["k"] ?? false) === true ? $o : null;',
                'assertions' => [
                    '$unsetOrTrue===' => 'array{k?: true}|null',
                    '$false===' => 'array{k: false}|null',
                    '$true===' => 'array{k: true}|null',
                ],
            ],
            'boolCoalescedWithTrueAsAConditionNarrowsTheOffset' => [
                'code' => '<?php
                    /** @return array{k?: bool} */
                    function shape(): array {
                        return [];
                    }

                    /** @return array{k?: bool|null} */
                    function nullableShape(): array {
                        return [];
                    }

                    /** @return array{k?: int} */
                    function intShape(): array {
                        return [];
                    }

                    $o = shape();
                    $unsetOrTrue = ($o["k"] ?? true) ? $o : null;
                    $false = !($o["k"] ?? true) ? $o : null;

                    $n = nullableShape();
                    $nullableFalse = ($n["k"] ?? true) ? null : $n;

                    $i = intShape();
                    $int = ($i["k"] ?? 1) ? $i : null;',
                'assertions' => [
                    '$unsetOrTrue===' => 'array{k?: true}|null',
                    '$false===' => 'array{k: false}|null',
                    '$nullableFalse===' => 'array{k: false}|null',
                    '$int===' => 'array{k?: int}|null',
                ],
            ],
            'isTypeCheckOfACoalesceToADefaultThatMayPassItDoesNotNarrow' => [
                'code' => '<?php
                    /** @return array{k?: int|string} */
                    function shape(): array {
                        return [];
                    }

                    /** @return int|string */
                    function defaultValue() {
                        return rand(0, 1) ? 1 : "a";
                    }

                    $o = shape();
                    $default = defaultValue();
                    $notString = !is_string($o["k"] ?? $default) ? $o : null;
                    $string = is_string($o["k"] ?? $default) ? $o : null;',
                'assertions' => [
                    '$notString===' => 'array{k?: int|string}|null',
                    '$string===' => 'array{k?: int|string}|null',
                ],
            ],
            'isTypeCheckOfACoalesceToADefaultThatAssignsTheVariableDoesNotNarrowIt' => [
                'code' => '<?php
                    /** @return array{k?: int} */
                    function shape(): array {
                        return [];
                    }

                    function nullableInt(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    $x = nullableInt();
                    $assigned = is_string($x ?? (string) ($x = 0)) ? $x : null;

                    $o = shape();
                    $item = is_string($o["k"] ?? (string) ($o["k"] = 0)) ? $o : null;

                    $y = nullableInt();
                    $captured = is_string($y ?? (function () use (&$y): string {
                        $y = 0;
                        return "a";
                    })()) ? $y : null;',
                'assertions' => [
                    '$assigned===' => 'int|null',
                    '$item===' => 'array{k: int}|null',
                    '$captured===' => 'int|null',
                ],
            ],
            'isTypeCheckOfACoalesceToADefaultThatCallsAMethodDoesNotNarrowTheProperty' => [
                'code' => '<?php
                    final class P {
                        public ?int $p = null;
                        public static ?int $s = null;

                        public function init(): string {
                            $this->p = 1;
                            return "";
                        }

                        public static function staticInit(): string {
                            self::$s = 1;
                            return "";
                        }

                        public function viaThis(): int {
                            if (is_string($this->p ?? $this->init())) {
                                return $this->p + 1;
                            }

                            return 0;
                        }
                    }

                    function getP(): P {
                        return new P();
                    }

                    $q = getP();
                    $viaMethod = is_string($q->p ?? $q->init()) ? $q->p : 0;
                    $viaStatic = is_string(P::$s ?? P::staticInit()) ? P::$s : 0;',
                'assertions' => [
                    '$viaMethod===' => 'int|null',
                    '$viaStatic===' => 'int|null',
                ],
                'ignored_issues' => ['PossiblyNullOperand'],
            ],
            'coalesceOfASetNonNullVariableIsTheVariable' => [
                'code' => '<?php
                    function f(?int $i): ?int {
                        return $i;
                    }
                    $i = f(1);
                    $result = $i !== null ? ($i ?? "never") : 0;',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
            ],
            'coalesceOnATemplateBoundByAnObjectIsTheTemplate' => [ // #15984
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $value
                     * @return T
                     */
                    function withFallback($value)
                    {
                        return $value ?? new stdClass;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
            ],
            'coalesceOnATemplateBoundByNonEmptyMixedIsTheTemplate' => [ // #15984
                'code' => '<?php
                    /**
                     * @template T of non-empty-mixed
                     * @param T $value
                     * @return T
                     */
                    function withFallback($value)
                    {
                        return $value ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
            ],
            'coalesceOnATemplateIntersectedWithAnObjectIsTheTemplate' => [ // #15984
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Countable $value
                     * @return T&Countable
                     */
                    function withFallback($value)
                    {
                        return $value ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
            ],
            'offsetUnderOneOfSeveralLiteralKeysIsTheValueOfThoseKeys' => [
                'code' => '<?php
                    function getUserIps(): string {
                        $ips = [];
                        foreach (["REMOTE_ADDR", "HTTP_X_FORWARDED_FOR", "HTTP_CLIENT_IP"] as $k) {
                            if (isset($_SERVER[$k])) {
                                $ips[] = $_SERVER[$k];
                            }
                        }

                        return implode(", ", $ips);
                    }

                    /**
                     * @param array{a?: non-empty-string, b?: non-empty-string, argv?: list<string>, ...<string, scalar>} $arr
                     * @param "a"|"b" $k
                     * @return non-empty-string
                     */
                    function setOne(array $arr, string $k): string {
                        if (isset($arr[$k])) {
                            return $arr[$k];
                        }
                        return "x";
                    }

                    /**
                     * @param array{a: int, b: string} $arr
                     * @param "a"|"c" $k
                     */
                    function sealed(array $arr, string $k): int {
                        if (isset($arr[$k])) {
                            return $arr[$k];
                        }
                        return 0;
                    }',
            ],
            'issetSaysNothingOfAVariableALaterOperandWrites' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $a
                     * @param array<string, int> $b
                     */
                    function f(array $a, array $b, ?string $k, string $l): string {
                        if (isset($k, $a[$k], $b[$k = rand(0, 1) ? $l : null])) {
                            /** @psalm-check-type-exact $k = string|null */;
                            return "set";
                        }
                        /** @psalm-check-type-exact $k = string|null */;
                        return $k ?? "not set";
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayOffset'],
            ],
            'issetNarrowsTheKeyToTheKeysOfAGlobalConstant' => [
                'code' => '<?php
                    const MAP = ["asc" => 1, "desc" => 2];
                    const INTS = [1 => "a", 5 => "b"];
                    const LETTERS = ["a", "b", "c"];
                    const BOTH = [1 => "a", "x" => "b"];
                    const EMPTY_KEY = ["" => "a", "x" => "b"];
                    const NULLABLE = ["a" => null, "b" => 1];
                    const CLASSES = [Exception::class => 1, "asc" => 2];
                    define("OTHERS", ["a" => 1, strtolower((string) getenv("KEY")) => 2]);

                    function strings(string $x, string $y): void {
                        if (isset(MAP[$x])) {
                            /** @psalm-check-type-exact $x = "asc"|"desc" */;
                            $x = $y;
                            /** @psalm-check-type-exact $x = string */;
                        } else {
                            /** @psalm-check-type-exact $x = string */;
                        }
                        if (isset(INTS[$y])) {
                            /** @psalm-check-type-exact $y = "1"|"5" */;
                        }
                    }

                    function keyOfAnArrayThatHasOthers(string $x): void {
                        if (isset(OTHERS[$x])) {
                            /** @psalm-check-type-exact $x = string */;
                        }
                    }

                    function notSetMayBeNull(string $x): void {
                        if (isset(NULLABLE[$x])) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = string */;
                        if ($x === "a") {
                            echo "null";
                        }
                    }

                    function intsMayComeFromAnotherType(int|string $x, float $y, bool $z): void {
                        if (isset(BOTH[$x])) {
                            /** @psalm-check-type-exact $x = int|string */;
                        }
                        if (isset(INTS[$y])) {
                            /** @psalm-check-type-exact $y = float */;
                        }
                        if (isset(INTS[$z])) {
                            /** @psalm-check-type-exact $z = bool */;
                        }
                    }

                    /** @param resource $x */
                    function resourceFindsAnInt($x): void {
                        if (isset(INTS[$x])) {
                            /** @psalm-check-type-exact $x = resource */;
                        }
                    }

                    /**
                     * @template T of string
                     * @param T $x
                     * @return T
                     */
                    function keepsTheTemplate(string $x): string {
                        if (!isset(MAP[$x])) {
                            throw new Exception("unknown");
                        }
                        return $x;
                    }

                    /**
                     * @template T of array-key
                     * @param T $x
                     * @return T
                     */
                    function keepsTheTemplateOfAKey(int|string $x): int|string {
                        if (!isset(MAP[$x])) {
                            throw new Exception("unknown");
                        }
                        return $x;
                    }

                    function nullFindsTheEmptyKey(?string $x, ?string $y): void {
                        if (isset(EMPTY_KEY[$x])) {
                            /** @psalm-check-type-exact $x = ""|"x"|null */;
                        }
                        if (isset(BOTH[$y])) {
                            /** @psalm-check-type-exact $y = "1"|"x" */;
                        }
                    }

                    function othersFindAnInt(bool|string $x, mixed $y): void {
                        if (isset(INTS[$x])) {
                            /** @psalm-check-type-exact $x = bool|string */;
                        }
                        if (isset(INTS[$y])) {
                            /** @psalm-check-type-exact $y = mixed */;
                        }
                        if (isset(MAP[$y])) {
                            /** @psalm-check-type-exact $y = "asc"|"desc" */;
                        }
                    }

                    /** @param class-string $x */
                    function classStringOfAnUnknownClass(string $x): void {
                        if (isset(CLASSES[$x])) {
                            /** @psalm-check-type-exact $x = class-string */;
                        }
                    }

                    /** @param "asc"|"desc" $x */
                    function alreadyKnown(string $x): string {
                        if (isset(MAP[$x]) && isset(MAP[$x])) {
                            return $x;
                        }
                        return "";
                    }

                    function checkedTwice(string $x): string {
                        if (isset(MAP[$x])) {
                            return isset(MAP[$x]) ? $x : "";
                        } elseif (isset(INTS[$x]) || $x === "a") {
                            return $x;
                        }
                        return isset(MAP[$x]) ? "" : $x;
                    }

                    function inALoop(): void {
                        for ($i = 0; isset(LETTERS[$i]); $i++) {
                            echo LETTERS[$i];
                        }
                        if ($i === 3) {
                            echo $i;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayOffset', 'InvalidArrayOffset', 'PossiblyInvalidArrayOffset', 'PossiblyNullArrayOffset'],
                'php_version' => '8.0',
            ],
            'offsetUnderSeveralLiteralKeysNoneOfWhichASealedShapeListsIsItsValue' => [
                'code' => '<?php
                    enum Level: int {
                        case Debug = 100;
                        case Info = 200;
                    }

                    final class Logger {
                        private const LEVELS = [7 => Level::Debug, 6 => Level::Info];

                        /** @param 100|200|Level $level */
                        public static function level(int|Level $level): Level {
                            if (is_int($level) && isset(self::LEVELS[$level])) {
                                $level = self::LEVELS[$level];
                            }

                            return $level instanceof Level ? $level : Level::from($level);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'offsetUnderSeveralLiteralKeysAShapeDoesNotListIsWhatItsOtherKeysHold' => [
                'code' => '<?php
                    /**
                     * @param array{status: int, ...<string, string>} $data
                     * @param "x"|"y" $field
                     */
                    function unlisted(array $data, string $field): string {
                        if (isset($data[$field])) {
                            return $data[$field];
                        }
                        return "";
                    }

                    /**
                     * @param array{status: int, x?: non-empty-string, ...<string, string>} $data
                     * @param "x"|"y" $field
                     */
                    function listedAndUnlisted(array $data, string $field): string {
                        if (isset($data[$field])) {
                            return $data[$field];
                        }
                        return "";
                    }

                    function getData(): array {
                        return [];
                    }

                    $data = getData();
                    if ($data["status"] !== "spam") {
                        $data["status"] = 1;
                    }
                    $field = rand(0, 1) ? "x" : "y";
                    if (!isset($data[$field])) {
                        exit;
                    }
                    $value = $data[$field];',
                'assertions' => [
                    '$value===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'emptyOnAKeyAShapeDoesNotListMayBeTrue' => [
                'code' => '<?php
                    /**
                     * @param array{status: positive-int, ...<string, positive-int>} $data
                     * @param "x"|"y" $field
                     */
                    function oneOfSeveralKeys(array $data, string $field): bool {
                        if (empty($data[$field])) {
                            return true;
                        }
                        return false;
                    }',
            ],
            'stringWithACharacterAtAnOffsetIsNonEmpty' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function firstIsA(string $s): string {
                        if ($s[0] === "a") {
                            return $s;
                        }
                        return "a";
                    }

                    /** @return non-empty-string */
                    function secondIsSet(string $s): string {
                        if (isset($s[1])) {
                            return $s;
                        }
                        return "a";
                    }

                    /**
                     * @param lowercase-string $s
                     * @return non-empty-lowercase-string
                     */
                    function lowercase(string $s): string {
                        if (isset($s[1])) {
                            return $s;
                        }
                        return "a";
                    }

                    /**
                     * @param ""|"ab" $s
                     * @return "ab"
                     */
                    function literal(string $s): string {
                        if (isset($s[1])) {
                            return $s;
                        }
                        return "ab";
                    }',
            ],
            'issetOnListOffsetDefinesTheOffsetsBeforeIt' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param list<int> $a
                     * @param list<int|null> $b
                     * @param list{0?: string, 1?: string, 2?: string} $c
                     * @param list<object> $d
                     * @param 1|2 $k
                     */
                    function f(array $a, array $b, array $c, array $d, int $k): void {
                        if (isset($a[1])) {
                            /** @psalm-check-type-exact $a = list{int, int, ...<int>} */
                        } else {
                            /** @psalm-check-type-exact $a = list<int> */
                        }

                        if (isset($b[1])) {
                            /** @psalm-check-type-exact $b = list{int|null, int, ...<int|null>} */
                        }

                        if (isset($c[2])) {
                            /** @psalm-check-type-exact $c = list{string, string, string} */
                        }

                        if (!empty($d[2])) {
                            /** @psalm-check-type-exact $d = list{object, object, object, ...<object>} */
                        }

                        if (isset($a[$k])) {
                            /** @psalm-check-type-exact $a = list{0: int, 1: int, 2?: int, ...<int>} */
                        }

                        if (isset($a[0])) {
                            /** @psalm-check-type-exact $a = list{int, ...<int>} */
                        }
                    }
                    PHP,
            ],
            'issetOfAnOffsetUnderACallMakesTheArrayNonEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    function getKey(): string {
                        return strtoupper("a");
                    }
                    /** @return array<string, array<string, int>>|null */
                    function getItems(): ?array {
                        return rand(0, 1) ? [] : null;
                    }

                    $items = getItems();
                    $set = isset($items[getKey()]) ? $items : null;
                    $nested_set = isset($items[getKey()]["b"]) ? $items : null;
                    $not_set = isset($items[getKey()]) ? null : $items;

                    $unset = getItems();
                    if (isset($unset[getKey()])) {
                        unset($unset[getKey()]);
                    }

                    /** @var string|ArrayObject<string, int> */
                    $object = "a";
                    $object = isset($object[getKey()]) ? $object : null;
                    PHP,
                'assertions' => [
                    '$set===' => 'non-empty-array<string, array<string, int>>|null',
                    '$nested_set===' => 'non-empty-array<string, array<string, int>>|null',
                    '$not_set===' => 'array<string, array<string, int>>|null',
                    '$unset===' => 'array<string, array<string, int>>|null',
                    '$object===' => 'ArrayObject<string, int>|null|string',
                ],
                'ignored_issues' => ['InvalidArrayOffset'],
            ],
            'issetOfAnOffsetUnderACallInALoopFillingTheArray' => [
                'code' => <<<'PHP'
                    <?php
                    function getKey(string $name): string {
                        return strtoupper($name);
                    }

                    /**
                     * @param list<string> $names
                     * @return array<string, int>
                     */
                    function getUniqueNames(array $names): array {
                        $used = [];
                        foreach ($names as $i => $name) {
                            while (isset($used[getKey($name)])) {
                                $name .= "x";
                            }
                            $used[getKey($name)] = $i;
                        }
                        if ($used === []) {
                            echo "none";
                        }
                        return $used;
                    }
                    PHP,
            ],
            'nullsafeCallCoalescedWithAFalsyValueKeepsTheReceiverNullableWhereItIsFalsy' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function m(): bool {
                            return rand() > 0;
                        }
                    }

                    function f(?A $a): void {
                        if ($a?->m() ?? false) {
                            /** @psalm-check-type-exact $a = A */
                        } else {
                            /** @psalm-check-type-exact $a = A|null */
                        }

                        if (!($a?->m() ?? false)) {
                            /** @psalm-check-type-exact $a = A|null */
                        } else {
                            /** @psalm-check-type-exact $a = A */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullsafePropertyCoalescedWithAFalsyValueKeepsTheReceiverNullableWhereItIsFalsy' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public bool $p = true;
                    }

                    function f(?A $a): void {
                        if ($a?->p ?? false) {
                            /** @psalm-check-type-exact $a = A */
                        } else {
                            /** @psalm-check-type-exact $a = A|null */
                        }

                        if (!($a?->p ?? false)) {
                            /** @psalm-check-type-exact $a = A|null */
                        } else {
                            /** @psalm-check-type-exact $a = A */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.1',
            ],
            'nullsafeCallCoalescedWithAnEmptyStringOrAZeroKeepsTheReceiverNullableWhereItIsFalsy' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function name(): string {
                            return 'a';
                        }

                        public function ratio(): float {
                            return 0.5;
                        }

                        /** @return list<int> */
                        public function items(): array {
                            return [1];
                        }
                    }

                    function emptyString(?A $a): void {
                        if ($a?->name() ?? '') {
                            /** @psalm-check-type-exact $a = A */
                        } else {
                            /** @psalm-check-type-exact $a = A|null */
                        }
                    }

                    function zeroString(?A $a): void {
                        if ($a?->name() ?? '0') {
                            /** @psalm-check-type-exact $a = A */
                        } else {
                            /** @psalm-check-type-exact $a = A|null */
                        }
                    }

                    function zeroFloat(?A $a): void {
                        if ($a?->ratio() ?? 0.0) {
                            /** @psalm-check-type-exact $a = A */
                        } else {
                            /** @psalm-check-type-exact $a = A|null */
                        }
                    }

                    function emptyArray(?A $a): void {
                        if ($a?->items() ?? []) {
                            /** @psalm-check-type-exact $a = A */
                        } else {
                            /** @psalm-check-type-exact $a = A|null */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullsafeCallCoalescedWithATruthyStringKeepsTheReceiverNullable' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function name(): string {
                            return 'a';
                        }
                    }

                    function f(?A $a): void {
                        if ($a?->name() ?? 'x') {
                            /** @psalm-check-type-exact $a = A|null */
                        } else {
                            /** @psalm-check-type-exact $a = A|null */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
                'php_version' => '8.1',
            ],
            'variableAssignedByAnArgumentOfTheLeftCallOfACoalesceIsSetOnTheRight' => [
                'code' => <<<'PHP'
                    <?php
                    final class K {
                        public function read(?int &$out): ?int {
                            $out = 1;
                            return null;
                        }

                        public static function st(int $n): ?int {
                            return $n;
                        }
                    }

                    function byReference(string $subject): string {
                        $result = preg_replace('/a/', 'b', $subject, -1, $count) ?? 'z';

                        return $result . (string) $count;
                    }

                    function method(K $k): int {
                        return ($k->read($out) ?? 0) + (int) $out;
                    }

                    function staticCall(): int {
                        return (K::st($y = 2) ?? 0) + $y;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.1',
            ],
            'negatedIssetOfAConditionallyDefinedVariableIsNullWhereTheLoopMayNotAssignIt' => [
                'code' => '<?php
                    /** @param list<string> $values */
                    function validate(array $values, bool $early, bool $answered): int {
                        if ($early) {
                            $status = 401;
                        }

                        if (!isset($status)) {
                            if ($answered) {
                                $status = 409;
                            }

                            if (!isset($status)) {
                                foreach ($values as $value) {
                                    if ($value === "") {
                                        $status = 400;
                                        break;
                                    }
                                }

                                if (!isset($status)) {
                                    $status = 201;
                                }
                            }
                        }

                        return $status;
                    }

                    function nested(bool $a, bool $b): void {
                        if ($a) {
                            $s = 409;
                        }

                        if (!isset($s)) {
                            if ($b) {
                                $s = 5;
                            }

                            if (!isset($s)) {
                                /** @psalm-check-type-exact $s? = null */
                                echo 1;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAnOptionalKeyOfAnUnsealedShapeKeepsTheShape' => [
                'code' => '<?php
                    /** @var array{name?: string, id: string, ...} $a */
                    $a = ["id" => "x"];

                    $name = $a["name"] ?? "";
                    $afterCoalesce = $a;

                    $whenSet = isset($a["name"]) ? $a : null;
                    $whenNotSet = isset($a["name"]) ? null : $a;

                    /** @var array{name?: string, ...} $b */
                    $b = [];
                    $onlyOptionalKey = isset($b["name"]) ? null : $b;',
                'assertions' => [
                    '$afterCoalesce===' => 'array{id: string, name?: string, ...<array-key, mixed>}',
                    '$whenSet===' => 'array{id: string, name: string, ...<array-key, mixed>}|null',
                    '$whenNotSet===' => 'array{id: string, name?: string, ...<array-key, mixed>}|null',
                    '$onlyOptionalKey===' => 'array{name?: string, ...<array-key, mixed>}|null',
                ],
            ],
            'variableAssertedNotSetAndThenDefinedStaysDefined' => [
                'code' => '<?php
                    if (random_int(0, 1)) {
                        $foo = 1;
                    }

                    if (!isset($foo)) {
                        $foo = 2;
                    }

                    $bar = $foo;

                    foreach ([1, 2] as $subject) {
                        if (preg_match("/a/", (string) $subject, $matches)) {
                            $first = $matches[0];
                            echo $first;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'variableIsSetAfterCoalesceThrowStatement' => [
                'code' => '<?php
                    class H {
                        public ?string $p = null;

                        public function a(?string $html): string {
                            $html ?? throw new Exception();

                            return $html;
                        }

                        public function b(?string $html): string {
                            $x = $html ?? throw new Exception();

                            return $html . $x;
                        }

                        public function c(): string {
                            $this->p ?? throw new Exception();

                            return $this->p;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryAfterIssetAndTypeCheckOfAnOffsetOfMixed' => [
                'code' => '<?php
                    /** @var mixed $array */
                    $array = json_decode("{}", true);

                    $text = isset($array["text"]) && is_string($array["text"]) ? $array["text"] : "";
                    $number = isset($array["n"]) && is_int($array["n"]) ? $array["n"] : 0;

                    /** @var mixed $other */
                    $other = [];
                    $kept = isset($other["text"]) ? $other["text"] : "";',
                'assertions' => [
                    '$text===' => 'string',
                    '$number===' => 'int',
                    '$kept===' => "''|mixed",
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'issetWithSimpleAssignment' => [
                'code' => '<?php
                    $array = [];

                    if (isset($array[$a = 5])) {
                        print "hello";
                    }

                    print $a;',
                'assertions' => [],
                'ignored_issues' => ['EmptyArrayAccess'],
            ],
            'issetOnAnEmptyArrayLeavesItEmpty' => [
                'code' => '<?php
                    $a = [];
                    assert(isset($a["min"]));',
                'assertions' => [
                    '$a===' => 'array<never, never>',
                ],
            ],
            'issetOfSeveralOffsetsOfAnEmptyArrayLeavesItEmpty' => [
                'code' => '<?php
                    $a = [];
                    assert(isset($a["min"], $a["max"]));',
                'assertions' => [
                    '$a===' => 'array<never, never>',
                ],
            ],
            'issetOfAnIntOffsetOfAnEmptyArrayLeavesItEmpty' => [
                'code' => '<?php
                    $a = [];
                    assert(isset($a[3]));',
                'assertions' => [
                    '$a===' => 'array<never, never>',
                ],
            ],
            'issetOfAnUnknownOffsetOfAnEmptyArrayLeavesItEmpty' => [
                'code' => '<?php
                    function f(string $k): void {
                        $a = [];
                        assert(isset($a[$k]));
                        /** @psalm-check-type-exact $a = array<never, never> */;
                    }',
            ],
            'issetOfANestedOffsetOfAnEmptyArrayLeavesItEmpty' => [
                'code' => '<?php
                    $a = [];
                    assert(isset($a["a"]["b"]));',
                'assertions' => [
                    '$a===' => 'array<never, never>',
                ],
            ],
            'coalesceOnAnEmptyArrayGivesTheDefault' => [
                'code' => '<?php
                    $a = [];
                    $b = $a["x"] ?? 5;',
                'assertions' => [
                    '$b===' => '5',
                ],
                'ignored_issues' => ['EmptyArrayAccess'],
            ],
            'coalesceAssignmentFillsAnEmptyArrayInALoop' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): void {
                        $a = [];
                        foreach ($keys as $k) {
                            $a[$k] ??= 1;
                        }
                        /** @psalm-check-type-exact $a = array<string, 1> */;
                    }',
            ],
            'issetWithMultipleAssignments' => [
                'code' => '<?php
                    if (rand(0, 4) > 2) {
                        $arr = [5 => [3 => "hello"]];
                    }

                    if (isset($arr[$a = 5][$b = 3])) {

                    }

                    echo $a;
                    echo $b;',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'issetWithArrayAssignment' => [
                'code'=> '<?php

                    /**
                     * @param array{0?: 0} $arr
                     * @param 0 $i
                     * @return array{0: 0|1}
                     */
                    function t2(array $arr, int $i): array {
                        if (!isset($arr[$i])) {
                            $arr[$i] = 1;
                        }
                        return $arr;
                    }',
            ],
            'issetWithArrayAssignment2' => [
                'code'=> '<?php

                    /**
                     * @param array{0?: 0, 1?: 0} $arr
                     * @param 0|1 $i
                     * @return array{0?: 0|1, 1?: 0|1}
                     */
                    function t2(array $arr, int $i): array {
                        if (!isset($arr[$i])) {
                            $arr[$i] = 1;
                        }
                        return $arr;
                    }',
            ],
            'issetWithArrayAssignmentSubVar' => [
                'code'=> '<?php

                    /**
                     * @param array{0?: 0, v: 0} $arr
                     * @return array{0: 0|1, v: 0}
                     */
                    function t2(array $arr): array {
                        if (!isset($arr[$arr["v"]])) {
                            $arr[$arr["v"]] = 1;
                        }
                        return $arr;
                    }',
            ],
            'isset' => [
                'code' => '<?php
                    $a = isset($b) ? $b : null;',
                'assertions' => [
                    '$a' => 'mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'nullCoalesce' => [
                'code' => '<?php
                    $a = $b ?? null;',
                'assertions' => [
                    '$a' => 'mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'nullCoalesceWithGoodVariable' => [
                'code' => '<?php
                    $b = rand(0, 10) > 5 ? "hello" : null;
                    $a = $b ?? null;',
                'assertions' => [
                    '$a' => 'null|string',
                ],
            ],
            'issetKeyedOffset' => [
                'code' => '<?php
                    function getArray() : array {
                        return [];
                    }

                    $foo = getArray();

                    if (!isset($foo["a"])) {
                        $foo["a"] = "hello";
                    }',
                'assertions' => [
                    '$foo[\'a\']' => 'mixed|string',
                ],
                'ignored_issues' => [],
            ],
            'issetKeyedOffsetORFalse' => [
                'code' => '<?php
                    /** @return void */
                    function takesString(string $str) {}

                    $bar = rand(0, 1) ? ["foo" => "bar"] : false;

                    if (isset($bar["foo"])) {
                        takesString($bar["foo"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'nullCoalesceKeyedOffset' => [
                'code' => '<?php
                    function getArray() : array {
                        return [];
                    }

                    $foo = getArray();

                    $foo["a"] = $foo["a"] ?? "hello";',
                'assertions' => [
                    '$foo[\'a\']' => 'mixed|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'issetArithmeticOffset' => [
                'code' => '<?php
                    /** @param list<array{int, string, int}> $tokens */
                    function previousToken(array $tokens): void {
                        foreach ($tokens as $offset => $token) {
                            if (isset($tokens[$offset - 1])) {
                                echo $tokens[$offset - 1][0];
                            }
                        }
                    }',
            ],
            'nullCoalesceArithmeticOffset' => [
                'code' => '<?php
                    /** @param list<array{int, string, int}> $tokens */
                    function previousLine(array $tokens): void {
                        foreach ($tokens as $offset => $token) {
                            $previous = ($tokens[$offset - 1][0] ?? null);
                        }
                    }',
            ],
            'issetCastOffset' => [
                'code' => '<?php
                    /** @param array{0?: int, 1?: int} $d */
                    function viaCast(array $d, bool $b): int {
                        return isset($d[(int) $b]) ? $d[(int) $b] : 1;
                    }',
            ],
            'assignCastOffset' => [
                'code' => '<?php
                    /** @var bool $b */
                    $d = [0, 0];
                    $d[(int) $b] = 123;
                    $read = $d[(int) $b];',
                'assertions' => [
                    '$read===' => '123',
                ],
            ],
            'noRedundantConditionOnMixed' => [
                'code' => '<?php
                    function testarray(array $data): void {
                        foreach ($data as $item) {
                            if (isset($item["a"]) && isset($item["b"]["c"])) {
                                echo "Found\n";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'testUnset' => [
                'code' => '<?php
                    $foo = ["a", "b", "c"];
                    foreach ($foo as $bar) {}
                    unset($foo, $bar);

                    function foo(): void {
                        $foo = ["a", "b", "c"];
                        foreach ($foo as $bar) {}
                        unset($foo, $bar);
                    }',
            ],
            'issetTKeyedArray' => [
                'code' => '<?php
                    $arr = [
                        "profile" => [
                            "foo" => "bar",
                        ],
                        "groups" => [
                            "foo" => "bar",
                            "hide"  => rand() % 2 > 0,
                        ],
                    ];

                    foreach ($arr as $item) {
                        if (!isset($item["hide"]) || !$item["hide"]) {}
                    }',
            ],
            'issetPropertyAffirmsObject' => [
                'code' => '<?php
                    class A {
                        /** @var ?int */
                        public $id;
                    }

                    function takesA(?A $a): A {
                        if (isset($a->id)) {
                            return $a;
                        }

                        return new A();
                    }',
            ],
            'issetOfAPropertyOfAPropertyThatMayBeFalseAffirmsTheObject' => [
                'code' => '<?php
                    final class Inner {
                        public ?int $number = null;
                        public string $name = "";
                    }
                    final class Outer {
                        /** @var Inner|false */
                        public $inner = false;
                    }

                    function check(Outer $outer): string {
                        return isset($outer->inner->number) ? $outer->inner->name : "";
                    }',
            ],
            'issetVariableKeysWithoutChange' => [
                'code' => '<?php
                    $arr = [[1, 2, 3], null, [1, 2, 3], null];
                    $b = rand(0, 2);
                    $c = rand(0, 2);
                    if (isset($arr[$b][$c])) {
                        echo $arr[$b][$c];
                    }',
            ],
            'issetNonNullArrayKey' => [
                'code' => '<?php
                    /**
                     * @param  array<int, int> $arr
                     */
                    function foo(array $arr) : int {
                        $b = rand(0, 3);
                        if (!isset($arr[$b])) {
                            throw new \Exception("bad");
                        }
                        return $arr[$b];
                    }',
            ],
            'issetWithCalculatedKeyAndEqualComparison' => [
                'code' => '<?php
                    /** @var array<string, string> $array */
                    $array = [];

                    function sameString(string $string): string {
                        return $string;
                    }

                    if (isset($array[sameString("key")]) === false) {
                        throw new \LogicException("No such key");
                    }
                    $value = $array[sameString("key")];
                    ',
                'assertions' => [
                    '$value' => 'string',
                ],
            ],
            'issetArrayOffsetConditionalCreationWithInt' => [
                'code' => '<?php
                    /** @param array<int, string> $arr */
                    function foo(array $arr) : string {
                        if (!isset($arr[0])) {
                            $arr[0] = "hello";
                        }

                        return $arr[0];
                    }',
            ],
            'issetArrayOffsetConditionalCreationWithVariable' => [
                'code' => '<?php
                    /** @param array<int, string> $arr */
                    function foo(array $arr) : string {
                        $b = 5;

                        if (!isset($arr[$b])) {
                            $arr[$b] = "hello";
                        }

                        return $arr[$b];
                    }',
            ],
            'noExceptionOnBracketString' => [
                'code' => '<?php
                    if (isset($foo["bar[]"])) {}',
            ],
            'issetArrayOffsetAndProperty' => [
                'code' => '<?php
                    class A {
                        /** @var ?B */
                        public $b;
                    }
                    class B {}

                    /**
                     * @param A[] $arr
                     */
                    function takesAList(array $arr) : B {
                        if (isset($arr[1]->b)) {
                            return $arr[1]->b;
                        }
                        throw new \Exception("bad");
                    }',
            ],
            'allowUnknownAdditionToInt' => [
                'code' => '<?php
                    $arr = [1, 1, 1, 1, 2, 5, 3, 2];
                    $cumulative = [];

                    foreach ($arr as $val) {
                        if (isset($cumulative[$val])) {
                            $cumulative[$val] = $cumulative[$val] + 1;
                        } else {
                            $cumulative[$val] = 1;
                        }
                    }',
            ],
            'allowUnknownArrayMergeToInt' => [
                'code' => '<?php
                    $arr = [1, 1, 1, 1, 2, 5, 3, 2];
                    $cumulative = [];

                    foreach ($arr as $val) {
                        if (isset($cumulative[$val])) {
                            $cumulative[$val] = array_merge($cumulative[$val], [$val]);
                        } else {
                            $cumulative[$val] = [$val];
                        }
                    }

                    foreach ($cumulative as $arr) {
                        foreach ($arr as $val) {
                            takesInt($val);
                        }
                    }

                    function takesInt(int $i) : void {}',
            ],
            'returnArrayWithDefinedKeys' => [
                'code' => '<?php
                    /**
                     * @param array{bar?: int, foo: int|string} $arr
                     * @return array{bar: int, foo: string}|null
                     */
                    function foo(array $arr) : ?array {
                        if (!isset($arr["bar"])) {
                            return null;
                        }

                        if (is_int($arr["foo"])) {
                            return null;
                        }

                        return $arr;
                    }',
            ],
            'unsetOfTheOffsetAnIssetCheckedInALoopMakesANonEmptyArrayPossiblyEmpty' => [
                'code' => '<?php
                    /** @param non-empty-array<string, int> $first */
                    function removeInALoop(array $first): void {
                        foreach (["bad", "worse"] as $key) {
                            if (isset($first[$key])) {
                                unset($first[$key]);
                            }
                        }

                        if (empty($first)) {
                            echo "empty";
                        }
                    }',
            ],
            'typeOfAnArrayAfterAnUnsetOfTheOffsetAnIssetChecked' => [
                'code' => '<?php
                    /** @var non-empty-array<string, int> $data */
                    $data = ["a" => 1];

                    /** @var string $key */
                    $key = "a";

                    if (isset($data[$key])) {
                        unset($data[$key]);
                    }

                    $after = $data;',
                'assertions' => [
                    '$after===' => 'array<string, int>',
                ],
            ],
            'arrayAccessAfterOneIsset' => [
                'code' => '<?php
                    $arr = [];

                    foreach ([1, 2, 3] as $foo) {
                        if (!isset($arr["bar"])) {
                            $arr["bar"] = 0;
                        }

                        echo $arr["bar"];
                    }',
            ],
            'arrayAccessAfterTwoIssets' => [
                'code' => '<?php
                    $arr = [];

                    foreach ([1, 2, 3] as $foo) {
                        if (!isset($arr["foo"])) {
                            $arr["foo"] = 0;
                        }

                        if (!isset($arr["bar"])) {
                            $arr["bar"] = 0;
                        }

                        echo $arr["bar"];
                    }',
            ],
            'issetAdditionalVar' => [
                'code' => '<?php
                    class Example {
                        const FOO = "foo";
                        /**
                         * @param array{bar:string, ...} $params
                         */
                        public function test(array $params) : bool {
                            if (isset($params[self::FOO])) {
                                return true;
                            }

                            if (isset($params["bat"])) {
                                return true;
                            }

                            return false;
                        }
                    }',
            ],
            'noRedundantConditionAfterIsset' => [
                'code' => '<?php
                    /** @param array<string, array<int, string>> $arr */
                    function foo(array $arr, string $k) : void {
                        if (!isset($arr[$k])) {
                            return;
                        }

                        if ($arr[$k][0]) {}
                    }',
            ],
            'mixedArrayIsset' => [
                'code' => '<?php
                    $a = isset($_GET["a"]) ? $_GET["a"] : "";
                    if ($a) {}',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess', 'RiskyTruthyFalsyComparison'],
            ],
            'mixedArrayIssetGetStringVar' => [
                'code' => '<?php
                    if (isset($_GET["b"]) && is_string($_GET["b"])) {
                        echo $_GET["b"];
                    }',
            ],
            'regularArrayAccessInLoopAfterIsset' => [
                'code' => '<?php
                    $arr = [];
                    while (rand(0, 1)) {
                        if (!isset($arr["a"]["b"])) {
                            $arr["a"]["b"] = "foo";
                        }
                        echo $arr["a"]["b"];
                    }',
            ],
            'conditionalArrayAccessInLoopAfterIssetWithAltAssignment' => [
                'code' => '<?php
                    $arr = [];
                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            if (!isset($arr["a"]["b"])) {
                                $arr["a"]["b"] = "foo";
                            }
                            echo $arr["a"]["b"];
                        } else {
                            $arr["c"] = "foo";
                        }
                    }',
            ],
            'issetVarInLoopBeforeAssignment' => [
                'code' => '<?php
                    function foo() : void {
                        while (rand(0, 1)) {
                            if (!isset($foo)) {
                                $foo = 1;
                            }
                        }
                    }',
            ],
            'issetOnArrayAccess' => [
                'code' => '<?php
                    function foo(ArrayAccess $arr) : void {
                        $a = isset($arr["a"]) ? $arr["a"] : 4;
                        takesInt($a);
                    }
                    function takesInt(int $i) : void {}',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'noParadoxOnMultipleNotIssets' => [
                'code' => '<?php
                    /** @var array */
                    $array = [];
                    function sameString(string $string): string {
                        return $string;
                    }

                    if (isset($array[sameString("key1")]) || isset($array[sameString("key2")])) {
                        throw new \InvalidArgumentException();
                    }

                    if (!isset($array[sameString("key3")]) || !isset($array[sameString("key4")])) {
                        throw new \InvalidArgumentException();
                    }',
            ],
            'notIssetOneOrOtherSimple' => [
                'code' => '<?php
                    $foo = [
                        "one" => rand(0,1) ? new DateTime : null,
                        "two" => rand(0,1) ? new DateTime : null,
                        "three" => new DateTime
                    ];

                    if (!(isset($foo["one"]) || isset($foo["two"]))) {
                        exit;
                    }

                    echo $foo["one"]->format("Y");',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullReference'],
            ],
            'notIssetOneOrOtherWithoutAssert' => [
                'code' => '<?php
                    $foo = [
                        "one" => rand(0,1) ? new DateTime : null,
                        "two" => rand(0,1) ? new DateTime : null,
                        "three" => new DateTime
                    ];

                    $a = isset($foo["one"]) || isset($foo["two"]);

                    echo $foo["one"]->format("Y");',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullReference'],
            ],
            'notIssetOneOrOtherWithAssert' => [
                'code' => '<?php
                    $foo = [
                        "one" => rand(0,1) ? new DateTime : null,
                        "two" => rand(0,1) ? new DateTime : null,
                        "three" => new DateTime
                    ];

                    assert(isset($foo["one"]) || isset($foo["two"]));

                    echo $foo["one"]->format("Y");',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullReference'],
            ],
            'assertArrayAfterIssetStringOffset' => [
                'code' => '<?php
                    /**
                     * @param string|array $a
                     */
                    function _renderInput($a) : array {
                        if (isset($a["foo"], $a["bar"])) {
                            return $a;
                        }

                        return [];
                    }',
            ],
            'assertMoreComplicatedArrayAfterIssetStringOffset' => [
                'code' => '<?php
                    /**
                     * @param string|int $val
                     * @param string|array $text
                     * @param array $data
                     */
                    function _renderInput($val, $text, $data) : array {
                        if (is_int($val) && isset($text["foo"], $text["bar"])) {
                            $radio = $text;
                        } else {
                            $radio = ["value" => $val, "text" => $text];
                        }
                        return $radio;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'assertAfterIsset' => [
                'code' => '<?php
                    /**
                     * @param mixed $arr
                     */
                    function foo($arr) : void {
                        if (empty($arr)) {
                            return;
                        }

                        if (isset($arr["a"]) && isset($arr["b"])) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'noCrashAfterIsset' => [
                'code' => '<?php
                    /**
                     * @param string[] $columns
                     * @param mixed[]  $options
                     */
                    function foo(array $columns, array $options) : void {
                        $arr = $options["b"];

                        foreach ($arr as $a) {
                            if (isset($columns[$a]["c"])) {
                                return;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayOffset', 'InvalidArrayOffset'],
            ],
            'sessionNullCoalesce' => [
                'code' => '<?php
                    $a = $_SESSION ?? [];',
            ],
            'sessionIssetNull' => [
                'code' => '<?php
                    $a = isset($_SESSION) ? $_SESSION : [];',
            ],
            'issetSeparateNegated' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if (!isset($a) || !isset($b)) {
                            return "";
                        }
                        return $a . $b;
                    }',
            ],
            'issetMultipleNegated' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if (!isset($a, $b)) {
                            return "";
                        }
                        return $a . $b;
                    }',
            ],
            'issetMultipleNegatedWithExtraClause' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if (!(isset($a, $b) && rand(0, 1))) {
                            return "";
                        }
                        return $a . $b;
                    }',
            ],
            'issetMultipleNotNegated' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if (isset($a, $b)) {
                            return $a . $b;
                        }

                        return "";
                    }',
            ],
            'issetNotIssetTest' => [
                'code' => '<?php
                    class B {
                        /** @var string */
                        public $c = "hello";
                    }

                    function foo(array $a, B $b, string $s): void {
                        if ($s !== "bar" && !isset($a[$b->c])) {
                            return;
                        }

                        if ($s !== "bar" && isset($a[$b->c])) {
                            // do something
                        } else {
                            // something else
                        }
                    }',
            ],
            'issetOnNestedObjectlikeOneLevel' => [
                'code' => '<?php
                    /**
                     * @param array{a:array} $array
                     * @return array{a:array{b:mixed, ...}, ...}
                     * @throw \LogicException
                     */
                    function level3($array) {
                        if (!isset($array["a"]["b"])) {
                            throw new \LogicException();
                        }
                        return $array;
                    }',
            ],
            'issetOnStringArrayShouldInformArrayness' => [
                'code' => '<?php
                    /**
                     * @param string[] $a
                     * @return array{b: string, ...}
                     */
                    function foo(array $a) {
                        if (isset($a["b"])) {
                            return $a;
                        }

                        throw new \Exception("bad");
                    }',
            ],

            'issetOnArrayTwice' => [
                'code' => '<?php
                    function foo(array $options): void {
                        if (!isset($options["a"])) {
                            $options["a"] = "hello";
                        }

                        if (!isset($options["b"])) {
                            $options["b"] = 1;
                        }

                        if ($options["b"] === 2) {}
                    }',
            ],
            'listDestructuringErrorSuppress' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        @list(, $port) = explode(":", $s);
                        echo isset($port) ? "cool" : "uncool";
                    }',
            ],
            'listDestructuringErrorSuppressWithFirstString' => [
                'code' => '<?php
                    function foo(string $s) : string {
                        @list($port, $starboard) = explode(":", $s);
                        return $port;
                    }',
            ],
            'errorSuppressAroundACheckedAssignment' => [
                'code' => '<?php
                    if (!@$file = fopen("a", "r")) {
                        exit;
                    }',
                'assertions' => ['$file===' => 'resource'],
            ],
            'errorSuppressAroundACheckAndItsArgument' => [
                'code' => '<?php
                    /** @var array<string, int|string> $_a */
                    $_a = [];
                    $b = $_a["b"] ?? 1;
                    $c = $_a["c"] ?? 1;
                    if (!@is_string($b) || !is_int(@$c)) {
                        exit;
                    }',
                'assertions' => ['$b===' => 'string', '$c===' => 'int'],
            ],
            'accessAfterArrayExistsVariable' => [
                'code' => '<?php
                    abstract class P {
                        const MAP = [
                            A::class => 1,
                            B::class => 2,
                            C::class => 3,
                        ];

                        public function foo(string $s) : int {
                            $a = static::class;
                            if (!isset(self::MAP[$a])) {
                                throw new \Exception("bad");
                            }
                            return self::MAP[$a];
                        }
                    }

                    class A extends P {}
                    class B extends P {}
                    class C extends P {}',
            ],
            'accessAfterArrayExistsStaticClass' => [
                'code' => '<?php
                    abstract class P {
                        const MAP = [
                            A::class => 1,
                            B::class => 2,
                            C::class => 3,
                        ];

                        public function foo(string $s) : int {
                            if (!isset(self::MAP[static::class])) {
                                throw new \Exception("bad");
                            }
                            return self::MAP[static::class];
                        }
                    }

                    class A extends P {}
                    class B extends P {}
                    class C extends P {}',
            ],
            'issetCreateTKeyedArrayWithType' => [
                'code' => '<?php
                    function foo(array $options): void {
                        if (isset($options["a"])) {
                            $options["b"] = "hello";
                        }

                        if (\is_array($options["b"])) {}
                    }',
            ],
            'issetOnThing' => [
                'code' => '<?php
                    function foo() : void {
                        $p = [false, false];
                        $i = rand(0, 1);
                        if (rand(0, 1) && isset($p[$i])) {
                            $p[$i] = true;
                        }

                        foreach ($p as $q) {
                            if ($q) {}
                        }
                    }',
            ],
            'issetOnNullableObjectWithNullCoalesce' => [
                'code' => '<?php
                    class A {
                        public bool $s = true;
                    }
                    function foo(?A $a) : string {
                        if (rand(0, 1) && !($a->s ?? false)) {
                            return "foo";
                        }
                        return "bar";
                    }',
            ],
            'issetOnNullableObjectWithIsset' => [
                'code' => '<?php
                    class A {
                        public bool $s = true;
                    }
                    function foo(?A $a) : string {
                        if (rand(0, 1) && !(isset($a->s) ? $a->s : false)) {
                            return "foo";
                        }
                        return "bar";
                    }',
            ],
            'issetOnMethodCallInsideFunctionCall' => [
                'code' => '<?php
                    class C {
                        public function foo() : ?string {
                            return null;
                        }
                    }

                    function foo(C $c) : void {
                        strlen($c->foo() ?? "");
                    }',
            ],
            'issetOnMethodCallInsideMethodCall' => [
                'code' => '<?php
                    class C {
                        public function foo() : ?string {
                            return null;
                        }
                    }

                    function foo(C $c) : void {
                        new DateTime($c->foo() ?? "");
                    }',
            ],
            'methodCallAfterIsset' => [
                'code' => '<?php
                    class B {
                        public function bar() : void {}
                    }

                    /** @psalm-suppress MissingConstructor */
                    class A {
                        /** @var B */
                        public $foo;

                        public function init() : void {
                            /** @psalm-suppress RedundantPropertyInitializationCheck */
                            if (isset($this->foo)) {
                                return;
                            }

                            if (rand(0, 1)) {
                                $this->foo = new B;
                            } else {
                                $this->foo = new B;
                            }

                            $this->foo->bar();
                        }
                    }',
            ],
            'issetOnArrayOfArraysReturningStringInElse' => [
                'code' => '<?php
                    function foo(int $i) : string {
                        /** @var array<int, array<string, string>> */
                        $tokens = [];

                        if (isset($tokens[$i]["a"])) {
                            return "hello";
                        } else {
                            return $tokens[$i]["b"];
                        }
                    }',
            ],
            'issetOnArrayOfObjectsAssertingOnIssetValue' => [
                'code' => '<?php
                    class A {
                        public ?string $name = null;
                    }

                    function foo(int $i) : void {
                        /** @var array<int, A> */
                        $tokens = [];

                        if (isset($tokens[$i]->name) && $tokens[$i]->name === "hello") {}
                    }',
            ],
            'issetOnArrayOfObjectsAssertingOnNotIssetValue' => [
                'code' => '<?php
                    class A {
                        public ?string $name = null;
                    }

                    function foo(int $i) : void {
                        /** @var array<int, A> */
                        $tokens = [];

                        if (!isset($tokens[$i])) {
                            if (rand(0, 1)) {
                                if (rand(0, 1)) {
                                    $tokens[$i] = new A();
                                } else {
                                    return;
                                }
                            } else {
                                return;
                            }
                        }

                        echo $tokens[$i]->name;
                    }',
            ],
            'issetOnArrayOfMixed' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedArrayAccess
                     * @psalm-suppress MixedArgument
                     */
                    function foo(int $i) : void {
                        /** @var array */
                        $tokens = [];

                        if (!isset($tokens[$i]["a"])) {
                            echo $tokens[$i]["b"];
                        }
                    }',
            ],
            'issetOnArrayOfArrays' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedArgument
                     */
                    function foo(int $i) : void {
                        /** @var array<array> */
                        $tokens = [];

                        if (!isset($tokens[$i]["a"])) {
                            echo $tokens[$i]["b"];
                        }
                    }',
            ],
            'issetOnArrayOfArrayOfStrings' => [
                'code' => '<?php
                    function foo(int $i) : void {
                        /** @var array<int, array<string, string>> */
                        $tokens = [];

                        if (!isset($tokens[$i]["a"])) {
                            echo $tokens[$i]["b"];
                        }
                    }',
            ],
            'noMixedMethodCallAfterIsset' => [
                'code' => '<?php
                    $data = file_get_contents("php://input");
                    /** @psalm-suppress MixedAssignment */
                    $payload = json_decode($data, true);

                    if (!isset($payload["a"]) || rand(0, 1)) {
                        return;
                    }

                    /**
                     * @psalm-suppress MixedArrayAccess
                     * @psalm-suppress MixedArgument
                     */
                    echo $payload["b"];',
            ],
            'noMixedMethodCallAfterIssetInAndCondition' => [
                'code' => '<?php
                    $data = file_get_contents("php://input");
                    /** @psalm-suppress MixedAssignment */
                    $payload = json_decode($data, true);

                    if (isset($payload["a"]) && rand(0, 1)) {
                        /**
                         * @psalm-suppress MixedArgument
                         */
                        echo $payload["b"];
                    }',
            ],
            'implicitIssetWithStringKeyOnArrayDoesntChangeArrayType' => [
                'code' => '<?php
                    class A {}

                    function run1(array $arguments): void {
                        if ($arguments["a"] instanceof A) {}

                        if ($arguments["b"]) {
                            /** @psalm-suppress MixedArgument */
                            echo $arguments["b"];
                        }
                    }',
            ],
            'issetOnClassConstantOffset' => [
                'code' => '<?php

                    final class StudyJwtPayload {
                        public const STUDY_ID = "studid";

                        public static function fromClaims(array $claims): string
                        {
                            if (!isset($claims["usrid"])) {
                                throw new \InvalidArgumentException();
                            }

                            if (!\is_string($claims["usrid"])) {
                                throw new \InvalidArgumentException();
                            }

                            if (!isset($claims[self::STUDY_ID])) {
                                throw new \InvalidArgumentException();
                            }

                            if (!\is_string($claims[self::STUDY_ID])) {
                                throw new \InvalidArgumentException();
                            }

                            return $claims[self::STUDY_ID];
                        }
                    }',
            ],
            'offsetOfAConstantSetWhereItWasMissing' => [
                'code' => '<?php
                    const K = "k";

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a[K])) {
                            $a[K] = "x";
                        }

                        return strlen($a[K]);
                    }',
            ],
            'offsetOfAnIntConstantSetWhereItWasMissing' => [
                'code' => '<?php
                    const K = 3;

                    /** @param array<int, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a[K])) {
                            $a[K] = "x";
                        }

                        return strlen($a[K]);
                    }',
            ],
            'offsetOfAClassNameSetWhereItWasMissing' => [
                'code' => '<?php
                    namespace N;

                    final class A {}

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a[A::class])) {
                            $a[A::class] = "x";
                        }

                        return strlen($a[A::class]);
                    }',
            ],
            'offsetOfAStaticPropertySetWhereItWasMissing' => [
                'code' => '<?php
                    final class A {
                        public static string $k = "k";
                    }

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a[A::$k])) {
                            $a[A::$k] = "x";
                        }

                        return strlen($a[A::$k]);
                    }',
            ],
            'offsetOfSelfClassSetWhereItWasMissing' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, ?string> $a */
                        public function f(array $a): int {
                            if (!isset($a[self::class])) {
                                $a[self::class] = "x";
                            }

                            return strlen($a[self::class]) + strlen($a[A::class]);
                        }
                    }',
            ],
            'offsetOfAShapeSetUnderAConstantWhereItWasMissing' => [
                'code' => '<?php
                    const K = "k";

                    /** @param array{k?: string} $a */
                    function f(array $a): int {
                        if (!isset($a[K])) {
                            $a[K] = "x";
                        }

                        return strlen($a["k"]);
                    }',
            ],
            'constantAndItsValueAreTheSameOffset' => [
                'code' => '<?php
                    namespace N;

                    use const N\K as L;

                    const K = "k";

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        return isset($a[K]) ? strlen($a["k"]) + strlen($a[L]) + strlen($a[\N\K]) : 0;
                    }',
            ],
            'offsetOfAClassNameStaysNarrowedWhenTheOneOfAnotherClassIsWritten' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a[A::class])) {
                            return 0;
                        }

                        $a[B::class] = null;

                        return strlen($a[A::class]);
                    }',
            ],
            'referenceToAnOffsetOfAConstantGivesItsValue' => [
                'code' => '<?php
                    const K = "k";

                    /** @param array<string, ?string> $a */
                    function f(array $a, ?string $v): int {
                        $a[K] = &$v;
                        $v = "x";

                        return strlen($a[K]);
                    }',
            ],
            'referenceUnderAnOffsetOfAConstantGivesItsValue' => [
                'code' => '<?php
                    const K = "k";

                    /** @param array<string, array<string, ?string>> $a */
                    function f(array $a): int {
                        $r = &$a[K]["z"];
                        $r = "x";

                        return strlen($a[K]["z"]);
                    }',
            ],
            'offsetOfAClassConstantOfUnknownValueSetWhereItWasMissing' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public const K = "k" . PHP_OS;
                    }

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a[A::K])) {
                            $a[A::K] = "x";
                        }

                        return strlen($a[A::K]);
                    }',
            ],
            'noCrashAfterTwoIsset' => [
                'code' => '<?php
                    /** @psalm-suppress MixedArrayOffset */
                    function foo(array $a, array $b) : void {
                        if (! isset($b["id"], $a[$b["id"]])) {
                            echo "z";
                        }
                    }',
            ],
            'issetChecksAVariableOnlyWhenTheOnesBeforeItAreSet' => [ // #15688
                'code' => '<?php
                    function f(array $a, ?int $b): bool {
                        return isset($b, $a[$b]);
                    }',
            ],
            'issetOfThreeVariablesChecksEachAfterTheOnesBeforeIt' => [
                'code' => '<?php
                    function f(array $a, ?int $b, ?string $c): bool {
                        return isset($b, $c, $a[$b][$c]);
                    }',
            ],
            'issetOfSeveralVariablesNarrowsThemInTheIfBody' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a, ?int $b): string {
                        if (isset($b, $a[$b])) {
                            return $a[$b];
                        }

                        return "";
                    }',
            ],
            'negatedIssetOfSeveralVariablesNarrowsThemAfterwards' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a, ?int $b): string {
                        if (!isset($b, $a[$b])) {
                            return "";
                        }

                        return $a[$b];
                    }',
            ],
            'issetOfSeveralVariablesInATernary' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a, ?int $b): string {
                        return isset($b, $a[$b]) ? $a[$b] : "";
                    }',
            ],
            'issetOfSeveralVariablesDoesNotNarrowThemOutsideACondition' => [
                'code' => '<?php
                    $b = rand(0, 1) ? 1 : null;
                    $r = isset($b, $_GET[$b]);',
                'assertions' => [
                    '$b===' => '1|null',
                    '$r===' => 'bool',
                ],
            ],
            'issetOfSeveralPropertiesOfThis' => [
                'code' => '<?php
                    final class A {
                        public ?int $i = null;
                        /** @var array<int, string> */
                        public array $a = [];

                        public function f(): string {
                            if (isset($this->i, $this->a[$this->i])) {
                                return $this->a[$this->i];
                            }

                            return "";
                        }
                    }',
            ],
            'variableAssignedInALaterIssetArgumentIsSetWhereTheIssetIsTrue' => [
                'code' => '<?php
                    function f(array $a, ?int $b): int {
                        if (isset($b, $a[$i = 0])) {
                            return $i;
                        }

                        return 0;
                    }

                    function g(array $a, ?int $b): int {
                        if (!isset($b, $a[$i = 0])) {
                            return 0;
                        }

                        return $i;
                    }

                    function h(array $a, ?int $b): int {
                        return isset($b, $a[$i = 0]) ? $i : 0;
                    }

                    function k(array $a, ?int $b): int {
                        while (isset($b, $a[$i = 0])) {
                            return $i;
                        }

                        return 0;
                    }',
            ],
            'assertOnPossiblyDefined' => [
                'code' => '<?php
                    function crashes(): void {
                        if (rand(0,1)) {
                            $dt = new \DateTime;
                        }
                        /**
                         * @psalm-suppress PossiblyUndefinedVariable
                         */
                        assert($dt);
                    }',
            ],
            'issetOnNullableMixed' => [
                'code' => '<?php
                    function processParam(mixed $param) : void {
                        if (rand(0, 1)) {
                            $param = null;
                        }

                        if (isset($param["name"])) {
                            /**
                             * @psalm-suppress MixedArgument
                             */
                            echo $param["name"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOnNullableMixedInElseif' => [
                'code' => '<?php
                    function processParam(mixed $param) : void {
                        if (rand(0, 1)) {
                            $param = null;
                        }

                        if (rand(0, 1)) {
                        } elseif (isset($param["name"])) {
                            /**
                             * @psalm-suppress MixedArgument
                             */
                            echo $param["name"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOnMixedAssignedInElseifCondition' => [
                'code' => '<?php
                    function getMixed(): mixed {
                        return rand(0, 1) ? ["name" => "a"] : null;
                    }

                    function processParam() : void {
                        if (rand(0, 1)) {
                        } elseif (($param = getMixed()) !== null && isset($param["name"])) {
                            /**
                             * @psalm-suppress MixedArgument
                             */
                            echo $param["name"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'elseifTooComplicatedToNegateKeepsEarlierNegation' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    function f(?int $x, ?int $y, bool $a1, bool $b1, bool $a2, bool $b2, bool $a3, bool $b3, bool $a4, bool $b4, bool $a5, bool $b5, bool $a6, bool $b6, bool $a7, bool $b7, bool $a8, bool $b8, bool $a9, bool $b9, bool $a10, bool $b10, bool $a11, bool $b11, bool $a12, bool $b12, bool $a13, bool $b13, bool $a14, bool $b14, bool $a15, bool $b15): void {
                        if ($x === null) {
                            return;
                        } elseif ($y !== null && ($a1 || $b1) && ($a2 || $b2) && ($a3 || $b3) && ($a4 || $b4) && ($a5 || $b5) && ($a6 || $b6) && ($a7 || $b7) && ($a8 || $b8) && ($a9 || $b9) && ($a10 || $b10) && ($a11 || $b11) && ($a12 || $b12) && ($a13 || $b13) && ($a14 || $b14) && ($a15 || $b15)) {
                            takesInt($x);
                            takesInt($y);
                        } else {
                            takesInt($x);
                        }
                    }',
            ],
            'assertComplex' => [
                'code' => '<?php
                    function returnsInt(?int $a, ?int $b): int {
                        assert($a !== null || $b !== null);
                        return isset($a) ? $a : $b;
                    }',
            ],
            'assertComplexWithNullCoalesce' => [
                'code' => '<?php
                    function returnsInt(?int $a, ?int $b): int {
                        assert($a !== null || $b !== null);
                        return $a ?? $b;
                    }',
            ],
            'nullCoalesceSimpleArrayOffset' => [
                'code' => '<?php
                    function a(array $arr) : void {
                        /** @psalm-suppress MixedArgument */
                        echo isset($arr["a"]["b"]) ? $arr["a"]["b"] : 0;
                    }

                    function b(array $arr) : void {
                        /** @psalm-suppress MixedArgument */
                        echo $arr["a"]["b"] ?? 0;
                    }',
            ],
            'coalescePreserveContext' => [
                'code' => '<?php
                    function foo(array $test) : void {
                        /** @psalm-suppress MixedArgument */
                        echo $test[0] ?? ( $test[0] = 1 );
                        /** @psalm-suppress MixedArgument */
                        echo $test[0];
                    }',
            ],
            'coalesceKeepsTheTypeOfTheArrayItReads' => [
                'code' => '<?php
                    /** @return list<mixed> */
                    function getList(): array {
                        return [];
                    }

                    $l = getList();
                    $x = $l[0]["w"] ?? false;
                    $w = $l[0]["w"];',
                'assertions' => [
                    '$l===' => 'list<mixed>',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'coalesceKeepsTheTypeOfTheParamItReads' => [
                'code' => '<?php
                    /** @param list<mixed> $l */
                    function f(array $l): void {
                        $x = $l[0]["w"] ?? false;
                        $w = $l[0]["w"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'coalesceChainKeepsTheTypeOfTheArrayItReads' => [
                'code' => '<?php
                    /** @param list<mixed> $l */
                    function f(array $l): void {
                        $x = $l[0]["w"] ?? $l[1]["x"] ?? null;
                        $w = $l[1]["x"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'coalesceReadsTheItemOfAListAtAVariableKeyAsSet' => [
                'code' => '<?php
                    /** @param list<mixed> $a */
                    function f(array $a, int $i): void {
                        $h = $a[$i]["host"] ?? $a[$i]["path"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'coalesceReadsTheFirstItemOfAListAsSet' => [
                'code' => '<?php
                    /** @param list<mixed> $a */
                    function g(array $a): void {
                        $h = $a[0]["host"] ?? $a[0]["path"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'coalesceReadsTheItemOfAListAtOneOfSeveralKeysAsSet' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $a
                     * @param 0|1 $i
                     */
                    function f(array $a, int $i): void {
                        $h = $a[$i]["host"] ?? $a[$i]["path"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'appendMaySetTheFirstItemOfAListThatIsNotSet' => [
                'code' => '<?php
                    /** @param list<array<string, string>> $a */
                    function f(array $a): string {
                        if (!isset($a[0]["host"])) {
                            if (!isset($a[0])) {
                                $a[] = ["host" => "x"];
                            }
                            return $a[0]["host"];
                        }
                        return "";
                    }',
            ],
            'appendMaySetAnItemOfAnArrayThatIsNotSet' => [
                'code' => '<?php
                    /** @param array<int, mixed> $a */
                    function f(array $a, int $i): int {
                        if (!isset($a[$i]["host"])) {
                            if (isset($a[$i])) {
                                return 2;
                            }
                            $a[] = 1;
                            if (isset($a[$i])) {
                                return 4;
                            }
                        }
                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'appendMaySetTheFirstItemOfAListOfNullableArraysThatIsNotSet' => [
                'code' => '<?php
                    /** @param list<?array<string, string>> $a */
                    function f(array $a): string {
                        if (!isset($a[0]["host"])) {
                            if (!isset($a[0])) {
                                $a[] = ["host" => "x"];
                                return $a[0] === null ? "null" : "array";
                            }
                        }
                        return "";
                    }',
            ],
            'appendMaySetTheFirstItemOfAListOfNullablesThatIsNotSet' => [
                'code' => '<?php
                    /** @param list<?string> $a */
                    function f(array $a): int {
                        if (!isset($a[0])) {
                            $a[] = "x";
                            if (isset($a[0])) {
                                return 1;
                            }
                        }
                        return 0;
                    }',
            ],
            'appendKeepsAnItemThatWasAssignedNull' => [
                'code' => '<?php
                    /**
                     * @param array<int, ?string> $a
                     * @return null
                     */
                    function f(array $a, int $i, bool $flag): ?string {
                        $a[$i] = null;
                        if ($flag) {
                            $a[] = "x";
                            return $a[$i];
                        }
                        return null;
                    }',
                'assertions' => [],
            ],
            'assertionOnANestedOffsetOfAListLeavesItsItemSet' => [
                'code' => '<?php
                    /** @param list<mixed> $a */
                    function f(array $a, int $i): void {
                        if (is_string($a[$i]["x"])) {
                            $y = $a[$i]["y"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'firstItemOfAListWhereATypeAssertionFailedIsNotPossiblyUndefined' => [
                'code' => '<?php
                    /** @param list<mixed> $args */
                    function notInt(array $args): string {
                        if (!is_int($args[0])) {
                            return gettype($args[0]);
                        }

                        return "int";
                    }

                    /** @param list<mixed> $args */
                    function notString(array $args): string {
                        if (!is_string($args[0])) {
                            return gettype($args[0]);
                        }

                        return "string";
                    }

                    /** @param list<mixed> $args */
                    function notNull(array $args): string {
                        if (!is_null($args[0])) {
                            return gettype($args[0]);
                        }

                        return "null";
                    }

                    /** @param list<mixed> $args */
                    function notEqual(array $args): string {
                        if ($args[0] != 1) {
                            return gettype($args[0]);
                        }

                        return "one";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueReadFromAListItemThatIsNotSetWhereItsNestedOffsetIsNotSetIsSet' => [
                'code' => '<?php
                    /** @param list<mixed> $a */
                    function f(array $a, int $i): void {
                        if (!isset($a[$i]["host"])) {
                            $c = $a[$i];
                            if (!isset($c)) {
                                echo (string) $c;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'referenceToAListItemThatIsNotSetWhereItsNestedOffsetIsNotSetIsSet' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<mixed> $a */
                    function f(array $a, int $i): string {
                        if (!isset($a[$i]['host'])) {
                            $c = &$a[$i];
                            if (!isset($c)) {
                                $r = $c;
                                return $r === null ? 'n' : 'v';
                            }
                        }
                        return '';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'itemMayBeMissingAfterAnIfOnItsNestedOffset' => [
                'code' => '<?php
                    /** @param array<string, array{port: int}> $servers */
                    function f(array $servers): int {
                        if (isset($servers["main"]["port"])) {
                            echo "configured";
                        }

                        $main = $servers["main"] ?? null;

                        return $main === null ? 80 : $main["port"];
                    }',
            ],
            'itemMayBeMissingWhereItsNestedOffsetIsNotSet' => [
                'code' => '<?php
                    /** @param array<string, array{port: int}> $a */
                    function inIf(array $a): void {
                        if (!isset($a["k"]["port"])) {
                            $k = $a["k"] ?? null;
                            /** @psalm-check-type-exact $k = array{port: int}|null */;
                        }
                    }

                    /** @param array<string, array{port: int}> $a */
                    function inElse(array $a): void {
                        if (isset($a["k"]["port"])) {
                            echo "set";
                        } else {
                            $k = $a["k"] ?? null;
                            /** @psalm-check-type-exact $k = array{port: int}|null */;
                        }
                    }

                    /** @param array<string, array{port: int}> $a */
                    function checkedWithEmpty(array $a): void {
                        if (!isset($a["k"]["port"])) {
                            if (!empty($a["k"])) {
                                echo "other";
                            }
                        }
                    }

                    /** @param array<string, array{port: int}> $a */
                    function checkedWithIsArray(array $a): void {
                        if (!isset($a["k"]["port"])) {
                            if (is_array($a["k"] ?? null)) {
                                echo "other";
                            }
                        }
                    }',
            ],
            'itemThatMayBeMissingCanBeCheckedAfterAnIfOnItsNestedOffset' => [
                'code' => '<?php
                    /** @param array<string, array{port: int}> $a */
                    function f(array $a): void {
                        if (isset($a["k"]["port"])) {
                            echo "set";
                        }

                        if (empty($a["k"])) {
                            echo "empty";
                        }

                        if (is_array($a["k"] ?? null)) {
                            echo "array";
                        }

                        if (($a["k"] ?? null) !== null) {
                            echo "not null";
                        }

                        if (!isset($a["k"])) {
                            echo "not set";
                        }

                        $k = $a["k"] ?? null;
                        /** @psalm-check-type-exact $k = array{port: int}|null */;
                    }',
            ],
            'comparisonOfACoalesceWithALiteralDefaultNarrowsTheLeftOperand' => [
                'code' => '<?php
                    /** @param array{pass?: string} $parts */
                    function notDefault(array $parts): ?string
                    {
                        return "" !== ($parts["pass"] ?? "") ? rawurldecode($parts["pass"]) : null;
                    }

                    /** @param array{scheme?: string} $parts */
                    function otherValue(array $parts): string
                    {
                        if (($parts["scheme"] ?? "") === "https") {
                            return $parts["scheme"];
                        }

                        return "http";
                    }

                    function nullable(?string $name): string
                    {
                        return ($name ?? "") !== "" ? $name : "anonymous";
                    }

                    /** @param array{pass?: string} $parts */
                    function elseOfTheDefault(array $parts): string
                    {
                        if (($parts["pass"] ?? "") === "") {
                            return "";
                        }

                        return $parts["pass"];
                    }

                    /** @param array{k?: string} $parts */
                    function elseOfAnotherValue(array $parts): string
                    {
                        if (($parts["k"] ?? "") !== "x") {
                            return "";
                        }

                        return $parts["k"];
                    }

                    /** @param array{n?: int} $parts */
                    function ofAnInt(array $parts): int
                    {
                        return ($parts["n"] ?? 0) === 5 ? $parts["n"] : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'comparisonOfACoalesceWithItsDefaultNarrowsBothBranches' => [
                'code' => '<?php
                    function notDefault(?string $s): void
                    {
                        if (($s ?? "") !== "") {
                            /** @psalm-check-type-exact $s = non-empty-string */
                        } else {
                            /** @psalm-check-type-exact $s = ""|null */
                        }
                    }

                    function isDefault(?int $i): void
                    {
                        if (($i ?? -1) === -1) {
                            /** @psalm-check-type-exact $i = -1|null */
                        } else {
                            /** @psalm-check-type-exact $i = int */
                        }
                    }

                    function afterAReturn(?string $s): void
                    {
                        if (($s ?? "") !== "") {
                            return;
                        }

                        /** @psalm-check-type-exact $s = ""|null */
                        if ($s === "") {
                        }
                    }',
            ],
            'comparisonOfACoalesceWithItsDefaultWrittenAsAClassStringNarrowsBothBranches' => [
                'code' => '<?php
                    function classStringValue(?string $s): void
                    {
                        if (($s ?? "stdClass") === stdClass::class) {
                            /** @psalm-check-type-exact $s = stdClass::class|null */
                        } else {
                            /** @psalm-check-type-exact $s = string */
                        }
                    }

                    function classStringDefault(?string $s): void
                    {
                        if (($s ?? stdClass::class) !== "stdClass") {
                            /** @psalm-check-type-exact $s = string */
                        } else {
                            /** @psalm-check-type-exact $s = "stdClass"|null */
                        }
                    }

                    /** @param "a"|"b"|null $s */
                    function defaultTheVariableCannotBe(?string $s): void
                    {
                        if (($s ?? "stdClass") === stdClass::class) {
                            /** @psalm-check-type-exact $s = null */
                        } else {
                            /** @psalm-check-type-exact $s = "a"|"b" */
                        }
                    }

                    function defaultThatAssignsTheVariable(?string $s): void
                    {
                        if (($s ?? ($s = "stdClass")) === stdClass::class) {
                            /** @psalm-check-type-exact $s = stdClass::class */
                        } else {
                            /** @psalm-check-type-exact $s = string */
                        }
                    }',
            ],
            'comparisonOfACoalesceWithTheAliasOfAClass' => [
                'code' => '<?php
                    class A {}
                    class_alias("A", "AliasOfA");

                    final class K
                    {
                        const ALIAS = AliasOfA::class;
                        const NAME = A::class;

                        public static function ofSelf(?string $s): void
                        {
                            if (($s ?? "K") === self::class) {
                                /** @psalm-check-type-exact $s = K::class|null */
                            } else {
                                /** @psalm-check-type-exact $s = string */
                            }
                        }
                    }

                    function f(?string $s): string
                    {
                        if (($s ?? "A") === AliasOfA::class) {
                            return $s;
                        }

                        return "";
                    }

                    function aliasOfTheDefault(?string $s): void
                    {
                        if (($s ?? "A") === AliasOfA::class) {
                            /** @psalm-check-type-exact $s = A::class */
                        } else {
                            /** @psalm-check-type-exact $s = string|null */
                        }
                    }

                    function defaultThatIsTheAlias(?string $s): void
                    {
                        if (($s ?? "AliasOfA") === AliasOfA::class) {
                            /** @psalm-check-type-exact $s = A::class|null */
                        } else {
                            /** @psalm-check-type-exact $s = string */
                        }

                        if (($s ?? AliasOfA::class) === "AliasOfA") {
                            /** @psalm-check-type-exact $s = "AliasOfA"|null */
                        } else {
                            /** @psalm-check-type-exact $s = string */
                        }
                    }

                    function classOfTheDefault(?string $s): void
                    {
                        if (($s ?? "AliasOfA") === A::class) {
                            /** @psalm-check-type-exact $s = A::class */
                        } else {
                            /** @psalm-check-type-exact $s = string|null */
                        }
                    }

                    function aliasInAVariableOrAConstant(?string $s): void
                    {
                        $alias = AliasOfA::class;

                        if (($s ?? "A") !== $alias) {
                            /** @psalm-check-type-exact $s = string|null */
                        }

                        if (($s ?? "A") !== K::ALIAS) {
                            /** @psalm-check-type-exact $s = string|null */
                        }

                        if (($s ?? AliasOfA::class) !== $alias) {
                            /** @psalm-check-type-exact $s = string|null */
                        }
                    }

                    function classInAConstant(?string $s): void
                    {
                        if (($s ?? A::class) !== K::NAME) {
                            /** @psalm-check-type-exact $s = string */
                        }
                    }',
            ],
            'comparisonOfACoalesceWithAClassStringOtherThanItsDefaultSetsTheLeftOperand' => [
                'code' => '<?php
                    function otherValue(?string $s): string
                    {
                        return ($s ?? "foo") === stdClass::class ? $s : "";
                    }

                    function otherLetterCase(?string $s): string
                    {
                        return ($s ?? "stdclass") === stdClass::class ? $s : "";
                    }

                    function otherClass(?string $s): string
                    {
                        return ($s ?? ArrayObject::class) === stdClass::class ? $s : "";
                    }

                    /** @param int|string|null $s */
                    function stringOfTheIntDefault($s): string
                    {
                        return ($s ?? 1) === "1" ? $s : "";
                    }',
            ],
            'comparisonOfACoalesceWithALongStringThatStartsAsItsDefaultSetsTheLeftOperand' => [
                'code' => '<?php
                    function f(?string $s): string
                    {
                        return ($s ?? "' . str_repeat('a', 80) . '1") === "' . str_repeat('a', 80) . '2" ? $s : "";
                    }',
            ],
            'comparisonOfACoalesceWithADefaultTheLeftOperandCannotBeChecksThatItIsSet' => [
                'code' => '<?php
                    function ofFalse(?string $s): void
                    {
                        if (($s ?? false) !== false) {
                            /** @psalm-check-type-exact $s = string */
                        } else {
                            /** @psalm-check-type-exact $s = null */
                        }
                    }

                    function ofAString(?int $i): void
                    {
                        if (($i ?? "") === "") {
                            /** @psalm-check-type-exact $i = null */
                        } else {
                            /** @psalm-check-type-exact $i = int */
                        }
                    }

                    /** @param array{k?: string} $a */
                    function ofAnOffset(array $a): string
                    {
                        return ($a["k"] ?? 0) !== 0 ? $a["k"] : "";
                    }',
            ],
            'comparisonOfACoalesceWhoseDefaultAssignsTheLeftOperandNarrowsTheAssignedValue' => [
                'code' => '<?php
                    function isDefault(?string $s): int
                    {
                        if (($s ?? ($s = false)) === false) {
                            /** @psalm-check-type-exact $s = false */
                            return 0;
                        }

                        /** @psalm-check-type-exact $s = string */
                        return strlen($s);
                    }

                    function isNotDefault(?string $s): int
                    {
                        if (($s ?? ($s = "")) !== "") {
                            /** @psalm-check-type-exact $s = non-empty-string */
                            return strlen($s);
                        }

                        return 0;
                    }',
            ],
            'comparisonOfACoalesceWhoseDefaultAssignsAnotherVariableNarrowsTheLeftOperand' => [
                'code' => '<?php
                    function f(?string $s): string
                    {
                        if (($s ?? ($missing = "")) === "") {
                            return "";
                        }

                        return $s;
                    }

                    /** @param array{k?: string} $a */
                    function ofAnOffset(array $a): string
                    {
                        if (($a["k"] ?? ($missing = false)) === false) {
                            return "";
                        }

                        return $a["k"];
                    }',
            ],
            'comparisonOfACoalesceWithAClassConstantDefaultSetsTheOffset' => [
                'code' => '<?php
                    final class C
                    {
                        private const NONE = 0;

                        /** @param list{0: string, 1?: int} $m */
                        public function f(array $m): int
                        {
                            return ($m[1] ?? self::NONE) !== self::NONE ? $m[1] : 1;
                        }
                    }',
            ],
            'listItemThatMayBeMissingIsSetWhereItsCoalesceIsNotTheDefault' => [
                'code' => '<?php
                    /** @param list{0: string, 1: string, 2?: string} $m */
                    function f(array $m): ?int
                    {
                        return ($m[2] ?? "") !== "" ? (int) $m[2] : null;
                    }',
            ],
            'comparisonOfACoalesceWithALiteralDefaultNarrowsTheLeftOperandWhenTheOperandsAreReversed' => [
                'code' => '<?php
                    /** @param array{s?: string} $p */
                    function reversed(array $p): string
                    {
                        if ("https" === ($p["s"] ?? "")) {
                            return $p["s"];
                        }

                        return "http";
                    }

                    /** @param array{k?: string} $p */
                    function typeWhereTheComparisonFails(array $p): void
                    {
                        if (($p["k"] ?? "") !== "x") {
                            return;
                        }

                        $k = $p["k"];

                        /** @psalm-check-type-exact $k = "x" */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'itemThatMayBeMissingIsSetOnceRead' => [
                'code' => '<?php
                    /** @param array<string, array{port: int}> $a */
                    function itsNestedOffset(array $a): void {
                        if (isset($a["k"]["port"])) {
                            echo "set";
                        }

                        echo $a["k"]["port"];
                        $k = $a["k"] ?? null;
                        /** @psalm-check-type-exact $k = array{port: int} */;
                    }

                    /** @param array<string, array{port: int}> $a */
                    function itself(array $a): void {
                        if (isset($a["k"]["port"])) {
                            echo "set";
                        }

                        echo count($a["k"]);
                        $k = $a["k"] ?? null;
                        /** @psalm-check-type-exact $k = array{port: int} */;
                    }',
            ],
            'coalesceOnAnOffsetKeepsTheTypeOfTheArrayItReads' => [
                'code' => '<?php
                    /** @param list<mixed> $l */
                    function f(array $l): void {
                        $y = $l[0] ?? [];
                        $w = $l[0]["w"];
                    }

                    /** @param list<mixed> $l */
                    function g(array $l): void {
                        $y = isset($l[0]) ? 1 : 2;
                        $w = $l[0]["w"];
                    }

                    /** @param list<mixed> $l */
                    function h(array $l): void {
                        $x = $l[0] ?? false;
                        $w = $l[0];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'ternaryCombinesANarrowingWithAnAssignmentOfAnotherType' => [
                'code' => '<?php
                    $a = rand(0, 1) ? null : 1;
                    $a === null ? 0 : ($a = "s");',
                'assertions' => [
                    '$a===' => "'s'|null",
                ],
            ],
            'issetTernaryKeepsTheTypeOfTheArrayItReads' => [
                'code' => '<?php
                    /** @return list<mixed> */
                    function getList(): array {
                        return [];
                    }

                    $l = getList();
                    $x = isset($l[0]["w"]) ? $l[0]["w"] : false;
                    $w = $l[0]["w"];',
                'assertions' => [
                    '$l===' => 'list<mixed>',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'issetAndTernaryKeepsTheTypeOfTheArrayItReads' => [
                'code' => '<?php
                    /** @return list<mixed> */
                    function getList(): array {
                        return [];
                    }

                    $l = getList();
                    $x = isset($l[0]["w"]) && $l[0]["w"] !== "" ? 1 : 2;
                    $w = $l[0]["w"];',
                'assertions' => [
                    '$l===' => 'list<mixed>',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'negatedIssetTernaryKeepsTheTypeOfTheArrayItReads' => [
                'code' => '<?php
                    /** @return list<mixed> */
                    function getList(): array {
                        return [];
                    }

                    $l = getList();
                    $x = !isset($l[0]["w"]) ? false : $l[0]["w"];
                    $w = $l[0]["w"];',
                'assertions' => [
                    '$l===' => 'list<mixed>',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'ternaryElseReadsAnOffsetOfAnArrayAssignedInOr' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getData(): array {
                        return rand(0, 1) ? [] : ["k" => 1];
                    }

                    $r = !($x = getData()) || !isset($x["k"]) ? null : $x["k"];',
                'assertions' => ['$r===' => 'int|null'],
            ],
            'ternaryElseReadsAnIntOffsetOfAnArrayAssignedInOr' => [
                'code' => '<?php
                    /** @return array<string, int|string> */
                    function getData(): array {
                        return ["k" => rand(0, 1) ? 1 : "value"];
                    }

                    $r = !($x = getData()) || !is_int($x["k"]) ? null : $x["k"];',
                'assertions' => ['$r===' => 'int|null'],
            ],
            'ternaryElseReadsAnOffsetAfterAnAssignedArrayIsComparedWithEmpty' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getData(): array {
                        return rand(0, 1) ? [] : ["k" => 1];
                    }

                    $r = ($x = getData()) === [] || !isset($x["k"]) ? null : $x["k"];',
                'assertions' => ['$r===' => 'int|null'],
            ],
            'ternaryElseReadsAnOffsetOfAnArrayAssignedInNegatedAnd' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getData(): array {
                        return rand(0, 1) ? [] : ["k" => 1];
                    }

                    $r = !(($x = getData()) && isset($x["k"])) ? null : $x["k"];',
                'assertions' => ['$r===' => 'int|null'],
            ],
            'ternaryElseReadsAnOffsetOfAnArrayAssignedOnTheRightOfOr' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getData(): array {
                        return rand(0, 1) ? [] : ["k" => 1];
                    }

                    $skip = (bool) rand(0, 1);
                    $r = $skip || !($x = getData()) || !isset($x["k"]) ? null : $x["k"];',
                'assertions' => ['$r===' => 'int|null'],
            ],
            'ternaryInCoalesceReadsAnOffsetOfAnArrayAssignedInOr' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getData(): array {
                        return rand(0, 1) ? [] : ["k" => 1];
                    }

                    $r = (!($x = getData()) || !isset($x["k"]) ? null : $x["k"]) ?? false;',
                'assertions' => ['$r===' => 'false|int'],
            ],
            'ternaryCombinesANarrowingWithAnAssignmentInTheOtherBranch' => [
                'code' => '<?php
                    $a = rand(0, 1) ? null : 1;
                    $a === null ? $a = 5 : $a;',
                'assertions' => [
                    '$a===' => '1|5',
                ],
            ],
            'ternaryKeepsAnAssignmentOfItsCondition' => [
                'code' => '<?php
                    $x = rand(0, 1) ? null : 1;
                    $y = 1;
                    $r = (isset($x) && ($y = "a")) ? 1 : 2;',
                'assertions' => [
                    '$y===' => "'a'|1",
                ],
            ],
            'ternaryCombinesTheAssignmentsOfBothBranches' => [
                'code' => '<?php
                    $a = 1;
                    $b = 1;
                    rand(0, 1) ? ($a = "x") : ($a = 2.0);
                    $r = rand(0, 1) ? ($b = "x") : 0;',
                'assertions' => [
                    '$a===' => "'x'|float(2)",
                    '$b===' => "'x'|1",
                ],
            ],
            'issetNarrowsObjectShapeAfterAnEarlyReturn' => [
                'code' => '<?php
                    /** @param object{bar?: string} $foo */
                    function check(object $foo): void {
                        if (!isset($foo->bar)) {
                            return;
                        }

                        requiresBar($foo);
                    }

                    /** @param object{bar: string} $foo */
                    function requiresBar(object $foo): void {
                        echo $foo->bar;
                    }',
            ],
            'declaredRequiredPropertyOfObjectShapeSurvivesAnUnrelatedUnset' => [
                'code' => '<?php
                    /** @param object{bar: string, baz?: string} $foo */
                    function check(object $foo): void {
                        if (isset($foo->baz)) {
                            unset($foo->baz);
                        }

                        requiresBar($foo);
                    }

                    /** @param object{bar: string} $foo */
                    function requiresBar(object $foo): void {
                        echo $foo->bar;
                    }',
            ],
            'issetNarrowsOptionalPropertyOfObjectShape' => [
                'code' => '<?php
                    /** @param object{bar?: string} $foo */
                    function takesRequired(object $foo): void {
                        if (isset($foo->bar)) {
                            requiresBar($foo);
                        }
                    }

                    /** @param object{bar: string} $foo */
                    function requiresBar(object $foo): void {
                        echo $foo->bar;
                    }',
            ],
            'narrowedPropertyOfObjectShapeIsForgottenAfterBranchesJoin' => [
                'code' => '<?php
                    /** @param object{a: ?int, b: ?int} $o */
                    function mergeBranches(object $o): void {
                        if ($o->a === null) {
                            return;
                        }

                        /** @psalm-check-type-exact $o = object{a: int, b: ?int} */
                        if ($o->b !== null) {
                            echo $o->b;
                        }

                        change($o);
                        /** @psalm-check-type-exact $o = object{a: ?int, b: ?int} */
                        if ($o->a === null) {
                            echo 1;
                        }
                    }

                    function change(object $o): void {
                        $o->a = null;
                    }',
            ],
            'propertyNarrowedInOneBranchIsForgottenAfterTheBranchesJoin' => [
                'code' => '<?php
                    /**
                     * @param object{a: ?int, b: ?int} $o
                     * @param object{a: 1|2, b: ?int} $p
                     */
                    function mergeBranches(object $o, object $p, bool $b): void {
                        if ($o->a === null) {
                            return;
                        }

                        if ($b) {
                            $o = $p;
                        }

                        /** @psalm-check-type-exact $o = object{a: int, b: ?int} */
                        if ($o->a === 5) {
                            return;
                        }

                        change($o);
                        /** @psalm-check-type-exact $o = object{a: ?int, b: ?int} */
                    }

                    function change(object $o): void {
                        $o->a = null;
                    }',
            ],
            'narrowedPropertyOfObjectShapeIsForgottenAfterAnotherShapeIsAsserted' => [
                'code' => '<?php
                    /** @param object{a: ?int, b: ?int} $o */
                    function assertThen(object $o): void {
                        if ($o->a === null) {
                            return;
                        }

                        hasC($o);
                        change($o);
                        /** @psalm-check-type-exact $o = object{a: ?int, b: ?int, c: int} */
                        if ($o->a === null) {
                            echo 1;
                        }
                    }

                    /** @psalm-assert object{c: int} $o */
                    function hasC(object $o): void {}

                    function change(object $o): void {
                        $o->a = null;
                    }',
            ],
            'narrowedPropertyIsForgottenDownToTheTypeBothShapesDeclare' => [
                'code' => '<?php
                    /** @param object{a: int|string|null} $o */
                    function assertThen(object $o): void {
                        if (!is_int($o->a)) {
                            return;
                        }

                        hasA($o);
                        change($o);
                        /** @psalm-check-type-exact $o = object{a: ?int, c: int} */
                    }

                    /** @psalm-assert object{a: ?int, c: int} $o */
                    function hasA(object $o): void {}

                    function change(object $o): void {
                        $o->a = null;
                    }',
            ],
            'propertyOfEqualShapesNarrowedInOneBranchIsForgotten' => [
                'code' => '<?php
                    /**
                     * @param object{a: ?int, b: ?int} $o
                     * @param object{a: int, b: ?int} $p
                     */
                    function mergeBranches(object $o, object $p, bool $b): void {
                        if ($o->a === null) {
                            return;
                        }

                        $q = $b ? $p : $o;
                        change($q);
                        /** @psalm-check-type-exact $q = object{a: ?int, b: ?int} */
                    }

                    function change(object $o): void {
                        $o->a = null;
                    }',
            ],
            'narrowedPropertyOfObjectShapeIsKeptWhenTheObjectItHoldsIsWritten' => [
                'code' => '<?php
                    final class Inner {
                        public ?int $n = null;
                    }

                    function writeInner(Inner $inner): void {
                        $inner->n = null;
                    }

                    /** @param object{x: ?Inner, y: ?int} $o */
                    function holder(object $o): void {
                        if ($o->x === null) {
                            return;
                        }

                        writeInner($o->x);
                        needsInner($o);
                    }

                    /** @param object{x: Inner} $o */
                    function needsInner(object $o): void {
                        echo $o->x->n ?? 0;
                    }',
            ],
            'narrowedShapeInAnObjectShapeIsKeptWhenAnotherPropertyIsWritten' => [
                'code' => '<?php
                    /** @param object{a: ?int, b: ?int} $o */
                    function writeA(object $o): void {
                        $o->a = null;
                    }

                    /** @param object{x: ?object{a: ?int, b: ?int}, y: ?int} $o */
                    function shapeInShape(object $o): void {
                        if ($o->x === null) {
                            return;
                        }

                        writeA($o->x);
                        needsX($o);
                    }

                    /** @param object{x: object{b: ?int}} $o */
                    function needsX(object $o): void {
                        echo $o->x->b ?? 0;
                    }',
            ],
            'shapeHeldByAnObjectShapeStaysNonNullWhenItsNarrowedPropertyIsWritten' => [
                'code' => '<?php
                    /** @param object{a: ?int, b: ?int} $o */
                    function writeA(object $o): void {
                        $o->a = null;
                    }

                    /** @param object{x: ?object{a: ?int, b: ?int}, y: ?int} $o */
                    function joinOnTheInnerShape(object $o): void {
                        if ($o->x === null || $o->x->a === null) {
                            return;
                        }

                        if ($o->x->b !== null) {
                            echo $o->x->b;
                        }

                        writeA($o->x);
                        /** @psalm-check-type-exact $o = object{x: object{a: ?int, b: ?int}, y: ?int} */
                    }

                    /** @param object{x: ?object{a: ?int, b: ?int}, y: ?int} $o */
                    function joinOnTheOuterShape(object $o): void {
                        if ($o->x === null || $o->x->a === null) {
                            return;
                        }

                        if ($o->y !== null) {
                            echo $o->y;
                        }

                        writeA($o->x);
                        needsX($o);
                    }

                    /** @param object{x: object{b: ?int}} $o */
                    function needsX(object $o): void {
                        echo $o->x->b ?? 0;
                    }',
            ],
            'narrowedPropertyOfObjectShapeIsKeptByAPureCall' => [
                'code' => '<?php
                    /** @param object{a: ?int, b: ?int} $o */
                    function mergeBranches(object $o): void {
                        if ($o->a === null) {
                            return;
                        }

                        if ($o->b !== null) {
                            echo $o->b;
                        }

                        /** @psalm-check-type-exact $o = object{a: int, b: ?int} */
                        echo look($o);
                    }

                    /** @psalm-pure */
                    function look(object $o): int {
                        return $o instanceof Countable ? 1 : 2;
                    }',
            ],
            'issetNarrowsNestedOptionalPropertiesOfObjectShape' => [
                'code' => '<?php
                    /** @param object{bar?: object{baz?: string}}|null $foo */
                    function testSparse($foo): void {
                        if (isset($foo->bar->baz)) {
                            testConcrete($foo);
                        }
                    }

                    /** @param object{bar: object{baz: string}} $foo */
                    function testConcrete(object $foo): void {
                        echo $foo->bar->baz;
                    }',
            ],
            'identicalOfAPropertyNarrowsTheObjectShape' => [
                'code' => '<?php
                    /** @param object{p: ?object{q: string}} $o */
                    function f(object $o): void {
                        if ($o->p->q === "x") {
                            /** @psalm-check-type-exact $o = object{p: object{q: "x"}} */
                        }
                        if ($o->p->q !== "") {
                            /** @psalm-check-type-exact $o = object{p: null|object{q: non-empty-string}} */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullPropertyFetch'],
            ],
            'issetRemovesNullFromTheBoundOfATemplateProperty' => [
                'code' => '<?php
                    interface Item {
                        public function name(): string;
                    }

                    /**
                     * @template T of Item|null
                     */
                    final class Holder {
                        /** @var T */
                        public $item;

                        /** @param T $item */
                        public function __construct($item) {
                            $this->item = $item;
                        }

                        public function viaCoalesce(): Item {
                            return $this->item ?? throw new Exception("none");
                        }

                        public function viaIsset(): string {
                            if (isset($this->item)) {
                                return $this->item->name();
                            }

                            return "";
                        }
                    }',
            ],
            'variableAssignedInTheCallOnTheLeftOfACoalesceIsSetOnTheRight' => [
                'code' => '<?php
                    function foo(int $limit): ?string {
                        return random_int(0, $limit) ? "" : null;
                    }

                    function bar(): string {
                        return foo($limit = 3) ?? throw new Exception((string) $limit);
                    }

                    function baz(): string {
                        $result = foo($limit = 3) ?? (string) $limit;
                        return $result . $limit;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInTheCallOnTheLeftOfACoalesceInALoopHasTheAssignedType' => [
                'code' => '<?php
                    function f(int $n): ?int {
                        return $n ?: null;
                    }

                    function whileCoalesce(): void {
                        $x = "a";
                        while (rand(0, 1)) {
                            $r = f($x = 5) ?? 0;
                            /** @psalm-check-type-exact $x = 5 */
                            echo $x, $r;
                        }
                    }

                    function forCoalesce(): void {
                        $x = "a";
                        for ($i = 0; $i < 3; $i++) {
                            $r = f($x = $i) ?? 0;
                            /** @psalm-check-type-exact $x = int<0, 2> */
                            echo $x, $r;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInTheCallOnTheLeftOfACoalesceLosesTheClausesOfItsOldValue' => [
                'code' => '<?php
                    function g(?int $n): ?int {
                        return $n === 0 ? null : $n;
                    }

                    function staleClause(?int $x, ?int $y): void {
                        if ($x !== null || $y !== null) {
                            $r = g($x = null) ?? 0;
                            if ($y === null) {
                                /** @psalm-check-type-exact $x = null */
                                echo $r;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentOnTheLeftOfACoalesce' => [
                'code' => '<?php
                    function coalesceAssignment(?string $x, ?string $y): string {
                        $r = ($x ??= $y) ?? "d";
                        /** @psalm-check-type-exact $x = null|string */;
                        return $r;
                    }

                    function assignment(?string $x, ?string $y): string {
                        return ($x = $y) ?? "d";
                    }

                    function assignmentOfAnArray(?array $a, ?string $y): string {
                        return ($a = ["k" => $y])["k"] ?? "d";
                    }

                    function coalesceAssignmentOrThrow(?string $x, ?string $y): string {
                        ($x ??= $y) ?? throw new Exception();
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memoizedArrayOnTheLeftOfACoalesceInALoop' => [
                'code' => '<?php
                    /** @return non-empty-array<string, list<string>> */
                    function aliases(): array {
                        return ["a" => ["b"]];
                    }

                    /** @param list<string> $names */
                    function f(array $names): int {
                        $count = 0;
                        foreach ($names as $name) {
                            $count += count(($aliases ??= aliases())[$name] ?? []);
                        }
                        return $count;
                    }',
            ],
            'objectAssignedInTheCallOnTheLeftOfACoalesceLosesTheTypesOfItsOldProperties' => [
                'code' => '<?php
                    final class O {
                        public ?int $p = null;
                    }

                    function g(O $o): ?int {
                        return $o->p;
                    }

                    function objDesc(O $o, O $o2): void {
                        $o->p = 5;
                        $r = g($o = $o2) ?? 0;
                        $p = $o->p;
                        /** @psalm-check-type-exact $p = ?int */
                        echo $p, $r;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOnPropertyOfUnionWhereALaterMemberHasAMagicGetterStillSeesTheMissingOne' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                    }

                    final class B {}

                    final class C {
                        public function __get(string $name): string {
                            return "";
                        }
                    }

                    function f(A|C|B $x): string {
                        return isset($x->a) ? $x->a : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'issetOnPropertyOfOnlyOneMemberOfUnion' => [
                'code' => '<?php
                    class A {
                        public function __construct(public readonly string $a) {}
                    }

                    class B {
                        public function __construct(public readonly string $b) {}
                    }

                    function f(A|B $obj): string {
                        return $obj->a ?? "";
                    }

                    function g(B|A $obj): string {
                        return $obj->a ?? "";
                    }

                    function h(A|B $obj): void {
                        if (isset($obj->a)) {
                            echo $obj->a;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'issetOnPropertyOfNoMemberOfUnionIsStillUnknown' => [
                'code' => '<?php
                    class A {}

                    class B {}

                    function f(A|B $obj): void {
                        if (isset($obj->nope)) {
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'issetOnUndeclaredPropertyOfAnArrayItemIsUnknown' => [
                'code' => '<?php
                    class Theme {}

                    final class ChildTheme extends Theme {
                        public string $base = "classy";
                    }

                    /** @param array<string, Theme> $themes */
                    function baseOf(array $themes, string $name): string {
                        if (isset($themes[$name]->base)) {
                            return (string) $themes[$name]->base;
                        }

                        return "none";
                    }

                    echo baseOf(["a" => new ChildTheme()], "a");',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'issetOnUndeclaredPropertyOfANullableObjectIsUnknown' => [
                'code' => '<?php
                    class Theme {}

                    final class ChildTheme extends Theme {
                        public string $base = "classy";
                    }

                    function f(?Theme $theme): void {
                        if (isset($theme->base)) {
                            $base = $theme->base;
                            /** @psalm-check-type-exact $base = mixed */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'coalesceAndEmptyOnUndeclaredPropertyOfANullableObject' => [
                'code' => '<?php
                    class Theme {}

                    final class ChildTheme extends Theme {
                        public string $base = "classy";
                    }

                    function f(?Theme $theme): void {
                        $base = $theme->base ?? "none";
                        /** @psalm-check-type-exact $base = "none"|mixed */
                    }

                    function g(?Theme $theme): void {
                        if (!empty($theme->base)) {
                            $base = $theme->base;
                            /** @psalm-check-type-exact $base = non-empty-mixed */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'coalesceOnUndeclaredPropertyAfterANullsafeFetch' => [
                'code' => '<?php
                    class Theme {}

                    final class ChildTheme extends Theme {
                        public string $base = "classy";
                    }

                    final class Page {
                        public function __construct(public readonly Theme $theme) {}
                    }

                    function f(?Page $page): void {
                        $base = $page?->theme->base ?? "none";
                        /** @psalm-check-type-exact $base = "none"|mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'RedundantNullsafeOperator'],
                'php_version' => '8.1',
            ],
            'issetOnUndeclaredPropertyOfANullableInterfaceIsUnknown' => [
                'code' => '<?php
                    class Theme {}

                    final class ChildTheme extends Theme {
                        public string $base = "classy";
                    }

                    interface HasTheme {}

                    function f(?HasTheme $object): void {
                        if (isset($object->base)) {
                            $base = $object->base;
                            /** @psalm-check-type-exact $base = mixed */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'whileIssetOnUndeclaredPropertyOfAnArrayItem' => [
                'code' => '<?php
                    class Theme {}

                    final class ChildTheme extends Theme {
                        public string $base = "classy";
                    }

                    /** @param array<string, Theme> $themes */
                    function rootOf(array $themes, string $name): string {
                        while (isset($themes[$name]->base)) {
                            $name = (string) $themes[$name]->base;
                        }

                        return $name;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'declaredPropertyOfANullableObjectIsNullWhereTheObjectIs' => [
                'code' => '<?php
                    class A {
                        public int $n = 0;
                    }

                    class B {}

                    /** @param array<string, A> $items */
                    function f(?A $a, A|B|null $union, array $items): void {
                        $of_nullable = $a->n ?? "none";
                        /** @psalm-check-type-exact $of_nullable = "none"|int */
                        $of_union = $union->n ?? "none";
                        /** @psalm-check-type-exact $of_union = "none"|int */
                        $of_item = $items["a"]->n ?? "none";
                        /** @psalm-check-type-exact $of_item = "none"|int */
                    }

                    /** @param "n" $name */
                    function g(?A $a, string $name): void {
                        $value = $a->{$name};
                        /** @psalm-check-type-exact $value = int|null */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullsafeCallCoalescedWithAFalsyValueNarrowsTheReceiver' => [
                'code' => '<?php
                    class Checker {
                        public function isValid(): bool {
                            return (bool) rand(0, 1);
                        }

                        public function count(): int {
                            return rand(0, 3);
                        }
                    }

                    class Holder {
                        public function __construct(private ?Checker $checker = null) {}

                        public function fromProperty(): Checker {
                            if ($this->checker?->isValid() ?? false) {
                                return $this->checker;
                            }

                            throw new RuntimeException();
                        }

                        public function fromParameter(?Checker $checker): Checker {
                            if ($checker?->isValid() ?? null) {
                                return $checker;
                            }

                            throw new RuntimeException();
                        }

                        public function fromZero(?Checker $checker): Checker {
                            if ($checker?->count() ?? 0) {
                                return $checker;
                            }

                            throw new RuntimeException();
                        }

                        public function negated(?Checker $checker): Checker {
                            if (!($checker?->isValid() ?? false)) {
                                throw new RuntimeException();
                            }

                            return $checker;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonOfAnItemWithAUnionKeyKeepsTheTypesOfItemsOfOtherTypes' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a: int, b: string} $p
                     * @param 'a'|'b' $key
                     */
                    function comparison(array $p, string $key): int {
                        if ($p[$key] === $p[$key]) {
                            /** @psalm-check-type-exact $p = array{a: int, b: string} */
                            return 1;
                        }

                        return 0;
                    }

                    /**
                     * @param array{a: int, b: string} $p
                     * @param 'a'|'b' $key
                     */
                    function issetOf(array $p, string $key): void {
                        if (isset($p[$key])) {
                            /** @psalm-check-type-exact $p = array{a: int, b: string} */
                        }
                    }

                    /**
                     * @param array{a: int, b: string} $p
                     * @param 'a'|'b' $key
                     */
                    function isInt(array $p, string $key): void {
                        if (is_int($p[$key])) {
                            /** @psalm-check-type-exact $p = array{a: int, b: string} */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'RedundantConditionGivenDocblockType', 'TypeDoesNotContainType'],
                'php_version' => '8.1',
            ],
            'assertionOnAListItemWithAUnionKeyOnlyRequiresTheItemsUpToTheSmallestKey' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<array{string}|string> $l */
                    function bigFirst(array $l, bool $b): void {
                        $i = $b ? 5 : 2;
                        if (is_array($l[$i])) {
                            /** @psalm-check-type-exact $l = list{0: list{string}|string, 1: list{string}|string, 2: list{string}|string, 3?: list{string}|string, 4?: list{string}|string, 5?: list{string}, ...<list{string}|string>} */
                        }
                    }

                    /** @param list<array{string}|string> $l */
                    function smallFirst(array $l, bool $b): void {
                        $i = $b ? 2 : 5;
                        if (is_array($l[$i])) {
                            /** @psalm-check-type-exact $l = list{0: list{string}|string, 1: list{string}|string, 2: list{string}|string, 3?: list{string}|string, 4?: list{string}|string, 5?: list{string}, ...<list{string}|string>} */
                        }
                    }

                    /** @param list<string> $l */
                    function issetBigFirst(array $l, bool $b): void {
                        $i = $b ? 5 : 2;
                        if (isset($l[$i])) {
                            /** @psalm-check-type-exact $l = list{0: string, 1: string, 2: string, 3?: string, 4?: string, 5?: string, ...<string>} */
                        }
                    }

                    /** @param list<string> $l */
                    function notIsset(array $l, bool $b): void {
                        $i = $b ? 5 : 2;
                        if (!isset($l[$i])) {
                            /** @psalm-check-type-exact $l = list<string> */
                        }
                    }
                    PHP,
            ],
            'issetOnAListItemWithAUnionKeyIgnoresTheNegativeKeysForTheItemsItRequires' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $l */
                    function negativeLast(array $l, bool $b): void {
                        $i = $b ? 5 : -1;
                        if (isset($l[$i])) {
                            /** @psalm-check-type-exact $l = list{string, string, string, string, string, string, ...<string>} */
                        }
                    }

                    /** @param list<string> $l */
                    function negativeFirst(array $l, bool $b): void {
                        $i = $b ? -1 : 5;
                        if (isset($l[$i])) {
                            /** @psalm-check-type-exact $l = list{string, string, string, string, string, string, ...<string>} */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['InvalidArrayOffset'],
            ],
            'checkOfEachItemOfAnArrayInALoopNarrowsAllTheItems' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $payload): void {
                        foreach (['iv', 'mac'] as $item) {
                            if (!isset($payload[$item]) || !is_string($payload[$item])) {
                                return;
                            }
                        }
                        /** @psalm-check-type-exact $payload = array{iv?: string, mac?: string, ...<array-key, mixed>} */
                    }
                    PHP,
            ],
            'comparisonOfAnItemWithAUnionKeyKeepsTheOtherItemsDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{asd: int, qwe: int} $p
                     * @param 'asd'|'qwe' $key
                     */
                    function comparison(array $p, string $key): int {
                        if ($p[$key] < 0) {
                            /** @psalm-check-type-exact $p = array{asd: int, qwe: int} */
                            return 1;
                        }

                        /** @psalm-check-type-exact $p = array{asd: int, qwe: int} */
                        return 0;
                    }

                    /**
                     * @param array{asd: int, qwe: int} $p
                     * @param list<'asd'|'qwe'> $keys
                     */
                    function loop(array $p, array $keys): int {
                        $negatives = 0;
                        foreach ($keys as $key) {
                            if ($p[$key] < 0) {
                                ++$negatives;
                            }
                        }

                        return $negatives;
                    }

                    /**
                     * @param array{asd?: int, qwe?: int} $p
                     * @param 'asd'|'qwe' $key
                     */
                    function optional(array $p, string $key): void {
                        if (isset($p[$key])) {
                            /** @psalm-check-type-exact $p = array{asd?: int, qwe?: int} */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'issetModeStillHoldsAroundTheNameOfAVariableVariable' => [
                'code' => '<?php
                    function isDefined(string $n): bool {
                        return isset(${$n});
                    }

                    function offsets(string $n): mixed {
                        return ${$n}["k"]["l"] ?? 1;
                    }

                    function guardedName(): mixed {
                        if (rand(0, 1)) {
                            $n = "x";
                        }

                        return ${$n ?? "y"} ?? 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfDynamicOffsetSetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (isset($data[$k])) {
                            echo $data[$k];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'issetOfLiteralOffsetSetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (isset($data["a"])) {
                            echo $data["a"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'issetOfOffsetsOfSetMixedVariableNarrowsItAfterTheReturn' => [
                'code' => '<?php
                    function f(array $trace): ?string {
                        $i = count($trace);
                        $line = $trace[$i];

                        if (!isset($line["object"]) && !isset($line["class"])) {
                            return null;
                        }

                        if (!isset($line["class"], $trace[$i - 2]["function"])
                            || !str_starts_with((string) $line["class"], "X")
                        ) {
                            return "a";
                        }

                        $test = $line["args"][0] ?? null;
                        return is_string($test) ? $test : null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mixedValueCheckedWithIssetInAnElseifCanBeFetchedFrom' => [
                'code' => '<?php
                    function f(mixed $config): void {
                        if (isset($config["driver"]) && $config["driver"] === "file") {
                        } elseif (isset($config["driver"]) && $config["driver"] === "dynamodb") {
                            /** @psalm-check-type-exact $config = ArrayAccess|array{driver: "dynamodb", ...<array-key, mixed>} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'checkOfAnOffsetOfAValueThatMayBeMixedKeepsItsOtherOffsets' => [
                'code' => '<?php
                    /** @return int|false */
                    function read(string $data) {
                        return strlen($data) ?: false;
                    }

                    /** @return array|false */
                    function pageHeader() {
                        return rand(0, 1) ? ["number" => 1] : false;
                    }

                    function f(array $info, string $data): void {
                        $header = pageHeader();
                        $info["pages"][$header["number"]] = $header;
                        $info["pages"]["theora"]["numerator"] = read($data);
                        $info["pages"]["theora"]["denominator"] = read($data);

                        if ($info["pages"]["theora"]["denominator"] > 0) {
                            $numerator = $info["pages"]["theora"]["numerator"];
                            $denominator = $info["pages"]["theora"]["denominator"];
                            /** @psalm-check-type-exact $numerator = int|false */;
                            /** @psalm-check-type-exact $denominator = int<1, max> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment', 'MixedArrayOffset', 'MixedAssignment', 'PossiblyInvalidArrayAccess'],
            ],
            'instanceofOfAnOffsetOfAMixedValueCheckedWithIssetNarrowsIt' => [
                'code' => '<?php
                    interface D {}

                    function intKey(array $config, int $mode): void {
                        if (isset($config["x"][$mode])) {
                            if ($config["x"][$mode] instanceof D) {
                                $d = $config["x"][$mode];
                                /** @psalm-check-type-exact $d = D */;
                            }
                        }
                    }

                    function stringKey(array $config, string $key): void {
                        if (isset($config["x"][$key])) {
                            if ($config["x"][$key] instanceof D) {
                                $d = $config["x"][$key];
                                /** @psalm-check-type-exact $d = D */;
                            }
                        }
                    }

                    function inAnElseif(array $config, int $mode, bool $c): void {
                        if (isset($config["x"][$mode])) {
                            if ($c) {
                            } elseif ($config["x"][$mode] instanceof D) {
                                $d = $config["x"][$mode];
                                /** @psalm-check-type-exact $d = D */;
                            }
                        }
                    }

                    function inATernary(array $config, int $mode): ?D {
                        if (isset($config["x"][$mode])) {
                            return $config["x"][$mode] instanceof D ? $config["x"][$mode] : null;
                        }
                        return null;
                    }',
            ],
            'parentOfAnIntOffsetCheckedWithIssetMayBeAString' => [
                'code' => '<?php
                    function f(array $a): string {
                        if (isset($a["x"][3]) && is_string($a["x"])) {
                            return $a["x"];
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'stringOffsetUnderAnIntOffsetCheckedWithIssetIsReadWithoutIssue' => [
                'code' => '<?php
                    function f(array $r): string {
                        if (isset($r["messages"][0]["messageId"])) {
                            return (string) $r["messages"][0]["messageId"];
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'propertyUnderAnIntOffsetCheckedWithIssetIsReadWithoutIssue' => [
                'code' => '<?php
                    function f(array $u): string {
                        if (isset($u["x"][0]->current)) {
                            return (string) $u["x"][0]->current;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedPropertyFetch'],
                'php_version' => '8.0',
            ],
            'appendUnderAnIntOffsetCheckedWithIssetIsWrittenWithoutIssue' => [
                'code' => '<?php
                    function f(array $a, int $p): array {
                        if (isset($a["x"][$p])) {
                            $a["x"][$p][] = 1;
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
                'php_version' => '8.0',
            ],
            'offsetUnderAnIntOffsetCheckedWithIssetIsWrittenWithoutIssue' => [
                'code' => '<?php
                    function f(array $a): array {
                        if (isset($a["x"][0])) {
                            $a["x"][0]["y"] = 1;
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
                'php_version' => '8.0',
            ],
            'offsetUnderAnIntOffsetCheckedWithIssetIsReadWithoutIssue' => [
                'code' => '<?php
                    function f(array $a, int $p): string {
                        if (isset($a["x"][$p])) {
                            return (string) $a["x"][$p]["y"];
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'parentOfAnOffsetThatMayBeIntCheckedWithIssetStaysMixed' => [
                'code' => '<?php
                    function f(array $a, string $k, int $i): void {
                        if (isset($a["x"][$k], $a["y"][$i], $a["z"][3])) {
                            $x = $a["x"];
                            $y = $a["y"];
                            $z = $a["z"];
                            /** @psalm-check-type-exact $x = mixed */;
                            /** @psalm-check-type-exact $y = mixed */;
                            /** @psalm-check-type-exact $z = mixed */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'appendAfterAnIntOffsetIsSetOnEveryBranchIsWrittenWithoutIssue' => [
                'code' => '<?php
                    final class Hooks {
                        private array $hooks = [];

                        public function register(string $hook, callable $callback, int $priority = 0): void {
                            if (!isset($this->hooks[$hook])) {
                                $this->hooks[$hook] = [$priority => []];
                            } elseif (!isset($this->hooks[$hook][$priority])) {
                                $this->hooks[$hook][$priority] = [];
                            }

                            $this->hooks[$hook][$priority][] = $callback;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
                'php_version' => '8.0',
            ],
            'appendAfterAnEarlyReturnOnAnIntOffsetNotSetIsWrittenWithoutIssue' => [
                'code' => '<?php
                    function f(array $a, int $p): array {
                        if (!isset($a["x"][$p])) {
                            return $a;
                        }

                        $a["x"][$p][] = 1;

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
                'php_version' => '8.0',
            ],
            'appendAtAnotherIntOffsetThanTheOneCheckedWithIssetIsWrittenWithoutIssue' => [
                'code' => '<?php
                    function f(array $a, int $p, int $q): array {
                        if (isset($a["x"][$p])) {
                            $a["x"][$q][] = 1;
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
                'php_version' => '8.0',
            ],
            'appendUnderACopyOfAParentCheckedWithIssetIsWrittenWithoutIssue' => [
                'code' => '<?php
                    function f(array $a, int $p): array {
                        if (isset($a["x"][$p])) {
                            $x = $a["x"];
                            $x[$p][] = 1;

                            return ["x" => $x];
                        }

                        return [];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess', 'MixedArrayAssignment'],
                'php_version' => '8.0',
            ],
            'offsetBesideANestedIntOffsetCheckedWithIssetIsWrittenWithoutIssue' => [
                'code' => '<?php
                    function f(array $a, int $p, int $q): array {
                        if (isset($a["x"][$p][$q])) {
                            $a["x"][$p]["z"] = 1;
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
                'php_version' => '8.0',
            ],
            'issetOfIntOffsetSetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (isset($data[0])) {
                            echo $data[0];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'issetOfOffsetSetsMixedVariableAssignedInTry' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function f(string $s, string $k): void {
                        try {
                            $data = dec($s);
                        } catch (\Exception $e) {
                            echo "error";
                        }
                        if (!isset($data[$k])) {
                            return;
                        }
                        echo $data[$k];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'issetOfNestedOffsetSetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (isset($data[$k]["b"])) {
                            echo $data[$k]["b"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'nonEmptyOffsetSetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (!empty($data[$k])) {
                            echo $data[$k];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'issetOfPropertySetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s); }

                    function g(string $s): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (isset($data->a)) {
                            echo $data->a;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedPropertyFetch'],
            ],
            'elseifIssetOfOffsetSetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (rand(0, 1)) {
                            echo "a";
                        } elseif (isset($data[$k])) {
                            echo $data[$k];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'elseifNotIssetOfOffsetSetsPossiblyUndefinedMixedVariableAfterIt' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (rand(0, 1)) {
                            return;
                        } elseif (!isset($data[$k])) {
                            return;
                        }
                        echo $data[$k];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'ternaryIssetOfOffsetSetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    /** @return mixed */
                    function g(string $s, string $k) {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        return isset($data[$k]) ? $data[$k] : null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'ternaryNotIssetOfOffsetSetsPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    /** @return mixed */
                    function g(string $s, string $k) {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        return !isset($data[$k]) ? null : $data[$k];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'doWhileNotIssetOfOffsetSetsPossiblyUndefinedMixedVariableAfterIt' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        do {
                            if (rand(0, 1)) {
                                $data = dec($s);
                            }
                        } while (!isset($data[$k]));
                        echo $data[$k];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'coalesceOfOffsetOfPossiblyUndefinedMixedVariable' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        echo $data["a"] ?? "x";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArrayAccess'],
            ],
            'nonEmptyOffsetOfSetMixedItemKeepsTheArrayType' => [
                'code' => '<?php
                    /** @return mixed */
                    function hooks() { return []; }

                    $result = hooks();
                    if ($result) {
                        foreach ($result as $hook => $_) {
                            $result[$hook]["type"] = "module";
                            if (!empty($result[$hook]["base hook"])) {
                                $result[$hook]["incomplete"] = true;
                            }
                        }
                        $r = $result;
                    }',
                'assertions' => [
                    '$r===' => 'non-empty-array<array-key, mixed>|non-empty-mixed',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess', 'MixedArrayOffset', 'MixedArrayAssignment'],
            ],
            'emptyOffsetOfSetMixedItemThenContinueKeepsTheArrayType' => [
                'code' => '<?php
                    /** @return mixed */
                    function hooks() { return []; }

                    $result = hooks();
                    if ($result) {
                        foreach ($result as $hook => $_) {
                            $result[$hook]["type"] = "module";
                            if (empty($result[$hook]["base hook"])) {
                                continue;
                            }
                            $result[$hook]["incomplete"] = true;
                        }
                        $r = $result;
                    }',
                'assertions' => [
                    '$r===' => 'non-empty-array<array-key, mixed>|non-empty-mixed',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess', 'MixedArrayOffset', 'MixedArrayAssignment'],
            ],
            'issetOfAnotherOffsetOfMixedVariableIsNotRedundant' => [
                'code' => '<?php
                    /** @param mixed $data */
                    function f($data): void {
                        if (!isset($data["a"])) {
                            return;
                        }
                        if (isset($data["b"])) {
                            echo "b";
                        }
                    }',
            ],
            'nestedIssetOfOffsetsOfPossiblyUndefinedMixedVariableIsNotRedundant' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (isset($data["a"])) {
                            if (isset($data["b"])) {
                                echo "b";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'optionalObjectShapePropertyMayStayUnsetAfterAnIssetAlternative' => [
                'code' => '<?php
                    /** @param object{p?: mixed} $o */
                    function f(object $o): bool {
                        if (isset($o->p) && !is_bool($o->p)) {
                            throw new RuntimeException();
                        }

                        return $o->p ?? false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfANullsafePropertyOffsetNarrowsTheReceiver' => [
                'code' => '<?php
                    final class Box {
                        /** @var array<string, int> */
                        public array $items = [];
                    }

                    function fromIsset(?Box $box): int {
                        if (isset($box?->items["k"])) {
                            return $box->items["k"];
                        }

                        return 0;
                    }

                    function fromNotEmpty(?Box $box): int {
                        if (!empty($box?->items["k"])) {
                            return $box->items["k"];
                        }

                        return 0;
                    }

                    function fromEmpty(?Box $box): int {
                        if (empty($box?->items["k"])) {
                            return 0;
                        }

                        return $box->items["k"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'issetOfANullsafeChainOfAPossiblyUndefinedReceiverIsNotRedundant' => [
                'code' => '<?php
                    final class Box {
                        /** @var array<string, int> */
                        public array $items = [];
                        public ?string $name = null;
                    }

                    function undefinedReceiver(): void {
                        if (rand(0, 1)) {
                            $b = new Box();
                        }

                        if (isset($b?->items["k"])) {
                            echo $b->items["k"];
                        }

                        if (isset($b?->name)) {
                            echo $b->name;
                        }

                        if (!empty($b?->name)) {
                            echo $b->name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'PossiblyUndefinedVariable', 'RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'issetOfANullsafeMethodChainNarrowsANullableVariableReceiver' => [
                'code' => '<?php
                    final class Box {
                        /** @var array<string, int> */
                        public array $items = [];

                        /** @return array<string, int> */
                        public function arr(): array {
                            return $this->items;
                        }
                    }

                    function f(?Box $box): int {
                        if (isset($box?->arr()["k"])) {
                            return $box->arr()["k"];
                        }

                        return 0;
                    }

                    function g(?Box $box): int {
                        if (!empty($box?->arr()["k"])) {
                            return $box->arr()["k"];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'issetOfANullsafeChainNarrowsEveryReceiver' => [
                'code' => '<?php
                    final class Node {
                        public ?Node $next = null;
                        /** @var array<string, int> */
                        public array $items = [];
                    }

                    function f(?Node $node): int {
                        if (isset($node?->next?->items["k"])) {
                            return $node->next->items["k"];
                        }

                        return 0;
                    }

                    function g(?Node $node): int {
                        if (!empty($node?->next?->items["k"])) {
                            return $node->next->items["k"];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'RedundantNullsafeOperator'],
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
            'comparisonOfACoalesceWithTheDefaultDoesNotSayTheOffsetIsSet' => [
                'code' => '<?php
                    /** @param array{pass?: string} $parts */
                    function f(array $parts): string
                    {
                        if (($parts["pass"] ?? "") === "") {
                            return $parts["pass"];
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'comparisonOfACoalesceWithItsDefaultWrittenAsAClassStringKeepsNull' => [
                'code' => '<?php
                    function f(?string $s): string
                    {
                        if (($s ?? "stdClass") === stdClass::class) {
                            return $s;
                        }

                        return "";
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'comparisonOfACoalesceToTheAliasOfAClassWithTheClassKeepsNullWhereItFails' => [
                'code' => '<?php
                    class A {}
                    class_alias("A", "AliasOfA");

                    function g(?string $s): string
                    {
                        if (($s ?? AliasOfA::class) === A::class) {
                            return "";
                        }

                        return $s;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'comparisonOfACoalesceToTheNameOfAClassWithItsAliasKeepsNullWhereItFails' => [
                'code' => '<?php
                    class A {}
                    class_alias("A", "AliasOfA");

                    function f(?string $s): string
                    {
                        if (($s ?? "A") !== AliasOfA::class) {
                            return $s;
                        }

                        return "";
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'issetOfAnOffsetUnderACallOfAnEmptyArrayIsNeverTrue' => [
                'code' => <<<'PHP'
                    <?php
                    function getKey(): string {
                        return strtoupper("a");
                    }

                    $items = [];
                    if (isset($items[getKey()])) {
                        echo count($items);
                    }
                    PHP,
                'error_message' => 'NoValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:16',
            ],
            'notIssetOfANestedOffsetKeepsTheInvalidAlternativeOfItsArray' => [
                'code' => '<?php
                    /** @param array{x: array{y: int}}|int $a */
                    function f($a): void {
                        if (!isset($a["x"]["y"])) {
                            echo count($a["x"]);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:40',
            ],
            'checkOfAnOffsetOfAVariableTheConditionAssignsIsReported' => [
                'code' => '<?php
                    /** @param array{id: string}|null $x */
                    function f(?array $x): void {
                        if (($row = $x) && !is_string($row["id"])) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'ternaryWhoseOrAssignsAnArrayThatAlwaysHasTheOffset' => [
                'code' => '<?php
                    /** @return array{k: int} */
                    function getData(): array {
                        return ["k" => 1];
                    }

                    $r = rand(0, 1) || !isset(($x = getData())["k"]) ? 0 : $x["k"];',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:40',
            ],
            'issetOfAKeyWithAQuoteThatAShapeAlwaysHasIsRedundant' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{"it's": int} $a */
                    function f(array $a): void {
                        if (isset($a["it's"])) {
                        }
                    }
                    PHP,
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'issetOfAKeyWithABackslashThatAShapeAlwaysHasIsRedundant' => [
                'code' => <<<'PHP'
                    <?php
                    $a = ['App\Foo' => 1];
                    if (isset($a['App\Foo'])) {
                    }
                    PHP,
                'error_message' => 'RedundantCondition',
            ],
            'comparisonOfACoalesceOfAnItemThatIsAlwaysSetWithADefaultItCannotBeIsRedundant' => [
                'code' => '<?php
                    /** @param array{k: int} $a */
                    function f(array $a): void
                    {
                        if (($a["k"] ?? "") !== "") {
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'comparisonOfACoalesceWithAValueNeitherOperandCanBeIsRedundant' => [
                'code' => '<?php
                    function f(?int $i): void
                    {
                        if (($i ?? 0) !== "x") {
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'comparisonOfACoalesceWithAFloatDefaultDoesNotSayTheOffsetIsSet' => [
                'code' => '<?php
                    /** @param array{f?: float} $p */
                    function f(array $p): float
                    {
                        if (($p["f"] ?? 0.0) === -0.0) {
                            return $p["f"];
                        }

                        return 1.0;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'comparisonOfACoalesceWithAnotherValueDoesNotSayTheOffsetIsSetWhenItFails' => [
                'code' => '<?php
                    /** @param array{k?: string} $parts */
                    function f(array $parts): string
                    {
                        if (($parts["k"] ?? "") !== "x") {
                            return $parts["k"];
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'offsetOfAValueThatMayBeMixedIsNotRememberedAfterAnIssetCheck' => [
                'code' => '<?php
                    function f(array $args, string $id): void {
                        $args = array_merge(["data" => []], $args);

                        if (!isset($args["data"][$id])) {
                            echo "missing";
                        }

                        echo (string) $args["data"][$id];
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'issetAsOneAlternativeOfAClauseDoesNotSetAnOffsetWhoseValueIsNever' => [
                'code' => '<?php
                    /** @param array{id?: never, ...<string, string>} $m */
                    function f(array $m): string {
                        if (isset($m["id"]) || !array_key_exists("id", $m)) {
                            return $m["id"];
                        }

                        return "none";
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'readUnderSeveralKeysOfWhichOneIsAnOptionalOffsetWhoseValueIsNever' => [
                'code' => '<?php
                    /**
                     * @param array{a?: never, b: int} $a
                     * @param "a"|"b" $k
                     */
                    function f(array $a, string $k): int {
                        return $a[$k];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'isTypeCheckOfACoalesceToNullOfAnOffsetOfAMixedValueIsForgottenWhenTheValueIsReassigned' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        if (is_string($m["k"] ?? null)) {
                            $m = json_decode("[]");

                            return $m["k"];
                        }

                        return "";
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedAssignment'],
            ],
            'negatedIsTypeCheckOfACoalesceToNullDoesNotNarrowTheOffsetOfAMixedValue' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        if (is_string($m["k"] ?? null)) {
                            return "";
                        }

                        return $m["k"];
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess'],
            ],
            'isTypeCheckOfACoalesceToNullAsOneAlternativeDoesNotNarrowTheOffsetOfAMixedValue' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        return is_string($m["k"] ?? null) || is_string($m["j"] ?? null) ? $m["k"] : "";
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess'],
            ],
            'isTypeCheckOfACoalesceToNullSavedInAVariableIsForgottenWhenTheMixedValueIsReassigned' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        $ok = is_string($m["k"] ?? null);
                        $m = json_decode("[]");

                        return $ok ? $m["k"] : "";
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedAssignment'],
            ],
            'offsetOfAMixedValueAfterADoWhileOnItsTypeCheckOfACoalesceToNullIsReadAsAfterAnIf' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m, int $i): string {
                        do {
                            $i++;
                        } while (is_string($m["k"] ?? null));

                        return $m["k"];
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedReturnStatement'],
            ],
            'typeCheckOfAnOffsetOfAMixedValueIsForgottenWhenTheValueIsReassigned' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        if (is_string($m["k"])) {
                            $m = json_decode("[]");

                            return $m["k"];
                        }

                        return "";
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedAssignment'],
            ],
            'typeCheckOfAnOffsetOfAMixedValueIsForgottenWhenADynamicOffsetIsWritten' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m, string $k): string {
                        if (is_string($m["k"])) {
                            $m[$k] = 1;

                            return $m["k"];
                        }

                        return "";
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedArrayAssignment'],
            ],
            'negatedTypeCheckOfAnOffsetOfAMixedValueDoesNotNarrowTheOffset' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        if (is_string($m["k"])) {
                            return "";
                        }

                        return $m["k"];
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess'],
            ],
            'typeCheckOfAnotherOffsetOfAMixedValueAsAnAlternativeDoesNotNarrowTheOffset' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): string {
                        return is_string($m["k"]) || is_string($m["j"]) ? $m["k"] : "";
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess'],
            ],
            'isNullOfAnOffsetOfAMixedValueDoesNotNarrowTheOffset' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): ?string {
                        return is_null($m["k"]) ? $m["k"] : "";
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess'],
            ],
            'isNullAsOneAlternativeOfATypeCheckOfAnOffsetOfAMixedValueDoesNotNarrowTheOffset' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): ?string {
                        return is_string($m["k"]) || is_null($m["k"]) ? $m["k"] : "";
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess'],
            ],
            'itemOfAMixedValueCheckedToBeAnArrayAccessIsNotKnownAfterAWrite' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): int {
                        if ($m instanceof ArrayAccess && is_array($m["k"]) && !empty($m["k"])) {
                            $m["k"] = 1;

                            return $m["k"];
                        }

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedArrayAssignment'],
            ],
            'issetCastOffsetInvalidatedOnReassignment' => [
                'code' => '<?php
                    /** @param array{0?: int, 1?: int} $d */
                    function viaCastReassigned(array $d, bool $b): int {
                        if (isset($d[(int) $b])) {
                            $b = !$b;
                            return $d[(int) $b];
                        }

                        return 1;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'issetCastOffsetArrayOperandMutated' => [
                'code' => '<?php
                    /** @param array{0?: int, 1?: int} $d */
                    function viaCastArrayMutated(array $d, array $flags): int {
                        /** @psalm-suppress RiskyCast */
                        if (isset($d[(int) $flags])) {
                            unset($flags[0]);
                            /** @psalm-suppress RiskyCast */
                            return $d[(int) $flags];
                        }

                        return 1;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'issetCastOffsetStringOperandMutated' => [
                'code' => '<?php
                    /**
                     * @param array{0?: int, 1?: int} $d
                     * @param \'0\'|\'1\' $s
                     */
                    function viaCastStringMutated(array $d, string $s): int {
                        if (isset($d[(int) $s])) {
                            $s[0] = \'1\';
                            return $d[(int) $s];
                        }

                        return 1;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'issetOfAnOptionalOffsetWhoseValueIsNeverIsDeadCode' => [
                'code' => '<?php
                    /** @param array{id?: never, ...<string, string>} $m */
                    function f(array $m): string {
                        if (isset($m["id"])) {
                            return $m["id"];
                        }

                        return "none";
                    }',
                'error_message' => 'NoValue',
            ],
            'issetOfAFetchNestedInAnOptionalOffsetWhoseValueIsNeverIsDeadCode' => [
                'code' => '<?php
                    /** @param array{id?: never, ...<string, string>} $m */
                    function f(array $m): string {
                        if (isset($m["id"][0])) {
                            return $m["id"];
                        }

                        return "none";
                    }',
                'error_message' => 'NoValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'issetOfAPropertyOfAnOptionalOffsetWhoseValueIsNeverIsDeadCode' => [
                'code' => '<?php
                    /** @param array{id?: never, ...<string, string>} $m */
                    function f(array $m): string {
                        if (isset($m["id"]->x)) {
                            return $m["id"];
                        }

                        return "none";
                    }',
                'error_message' => 'NoValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
                'error_levels' => ['NullPropertyFetch'],
            ],
            'arrayKeyExistsOfAnOptionalOffsetWhoseValueIsNeverIsDeadCode' => [
                'code' => '<?php
                    /** @param array{id?: never, ...<string, string>} $m */
                    function f(array $m): string {
                        if (array_key_exists("id", $m)) {
                            return $m["id"];
                        }

                        return "none";
                    }',
                'error_message' => 'NoValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'nonEmptyFetchNestedInAnOptionalOffsetWhoseValueIsNeverIsDeadCode' => [
                'code' => '<?php
                    /** @param array{id?: never, ...<string, string>} $m */
                    function f(array $m): string {
                        if (!empty($m["id"]["x"])) {
                            return $m["id"];
                        }

                        return "none";
                    }',
                'error_message' => 'NoValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'issetOfAVariableBeforeAnUnresolvableIncludeIsReported' => [
                'code' => '<?php
                    function config(string $file): bool {
                        $before = isset($config);
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;
                        return $before;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:41 - Cannot find referenced variable $config',
            ],
            'readOfAVariableAfterAnUnresolvableIncludeIsReported' => [
                'code' => '<?php
                    function config(string $file): void {
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;
                        echo (string) $config;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:39 - Cannot find referenced variable $config',
            ],
            'readInAnArrowFunctionAfterAnUnresolvableIncludeIsReported' => [
                'code' => '<?php
                    function config(string $file): mixed {
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;
                        $f = fn(): mixed => $config;
                        return $f();
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:45 - Cannot find referenced variable $config',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetInAClosureAfterAnUnresolvableIncludeIsReported' => [
                'code' => '<?php
                    function config(string $file): bool {
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;
                        $f = function (): bool {
                            return isset($config);
                        };
                        return $f();
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:42 - Cannot find referenced variable $config',
            ],
            'receiverOfACallUnderAFetchInIssetIsRead' => [ // #14999
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array { return null; }
                        public function self(): ?R { return $this; }
                        public static function st(): array { return []; }
                    }

                    function f(): mixed {
                        if (rand(0, 1)) { $r = new R(); }
                        return isset($r->info()["k"]);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['PossiblyNullReference', 'PossiblyNullFunctionCall', 'UndefinedClass'],
                'php_version' => '8.0',
            ],
            'receiverOfACallUnderAFetchInEmptyIsRead' => [ // #14999
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array { return null; }
                        public function self(): ?R { return $this; }
                        public static function st(): array { return []; }
                    }

                    function f(): mixed {
                        if (rand(0, 1)) { $r = new R(); }
                        return empty($r->info()["k"]);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['PossiblyNullReference', 'PossiblyNullFunctionCall', 'UndefinedClass'],
                'php_version' => '8.0',
            ],
            'instanceofCheckOfACoalesceToAnObjectOfASubclassThatMayImplementTheInterfaceDoesNotSetTheVariable' => [
                'code' => '<?php
                    interface I {}
                    class B {}

                    function takesI(I $i): void {}

                    function f(?I $x, B $default): void {
                        if (($x ?? $default) instanceof I) {
                            takesI($x);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'typeCheckOfACoalesceToAnArrayThatMayBeEmptyDoesNotSetTheVariable' => [
                'code' => '<?php
                    function takesArray(array $a): void {}

                    /** @param array<string, int> $default */
                    function f(?array $x, array $default): void {
                        if (array_is_list($x ?? $default)) {
                            takesArray($x);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'failedInstanceofOfSeveralClassesOnACoalesceDoesNotSetTheVariable' => [
                'code' => '<?php
                    final class A {}
                    final class C {}

                    function takesObject(object $o): void {}

                    function f(?object $x): void {
                        $class = rand(0, 1) ? A::class : C::class;
                        if (!(($x ?? new A()) instanceof $class)) {
                            takesObject($x);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'receiverOfACallUnderAFetchOnTheLeftOfACoalesceIsRead' => [ // #14999
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array { return null; }
                        public function self(): ?R { return $this; }
                        public static function st(): array { return []; }
                    }

                    function f(): mixed {
                        if (rand(0, 1)) { $r = new R(); }
                        return $r->info()["k"] ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['PossiblyNullReference', 'PossiblyNullFunctionCall', 'UndefinedClass'],
                'php_version' => '8.0',
            ],
            'receiverOfANullsafeChainUnderAFetchOnTheLeftOfACoalesceIsRead' => [ // #14999
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array { return null; }
                        public function self(): ?R { return $this; }
                        public static function st(): array { return []; }
                    }

                    function f(): mixed {
                        if (rand(0, 1)) { $r = new R(); }
                        return $r?->x?->info()["k"] ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['PossiblyNullReference', 'PossiblyNullFunctionCall', 'UndefinedClass'],
                'php_version' => '8.0',
            ],
            'closureCalledUnderAFetchOnTheLeftOfACoalesceIsRead' => [ // #14999
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array { return null; }
                        public function self(): ?R { return $this; }
                        public static function st(): array { return []; }
                    }

                    function f(): mixed {
                        if (rand(0, 1)) { $c = fn(): array => []; }
                        return $c()["k"] ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['PossiblyNullReference', 'PossiblyNullFunctionCall', 'UndefinedClass'],
                'php_version' => '8.0',
            ],
            'classOfAStaticCallUnderAFetchOnTheLeftOfACoalesceIsRead' => [ // #14999
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array { return null; }
                        public function self(): ?R { return $this; }
                        public static function st(): array { return []; }
                    }

                    function f(): mixed {
                        if (rand(0, 1)) { $c = R::class; }
                        return $c::st()["k"] ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['PossiblyNullReference', 'PossiblyNullFunctionCall', 'UndefinedClass'],
                'php_version' => '8.0',
            ],
            'listItemAfterTheSmallestKeyOfAUnionKeyAssertionIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $l */
                    function f(array $l, bool $b): string {
                        $i = $b ? 5 : 2;
                        if (isset($l[$i])) {
                            return $l[4];
                        }
                        return '';
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetOfAnUnsealedShapeAfterIssetAndItsElseIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a: string, ...<array-key, mixed>} $a */
                    function f(array $a): void {
                        if (isset($a['b'])) {
                            assert(is_string($a['b']));
                        } else {
                            echo 'not set';
                        }
                        if ($a['b'] === 'z') {}
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:9',
            ],
            'offsetOfAnUnsealedShapeAfterIssetWithoutElseIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a: string, ...<array-key, mixed>} $a */
                    function f(array $a): void {
                        if (isset($a['b'])) {}
                        if ($a['b'] === 'z') {}
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:9',
            ],
            'offsetOfAnUnsealedShapeWhereIssetIsFalseIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a: string, ...<array-key, mixed>} $a */
                    function f(array $a): void {
                        if (!isset($a['b'])) {
                            echo 'not set';
                        }
                        if ($a['b'] === 'z') {}
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:9',
            ],
            'offsetOfAnUnsealedShapeReadWhereIssetIsFalseIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a: string, ...<array-key, mixed>} $a */
                    function f(array $a): void {
                        if (!isset($a['b'])) {
                            echo (string) $a['b'];
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:23',
            ],
            'mixedOffsetOfAGenericArrayReadWhereIssetIsFalseIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, mixed> $a */
                    function f(array $a): void {
                        if (!isset($a['b'])) {
                            echo (string) $a['b'];
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:23',
            ],
            'mixedOffsetOfAGenericArrayAfterItWasCheckedToBeSetAndTruthyIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, mixed> $a */
                    function f(array $a): void {
                        if (isset($a['b']) && $a['b']) {}
                        echo (string) $a['b'];
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:19',
            ],
            'firstItemOfAListWhereIssetIsFalseIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<mixed> $a */
                    function f(array $a): void {
                        if (!isset($a[0])) {
                            echo gettype($a[0]);
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:22',
            ],
            'firstItemOfAListWhereEmptyIsTrueIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<mixed> $a */
                    function f(array $a): void {
                        if (empty($a[0])) {
                            echo gettype($a[0]);
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:22',
            ],
            'listItemAtAVariableKeyReadWhereIssetIsFalseIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<mixed> $a */
                    function f(array $a, int $i): void {
                        if (!isset($a[$i])) {
                            echo (string) $a[$i];
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:23',
            ],
            'listItemThatIsNotSetWhereItsNestedOffsetIsNotSetIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<mixed> $a */
                    function f(array $a, int $i): void {
                        if (!isset($a[$i]['host'])) {
                            if (!isset($a[$i])) {
                                echo (string) $a[$i];
                            }
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:27',
            ],
            'listItemAtOneOfSeveralKeysReadWhereIssetIsFalseIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param list<mixed> $a
                     * @param 0|1 $i
                     */
                    function f(array $a, int $i): void {
                        if (!isset($a[$i])) {
                            echo (string) $a[$i];
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:23',
            ],
            'appendDoesNotSetAStringKeyThatIsNotSet' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<array-key, mixed> $a
                     * @param 'x'|'y' $k
                     */
                    function f(array $a, string $k): int {
                        if (!isset($a[$k]['host'])) {
                            if (isset($a[$k])) {
                                return 2;
                            }
                            $a[] = 1;
                            if (isset($a[$k])) {
                                return 4;
                            }
                        }
                        return 0;
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:',
            ],
            'coalesceOnANestedOffsetKeepsTheOptionalKeyOfAShapePossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{x?: mixed} $a */
                    function f(array $a): void {
                        $h = $a['x']['host'] ?? $a['x']['path'];
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
                'error_levels' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'appendUnderAnIntOffsetOfADeclaredStringCheckedWithIssetIsReported' => [
                'code' => '<?php
                    /** @param array{x: non-empty-array|non-empty-string|ArrayAccess} $a */
                    function f(array $a, int $p): void {
                        if (isset($a["x"][$p])) {
                            $a["x"][$p][] = 1;
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
                'error_levels' => ['MixedArrayAssignment'],
                'php_version' => '8.0',
            ],
            'coalesceOnANullsafeCallKeepsArgumentIssues' => [
                'code' => '<?php
                    final class R {
                        public function info(mixed $_x): ?array {
                            return null;
                        }
                    }

                    function f(?R $r): array {
                        return $r?->info($u) ?? [];
                    }',
                'error_message' => 'UndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnANullsafeCallKeepsDynamicNameIssues' => [
                'code' => '<?php
                    final class R {
                        public function info(): ?array {
                            return null;
                        }
                    }

                    function f(?R $r): mixed {
                        if (rand(0, 1)) {
                            $n = "info";
                        }

                        return $r?->{$n}() ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOfADynamicPropertyNameReadsTheName' => [
                'code' => '<?php
                    final class R {
                        public ?array $p = null;
                    }

                    function f(R $r): bool {
                        if (rand(0, 1)) {
                            $n = "p";
                        }

                        return isset($r->{$n});
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnAnOffsetOfADynamicPropertyReadsTheName' => [
                'code' => '<?php
                    final class R {
                        public ?array $p = null;
                    }

                    function f(R $r): mixed {
                        if (rand(0, 1)) {
                            $n = "p";
                        }

                        return $r->{$n}["k"] ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAClassNameIsForgottenWhenItIsWrittenUnderTheNameAsAString' => [
                'code' => '<?php
                    final class A {}

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a[A::class])) {
                            return 0;
                        }

                        $a["A"] = null;

                        return strlen($a[A::class]);
                    }',
                'error_message' => 'NullArgument',
            ],
            'offsetOfAStringIsForgottenWhenItIsWrittenUnderTheClassName' => [
                'code' => '<?php
                    final class A {}

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a["A"])) {
                            return 0;
                        }

                        $a[A::class] = null;

                        return strlen($a["A"]);
                    }',
                'error_message' => 'NullArgument',
            ],
            'offsetOfAStaticPropertyIsForgottenWhenThePropertyIsAssigned' => [
                'code' => '<?php
                    final class A {
                        public static string $k = "k";
                    }

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        $a[A::$k] = "x";
                        A::$k = "l";

                        return strlen($a[A::$k]);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'offsetOfAConstantIsForgottenWhenItsValueIsWritten' => [
                'code' => '<?php
                    const K = "k";

                    /** @param array<string, ?string> $a */
                    function f(array $a): int {
                        if (!isset($a[K])) {
                            return 0;
                        }

                        $a["k"] = null;

                        return strlen($a[K]);
                    }',
                'error_message' => 'NullArgument',
            ],
            'nullWrittenThroughAReferenceToAnOffsetOfAConstant' => [
                'code' => '<?php
                    const K = "k";

                    /** @param array<string, ?string> $a */
                    function f(array $a, string $v): int {
                        $a[K] = &$v;
                        $v = null;

                        return strlen($a[K]);
                    }',
                'error_message' => 'NullArgument',
            ],
            'nullWrittenToAnOffsetOfAConstantIsGivenByTheVariableItRefersTo' => [
                'code' => '<?php
                    const K = "k";

                    /** @param array<string, ?string> $a */
                    function f(array $a, string $v): int {
                        $a[K] = &$v;
                        $a[K] = null;

                        return strlen($v);
                    }',
                'error_message' => 'NullArgument',
            ],
            'offsetOfSelfClassIsForgottenWhenTheOneOfStaticClassIsWritten' => [
                'code' => '<?php
                    class A {
                        /** @param array<string, ?string> $a */
                        public function f(array $a): int {
                            if (!isset($a[self::class])) {
                                return 0;
                            }

                            $a[static::class] = null;

                            return strlen($a[self::class]);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'issetOfADynamicStaticPropertyNameReadsTheName' => [
                'code' => '<?php
                    final class R {
                        public static ?array $s = null;
                    }

                    function f(): bool {
                        if (rand(0, 1)) {
                            $n = "s";
                        }

                        return isset(R::${$n});
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnAnOffsetOfADynamicClassConstantReadsTheName' => [
                'code' => '<?php
                    final class R {
                        const P = ["k" => 1];
                    }

                    function f(): mixed {
                        if (rand(0, 1)) {
                            $n = "P";
                        }

                        return R::{$n}["k"] ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'issetOfAnOffsetOfADynamicClassConstantOfAnObjectReadsTheName' => [
                'code' => '<?php
                    final class R {
                        const P = ["k" => 1];
                    }

                    function f(R $c): bool {
                        if (rand(0, 1)) {
                            $n = "P";
                        }

                        return isset($c::{$n}["k"]);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'issetOfAVariableVariableReadsTheName' => [
                'code' => '<?php
                    function f(): bool {
                        if (rand(0, 1)) {
                            $n = "x";
                        }

                        return isset(${$n});
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'emptyOfAVariableVariableReadsTheName' => [
                'code' => '<?php
                    function f(): bool {
                        if (rand(0, 1)) {
                            $n = "x";
                        }

                        return empty(${$n});
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'coalesceOnAnOffsetOfAVariableVariableReadsTheName' => [
                'code' => '<?php
                    function f(): mixed {
                        if (rand(0, 1)) {
                            $n = "x";
                        }

                        return ${$n}["k"] ?? 1;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOfANestedVariableVariableReadsTheInnermostName' => [
                'code' => '<?php
                    function f(): bool {
                        if (rand(0, 1)) {
                            $n = "x";
                        }

                        return isset(${${$n}});
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'coalesceOnAFetchFromANullsafeCallKeepsDynamicNameIssues' => [
                'code' => '<?php
                    final class R {
                        public function info(): ?array {
                            return null;
                        }
                    }

                    function f(?R $r): mixed {
                        if (rand(0, 1)) {
                            $n = "info";
                        }

                        return $r?->{$n}()["k"] ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnANullsafeCallOnAVariableVariableReadsTheName' => [
                'code' => '<?php
                    final class R {
                        public function info(): ?array {
                            return null;
                        }
                    }

                    function f(): mixed {
                        if (rand(0, 1)) {
                            $n = "r";
                        }

                        return $$n?->info() ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnAFetchFromAStaticCallKeepsDynamicNameIssues' => [
                'code' => '<?php
                    final class R {
                        public static function info(): ?array {
                            return null;
                        }
                    }

                    function f(): mixed {
                        if (rand(0, 1)) {
                            $n = "info";
                        }

                        return R::{$n}()["k"] ?? [];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnANullsafeCallOnAFetchReadsTheVariable' => [
                'code' => '<?php
                    final class R {
                        public ?R $x = null;
                        public function info(): ?array {
                            return null;
                        }
                    }

                    function f(): array {
                        try {
                            $r = rand(0, 1) ? new R() : null;
                            throw new \RuntimeException("x");
                        } catch (\RuntimeException $e) {
                            return $r?->x?->info() ?? [];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnANullsafeCallOnACallReadsTheVariable' => [
                'code' => '<?php
                    final class R {
                        public function self(): ?R {
                            return $this;
                        }
                        public function info(): ?array {
                            return null;
                        }
                    }

                    function f(): array {
                        try {
                            $r = rand(0, 1) ? new R() : null;
                            throw new \RuntimeException("x");
                        } catch (\RuntimeException $e) {
                            return $r?->self()?->info() ?? [];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnAMethodCallReadsTheVariable' => [
                'code' => '<?php
                    final class R {
                        public function info(): ?array {
                            return null;
                        }
                    }

                    function f(): array {
                        try {
                            $r = new R();
                            throw new \RuntimeException("x");
                        } catch (\RuntimeException $e) {
                            return $r->info() ?? [];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'coalesceOnAConcatenationKeepsOffsetIssues' => [
                'code' => '<?php
                    /** @param array{a?: string} $arr */
                    function f(array $arr): string {
                        return "x: " . $arr["a"] ?? "none";
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'coalesceOnAConcatenationKeepsMixedOffsetIssues' => [
                'code' => '<?php
                    /** @param mixed $error */
                    function g($error): string {
                        return "x: " . $error[0]["description"] ?? "none";
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'issetOfANullsafeChainThatReassignsItsReceiver' => [
                'code' => '<?php
                    final class Node {
                        public ?int $size = null;

                        public function next(mixed $_): Node {
                            return $this;
                        }
                    }

                    function maybe(): ?Node {
                        return rand(0, 1) ? new Node() : null;
                    }

                    function f(?Node $node): ?int {
                        if (!isset($node?->next($node = maybe())->size)) {
                            return 0;
                        }

                        return $node->size;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOfANullsafeChainThatReassignsTheKeyOfItsReceiver' => [
                'code' => '<?php
                    final class Node {
                        public ?int $size = null;

                        public function next(mixed $_): Node {
                            return $this;
                        }
                    }

                    function maybe(): ?Node {
                        return rand(0, 1) ? new Node() : null;
                    }

                    /** @param array<int, ?Node> $nodes */
                    function f(array $nodes, int $i): ?int {
                        if (!isset($nodes[$i]?->next($i++)->size)) {
                            return 0;
                        }

                        return $nodes[$i]->size;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOfANullsafeChainThatReassignsItsReceiver' => [
                'code' => '<?php
                    final class Node {
                        public ?int $size = null;

                        public function next(mixed $_): Node {
                            return $this;
                        }
                    }

                    function maybe(): ?Node {
                        return rand(0, 1) ? new Node() : null;
                    }

                    function f(?Node $node): ?int {
                        $node?->next($node = maybe())->size ?? throw new Exception();

                        return $node->size;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceOfANullsafeChainWithAnOffsetThatReassignsItsReceiver' => [
                'code' => '<?php
                    final class Node {
                        public ?int $size = null;

                        /** @var array<int, int> */
                        public array $items = [];

                        public function next(mixed $_): Node {
                            return $this;
                        }
                    }

                    function maybe(): ?Node {
                        return rand(0, 1) ? new Node() : null;
                    }

                    function f(?Node $node): ?int {
                        $node?->items[strlen(($node = maybe()) ? "a" : "")] ?? throw new Exception();

                        return $node->size;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalescedOffsetOfAMixedVariableIsAMixedAccess' => [
                'code' => '<?php
                    function f(mixed $m): mixed {
                        return $m["a"] ?? null;
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalescedOffsetOfAnItemAssignedAMixedValueIsAMixedAccess' => [
                'code' => '<?php
                    function f(array $v, mixed $m): mixed {
                        $v["ca"] = $m;
                        return $v["ca"]["self"] ?? null;
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'coalescedOffsetInATraitIsAMixedAccessInTheClassWhoseItemIsMixed' => [
                'code' => '<?php
                    trait T {
                        public function run(): mixed {
                            $v = $this->data();

                            if (isset($v["ca"]["tls"])) {
                                return 1;
                            }

                            return $v["ca"]["self"] ?? null;
                        }
                    }

                    final class A {
                        use T;

                        private function data(): array {
                            return [];
                        }
                    }

                    final class B {
                        use T;

                        /** @return array{ca: mixed} */
                        private function data(): array {
                            return ["ca" => 1];
                        }
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
                'error_levels' => ['MixedReturnStatement'],
                'php_version' => '8.1',
            ],
            'coalescedOffsetOfAnItemAssignedAMixedValueInAnOuterBlockIsAMixedAccess' => [
                'code' => '<?php
                    function f(array $v, mixed $m, bool $b): mixed {
                        $v["ca"] = $m;
                        if ($b) {
                            return $v["ca"]["self"] ?? null;
                        }

                        return null;
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'coalescedOffsetOfAnItemAssignedAMixedValueBeforeALoopIsAMixedAccess' => [
                'code' => '<?php
                    function f(array $v, mixed $m, array $xs): mixed {
                        $v["ca"] = $m;
                        foreach ($xs as $_) {
                            return $v["ca"]["self"] ?? null;
                        }

                        return null;
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'coalescedOffsetOfAnItemAssignedAMixedValueLaterInALoopIsAMixedAccess' => [
                'code' => '<?php
                    /** @param list<int> $xs */
                    function f(array $v, mixed $m, array $xs): void {
                        if (isset($v["ca"]["tls"])) {
                            return;
                        }

                        foreach ($xs as $_) {
                            $r = $v["ca"]["self"] ?? null;
                            echo is_string($r) ? $r : "";
                            $v["ca"] = $m;
                        }
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentToAnOffsetOfAMixedItemIsAMixedAssignment' => [
                'code' => '<?php
                    function f(array $v): array {
                        $v["x"]["y"] ??= 1;
                        return $v;
                    }',
                'error_message' => 'MixedArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'coalesceAssignmentToAnOffsetOfAMixedVariableIsAMixedAccess' => [
                'code' => '<?php
                    function g(mixed $m): mixed {
                        $m["a"]["b"] ??= 1;
                        return $m;
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'coalesceOnAConcatenationKeepsNullOffsetIssuesOfACall' => [
                'code' => '<?php
                    function h(): string {
                        return "x: " . error_get_last()["message"] ?? "none";
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'possiblyUndefinedMixedVariableStaysSoWhereIssetOfOffsetIsFalse' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (isset($data[$k])) {
                            echo "set";
                        } else {
                            echo $data;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['MixedAssignment', 'MixedArgument'],
            ],
            'possiblyUndefinedMixedVariableStaysSoWhereIssetOfOffsetIsOnlyAnAlternative' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (isset($data[$k]) || rand(0, 1)) {
                            echo $data;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['MixedAssignment', 'MixedArgument'],
            ],
            'possiblyUndefinedMixedVariableStaysSoWhereOffsetIsNotSet' => [
                'code' => '<?php
                    /** @return mixed */
                    function dec(string $s) { return json_decode($s, true); }

                    function g(string $s, string $k): void {
                        if (rand(0, 1)) {
                            $data = dec($s);
                        }
                        if (!isset($data[$k])) {
                            echo $data;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['MixedAssignment', 'MixedArgument'],
            ],
            'variableAssignedInANullsafeCallOnTheLeftOfACoalesceIsPossiblyUndefined' => [
                'code' => '<?php
                    final class K {
                        public function m(int $x): ?int {
                            return $x ?: null;
                        }
                    }

                    function f(?K $k): void {
                        $r = $k?->m($x = 1) ?? 0;
                        echo $x, $r;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceAssignmentOfANonNullValueOnTheLeftOfACoalesce' => [
                'code' => '<?php
                    function f(?string $x): string {
                        return ($x ??= "a") ?? "d";
                    }',
                'error_message' => 'Type string for $x ??= "a" is never null',
            ],
            'coalesceOnATemplateBoundByMixedKeepsTheFallback' => [ // #15984
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function withFallback($value)
                    {
                        return $value ?? "fallback";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'variableAssignedInATernaryOnTheLeftOfACoalesceIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(int $n): ?int {
                        return $n ?: null;
                    }

                    $r = (rand(0, 1) ? f($x = 1) : null) ?? 0;
                    echo $x, $r;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'variableAssignedInAMatchOnTheLeftOfACoalesceIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(int $n): ?int {
                        return $n ?: null;
                    }

                    function g(int $i): void {
                        $r = match ($i) { 1 => f($x = 1), default => null } ?? 0;
                        echo $x, $r;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOnPropertyOfUnionWhoseMembersAllHaveItThroughAnIntersectionIsRedundant' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                    }

                    interface B {}

                    /** @param A|(B&object{a: string}) $x */
                    function f($x): string {
                        return isset($x->a) ? $x->a : "";
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'issetChecksAnOffsetBeforeTheVariablesAfterIt' => [
                'code' => '<?php
                    function f(array $a, ?int $b): bool {
                        return isset($a[$b], $b);
                    }',
                'error_message' => 'PossiblyNullArrayOffset',
            ],
            'issetOfANonNullableVariableBeforeAnotherOneIsRedundant' => [
                'code' => '<?php
                    function f(int $i, ?string $s): bool {
                        return isset($i, $s);
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Type int for $i is never null',
            ],
            'negatedIssetOfANonNullableVariableBeforeAnotherOneIsRedundant' => [
                'code' => '<?php
                    function f(int $i, ?string $s): void {
                        if (!isset($i, $s)) {
                            echo "unset";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:30 - Type int for $i is never null',
            ],
            'variableNotSetByTheEmptyBranchOfAnIssetCheckIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php

                    if (random_int(0, 1)) {
                        $foo = 1;
                    }

                    if (!isset($foo)) {
                    }

                    $bar = $foo;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'variableNotSetByTheEmptyBranchOfAnIssetCheckIsPossiblyUndefinedAfterItInAFunction' => [
                'code' => '<?php

                    function f(): void {
                        if (random_int(0, 1)) {
                            $foo = 1;
                        }

                        if (!isset($foo)) {
                        }

                        echo $foo;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableStaysNullableAfterCoalesceWithDefault' => [
                'code' => '<?php
                    function a(?string $html): string {
                        $html ?? "default";

                        return $html;
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'complainAboutBadCallInIsset' => [
                'code' => '<?php
                    class A {}
                    $a = isset(A::foo()[0]);',
                'error_message' => 'UndefinedMethod',
            ],
            'issetVariableKeysWithChange' => [
                'code' => '<?php
                    $arr = [[1, 2, 3], null, [1, 2, 3], null];
                    $b = 2;
                    $c = 0;
                    if (isset($arr[$b][$c])) {
                        $b = 1;
                        echo $arr[$b][$c];
                    }',
                'error_message' => 'NullArrayAccess',
            ],
            'issetAdditionalVarWithSealedTKeyedArray' => [
                'code' => '<?php
                    class Example {
                        const FOO = "foo";
                        public function test() : bool {
                            $params = ["bar" => "bat"];

                            if (isset($params[self::FOO])) {
                                return true;
                            }

                            return false;
                        }
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'undefinedVarInNullCoalesce' => [
                'code' => '<?php
                    function bar(): void {
                        $do_baz = $config["do_it"] ?? false;
                        if ($do_baz) {
                            baz();
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'issetNullVar' => [
                'code' => '<?php
                    function four(?string $s) : void {
                        if ($s === null) {
                            if (isset($s)) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'stringIsAlwaysSet' => [
                'code' => '<?php
                    function foo(string $s) : string {
                        if (!isset($s)) {
                            return "foo";
                        }
                        return "bar";
                    }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'issetOnArrayOfArraysReturningString' => [
                'code' => '<?php
                    function foo(int $i) : ?string {
                        /** @var array<array> */
                        $tokens = [];

                        if (!isset($tokens[$i]["a"])) {
                            return $tokens[$i]["a"];
                        }

                        return "hello";
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'accessAfterIssetCheckOnFalsableArray' => [
                'code' => '<?php
                    /**
                     * @return array{b?: string}|false
                     */
                    function returnPossiblyFalseArray() {
                        return rand(0, 1) ? false : (rand(0, 1) ? ["b" => "hello"] : []);
                    }

                    function foo() : void {
                        $arr = returnPossiblyFalseArray();
                        if (!isset($arr["b"])) {}
                        echo $arr["b"];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess',
            ],
            'issetOnStaticProperty' => [
                'code' => '<?php
                    class Singleton {
                        private static self $instance;
                        public function getInstance(): self {
                            if (isset(self::$instance)) {
                                return self::$instance;
                            }
                            return self::$instance = new self();
                        }
                        private function __construct() {}
                    }',
                'error_message' => 'RedundantPropertyInitializationCheck',
            ],
            'negatedIssetOnStaticProperty' => [
                'code' => '<?php
                    class Singleton {
                        private static self $instance;
                        public function getInstance(): self {
                            if (!isset(self::$instance)) {
                                self::$instance = new self();
                            }
                            return self::$instance;
                        }
                        private function __construct() {}
                    }',
                'error_message' => 'RedundantPropertyInitializationCheck',
            ],
            'negatedIssetOnInstancePropertyOutsideConstructor' => [
                'code' => '<?php
                    class A {
                        private string $s;

                        public function __construct() {
                            $this->s = "a";
                        }

                        public function get(): string {
                            if (!isset($this->s)) {
                                $this->s = "b";
                            }
                            return $this->s;
                        }
                    }',
                'error_message' => 'RedundantPropertyInitializationCheck',
            ],
            'setArbitraryListElementAfterIsset' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function foo(array &$list, int $offset): void {
                        if (isset($list[$offset])) {}
                        $list[$offset] = "";
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'setArbitraryListWithinNotIsset' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function foo(array &$list, int $offset): void {
                        if (!isset($list[$offset])) {
                            $list[$offset] = "";
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'issetNarrowingOfNestedObjectShapeIsForgottenAfterUnsetOfTheInnerProperty' => [
                'code' => '<?php
                    /** @param object{bar?: object{baz?: string}} $foo */
                    function check(object $foo): void {
                        if (isset($foo->bar->baz)) {
                            unset($foo->bar->baz);
                            requiresBaz($foo);
                        }
                    }

                    /** @param object{bar: object{baz: string}} $foo */
                    function requiresBaz(object $foo): void {
                        echo $foo->bar->baz;
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41 - Argument 1 of'
                    . ' requiresBaz expects object{bar:object{baz:string}}, but parent type object{bar:object{baz?:string}}'
                    . ' provided',
            ],
            'issetNarrowingOfNestedObjectShapeIsForgottenAfterAssigningTheInnerProperty' => [
                'code' => '<?php
                    /** @param object{bar?: object{baz?: string}} $foo */
                    function check(object $foo): void {
                        if (isset($foo->bar->baz)) {
                            $foo->bar->baz = null;
                            requiresBaz($foo);
                        }
                    }

                    /** @param object{bar: object{baz: string}} $foo */
                    function requiresBaz(object $foo): void {
                        echo $foo->bar->baz;
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41 - Argument 1 of'
                    . ' requiresBaz expects object{bar:object{baz:string}}, but parent type object{bar:object{baz?:string}}'
                    . ' provided',
            ],
            'issetNarrowingOfObjectShapeIsForgottenAfterUnset' => [
                'code' => '<?php
                    /** @param object{bar?: string} $foo */
                    function check(object $foo): void {
                        if (isset($foo->bar)) {
                            unset($foo->bar);
                            requiresBar($foo);
                        }
                    }

                    /** @param object{bar: string} $foo */
                    function requiresBar(object $foo): void {
                        echo $foo->bar;
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'issetNarrowingOfObjectShapeIsForgottenAfterAssigningTheProperty' => [
                'code' => '<?php
                    /** @param object{bar?: string} $foo */
                    function check(object $foo): void {
                        if (isset($foo->bar)) {
                            $foo->bar = null;
                            requiresBar($foo);
                        }
                    }

                    /** @param object{bar: string} $foo */
                    function requiresBar(object $foo): void {
                        echo $foo->bar;
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'issetNarrowingOfObjectShapeIsForgottenAfterTheBranch' => [
                'code' => '<?php
                    /** @param object{bar?: string} $foo */
                    function check(object $foo): void {
                        if (isset($foo->bar)) {
                            echo 1;
                        }

                        requiresBar($foo);
                    }

                    /** @param object{bar: string} $foo */
                    function requiresBar(object $foo): void {
                        echo $foo->bar;
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'propertyAssertedOnANestedObjectShapeIsForgottenOnceAssigned' => [
                'code' => '<?php
                    /** @param object{x: object{a: ?int, b: ?int}, y: ?int} $o */
                    function assertThen(object $o): void {
                        hasIntA($o->x);
                        $o->x->a = null;
                        needsIntA($o);
                    }

                    /** @psalm-assert object{a: int} $o */
                    function hasIntA(object $o): void {}

                    /** @param object{x: object{a: int}} $o */
                    function needsIntA(object $o): void {
                        echo $o->x->a;
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'forgottenPropertyOfAnAssertedObjectShapeIsStillDocblockDefined' => [
                'code' => '<?php
                    /** @param object{a: int|string|null, b: ?int} $o */
                    function assertThen(object $o): void {
                        if (!is_int($o->a)) {
                            return;
                        }

                        hasA($o);
                        change($o);

                        if (is_string($o->a)) {
                            echo 1;
                        }
                    }

                    /** @psalm-assert object{a: ?int, c: int} $o */
                    function hasA(object $o): void {}

                    function change(object $o): void {
                        $o->a = null;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'typeNarrowingOfObjectShapePropertyIsForgottenAfterTheBranch' => [
                'code' => '<?php
                    /** @param object{bar: ?string} $foo */
                    function check(object $foo): void {
                        if ($foo->bar !== null) {
                            echo 1;
                        }

                        requiresBar($foo);
                    }

                    /** @param object{bar: string} $foo */
                    function requiresBar(object $foo): void {
                        echo $foo->bar;
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'issetOfOptionalPropertyOfObjectShapeDoesNotLeakOutOfTheBranch' => [
                'code' => '<?php
                    /** @param object{bar?: string} $foo */
                    function check(object $foo): void {
                        if (isset($foo->bar)) {
                            echo $foo->bar;
                        }

                        requiresBar($foo);
                    }

                    /** @param object{bar: string} $foo */
                    function requiresBar(object $foo): void {
                        echo $foo->bar;
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'variableAssignedOnlyOnTheRightOfACoalesceIsNotSetBefore' => [
                'code' => '<?php
                    function foo(int $limit): ?string {
                        return random_int(0, $limit) ? "" : null;
                    }

                    function bar(): string {
                        $result = foo(1) ?? ($limit = 3);
                        return $result . $limit;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOnPropertyOfEveryMemberOfUnionStaysRedundant' => [
                'code' => '<?php
                    class A {
                        public function __construct(public readonly string $a) {}
                    }

                    class B {
                        public function __construct(public readonly string $a) {}
                    }

                    function f(A|B $obj): void {
                        if (isset($obj->a)) {
                            echo $obj->a;
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'issetOnPropertyOfANullableObjectThatIsAlwaysNullIsStillContradictory' => [
                'code' => '<?php
                    class A {
                        public null $a = null;
                    }

                    function f(?A $obj): void {
                        if (isset($obj->a)) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Type null for $obj->a is never isset',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'issetOnPropertyOfANullableObjectThatNeverHasAValueIsStillContradictory' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<never>|null $box */
                    function f(?Box $box): void {
                        if (isset($box->value)) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:29 - Docblock-defined type null for $box->value is never isset',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'issetOnPropertyOfMemberWithMagicGetterOfUnion' => [
                'code' => '<?php
                    class A {
                        public string $a = "";
                    }

                    class B {
                        public function __get(string $name): string {
                            return $name;
                        }
                    }

                    function f(A|B $obj): void {
                        if (isset($obj->a)) {
                            echo $obj->a;
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nullsafeCallCoalescedWithATruthyValueDoesNotNarrowTheReceiver' => [
                'code' => '<?php
                    class Checker {
                        public function isValid(): bool {
                            return (bool) rand(0, 1);
                        }
                    }

                    function check(?Checker $checker): Checker {
                        if ($checker?->isValid() ?? true) {
                            return $checker;
                        }

                        throw new RuntimeException();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'emptyOfANullsafePropertyOffsetKeepsTheReceiverNullableWhereItIsEmpty' => [
                'code' => '<?php
                    final class Box {
                        /** @var array<string, int> */
                        public array $items = [];
                    }

                    function f(?Box $box): int {
                        if (empty($box?->items["k"])) {
                            return $box->items["k"];
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => ['RiskyTruthyFalsyComparison', 'RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'issetOfANullsafePropertyOffsetDoesNotNarrowTheReceiverElsewhere' => [
                'code' => '<?php
                    final class Box {
                        /** @var array<string, int> */
                        public array $items = [];
                    }

                    function f(?Box $box): int {
                        if (isset($box?->items["k"]) || rand(0, 1)) {
                            return $box->items["k"];
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchInIssetModeOnARequiredKeyOfAnOpenShapeIsNeverNull' => [
                'code' => '<?php
                    final class Ext {
                        public int $weight = 0;
                    }

                    /** @param array{a: Ext, ...<string, Ext>} $l */
                    function f(array $l): int {
                        return $l["a"]?->weight ?? -1;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchInIssetModeOnRequiredKeysOfAClosedShapeIsNeverNull' => [
                'code' => '<?php
                    final class Ext {
                        public int $weight = 0;
                    }

                    /**
                     * @param array{a: Ext, b: Ext} $l
                     * @param "a"|"b" $k
                     */
                    function f(array $l, string $k): int {
                        return $l[$k]?->weight ?? -1;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchInIssetModeOnAnItemThatMayBeMissingIsStillRedundant' => [
                'code' => '<?php
                    final class Ext {
                        public int $weight = 0;
                    }

                    /** @param array<string, Ext> $l */
                    function f(array $l, string $k): int {
                        return $l[$k]?->weight ?? -1;
                    }',
                'error_message' => 'RedundantNullsafeOperator',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceNestedInIssetModeStillReportsItsRightOperand' => [
                'code' => '<?php
                    final class Obj {
                        public int $w = 0;
                        public ?Obj $next = null;
                    }

                    function f(?Obj $a, ?Obj $b): int {
                        return ($a ?? $b->next)->w ?? -1;
                    }',
                'error_message' => 'possibly null variable $b',
            ],
            'coalesceNestedInIssetStillReportsItsRightOperand' => [
                'code' => '<?php
                    final class Obj {
                        public int $w = 0;
                        public ?Obj $next = null;
                    }

                    function f(?Obj $a, ?Obj $b): bool {
                        return isset(($a ?? $b->next)->w);
                    }',
                'error_message' => 'possibly null variable $b',
            ],
            'ternaryInIssetModeStillReportsItsBranches' => [
                'code' => '<?php
                    final class Obj {
                        public int $w = 0;
                        public ?Obj $next = null;
                    }

                    function f(?Obj $a, ?Obj $b): int {
                        return (isset($a) ? $a : $b->next)->w ?? -1;
                    }',
                'error_message' => 'possibly null variable $b',
            ],
            'shortTernaryInIssetModeStillReportsItsElse' => [
                'code' => '<?php
                    final class Obj {
                        public int $w = 0;
                        public ?Obj $next = null;
                    }

                    function f(?Obj $a, ?Obj $b): int {
                        return ($a ?: $b->next)->w ?? -1;
                    }',
                'error_message' => 'possibly null variable $b',
            ],
            'issetOfADocblockPropertyOfANarrowedReceiverIsStillContradictory' => [
                'code' => '<?php
                    final class Post {
                        /** @var string */
                        public $filter = "";
                    }

                    /** @param Post|string|null $post */
                    function f($post = null): void {
                        if (!$post instanceof Post || !isset($post->filter)) {
                            return;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:55',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOfADocblockPropertyOfANonNullReceiverIsStillRedundant' => [
                'code' => '<?php
                    final class Post {
                        /** @var string */
                        public $title = "";

                        public function __isset(string $key): bool
                        {
                            return true;
                        }

                        public function __get(string $key): mixed
                        {
                            return null;
                        }
                    }

                    /** @param Post $post */
                    function f($post): bool {
                        if (isset($post->title)) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }
}
