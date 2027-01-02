<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;

use function array_fill;
use function implode;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class ArrayAssignmentTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testConditionalAssignment(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                if ($b) {
                    $foo["a"] = "hello";
                }',
        );

        $context = new Context();
        $context->vars_in_scope['$b'] = Type::getBool();
        $context->vars_in_scope['$foo'] = Type::getArray();

        $this->analyzeFile('somefile.php', $context);

        $this->assertArrayNotHasKey('$foo[\'a\']', $context->vars_in_scope);
    }

    public function testCallForgetsTheItemUnderAKeyTakenFromASuperglobal(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            <<<'PHP'
                <?php
                function setKey(): void {
                    $_SESSION['k'] = 'other';
                }

                /**
                 * @param array<array-key, string> $a
                 * @return non-empty-string
                 * @psalm-suppress MixedArrayOffset
                 */
                function f(array $a): string {
                    $a[$_SESSION['k']] = 'x';
                    setKey();
                    return $a[$_SESSION['k']];
                }
                PHP,
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('LessSpecificReturnStatement');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCallWritingAnArrayAccessForgetsItsOffsetsWithoutRememberedPropertyAssignments(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            <<<'PHP'
                <?php
                /** @param ArrayObject<string, ?string> $d */
                function viaOffsetSet(ArrayObject $d): void {
                    if ($d["a"] !== null) {
                        $d->offsetSet("a", null);
                        if ($d["a"] === null) {
                            echo "reached";
                        }
                    }
                }
                PHP,
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function providerItemsBeyondMaxShapedArraySize(): iterable
    {
        yield 'keyed items' => [
            '<?php
                $a = ["a" => 1, "b" => "x", "c" => null, "d" => 2.5, "e" => 3];',
            ['$a' => 'array{a: 1, b: \'x\', c: null, ...<\'d\'|\'e\', 3|float(2.5)>}'],
        ];

        yield 'list items' => [
            '<?php
                $a = [1, "x", null, 2.5, 3];',
            ['$a' => 'list{1, \'x\', null, ...<3|float(2.5)>}'],
        ];

        yield 'items of an unpacked iterable' => [
            '<?php
                $a = ["a" => 1, "b" => "x", "c" => null, ...$it, "d" => 2.5, "e" => 3];',
            ['$a' => 'array{a: 1, b: \'x\', c: null, ...<\'d\'|\'e\'|int, 3|float>}'],
        ];

        yield 'items of an unpacked array with a fallback' => [
            '<?php
                $a = ["a" => 1, "b" => "x", "c" => null, "d" => 2.5, ...$map, ...$it];',
            ['$a' => 'array{a: 1|bool, b: \'x\'|bool, c: bool|null, ...<int|string, bool|float>}'],
        ];

        yield 'item of unknown type' => [
            '<?php
                $a = ["a" => 1, "b" => "x", "c" => null, "d" => $mixed, "e" => 3];',
            ['$a' => 'array{a: 1, b: \'x\', c: null, ...<\'d\'|\'e\', 3|mixed>}'],
        ];

        yield 'count of a list of at least more items' => [
            '<?php
                /** @return list<int> */
                function getList(): array {
                    return [];
                }
                $a = getList();
                assert(count($a) >= 65536);
                $b = getList();
                assert(count($b) >= 2);',
            [
                '$a' => 'list{int, int, ...<int>}',
                '$b' => 'list{int, int, ...<int>}',
            ],
        ];

        yield 'count of a list of exactly more items' => [
            '<?php
                /** @return list<int> */
                function getList(): array {
                    return [];
                }
                $a = getList();
                assert(count($a) === 65536);
                $b = getList();
                assert(count($b) === 2);',
            [
                '$a' => 'list{int, int, ...<int>}',
                '$b' => 'list{int, int}',
            ],
        ];

        yield 'count of a list of fewer items' => [
            '<?php
                /** @return list<int> */
                function getList(): array {
                    return [];
                }
                $a = getList();
                assert(count($a) < 65536);
                $b = getList();
                assert(count($b) < 3);',
            [
                '$a' => 'list<int>',
                '$b' => 'list{0?: int, 1?: int}',
            ],
        ];

        yield 'count of a list shape longer than the limit' => [
            '<?php
                /** @return list{int, int, int, ...<int>} */
                function getList(): array {
                    return [1, 2, 3];
                }
                $a = getList();
                assert(count($a) >= 5);
                $b = getList();
                assert(count($b) === 5);',
            [
                '$a' => 'list{int, int, int, ...<int>}',
                '$b' => 'list{int, int, int, ...<int>}',
            ],
        ];

        yield 'constants' => [
            '<?php
                class C {
                    const A = ["a" => 1, "b" => "x", "c" => null, "d" => 2.5, "e" => 3];
                    const B = [1, "x", null, 2.5, 3];
                    const M = ["a" => 1, "b" => "x", "c" => null, "d" => 2.5, "e" => 3.5];
                    const U = [...self::B, ...self::M, "z" => true];
                    const W = [...[], ...self::M, 5 => "v", 6 => "w", 7 => "u", 8 => 1.5, "k" . "x" => 9];
                }
                $a = C::A;
                $b = C::B;
                $u = C::U;
                $w = C::W;',
            [
                '$a' => 'non-empty-array<\'a\'|\'b\'|\'c\'|\'d\'|\'e\', \'x\'|1|3|float(2.5)|null>',
                '$b' => 'non-empty-list<\'x\'|1|3|float(2.5)|null>',
                '$u' => 'non-empty-array<\'a\'|\'b\'|\'c\'|\'d\'|\'e\'|\'z\'|int, \'x\'|1|3|float(2.5)|float(3.5)|null|true>',
                '$w' => 'non-empty-array<\'a\'|\'b\'|\'c\'|\'d\'|\'e\'|\'kx\'|5|6|7|8, \'u\'|\'v\'|\'w\'|\'x\'|1|9|float(1.5)|float(2.5)|float(3.5)|null>',
            ],
        ];

        yield 'constantsSpreadBesideAnotherClassConstant' => [
            '<?php
                class A {
                    const TYPE = "smm";
                }
                class C {
                    const M = ["a" => 1, "b" => "x", "c" => null, "d" => 2.5, "e" => 3.5];
                    const T = [...self::M, "type" => A::TYPE];
                    const K = [...self::M, A::TYPE . "_count" => 9];
                }
                $t = C::T;
                $k = C::K;',
            [
                '$t' => 'non-empty-array<\'a\'|\'b\'|\'c\'|\'d\'|\'e\'|\'type\', \'smm\'|\'x\'|1|float(2.5)|float(3.5)|null>',
                '$k' => 'non-empty-array<\'a\'|\'b\'|\'c\'|\'d\'|\'e\'|\'smm_count\', \'x\'|1|9|float(2.5)|float(3.5)|null>',
            ],
        ];

        yield 'constantsWithAValueDeclaredLater' => [
            '<?php
                class C {
                    const ITEMS = [1, 2, 3, self::LATER];
                    const KEYED = ["a" => 1, "b" => 2, "c" => 3, "d" => self::LATER];
                    const SUM = self::ITEMS + ["k" => self::LATER];
                    const LATER = "z";
                }
                $items = C::ITEMS;
                $keyed = C::KEYED;
                $sum = C::SUM;',
            [
                '$items' => 'non-empty-list<\'z\'|1|2|3>',
                '$keyed' => 'non-empty-array<\'a\'|\'b\'|\'c\'|\'d\', \'z\'|1|2|3>',
                '$sum' => 'array{0: \'z\'|1|2|3, k: \'z\', ...<int<0, max>, \'z\'|1|2|3>}',
            ],
        ];
    }

    /**
     * @param array<string, string> $expected_types
     */
    #[DataProvider('providerItemsBeyondMaxShapedArraySize')]
    public function testItemsBeyondMaxShapedArraySize(string $code, array $expected_types): void
    {
        $this->testConfig->max_shaped_array_size = 2;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->addFile('somefile.php', $code);

        $context = new Context();
        $context->vars_in_scope['$it'] = Type::parseString('iterable<int, float>');
        $context->vars_in_scope['$map'] = Type::parseString('iterable<string, bool>');
        $context->vars_in_scope['$mixed'] = Type::getMixed();

        $this->analyzeFile('somefile.php', $context);

        $actual_types = [];
        foreach ($expected_types as $var_id => $_) {
            $actual_types[$var_id] = $context->vars_in_scope[$var_id]->getId();
        }

        $this->assertSame($expected_types, $actual_types);
    }

    public function testItemSetAfterAnUnpackedShapePastTheSizeLimitReplacesItsKey(): void
    {
        $this->project_analyzer->getConfig()->max_shaped_array_size = 1;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array{a?: int, b: int, c: int} $shape */
                function set(array $shape): string {
                    return [...$shape, "a" => "x"]["a"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUnpackOfAStringKeyBeforePhp81IsReportedOnlyAsUnsupported(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = [...["x" => 1], "x" => 2];',
        );

        $this->analyzeFile($file_path, new Context());

        $messages = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $messages[] = $issue->type . ': ' . $issue->message;
        }

        $this->assertSame(['DuplicateArrayKey: String keys are not supported in unpacked arrays'], $messages);
    }

    /**
     * Where a possibly undefined offset is read, the narrowing also tells whether it is set. Suppressing
     * PossiblyUndefinedArrayOffset makes the read assume the offset is set, so these run with the issues reported.
     *
     * @param list<string> $expected_traces
     */
    #[DataProvider('providerNarrowingAnOffsetOfAPossiblyUndefinedOffset')]
    public function testNarrowingAnOffsetOfAPossiblyUndefinedOffset(string $code, array $expected_traces): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $traces = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'Trace') {
                $traces[] = $issue->message;
            }
        }

        $this->assertSame($expected_traces, $traces);
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerNarrowingAnOffsetOfAPossiblyUndefinedOffset(): iterable
    {
        yield 'identical' => [
            '<?php
                /** @param array{a?: array{k: string, n: int}} $t */
                function f(array $t): void {
                    if ($t["a"]["k"] === "") {
                        /** @psalm-trace $t */;
                    } else {
                        /** @psalm-trace $t */;
                    }
                }',
            [
                '$t: array{a: array{k: \'\', n: int}}',
                '$t: array{a?: array{k: non-empty-string, n: int}}',
            ],
        ];

        yield 'not identical' => [
            '<?php
                /** @param array{a?: array{k: string, n: int}} $t */
                function f(array $t): void {
                    if ($t["a"]["k"] !== "") {
                        /** @psalm-trace $t */;
                    } else {
                        /** @psalm-trace $t */;
                    }
                }',
            [
                '$t: array{a?: array{k: non-empty-string, n: int}}',
                '$t: array{a: array{k: \'\', n: int}}',
            ],
        ];

        yield 'not identical, list item' => [
            '<?php
                /** @param array{0: string, 1: int} $u */
                function f(array $u): void {
                    $t = [$u];
                    if (rand(0, 1)) {
                        $t[] = $u;
                    }
                    if ($t[1][0] !== "") {
                        /** @psalm-trace $t */;
                    }
                }',
            ['$t: list{0: array{0: string, 1: int}, 1?: array{0: non-empty-string, 1: int}}'],
        ];

        yield 'identical to null' => [
            '<?php
                /** @param array{a?: array{k: string, n: int}} $t */
                function f(array $t): void {
                    if ($t["a"]["k"] === null) {
                        /** @psalm-trace $t */;
                    } else {
                        /** @psalm-trace $t */;
                    }
                }',
            [
                '$t: array{a?: array{k: string, n: int}}',
                '$t: array{a: array{k: string, n: int}}',
            ],
        ];

        yield 'identical to null, nullable offset' => [
            '<?php
                /** @param array{a?: array{k: ?string, n: int}} $t */
                function f(array $t): void {
                    if ($t["a"]["k"] === null) {
                        /** @psalm-trace $t */;
                    } else {
                        /** @psalm-trace $t */;
                    }
                }',
            [
                '$t: array{a?: array{k: null, n: int}}',
                '$t: array{a: array{k: string, n: int}}',
            ],
        ];

        yield 'isset' => [
            '<?php
                /** @param array{a?: array{k: string, n: int}} $t */
                function f(array $t): void {
                    if (isset($t["a"]["k"])) {
                        /** @psalm-trace $t */;
                    } else {
                        /** @psalm-trace $t */;
                    }
                }',
            [
                '$t: array{a: array{k: string, n: int}}',
                '$t: array{a?: array{k: string, n: int}}',
            ],
        ];

        yield 'not identical, single level' => [
            '<?php
                /** @param array{k?: string} $t */
                function f(array $t): void {
                    if ($t["k"] !== "") {
                        /** @psalm-trace $t */;
                    }
                }',
            ['$t: array{k?: non-empty-string}'],
        ];

        yield 'identical to null, single level nullable offset' => [
            '<?php
                /** @param array{k?: ?string} $t */
                function f(array $t): void {
                    if ($t["k"] === null) {
                        /** @psalm-trace $t */;
                    } else {
                        /** @psalm-trace $t */;
                    }
                }',
            [
                '$t: array{k?: null}',
                '$t: array{k: string}',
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
            'nestedWriteUnderOneOfSeveralKeysWritesTheItemOfEachKey' => [
                'code' => '<?php
                    $k = rand(0, 1) ? "a" : "x";

                    $lists = ["a" => [1]];
                    $lists[$k][] = 2;

                    $shapes = ["a" => ["z" => 1]];
                    $shapes[$k]["y"] = 2;

                    $overwritten = ["a" => ["z" => 1]];
                    $overwritten[$k]["z"] = "s";

                    $i = rand(0, 1) ? 0 : 1;
                    $indexed = [[1]];
                    $indexed[$i][] = 2;',
                'assertions' => [
                    '$lists===' => 'array{a: list{1|2, ...<2>}, x?: non-empty-list<2>}',
                    '$shapes===' => 'array{a: array{y?: 2, z: 1}, x?: array{y: 2}}',
                    '$overwritten===' => "array{a: array{z: 's'|1}, x?: array{z: 's'}}",
                    '$indexed===' => 'list{0: list{1|2, ...<2>}, 1?: non-empty-list<2>}',
                ],
            ],
            'nestedWriteUnderOneOfSeveralKeysAShapeWithAMixedFallbackDoesNotList' => [
                'code' => '<?php
                    /**
                     * @param array{cases: int, ...} $open
                     * @param array{cases: int, ...<string, float>} $floats
                     */
                    function f(array $open, array $floats): void {
                        $section = rand(0, 1) ? "thead" : "tbody";
                        $open[$section]["height"] = 0;
                        $item = $open[$section];
                        $open[$section]["tr"][] = 5;
                        $floats[$section]["height"] = 0;
                        /** @psalm-check-type-exact $item = mixed */;
                        /** @psalm-check-type-exact $floats = array{cases: int, tbody?: array{height: 0}|float, thead?: array{height: 0}|float, ...<string, float>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment', 'MixedAssignment'],
            ],
            'readUnderOneOfSeveralKeysAfterAWriteToAShapeWithAMixedFallback' => [
                'code' => '<?php
                    function f(array $table): int {
                        $table["cases"] = 1;
                        $section = rand(0, 1) ? "thead" : "tbody";
                        $table[$section]["height"] = 0;

                        return count($table[$section]["tr"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment', 'MixedArrayAccess', 'MixedArgument'],
            ],
            'loopWritingBelowEachLiteralKeyWritesAllOfThem' => [
                'code' => '<?php
                    /** @return array{a: array{n: int}, b: array{n: int}} */
                    function counters(): array {
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            $r[$k]["n"] = 1;
                        }
                        return $r;
                    }',
            ],
            'nestedWriteToAListOffsetOfAPropertyAfterAssertIsset' => [
                'code' => '<?php
                    final class Collection {
                        /** @param list<array{id: int, name: string}> $list */
                        public function __construct(public array $list) {}

                        public function updateName(int $index, string $name): void {
                            assert(isset($this->list[$index]));
                            $this->list[$index]["name"] = $name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedWriteOfAnEmptyArrayLeavesTheOtherItemsPossiblyEmpty' => [
                'code' => '<?php
                    /** @param array<string, array<string, non-empty-list<int>>> $a */
                    function twoLevels(array $a, string $k, string $j): void {
                        $a[$k][$j] = [];
                        /** @psalm-check-type-exact $a = non-empty-array<string, array<string, list<int>>> */;
                        foreach ($a as $m) {
                            foreach ($m as $l) {
                                if ($l === []) {
                                    echo "empty";
                                }
                            }
                        }
                    }

                    /** @param array<string, array<string, array<string, non-empty-list<int>>>> $a */
                    function threeLevels(array $a, string $k, string $j, string $i): void {
                        $a[$k][$j][$i] = [];
                        /** @psalm-check-type-exact $a = non-empty-array<string, array<string, array<string, list<int>>>> */;
                    }

                    /** @param array<string, list<non-empty-list<int>>> $a */
                    function appended(array $a, string $k): void {
                        $a[$k][] = [];
                        /** @psalm-check-type-exact $a = non-empty-array<string, list<list<int>>> */;
                    }

                    /** @param array<string, array{lit: non-empty-list<int>, o: int}> $a */
                    function shapeKey(array $a, string $k): void {
                        $a[$k]["lit"] = [];
                        /** @psalm-check-type-exact $a = non-empty-array<string, array{lit: list<int>, o: int}> */;
                    }

                    /**
                     * @param array{x: array<string, non-empty-list<int>>, ...<string, array<string, non-empty-list<int>>>} $a
                     */
                    function unsealedShape(array $a, string $k, string $j): void {
                        $a[$k][$j] = [];
                        /** @psalm-check-type-exact $a = array{x: array<string, list<int>>, ...<string, array<string, list<int>>>} */;
                    }

                    /** @param array<string, array<string, non-empty-list<int>>> $a */
                    function nonEmptyWrite(array $a, string $k, string $j): void {
                        $a[$k][$j] = [1];
                        /** @psalm-check-type-exact $a = non-empty-array<string, array<string, non-empty-list<int>>> */;
                    }',
            ],
            'nestedWriteToAListOffsetAfterIsset' => [
                'code' => '<?php
                    /**
                     * @param list<array{id: int, name: string}> $list
                     * @return list<array{id: int, name: string}>
                     */
                    function renameItem(array $list, int $index, string $name): array {
                        if (isset($list[$index])) {
                            $list[$index]["name"] = $name;
                        }
                        return $list;
                    }',
            ],
            'nestedWriteToAListOffsetAfterArrayKeyExists' => [
                'code' => '<?php
                    /**
                     * @param list<array{id: int, name: string}> $list
                     * @return list<array{id: int, name: string}>
                     */
                    function renameItem(array $list, int $index, string $name): array {
                        if (array_key_exists($index, $list)) {
                            $list[$index]["name"] = $name;
                        }
                        return $list;
                    }',
            ],
            'nestedWriteToAListOffsetOfAListOffsetAfterIsset' => [
                'code' => '<?php
                    /**
                     * @param list<array{id: int, tags: list<array{t: string}>}> $list
                     * @return list<array{id: int, tags: list<array{t: string}>}>
                     */
                    function retag(array $list, int $i, int $j): array {
                        if (isset($list[$i]["tags"][$j])) {
                            $list[$i]["tags"][$j]["t"] = "x";
                        }
                        return $list;
                    }',
            ],
            'itemWrittenToAnUndefinedVariableCreatesTheArray' => [
                'code' => '<?php
                    $list[] = "example";
                    $keyed["k"] = 1;
                    $nested["a"][] = 1;
                    [$destructured[]] = [5];',
                'assertions' => [
                    '$list===' => "list{'example'}",
                    '$keyed===' => 'array{k: 1}',
                    '$nested===' => 'array{a: non-empty-list<1>}',
                    '$destructured===' => 'list{5}',
                ],
            ],
            'itemWrittenToAPossiblyUndefinedVariableCreatesTheArrayWhereItIsNot' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $list = ["x"];
                    }
                    $list[] = "y";

                    try {
                        $tried = [1];
                        throw new Exception();
                    } catch (Exception $_e) {
                    }
                    $tried[] = 2;',
                'assertions' => [
                    '$list===' => "list{0: 'x'|'y', 1?: 'y'}",
                    '$tried===' => 'list{0: 1|2, 1?: 2}',
                ],
            ],
            'implicitKeyAfterANegativeKeyFollowsItFromPhp80' => [
                'code' => '<?php
                    $after_negative = [-42 => "x", "y"];
                    $after_string_key = ["k" => 1, -5 => 2, 3];
                    $smaller_negative_after = [-10 => "a", -20 => "b", "c"];
                    $minus_one_first = [-1 => "a", -5 => "b", "c"];
                    $implicit_first = ["a", -10 => "b", "c"];
                    $positive_before = [5 => "a", -10 => "b", "c"];
                    $consecutive_negatives = [-3 => "a", -2 => "b", "c"];
                    $unpacked = [-3 => "a", ...[1, 2]];',
                'assertions' => [
                    '$after_negative===' => 'array{-41: \'y\', -42: \'x\'}',
                    '$after_string_key===' => 'array{-4: 3, -5: 2, k: 1}',
                    '$smaller_negative_after===' => 'array{-10: \'a\', -20: \'b\', -9: \'c\'}',
                    '$minus_one_first===' => 'array{-1: \'a\', -5: \'b\', 0: \'c\'}',
                    '$implicit_first===' => 'array{-10: \'b\', 0: \'a\', 1: \'c\'}',
                    '$positive_before===' => 'array{-10: \'b\', 5: \'a\', 6: \'c\'}',
                    '$consecutive_negatives===' => 'array{-1: \'c\', -2: \'b\', -3: \'a\'}',
                    '$unpacked===' => 'array{-1: 2, -2: 1, -3: \'a\'}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implicitKeyAfterANegativeKeyIsZeroBeforePhp80' => [
                'code' => '<?php
                    $after_negative = [-42 => "x", "y"];
                    $after_string_key = ["k" => 1, -5 => 2, 3];
                    $smaller_negative_after = [-10 => "a", -20 => "b", "c"];
                    $minus_one_first = [-1 => "a", -5 => "b", "c"];
                    $implicit_first = ["a", -10 => "b", "c"];
                    $positive_before = [5 => "a", -10 => "b", "c"];
                    $consecutive_negatives = [-3 => "a", -2 => "b", "c"];
                    $unpacked = [-3 => "a", ...[1, 2]];',
                'assertions' => [
                    '$after_negative===' => 'array{-42: \'x\', 0: \'y\'}',
                    '$after_string_key===' => 'array{-5: 2, 0: 3, k: 1}',
                    '$smaller_negative_after===' => 'array{-10: \'a\', -20: \'b\', 0: \'c\'}',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'implicitKeyAfterANegativeKeyOfAClassConstantFollowsItFromPhp80' => [
                'code' => '<?php
                    class C {
                        const A = [-42 => "x", "y"];
                        const B = [-3 => "a", ...[1, 2]];
                        const D = ["k" => 1, -5 => 2, 3];
                    }
                    $a = C::A;
                    $b = C::B;
                    $d = C::D;',
                'assertions' => [
                    '$a===' => 'array{-41: \'y\', -42: \'x\'}',
                    '$b===' => 'array{-1: 2, -2: 1, -3: \'a\'}',
                    '$d===' => 'array{-4: 3, -5: 2, k: 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implicitKeyAfterANegativeKeyOfAClassConstantIsZeroBeforePhp80' => [
                'code' => '<?php
                    class C {
                        const A = [-42 => "x", "y"];
                        const D = ["k" => 1, -5 => 2, 3];
                    }
                    $a = C::A;
                    $d = C::D;',
                'assertions' => [
                    '$a===' => 'array{-42: \'x\', 0: \'y\'}',
                    '$d===' => 'array{-5: 2, 0: 3, k: 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'writeUnderATemplateKeyWithASingleLiteralBoundIsAWriteUnderThatKey' => [
                'code' => '<?php
                    /**
                     * @template T of \'a\'
                     * @param T $k
                     */
                    function single(string $k): void {
                        $a = [\'a\' => 1, \'b\' => 2];
                        $a[$k] = 3;
                        /** @psalm-check-type-exact $a = array{a: 3, b: 2} */;
                    }

                    /**
                     * @template T of 1
                     * @param T $k
                     */
                    function singleInt(int $k): void {
                        $a = [1 => \'x\', 2 => \'y\'];
                        $a[$k] = \'z\';
                        /** @psalm-check-type-exact $a = array{1: \'z\', 2: \'y\'} */;
                    }

                    /**
                     * @template T of \'a\'
                     * @template U of T
                     * @param U $k
                     */
                    function nested(string $k): void {
                        $a = [\'a\' => 1, \'b\' => 2];
                        $a[$k] = 3;
                        /** @psalm-check-type-exact $a = array{a: 3, b: 2} */;
                    }

                    /**
                     * @template T of \'a\'|\'b\'
                     * @param T $k
                     */
                    function union(string $k): void {
                        $a = [\'a\' => 1, \'b\' => 2];
                        $a[$k] = 3;
                        $b = $a[\'b\'];
                        /** @psalm-check-type-exact $b = 2|3 */;
                    }

                    /**
                     * @template T of string
                     * @param T $k
                     */
                    function nonLiteral(string $k): void {
                        $a = [\'a\' => 1, \'b\' => 2];
                        $a[$k] = 3;
                        $b = $a[\'b\'];
                        /** @psalm-check-type-exact $b = 2|3 */;
                    }',
            ],
            'nestedWriteUnderAListedKeyOfAShapeWithAMixedFallback' => [
                'code' => '<?php
                    /** @param array{meta: array<string, string>, ...} $payload */
                    function addId(array $payload): array {
                        $payload["meta"]["id"] = "foo";
                        /** @psalm-check-type-exact $payload = array{meta: array{id: \'foo\', ...<string, string>}, ...<array-key, mixed>} */;

                        return $payload;
                    }

                    /** @param array{blocks: list<int>, ...<string, mixed>} $document */
                    function addBlock(array $document): array {
                        $document["blocks"][] = 1;
                        /** @psalm-check-type-exact $document = array{blocks: non-empty-list<int>, ...<string, mixed>} */;

                        return $document;
                    }',
            ],
            'foreachWritingBackUnderItsKeysKeepsTheListShape' => [
                'code' => '<?php
                    /** @param list{int, int} $l */
                    function f(array $l): void {
                        foreach ($l as $i => $v) {
                            $l[$i] = (string) $v;
                        }
                        /** @psalm-check-type-exact $l = list{decimal-int-string|int, decimal-int-string|int} */;
                    }',
            ],
            'foreachWritingBackUnderItsKeysConditionallyKeepsTheListShape' => [
                'code' => '<?php
                    /** @param list{int, int} $l */
                    function f(array $l, bool $c): void {
                        foreach ($l as $i => $v) {
                            if ($c) {
                                $l[$i] = $v + 1;
                            }
                        }
                        /** @psalm-check-type-exact $l = list{int, int} */;
                    }',
            ],
            'foreachWritingBackUnderItsKeysKeepsNestedListShapes' => [
                'code' => '<?php
                    /** @param list{list{int}, list{int}} $l */
                    function f(array $l): void {
                        foreach ($l as $i => $_) {
                            $l[$i][0] = "x";
                        }
                        /** @psalm-check-type-exact $l = list{list{"x"|int}, list{"x"|int}} */;
                    }',
            ],
            'foreachWritingUnderTheKeysOfAnotherListMayAddItems' => [
                'code' => '<?php
                    /**
                     * @param list{int, int, int} $a
                     * @param list{int, int} $l
                     */
                    function f(array $a, array $l): void {
                        foreach ($a as $i => $_) {
                            $l[$i] = "x";
                        }
                        /** @psalm-check-type-exact $l = non-empty-array<int<0, 2>, "x"|int> */;
                    }',
            ],
            'writeUnderTheLastKeyOfAListKeepsItsShape' => [
                'code' => '<?php
                    /** @param list{int, int} $l */
                    function f(array $l): void {
                        $l[array_key_last($l)] = "x";
                        /** @psalm-check-type-exact $l = list{"x"|int, "x"|int} */;
                    }',
            ],
            'writeUnderAnIntRangeOfTheItemsOfAListKeepsItsShape' => [
                'code' => '<?php
                    /**
                     * @param list{int, int} $l
                     * @param int<0, 1> $i
                     */
                    function f(array $l, int $i): void {
                        $l[$i] = "x";
                        /** @psalm-check-type-exact $l = list{"x"|int, "x"|int} */;
                    }',
            ],
            'writeUnderAnIntRangeOfSomeItemsLeavesTheOthers' => [
                'code' => '<?php
                    /**
                     * @param array{0: int, 1: int, 2: int} $l
                     * @param int<0, 1> $i
                     */
                    function f(array $l, int $i): void {
                        $l[$i] = "x";
                        /** @psalm-check-type-exact $l = array{0: "x"|int, 1: "x"|int, 2: int} */;
                    }',
            ],
            'writeUnderAnIntRangeOfAnOptionalItemOfAListMayMakeItNoList' => [
                'code' => '<?php
                    /**
                     * @param list{0: int, 1?: int} $l
                     * @param int<0, 1> $i
                     */
                    function f(array $l, int $i): void {
                        $l[$i] = "x";
                        /** @psalm-check-type-exact $l = non-empty-array<int<0, 1>, "x"|int> */;
                    }',
            ],
            'valueIsKeptWhereTheOffsetIsAPropertyAnInterfaceCannotHave' => [
                'code' => '<?php
                    interface Translation {
                        public function save(): void;
                    }

                    /** @var Translation $t */
                    $t = $_GET["x"];
                    $byId = [];
                    $byId[$t->id] = $t;

                    foreach ($byId as $translation) {
                        $translation->save();
                    }',
                'assertions' => [
                    '$byId===' => 'non-empty-array<array-key, Translation>',
                ],
                'ignored_issues' => ['NoInterfaceProperties', 'MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'valueIsKeptWhereTheOffsetIsACallOfAMethodAnInterfaceDoesNotHave' => [
                'code' => '<?php
                    interface Translation {
                        public function save(): void;
                    }

                    /** @param list<Translation> $ts */
                    function f(array $ts): void {
                        $a = [];
                        foreach ($ts as $t) {
                            $a[$t->missing()] = $t;
                        }

                        foreach ($a as $x) {
                            $x->save();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedInterfaceMethod', 'MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'valueIsKeptWhereTheOffsetIsAStaticPropertyThatDoesNotExist' => [
                'code' => '<?php
                    interface Translation {
                        public function save(): void;
                    }

                    final class Holder {}

                    /** @param list<Translation> $ts */
                    function f(array $ts): void {
                        $b = [];
                        foreach ($ts as $t) {
                            $b[Holder::$missing] = $t;
                        }

                        foreach ($b as $x) {
                            $x->save();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedPropertyFetch', 'MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'valueIsKeptWhereTheNestedOffsetIsAPropertyAnInterfaceCannotHave' => [
                'code' => '<?php
                    interface Translation {
                        public function save(): void;
                    }

                    /** @param list<Translation> $ts */
                    function f(array $ts): void {
                        $byId = [];
                        foreach ($ts as $t) {
                            $byId[$t->id][] = $t;
                        }

                        foreach ($byId as $group) {
                            foreach ($group as $x) {
                                $x->save();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['NoInterfaceProperties', 'MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'valueIsKeptWhereTheOffsetIsAPropertyOfANonObject' => [
                'code' => '<?php
                    /** @var string $s */
                    $s = $_GET["x"];
                    $byId = [];
                    $byId[$s->id] = 1;',
                'assertions' => [
                    '$byId===' => 'non-empty-array<array-key, 1>',
                ],
                'ignored_issues' => ['InvalidPropertyFetch', 'MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'valueIsKeptWhereTheOffsetIsAPropertyOfNull' => [
                'code' => '<?php
                    $n = null;
                    $byId = [];
                    $byId[$n->id] = 1;',
                'assertions' => [
                    '$byId===' => "array{'': 1}",
                ],
                'ignored_issues' => ['NullPropertyFetch', 'NullArrayOffset'],
                'php_version' => '8.1',
            ],
            'writeUnderAnExistingOffsetOfAListKeepsItNonEmpty' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, int $k): void {
                        if (isset($l[$k])) {
                            $l[$k] = 5;
                            /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        }
                    }',
            ],
            'writeUnderAnIntRangeUpToTheLargestIntEnds' => [
                'code' => '<?php
                    /**
                     * @param array{0: int, 1: int} $l
                     * @param int<9223372036854775806, 9223372036854775807> $i
                     */
                    function f(array $l, int $i): array {
                        $l[$i] = "x";
                        return $l;
                    }',
            ],
            'writeUnderAnIntRangeOfOptionalItemsLeavesTheArrayNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param array{0?: int, 1?: int} $l
                     * @param int<0, 1> $i
                     */
                    function f(array $l, int $i): void {
                        $l[$i] = "x";
                        /** @psalm-check-type-exact $l = non-empty-array<int<0, 1>, "x"|int> */;
                    }',
            ],
            'namedSpreadOfAShapeWrittenUnderAnUnknownKeyMayPassAnyParameter' => [
                'code' => '<?php
                    /** @param Closure(int $mapper, mixed $from): mixed $c */
                    function call(Closure $c, mixed $from, string $name): mixed {
                        $data = ["from" => $from];
                        $data[$name] = 1;
                        return $c(...$data);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'namedSpreadOfAnUnsealedShapeMayPassAnyParameter' => [
                'code' => '<?php
                    /** @param array{from: mixed, ...<string, mixed>} $data */
                    function declared(array $data): void {
                        named(...$data);
                    }

                    function named(int $mapper, mixed $from): void {}',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'writeUnderATemplateKeyMayReachEveryItemOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @param K $k
                     */
                    function overwrite($k): void {
                        $a = ["a" => 1, 0 => 2];
                        $a[$k] = "v";
                        /** @psalm-check-type-exact $a = array{0: "v"|2, a: "v"|1, ...<K, "v">} */;
                    }',
            ],
            'writeUnderATemplateKeyBoundedByLiteralsMayLeaveAKeyTheShapeLacksUnset' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     */
                    function write(string $k): void {
                        $none = ["z" => 1];
                        $none[$k] = 2;
                        /** @psalm-check-type-exact $none = array{a?: 2, b?: 2, z: 1|2, ...<K, 2>} */;

                        $one = ["a" => 1];
                        $one[$k] = 2;
                        /** @psalm-check-type-exact $one = array{a: 1|2, b?: 2, ...<K, 2>} */;

                        $nested = ["z" => ["i" => 1]];
                        $nested[$k]["i"] = 2;
                        /** @psalm-check-type-exact $nested = array{a?: array{i: 2}, b?: array{i: 2}, z: array{i: 1|2}, ...<K, array{i: 2}>} */;
                    }',
            ],
            'writeUnderALiteralKeyKeepsTheOffsetsOfOtherLiteralKeysAndForgetsTheSameKey' => [
                'code' => '<?php
                    $a = [];
                    $a["x"] = 1;
                    $a["y"] = "b";
                    $a["01"] = true;
                    $a[1] = 2.5;
                    $a["1"] = "s";
                    $a[-1] = null;
                    $kept = $a["x"];
                    $kept2 = $a["01"];
                    $same = $a[1];
                    $same2 = $a["1"];',
                'assertions' => [
                    '$kept===' => '1',
                    '$kept2===' => 'true',
                    '$same===' => "'s'",
                    '$same2===' => "'s'",
                ],
            ],
            'writeUnderAStringKeyMayReachTheIntKeyOfItsDecimalString' => [
                'code' => '<?php
                    /**
                     * @return array{0: int, a: int}
                     */
                    function shape(): array {
                        return [0 => 1, "a" => 2];
                    }

                    function numberedKey(): string {
                        return "0";
                    }

                    /** @var class-string $class */
                    $class = stdClass::class;
                    $s = numberedKey();
                    $any = shape();
                    $any[$s] = "v";
                    $byClass = shape();
                    $byClass[$class] = "v";',
                'assertions' => [
                    '$any===' => "array{0: 'v'|int, a: 'v'|int, ...<string, 'v'>}",
                    '$byClass===' => "array{0: int, a: 'v'|int, ...<class-string, 'v'>}",
                ],
            ],
            'nestedWriteUnderAnUnknownKeyLeavesTheItemsThatCannotHoldItAsTheyWere' => [
                'code' => '<?php
                    /** @param array{name: string, options: array<string, int>} $user */
                    function name(array $user, string $key): string {
                        $user[$key]["done"] = 1;

                        return $user["name"];
                    }

                    function page(string $region): int {
                        $page = ["#type" => "page", "#attached" => ["library" => ["block"]]];
                        $page[$region]["#type"] = "inline";
                        $page["#attached"]["top"] = ["x"];

                        return count($page);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'nestedWriteUnderAnUnknownKeyOfAShapeKeepsTheTypesOfItsScalarItems' => [
                'code' => '<?php
                    /** @var array{name: string, options: array<string, int>} $user */
                    $user = unserialize("");
                    $key = uniqid();
                    $user[$key]["done"] = 1;
                ',
                'assertions' => [
                    '$user===' => 'array{name: string, options: array<string, int>, ...<non-empty-string, array{done: 1, ...<string, int>}>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'nestedWriteOfAStringOffsetUnderAnUnknownKeyChangesTheStringItem' => [
                'code' => '<?php
                    /** @param array{name: \'abc\', options: array<int, string>} $a */
                    function literal(array $a, string $k): bool {
                        $a[$k][0] = "x";

                        return $a["name"] === "xbc";
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'twoNestedWritesUnderTheSameUnknownKeyLeaveTheItemsThatCannotHoldThemAsTheyWere' => [
                'code' => '<?php
                    /** @var array{name: string, options: array<string, int>} $user */
                    $user = unserialize("");
                    $key = uniqid();
                    $user[$key]["done"] = 1;
                    $user[$key]["other"] = 2;
                    $name = $user["name"];
                ',
                'assertions' => [
                    '$name===' => 'string',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'nestedWriteUnderAnUnknownKeyOfAShapeKeepsTheItemsPhpMakesAnArrayOf' => [
                'code' => '<?php
                    /** @var array{k: false, name: string} $false */
                    $false = unserialize("");
                    /** @var array{k: bool, name: string} $bool */
                    $bool = unserialize("");
                    /** @var array{k: true, name: string} $true */
                    $true = unserialize("");
                    $key = uniqid();
                    $false[$key]["done"] = 1;
                    $bool[$key]["done"] = 1;
                    $true[$key]["done"] = 1;
                ',
                'assertions' => [
                    '$false===' => 'array{k: array{done: 1}|false, name: string, ...<non-empty-string, array{done: 1}|false>}',
                    '$bool===' => 'array{k: array{done: 1}|bool, name: string, ...<non-empty-string, array{done: 1}|bool>}',
                    '$true===' => 'array{k: true, name: string, ...<non-empty-string, array{done: 1}>}',
                ],
                'ignored_issues' => [
                    'InvalidArrayOffset',
                    'PossiblyInvalidArrayOffset',
                    'PossiblyInvalidArrayAssignment',
                    'InvalidArrayAssignment',
                ],
            ],
            'nestedWriteUnderAnUnknownKeyBelowOneOfSeveralKeysWritesTheItemOfEachKey' => [
                'code' => '<?php
                    /** @var array{a: array{n: int}, b: array{n: int}} $m */
                    $m = unserialize("");
                    $k = rand() ? "a" : "b";
                    $u = uniqid();
                    $m[$k][$u]["done"] = 1;
                ',
                'assertions' => [
                    '$m===' => 'array{a: array{n: int, ...<non-empty-string, array{done: 1}>}, b: array{n: int, ...<non-empty-string, array{done: 1}>}}',
                ],
                'ignored_issues' => [
                    'InvalidArrayAssignment',
                    'PossiblyInvalidArrayOffset',
                ],
            ],
            'unsetBelowOneOfSeveralKeysMakesTheItemOptionalUnderEachKeyTheShapeHas' => [
                'code' => '<?php
                    /** @var array{a: array{x: int, y: int}} $one */
                    $one = unserialize("");
                    /** @var array{a: array{x: int, y: int}, b: array{x: int, y: int}} $both */
                    $both = unserialize("");
                    $k = rand() ? "a" : "b";
                    unset($one[$k]["x"], $both[$k]["x"]);
                ',
                'assertions' => [
                    '$one===' => 'array{a: array{x?: int, y: int}}',
                    '$both===' => 'array{a: array{x?: int, y: int}, b: array{x?: int, y: int}}',
                ],
            ],
            'writeUnderAnUnknownKeyKeepsTheItemsTheKeyCantBe' => [
                'code' => '<?php
                    /**
                     * @param array{expired: string, ...<int, list<int>>} $data
                     * @param list<int> $ids
                     * @return array{expired: string, ...<int, list<int>>}
                     */
                    function setData(array $data, int $id, array $ids): array {
                        $data[$id] = $ids;
                        $data["expired"] = date("Y-m-d");
                        return $data;
                    }

                    /** @var array{0: string, name: string, ...<int, bool>} $mixedKeys */
                    $mixedKeys[rand(0, 9)] = true;

                    /** @var array{a: int} $sealed */
                    $sealed["k" . rand()] = "v";

                    /** @var array{a: int} $numericKey */
                    $numericKey[(string) rand(0, PHP_INT_MAX)] = "v";

                    /** @var array{name?: string, ...<int, bool>} $possiblyEmpty */
                    $possiblyEmpty[rand(0, 9)] = true;

                    /** @var array{a?: mixed, b: int, ...<string, mixed>} $optionalMixed */
                    $optionalMixed["k" . rand()] = [1];

                    /** @var array{0: int, 1: bool, 2: string, ...<int<3, max>, mixed>} $appended */
                    $appended[] = "a";

                    /** @var array{a: int} $sealedAppended */
                    $sealedAppended[] = "v";',
                'assertions' => [
                    '$mixedKeys===' => 'array{0: string|true, name: string, ...<int, bool>}',
                    '$sealed===' => 'array{a: \'v\'|int, ...<lowercase-string&non-falsy-string, \'v\'>}',
                    '$numericKey===' => 'array{a: int, ...<int, \'v\'>}',
                    '$possiblyEmpty===' => 'non-empty-array<\'name\'|int, bool|string>',
                    '$optionalMixed===' => 'array{a?: list{1}|mixed, b: int|list{1}, ...<string, list{1}|mixed>}',
                    '$appended===' => 'array{0: int, 1: bool, 2: string, ...<int<0, max>, \'a\'|mixed>}',
                    '$sealedAppended===' => 'array{a: int, ...<int<0, max>, \'v\'>}',
                ],
            ],
            'uuidLikeStringKeyStaysString' => [
                'code' => '<?php
                    $a = ["6e5212ed-a197-4339-99aa-5654798a4854" => 1, "1e999" => 2];',
                'assertions' => [
                    '$a===' => "array{'1e999': 2, '6e5212ed-a197-4339-99aa-5654798a4854': 1}",
                ],
            ],
            'constArrayKeyThatStaysStringDoesNotMoveTheNextKey' => [
                'code' => '<?php
                    class A {
                        const B = [K::BIG => 1, 2];
                        const C = [K::OCTAL => 1, 2];
                    }
                    class K {
                        const BIG = "99999999999999999999";
                        const OCTAL = "015";
                    }
                    $b = A::B;
                    $c = A::C;',
                'assertions' => [
                    '$b===' => "array{'99999999999999999999': 1, 0: 2}",
                    '$c===' => "array{'015': 1, 0: 2}",
                ],
            ],
            'appendsStopGrowingAListShapeAtTheMaximumSize' => [
                'code' => '<?php
                    $a = [];' . str_repeat('
                    $a[] = "x";', 150),
                'assertions' => [
                    '$a===' => 'list{' . implode(', ', array_fill(0, 100, '\'x\'')) . ', ...<\'x\'>}',
                ],
            ],
            'writeAtTheCountOfAListAppendsToIt' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getList(): array {
                        return [];
                    }

                    $a = getList();
                    $a[count($a)] = 1;
                    $b = getList();
                    $b[\\sizeof($b)] = 1;',
                'assertions' => [
                    '$a===' => 'non-empty-list<int>',
                    '$b===' => 'non-empty-list<int>',
                ],
            ],
            'writeAtTheCountOfAListPropertyInALoopKeepsItAList' => [
                'code' => '<?php
                    final class Test {
                        /** @var list<int> */
                        public array $list = [];

                        /** @param list<int> $other */
                        public function add(array $other): void {
                            foreach ($other as $v) {
                                $this->list[count($this->list)] = $v;
                            }
                        }
                    }',
            ],
            'writeAtTheCountOfAListInALoopKeepsItNonEmpty' => [
                'code' => '<?php
                    /** @param non-empty-array<int> $a */
                    function takesNonEmpty(array $a): void {
                        echo count($a);
                    }

                    /**
                     * @param list<int> $l
                     * @param list<int> $x
                     */
                    function f(array $l, array $x): void {
                        foreach ($x as $v) {
                            $l[count($l)] = $v;
                            takesNonEmpty($l);
                        }
                    }

                    /**
                     * @param list<int> $l
                     * @param list<int> $x
                     * @return list{non-empty-list<int>, int<0, max>}
                     */
                    function g(array $l, array $x): array {
                        $k = 0;
                        foreach ($x as $v) {
                            $n = count($l);
                            $l[$n] = $v;
                            $k = array_key_last($l);
                            takesNonEmpty($l);
                        }
                        return [$l === [] ? [1] : $l, $k];
                    }',
            ],
            'writeAtTheCountOfAnotherArrayIsNoAppend' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getList(): array {
                        return [];
                    }

                    /** @return array<int, int> */
                    function getMap(): array {
                        return [];
                    }

                    $other = getList();
                    $a = getList();
                    $a[count($other)] = 1;
                    $b = getList();
                    $b[count($b, COUNT_RECURSIVE)] = 1;
                    $c = getMap();
                    $c[count($c)] = 1;',
                'assertions' => [
                    '$a===' => 'non-empty-array<int<0, max>, int>',
                    '$b===' => 'non-empty-array<int<0, max>, int>',
                    '$c===' => 'non-empty-array<int, int>',
                ],
            ],
            'writeUnderAKeyOfTheRestOfAShapeKeepsItsItems' => [
                'code' => '<?php
                    /** @var list{int, int, ...<int>} $next */
                    $next = [1, 2];
                    $next[2] = 5;

                    /** @var list{int, int, ...<int>} $inside */
                    $inside = [1, 2];
                    $inside[1] = 5;

                    /** @var list{int, int, ...<int>} $beyond */
                    $beyond = [1, 2];
                    $beyond[5] = 5;',
                'assertions' => [
                    '$next===' => 'list{int, int, 5, ...<int>}',
                    '$inside===' => 'list{int, 5, ...<int>}',
                    '$beyond===' => 'array{0: int, 1: int, 5: 5, ...<int<0, max>, int>}',
                ],
            ],
            'writeUnderTheNextKeyOfACappedListKeepsItAList' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function takesAList(array $l): void {}

                    function capped(): int {
                        $a = [];' . str_repeat('
                        $a[] = 1;', 101) . '
                        $a[100] = 0;
                        takesAList($a);

                        return $a[0];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedWriteKeepsTheItemsTheArrayHeld' => [
                'code' => '<?php
                    /** @return array<string, list<int>> */
                    function lists(): array { return []; }
                    /** @return array<string, array<string, int>> */
                    function maps(): array { return []; }

                    $a = lists();
                    $a["k"][] = 1;
                    $b = maps();
                    $b["x"]["y"] = 2;',
                'assertions' => [
                    '$a===' => 'array{k: non-empty-list<int>, ...<string, list<int>>}',
                    '$b===' => 'array{x: array{y: 2, ...<string, int>}, ...<string, array<string, int>>}',
                ],
            ],
            'nestedWriteUnderAnItemThatMayAlsoBeAnObjectKeepsTheWrite' => [
                'code' => '<?php
                    final class M {}

                    /** @var array<string, M|array{"#items": array<never, never>}> $u */
                    $u = [];
                    $t = (string) rand();
                    $u[$t]["#items"][1] = "a";',
                'assertions' => [
                    '$u===' => 'non-empty-array<int|string, M|array{\'#items\': array{1?: \'a\'}}>',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'nestedWriteInALoopUnderAnItemThatMayAlsoBeAnObjectIsNotForgotten' => [
                'code' => '<?php
                    final class M {}

                    /** @param list<string> $keys */
                    function f(array $keys, int $i): void {
                        $form["u"] = ["#title" => new M];
                        foreach ($keys as $t) {
                            if (!isset($form["u"][$t])) {
                                $form["u"][$t] = ["#items" => []];
                            }
                            $form["u"][$t]["#items"][$i] = "a";
                        }
                        foreach ($keys as $t) {
                            ksort($form["u"][$t]["#items"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment', 'PossiblyInvalidArrayAccess'],
            ],
            'nestedWriteUnderAnItemThatMayAlsoBeAnArrayAccessObjectLeavesTheObject' => [
                'code' => '<?php
                    /** @var array<string, ArrayObject<string, int>|array{n: int}> $u */
                    $u = [];
                    $t = (string) rand();
                    $u[$t]["n"] = 2;
                    $r = $u[$t];',
                'assertions' => [
                    '$r===' => 'ArrayObject<string, int>|array{n: 2}',
                ],
            ],
            'writeIntoANullableArrayAccessObjectMakesAnArrayOfTheNull' => [
                'code' => '<?php
                    /** @return ArrayObject<string, string>|null */
                    function get(): ?ArrayObject {
                        return null;
                    }

                    $r = get();
                    $r["class"] = "x";
                    $u = get();
                    unset($u["class"]);',
                'assertions' => [
                    '$r===' => "ArrayObject<string, string>|array{class: 'x'}",
                    '$u===' => 'ArrayObject<string, string>|null',
                ],
            ],
            'writeIntoAnArrayAccessObjectWhoseNullIsIgnoredKeepsTheObject' => [
                'code' => '<?php
                    /**
                     * @return ArrayObject<string, int>|null
                     * @psalm-ignore-nullable-return
                     */
                    function get(): ?ArrayObject {
                        return rand(0, 1) ? new ArrayObject() : null;
                    }

                    function count_items(): int {
                        $r = get();
                        $r["x"] = 1;
                        return $r->count();
                    }

                    /** @return ArrayObject<string, int>|null */
                    function written(): ?ArrayObject {
                        $r = get();
                        $r["x"] = 1;
                        return $r;
                    }

                    final class A {
                        /** @var ArrayObject<string, int>|null */
                        public ?ArrayObject $p = null;

                        public function w(): void {
                            $this->p = get();
                            $this->p["x"] = 1;
                        }
                    }',
            ],
            'writeIntoANullableArrayAccessItemMakesAnArrayOfTheNull' => [
                'code' => '<?php
                    /** @var array{o: ArrayObject<string, int>|null} $a */
                    $a = ["o" => null];
                    $a["o"]["x"] = 1;',
                'assertions' => [
                    '$a===' => "array{o: ArrayObject<string, int>|array{x: 1}}",
                ],
            ],
            'nestedWriteUnderAnUnknownKeyOfAnItemThatMayAlsoBeAnArrayAccessObjectLeavesTheObject' => [
                'code' => '<?php
                    /** @var array{x: ArrayObject<string, int>|array{n: int}} $u */
                    $u = ["x" => ["n" => 1]];
                    /** @var non-empty-string $key */
                    $key = "k";
                    $u["x"][$key] = 2;
                    $r = $u["x"];',
                'assertions' => [
                    '$r===' => 'ArrayObject<string, int>|array{n: int, ...<non-empty-string, 2>}',
                ],
            ],
            'nestedWriteUnderAnUnknownKeyOfAnItemThatMayAlsoBeAnObjectWithoutArrayAccessDropsTheObject' => [
                'code' => '<?php
                    final class Markup {}
                    /** @var array{x: Markup|array{n: int}} $u */
                    $u = ["x" => ["n" => 1]];
                    /** @var non-empty-string $key */
                    $key = "k";
                    $u["x"][$key] = 2;
                    $r = $u["x"];',
                'assertions' => [
                    '$r===' => 'array{n: int, ...<non-empty-string, 2>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'nestedWriteUnderAnUnknownKeyOfAnItemThatMayAlsoBeAnyObjectDropsTheObject' => [
                'code' => '<?php
                    /** @var array{x: object|array{n: int}} $u */
                    $u = ["x" => ["n" => 1]];
                    /** @var non-empty-string $key */
                    $key = "k";
                    $u["x"][$key] = 2;
                    $r = $u["x"];',
                'assertions' => [
                    '$r===' => 'array{n: int, ...<non-empty-string, 2>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'nestedWriteUnderAnUnknownKeyOfAnItemThatMayAlsoBeATemplatedObjectKeepsItOnlyIfItsBoundTakesTheWrite' => [
                'code' => '<?php
                    final class Markup {}
                    /**
                     * @template T of ArrayObject<string, int>
                     * @template M of Markup
                     * @param array{x: T|array{n: int}} $u
                     * @param array{x: M|array{n: int}} $w
                     * @param non-empty-string $key
                     */
                    function f(array $u, array $w, string $key): void {
                        $u["x"][$key] = 2;
                        $w["x"][$key] = 2;
                        $r = $u["x"];
                        /** @psalm-check-type-exact $r = T|array{n: int, ...<non-empty-string, 2>} */;
                        $s = $w["x"];
                        /** @psalm-check-type-exact $s = array{n: int, ...<non-empty-string, 2>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'nestedWriteUnderAnUnknownKeyOfAnItemThatMayAlsoBeAnObjectShapeKeepsItOnlyWithArrayAccess' => [
                'code' => '<?php
                    /**
                     * @param array{x: (object{a: int}&ArrayAccess<string, int>)|array{n: int}} $u
                     * @param array{x: object{a: int}|array{n: int}} $w
                     * @param non-empty-string $key
                     */
                    function f(array $u, array $w, string $key): void {
                        $u["x"][$key] = 2;
                        $w["x"][$key] = 2;
                        $r = $u["x"];
                        /** @psalm-check-type-exact $r = (object{a: int}&ArrayAccess<string, int>)|array{n: int, ...<non-empty-string, 2>} */;
                        $s = $w["x"];
                        /** @psalm-check-type-exact $s = array{n: int, ...<non-empty-string, 2>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'nestedWriteUnderAnUnknownKeyOfAnItemThatMayAlsoBeAScalarLeavesOnlyTheArray' => [
                'code' => '<?php
                    /** @var array{x: array{n: int}|false} $f */
                    $f = ["x" => ["n" => 1]];
                    /** @var non-empty-string $key */
                    $key = "k";
                    $f["x"][$key] = 2;
                    $r = $f["x"];',
                'assertions' => [
                    '$r===' => 'array{n: int, ...<non-empty-string, 2>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'nestedWriteUnderAKeyTheListDoesNotHaveCreatesIt' => [
                'code' => '<?php
                    $string_key = [1];
                    $string_key["x"][] = 2;

                    $int_key = [1];
                    $int_key[5]["y"] = 2;

                    $list_items = [[1]];
                    $list_items["x"][] = 2;

                    $by_reference = [1];
                    $ref = &$by_reference["y"];

                    /** @param list<int> $l */
                    function unsealed(array $l): void {
                        $l["x"][] = 2;
                        /** @psalm-check-type-exact $l = array{0?: int, x: non-empty-list<2>, ...<int<0, max>, int>} */;
                    }

                    /** @param list<list<int>> $l */
                    function existingItem(array $l): void {
                        $l[0][] = 2;
                        /** @psalm-check-type-exact $l = list{non-empty-list<int>, ...<list<int>>} */;
                    }

                    /** @param mixed $m */
                    function mixedAfterAnAppend($m): void {
                        $m[] = 1;
                        $m["x"][] = 2;
                    }

                    $next_key = [1];
                    $next_key[1]["y"] = 2;

                    $negative_key = [1];
                    $negative_key[-1]["y"] = 2;',
                'assertions' => [
                    '$string_key===' => 'array{0: 1, x: non-empty-list<2>}',
                    '$int_key===' => 'array{0: 1, 5: array{y: 2}}',
                    '$list_items===' => 'array{0: list{1}, x: non-empty-list<2>}',
                    '$next_key===' => 'list{1, array{y: 2}}',
                    '$negative_key===' => 'array{-1: array{y: 2}, 0: 1}',
                ],
                'ignored_issues' => ['MixedArrayAccess', 'MixedArrayAssignment'],
            ],
            'assignWithAScalarOffsetGivesAnArrayKey' => [
                'code' => '<?php
                    /** @param scalar $key */
                    function f($key): int {
                        $a = [];
                        $a[$key] = 4;

                        return count($a);
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidArrayOffset'],
                'php_version' => '8.0',
            ],
            'assignWithACallableOrStringOffsetToAPropertyOfAnArrayType' => [
                'code' => '<?php
                    final class Handlers {
                        /** @var array<array-key, mixed> */
                        private array $handlers = [];

                        /** @param callable|string $class */
                        public function set($class, mixed $handler): void {
                            $this->handlers[$class] = $handler;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
                'php_version' => '8.0',
            ],
            'assignWithAnOffsetThatIsNotAKeyDoesNotPutItInTheKeysOfTheArray' => [
                'code' => '<?php
                    /**
                     * @param array-key|float|DateTime $key
                     */
                    function f($key): void {
                        $arr = [];
                        $arr[$key] = 1;
                        /** @psalm-check-type-exact $arr = non-empty-array<array-key, 1> */
                        echo count($arr);
                    }

                    function g(float|null $key): void {
                        $arr = [];
                        $arr[$key] = 1;
                        /** @psalm-check-type-exact $arr = non-empty-array<""|int, 1> */
                        echo count($arr);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset', 'PossiblyNullArrayOffset'],
                'php_version' => '8.1',
            ],
            'assignWithAnObjectOffsetDropsItFromTheKeysOfAStringKeyedArray' => [
                'code' => '<?php
                    function f(string|DateTime $key): void {
                        $arr = [];
                        $arr[$key] = 1;
                        /** @psalm-check-type-exact $arr = non-empty-array<string, 1> */
                        echo count($arr);
                    }

                    /**
                     * @param array<string, int> $arr
                     */
                    function g(array $arr, string|DateTime $key): void {
                        $arr[$key] = 1;
                        /** @psalm-check-type-exact $arr = non-empty-array<string, int> */
                        echo count($arr);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'assignWithKeyTypesThatAreCastToKeys' => [
                'code' => '<?php
                    /**
                     * @param int|string|bool $key
                     */
                    function f(array $arr, $key): array {
                        $arr[$key] = 1;
                        return $arr;
                    }',
            ],
            'unsetOfAnArrayOrAnArrayAccessOffsetIsNotAStringUnset' => [
                'code' => '<?php
                    /** @param array<string, array<int, int>> $a */
                    function f(array $a, \ArrayAccess $o, ?array $n): void {
                        unset($a["x"][0], $a["y"], $o[1], $n[2]);
                    }',
            ],
            'unsetInTheElseBranchOfACheckEmptiesTheArray' => [
                'code' => '<?php
                    /** @var non-empty-array<string, int> $test */
                    $test = ["a" => 0];
                    /** @var string $k */
                    $k = "a";
                    if (isset($test[$k])) {
                        echo 1;
                    } else {
                        unset($test[$k]);
                    }',
                'assertions' => [
                    '$test===' => 'array<string, int>',
                ],
            ],
            'unsetInABranchThatChecksALiteralOffsetEmptiesTheArray' => [
                'code' => '<?php
                    /** @var non-empty-array<string, int> $test */
                    $test = ["a" => 0];
                    if (array_key_exists("a", $test)) {
                        unset($test["a"]);
                    }',
                'assertions' => [
                    '$test===' => 'array<string, int>',
                ],
            ],
            'unsetInABranchThatChecksTheOffsetEmptiesTheArray' => [
                'code' => '<?php
                    /** @var non-empty-array<string|int, int> $test */
                    $test = ["test" => 0];
                    /** @var string|int $k */
                    $k = "test";
                    if (isset($test[$k])) {
                        unset($test[$k]);
                    }',
                'assertions' => [
                    '$test===' => 'array<int|string, int>',
                ],
            ],
            'unsetUnderOneOfSeveralKeysKeepsTheOtherItems' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: int, c: string} $x
                     * @param array{l: array{a: int, b: int, c: string}} $n
                     */
                    function f(array $x, array $n, bool $b): string {
                        foreach (["a", "b"] as $k) {
                            unset($x[$k]);
                        }
                        unset($n["l"][$b ? "a" : "b"]);

                        return $x["c"] . $n["l"]["c"];
                    }
                    $two = [1 => "x", 2 => "y", 3 => "z"];
                    unset($two[rand(0, 1) ? "1" : 2]);',
                'assertions' => [
                    '$two===' => "array{1?: 'x', 2?: 'y', 3: 'z'}",
                ],
            ],
            'unsetUnderAnIntKeepsTheItemsUnderStrings' => [
                'code' => '<?php
                    /** @var int $i */
                    $i = 0;
                    /** @var int<5, 9> $range */
                    $range = 5;
                    /** @var string $s */
                    $s = "";
                    $int = ["a" => 1, 0 => 2];
                    unset($int[$i]);
                    $in_range = ["a" => 1, 0 => 2, 5 => 3];
                    unset($in_range[$range]);
                    $string = ["a" => 1, 0 => 2];
                    unset($string[$s]);',
                'assertions' => [
                    '$int===' => 'array{0?: 2, a: 1}',
                    '$in_range===' => 'array{0: 2, 5?: 3, a: 1}',
                    '$string===' => 'array{0?: 2, a?: 1}',
                ],
            ],
            'unsetUnderAKeyAListCannotHaveKeepsTheList' => [
                'code' => '<?php
                    /** @var int<5, 9> $range */
                    $range = 5;
                    $list = [1, 2];
                    unset($list[$range]);
                    $list[] = 3;
                    /** @var list{int, ...<int>} $open */
                    $open = [1];
                    unset($open[-1]);',
                'assertions' => [
                    '$list===' => 'list{1, 2, 3}',
                    '$open===' => 'non-empty-list<int>',
                ],
                'ignored_issues' => ['InvalidArrayOffset'],
            ],
            'unsetOfAListItemUnderAnIntegerString' => [
                'code' => '<?php
                    $last = [1, 2];
                    unset($last["1"]);
                    $appended = $last;
                    $appended[] = 3;
                    /** @var list{int, ...<int>} $open */
                    $open = [1];
                    unset($open["1"]);',
                'assertions' => [
                    '$last===' => 'list{1}',
                    '$appended===' => 'array{0: 1, 2: 3}',
                    '$open===' => 'array{0: int, ...<0|int<2, max>, int>}',
                ],
            ],
            'unsetOfAnItemUnderAClassNameKeepsTheOtherClassNames' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    $x = [A::class => 1, B::class => 2];
                    unset($x[A::class]);',
                'assertions' => [
                    '$x===' => 'array{B::class: 2}',
                ],
            ],
            'ignoredFalseOfAWrittenKeyIsNotInTheArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $times
                     * @return array<int|string, int>
                     */
                    function f(array $times, string $s): array {
                        $times[strtotime($s)] = 1;
                        uksort($times, fn($a, $b): int => 0);

                        return $times;
                    }

                    $files = [];
                    $files[file_get_contents("a")] = 1;

                    $nested = [];
                    $nested[file_get_contents("a")]["x"] = 1;

                    $shape = ["a" => 1];
                    $shape[strtotime("b")] = 2;',
                'assertions' => [
                    '$files===' => 'non-empty-array<string, 1>',
                    '$nested===' => 'non-empty-array<string, array{x: 1}>',
                    '$shape===' => 'array{a: 1, ...<int, 2>}',
                ],
            ],
            'ignoredFalseOfAKeyOfAnArrayLiteralIsNotInTheArray' => [
                'code' => '<?php
                    /** @return array<string, string> */
                    function f(string $s): array {
                        return [
                            file_get_contents($s) => "a",
                            preg_replace("/a/", "b", $s) => "b",
                        ];
                    }

                    $files = [file_get_contents("a") => 1];',
                'assertions' => [
                    '$files===' => 'non-empty-array<string, 1>',
                ],
            ],
            'appendAfterUnsetOfTheLastItemOfAListSkipsItsKey' => [
                'code' => '<?php
                    $days = ["friday", "saturday", "monday"];
                    unset($days[2]);
                    $days[] = "sunday";
                    $sunday = $days[3];',
                'assertions' => [
                    '$days===' => "array{0: 'friday', 1: 'saturday', 3: 'sunday'}",
                    '$sunday===' => "'sunday'",
                ],
            ],
            'writeAtTheCountOfAListAfterUnsetOfItsLastItemTakesTheUnsetKey' => [
                'code' => '<?php
                    $days = ["friday", "saturday", "monday"];
                    unset($days[2]);
                    $days[count($days)] = "sunday";',
                'assertions' => [
                    '$days===' => "list{'friday', 'saturday', 'sunday'}",
                ],
            ],
            'unsetOfTheLastItemOfAListKeepsTheList' => [
                'code' => '<?php
                    $days = ["friday", "saturday", "monday"];
                    unset($days[2]);',
                'assertions' => [
                    '$days===' => "list{'friday', 'saturday'}",
                ],
            ],
            'appendAfterUnsetOfTheLastTwoItemsOfAListSkipsTheirKeys' => [
                'code' => '<?php
                    $a = ["a", "b", "c"];
                    unset($a[2], $a[1]);
                    $a[] = "d";',
                'assertions' => [
                    '$a===' => "array{0: 'a', 3: 'd'}",
                ],
            ],
            'appendAfterUnsetOfTheOnlyItemOfAListSkipsItsKey' => [
                'code' => '<?php
                    $a = ["a"];
                    unset($a[0]);
                    $b = $a;
                    $a[] = "b";',
                'assertions' => [
                    '$a===' => "array{1: 'b'}",
                    '$b===' => 'array<never, never>',
                ],
            ],
            'appendAfterUnsetOfAllTheItemsOfAList' => [
                'code' => '<?php
                    $a = ["a", "b"];
                    unset($a[0], $a[1]);
                    $a[] = "c";',
                'assertions' => [
                    '$a===' => "non-empty-array<int<0, max>, 'c'>",
                ],
            ],
            'appendToACopyOfAListAfterUnsetOfItsLastItem' => [
                'code' => '<?php
                    $a = ["a", "b"];
                    unset($a[1]);
                    $b = $a;
                    $b[] = "c";',
                'assertions' => [
                    '$a===' => "list{'a'}",
                    '$b===' => "array{0: 'a', 2: 'c'}",
                ],
            ],
            'appendAfterTheUnsetLastItemOfAListIsWrittenAgain' => [
                'code' => '<?php
                    $a = ["a", "b"];
                    unset($a[1]);
                    $a[1] = "c";
                    $a[] = "d";',
                'assertions' => [
                    '$a===' => "list{'a', 'c', 'd'}",
                ],
            ],
            'appendAfterUnsetAndArrayPopSkipsTheUnsetKey' => [
                'code' => '<?php
                    $a = ["a", "b", "c"];
                    unset($a[2]);
                    array_pop($a);
                    $a[] = "d";
                    $b = ["a", "b"];
                    unset($b[1]);
                    array_pop($b);
                    $b[] = "d";',
                'assertions' => [
                    '$a===' => "array{0: 'a', 3: 'd'}",
                    '$b===' => "array{2: 'd'}",
                ],
            ],
            'appendAfterUnsetAndAFunctionThatResetsTheNextKey' => [
                'code' => '<?php
                    $shifted = ["a", "b", "c"];
                    unset($shifted[2]);
                    array_shift($shifted);
                    $shifted[] = "d";
                    $unshifted = ["a", "b"];
                    unset($unshifted[1]);
                    array_unshift($unshifted, "z");
                    $unshifted[] = "d";
                    $reversed = ["a", "b", "c"];
                    unset($reversed[2]);
                    $reversed = array_reverse($reversed);
                    $reversed[] = "d";
                    $spliced = ["a", "b", "c"];
                    unset($spliced[2]);
                    array_splice($spliced, 0, 1);
                    $spliced[] = "d";
                    $values = ["a", "b"];
                    unset($values[1]);
                    $values = array_values($values);
                    $values[] = "d";
                    $spread = ["a", "b"];
                    unset($spread[1]);
                    $spread = [...$spread];
                    $spread[] = "d";',
                'assertions' => [
                    '$shifted===' => "list{'b', 'd'}",
                    '$unshifted===' => "list{'z', 'a', 'd'}",
                    '$reversed===' => "list{'b', 'a', 'd'}",
                    '$spliced===' => "non-empty-list<'a'|'b'|'d'>",
                    '$values===' => "list{'a', ...<'a'|'d'>}",
                    '$spread===' => "list{'a', 'd'}",
                ],
            ],
            'appendAfterUnsetAndAFunctionReturningAnotherEmptyArray' => [
                'code' => '<?php
                    $a = ["a"];
                    unset($a[0]);
                    $reversed = array_reverse($a);
                    $reversed[] = "b";
                    $flipped = array_flip($a);
                    $flipped[] = "b";
                    $filled = array_fill_keys($a, 1);
                    $filled[] = "b";',
                'assertions' => [
                    '$reversed===' => "list{'b'}",
                    '$flipped===' => "list{'b'}",
                    '$filled===' => "list{'b'}",
                ],
            ],
            'appendAfterUnsetEvaluatesTheArrayOnce' => [
                'code' => '<?php
                    /**
                     * @template T as array
                     * @param T $a
                     * @return T
                     */
                    function &same(array &$a, ?string $_): array {
                        return $a;
                    }
                    $a = ["a", "b"];
                    unset($a[1]);
                    $stack = ["x", "y", "z"];
                    same($a, array_pop($stack))[] = "c";',
                'assertions' => [
                    '$stack===' => "list{'x', 'y'}",
                ],
            ],
            'appendAfterUnsetOfAllTheItemsOfAListAndArraySplice' => [
                'code' => '<?php
                    function f(int $length): void {
                        $a = ["a"];
                        unset($a[0]);
                        array_splice($a, 0, $length);
                        $a[] = "b";
                        /** @psalm-check-type-exact $a = list{"b"} */
                    }',
            ],
            'appendAfterUnsetInAnItemThatMayBeMissing' => [
                'code' => '<?php
                    $x = [];
                    if (rand(0, 1)) {
                        $x["d"] = ["a", "b"];
                        unset($x["d"][1]);
                    }
                    $x["d"][] = "c";',
                'assertions' => [
                    '$x===' => "array{d: non-empty-array<int, 'a'|'c'>}",
                ],
            ],
            'appendAfterUnsetInAnItemOfAnArrayThatMayBeMissing' => [
                'code' => '<?php
                    $x = [];
                    if (rand(0, 1)) {
                        $x["p"]["d"] = ["a", "b"];
                        unset($x["p"]["d"][1]);
                    }
                    $x["p"]["d"][] = "c";
                    if ($x["p"]["d"][0] === "c") {
                        echo "created";
                    }',
                'assertions' => [
                    '$x===' => "array{p: array{d: non-empty-array<int, 'a'|'c'>}}",
                ],
            ],
            'foreachAppendingAfterUnsetOfTheLastItemOfAList' => [
                'code' => '<?php
                    $a = ["a", "b"];
                    unset($a[1]);
                    foreach (["x", "y"] as $a[]) {
                    }
                    $b = ["a", "b"];
                    unset($b[1]);
                    foreach (["x" => 1, "y" => 2] as $b[] => $_) {
                    }',
                'assertions' => [
                    '$a===' => "array{0: 'a', ...<int<0, max>, 'x'|'y'>}",
                    '$b===' => "array{0: 'a', ...<int<0, max>, 'x'|'y'>}",
                ],
            ],
            'appendAfterUnsetAndForeachByReference' => [
                'code' => '<?php
                    $a = ["a", "b", "c"];
                    unset($a[2]);
                    foreach ($a as &$v) {
                        $v = "z";
                    }
                    unset($v);
                    $a[] = "x";',
                'assertions' => [
                    '$a===' => "array{0: 'z', 1: 'z', 3: 'x'}",
                ],
            ],
            'foreachByReferenceKeepsAShapeNonEmpty' => [
                'code' => '<?php
                    /** @param non-empty-array{a?: int, b?: int} $a */
                    function f(array $a): void {
                        foreach ($a as &$v) {
                            $v = "x";
                        }
                        unset($v);
                        /** @psalm-check-type-exact $a = non-empty-array{a?: "x", b?: "x"} */;
                    }

                    /** @param non-empty-array{a?: array{x: int}, b?: array{x: int}} $a */
                    function nested(array $a): void {
                        foreach ($a as &$v) {
                            $v["x"] = "y";
                        }
                        unset($v);
                        /** @psalm-check-type-exact $a = non-empty-array{a?: array{x: "y"}, b?: array{x: "y"}} */;
                    }

                    /** @param array{a: int}|array{b: int} $a */
                    function disjoint(array $a): void {
                        foreach ($a as &$v) {
                            $v = "x";
                        }
                        unset($v);
                        /** @psalm-check-type-exact $a = non-empty-array{a?: "x", b?: "x"} */;
                    }',
            ],
            'appendAfterUnsetAndAWriteUnderAnUnknownKey' => [
                'code' => '<?php
                    /** @param int<0, 1> $i */
                    function f(int $i): void {
                        $a = [1, 1, 1];
                        unset($a[2]);
                        $a[$i] = 5;
                        $a[] = 6;
                        /** @psalm-check-type-exact $a = array{0: 1|5, 1: 1|5, 3: 6} */;
                    }',
            ],
            'appendAfterUnsetAndANarrowing' => [
                'code' => '<?php
                    /**
                     * @param list{int, int, int} $a
                     * @param array<int, 1> $b
                     */
                    function identical(array $a, array $b): void {
                        unset($a[2]);
                        if ($a === $b) {
                            $a[] = 5;
                            /** @psalm-check-type-exact $a = array{0: 1, 1: 1, ...<int<0, max>, 5>} */;
                        }
                    }

                    /** @param list{0: int, 1?: int, 2?: int} $a */
                    function smallerCount(array $a): void {
                        unset($a[2]);
                        if (count($a) < 2) {
                            $a[] = 5;
                            /** @psalm-check-type-exact $a = array{0: int, ...<int<0, max>, 5>} */;
                        }
                    }

                    /**
                     * @param list<int> $list
                     * @param list{int, int, int} $a
                     */
                    function exactCount(array $list, array $a): void {
                        unset($a[2]);
                        $either = rand(0, 1) ? $list : $a;
                        if (count($either) === 2) {
                            $either[] = 5;
                            /** @psalm-check-type-exact $either = array{0: int, 1: int, ...<int<0, max>, 5>} */;
                        }
                    }',
            ],
            'appendAfterUnsetAndAFunctionThatChangesTheCaseOfTheKeys' => [
                'code' => '<?php
                    $a = [1, 1, 1];
                    unset($a[2]);
                    $a = array_change_key_case($a);
                    $a[] = 6;',
                'assertions' => [
                    '$a===' => 'list{1, 1, 6}',
                ],
            ],
            'appendMayFillAMissingItemAfterTheLastIntKey' => [
                'code' => '<?php
                    $a = ["a", "b", "c"];
                    if (rand(0, 1)) {
                        unset($a[2]);
                    } else {
                        $a = ["a"];
                    }
                    $a[] = "d";
                    $b = ["k" => 1, 3 => "a"];
                    if (rand(0, 1)) {
                        $b[4] = "b";
                    }
                    if (rand(0, 1)) {
                        $b[1] = "b";
                    }
                    $b[] = "d";',
                'assertions' => [
                    '$a===' => "array{0: 'a', 1?: 'b'|'d', ...<int<0, max>, 'd'>}",
                    '$b===' => "array{1?: 'b', 3: 'a', 4?: 'b'|'d', k: 1, ...<int<0, max>, 'd'>}",
                ],
            ],
            'appendDoesNotFillAMissingItemAfterAGap' => [
                'code' => '<?php
                    /** @param array{id: string, 5?: int} $a */
                    function f(array $a): ?int {
                        $a[] = "x";
                        return $a[5] ?? null;
                    }',
            ],
            'arrayUnshiftOfAClassStringMap' => [
                'code' => '<?php
                    /** @param class-string-map<T as Exception, T> $map */
                    function f(array $map): void {
                        array_unshift($map, new Exception());
                    }',
            ],
            'arrayPushAfterUnsetOfTheLastItemOfAListSkipsItsKey' => [
                'code' => '<?php
                    $a = ["a", "b"];
                    unset($a[1]);
                    array_push($a, "c");
                    $b = ["a"];
                    unset($b[0]);
                    array_push($b, "c");
                    $c = ["a", "b"];
                    unset($c[1]);
                    array_push($c, "c", "d");',
                'assertions' => [
                    '$a===' => "array{0: 'a', 2: 'c'}",
                    '$b===' => "array{1: 'c'}",
                    '$c===' => "array{0: 'a', 2: 'c', ...<int<0, max>, 'd'>}",
                ],
            ],
            'appendAfterUnsetOfTheLastItemOfAListInABranch' => [
                'code' => '<?php
                    $a = ["a", "b"];
                    if (rand(0, 1)) {
                        unset($a[1]);
                    }
                    $a[] = "c";
                    $b = ["a", "b"];
                    if (rand(0, 1)) {
                        unset($b[1]);
                    } else {
                        array_pop($b);
                    }
                    $b[] = "c";',
                'assertions' => [
                    '$a===' => "array{0: 'a', 1?: 'b', 2: 'c'}",
                    '$b===' => "array{0: 'a', ...<int<0, max>, 'c'>}",
                ],
            ],
            'appendAfterUnsetOfTheOnlyItemOfAListInABranch' => [
                'code' => '<?php
                    $a = ["a"];
                    if (rand(0, 1)) {
                        unset($a[0]);
                    }
                    $a[] = "b";
                    $b = [];
                    if (rand(0, 1)) {
                        $b = ["a"];
                        unset($b[0]);
                    }
                    $b[] = "b";',
                'assertions' => [
                    '$a===' => "array{0?: 'a', 1: 'b'}",
                    '$b===' => "non-empty-array<int<0, max>, 'b'>",
                ],
            ],
            'appendAfterUnsetOfAnOptionalLastItemOfAList' => [
                'code' => '<?php
                    $a = ["a"];
                    if (rand(0, 1)) {
                        $a[] = "b";
                    }
                    unset($a[1]);
                    $b = $a;
                    $a[] = "c";',
                'assertions' => [
                    '$a===' => "array{0: 'a', ...<int<0, max>, 'c'>}",
                    '$b===' => "list{'a'}",
                ],
            ],
            'appendInALoopAfterUnsetOfTheLastItemOfAList' => [
                'code' => '<?php
                    $a = ["a", "b"];
                    unset($a[1]);
                    while (rand(0, 1)) {
                        $a[] = "c";
                    }
                    $b = ["a", "b"];
                    while (rand(0, 1)) {
                        unset($b[1]);
                        $b[] = "c";
                    }
                    $c = ["a", "b"];
                    while (rand(0, 1)) {
                        unset($c[1]);
                    }
                    $c[] = "c";',
                'assertions' => [
                    '$a===' => "array{0: 'a', ...<int<0, max>, 'c'>}",
                    '$b===' => "array{0: 'a', 1?: 'b'|'c', ...<int<0, max>, 'c'>}",
                    '$c===' => "array{0: 'a', 1?: 'b', 2: 'c'}",
                ],
            ],
            'appendAfterUnsetOfTheLastItemOfANestedList' => [
                'code' => '<?php
                    $x = ["days" => ["a", "b"]];
                    unset($x["days"][1]);
                    $x["days"][] = "c";
                    $y = [["a", "b"]];
                    unset($y[0][1], $y[0][0]);
                    $y[0][] = "c";
                    $z = [["a"], ["b"]];
                    unset($z[1]);
                    $z[][] = "c";
                    $w = [["k" => 1], 2];
                    unset($w[1]);
                    unset($w[0]["k"]);
                    $w[] = "c";',
                'assertions' => [
                    '$x===' => "array{days: array{0: 'a', 2: 'c'}}",
                    '$y===' => "list{array{2: 'c'}}",
                    '$z===' => "array{0: list{'a'}, 2: non-empty-list<'c'>}",
                    '$w===' => "array{0: array<never, never>, 2: 'c'}",
                ],
            ],
            'appendAfterUnsetOfTheLastItemOfANarrowedList' => [
                'code' => '<?php
                    $a = ["a", rand(0, 1) ? "x" : "y", "b"];
                    unset($a[2]);
                    if ($a[1] === "x") {
                        $a[] = "c";
                    }',
                'assertions' => [
                    '$a===' => "array{0: 'a', 1: 'x', 3: 'c'}|list{'a', 'y'}",
                ],
            ],
            'issetOfANestedOffsetUnderAKeyWithAQuoteNarrowsTheParent' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{"it's"?: array{z?: int}} $a */
                    function f(array $a): void {
                        if (isset($a["it's"]["z"])) {
                            /** @psalm-check-type-exact $a = array{'it\'s': array{z: int}} */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'notIdenticalToNullOfANestedOffsetUnderAKeyWithAQuoteNarrowsTheParent' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{"it's": array{z: int|null}} $a */
                    function f(array $a): void {
                        if ($a["it's"]["z"] !== null) {
                            /** @psalm-check-type-exact $a = array{'it\'s': array{z: int}} */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'identicalOfAnOffsetNarrowsTheArray' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{type: string, n: int} $a */
                    function f(array $a): void {
                        if ($a["type"] === "e" || $a["type"] === "f") {
                            /** @psalm-check-type-exact $a = array{n: int, type: 'e'|'f'} */
                        }
                        if (in_array($a["type"], ["p", "q"], true)) {
                            /** @psalm-check-type-exact $a = array{n: int, type: 'p'|'q'} */
                        }
                    }
                    PHP,
            ],
            'offsetOfAListPastTheSizeOfAShapedArrayKeepsTheList' => [
                'code' => '<?php
                    /** @param list<string> $xs */
                    function f(array $xs): void {
                        if ($xs[2147483647] === "x") {
                            /** @psalm-check-type-exact $xs = list<string> */
                        }
                        if (isset($xs[2147483647])) {
                            /** @psalm-check-type-exact $xs = list<string> */
                        }
                    }',
            ],
            'notIdenticalOfAnOffsetOfANullableOffsetKeepsTheNullOfTheOffset' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a: array{k: string, n: int}|null} $t */
                    function f(array $t): void {
                        if ($t["a"]["k"] !== "") {
                            /** @psalm-check-type-exact $t = array{a: array{k: non-empty-string, n: int}|null} */
                        } else {
                            /** @psalm-check-type-exact $t = array{a: array{k: '', n: int}} */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAccess'],
            ],
            'identicalOfAnOffsetInALoopKeepsTheListItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, array{0: string, 1: int}> $tokens */
                    function takes(array $tokens): void {}

                    /** @param list<string> $chars */
                    function tokenize(array $chars): void {
                        $tokens = [["", 0]];
                        $rtc = 0;
                        for ($i = 0, $c = count($chars); $i < $c; ++$i) {
                            $char = $chars[$i];
                            if ($char === " ") {
                                $tokens[++$rtc] = ["", $i];
                            }
                            if ($char === "(") {
                                if ($tokens[$rtc][0] === "f") {
                                    $tokens[$rtc][0] = "f()";
                                    continue;
                                }
                                if ($tokens[$rtc][0] === "") {
                                    $tokens[$rtc] = [$char, $i];
                                } else {
                                    $tokens[++$rtc] = [$char, $i];
                                }
                                continue;
                            }
                            takes($tokens);
                            $tokens[$rtc][0] .= $char;
                        }
                    }
                    PHP,
            ],
            'arrayKeyWithQuotesIsNotNestedOffset' => [
                'code' => '<?php
                    $foo = [];
                    $foo["bar"] = ["baz" => 1];
                    $foo["bar\']\'[baz"] = "s";
                    $foo["bar\'][\'baz"] = "s";
                    $v = $foo["bar"]["baz"];',
                'assertions' => [
                    '$v' => 'int',
                ],
            ],
            'arrayKeyExistsWithABackslashInTheKeyNarrows' => [
                'code' => '<?php
                    final class C {
                        const K = "a\\\\b";
                    }

                    function literal(): int {
                        $a = rand(0, 1) ? ["a\\\\b" => 1] : [];
                        if (array_key_exists("a\\\\b", $a)) {
                            return $a["a\\\\b"];
                        }

                        return 0;
                    }

                    function classConstant(): int {
                        $a = rand(0, 1) ? ["a\\\\b" => 1] : [];
                        if (array_key_exists(C::K, $a)) {
                            return $a["a\\\\b"];
                        }

                        return 0;
                    }',
            ],
            'arrayKeyWithBackslashAndQuoteNarrowing' => [
                'code' => '<?php
                    /** @param array<string, int|string> $a */
                    function f(array $a): int {
                        if (is_int($a["it\'s"]) && is_int($a["a\\\\b"]) && isset($a["x\\\'y"])) {
                            return $a["it\'s"] + $a["a\\\\b"];
                        }

                        return 0;
                    }',
            ],
            'arrayAssignedInALoopFromAnInvalidOffsetHasTheKeysOfTheValidPartsOfIt' => [
                'code' => '<?php
                    /** @var list<array|int|string> $items */
                    $items = [];
                    $new = [];
                    foreach ($items as $element) {
                        $new[$element] = 1;
                    }',
                'assertions' => [
                    '$new' => 'array<int|string, int>',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'templateOffsetBoundByArrayKeyAssignedToAnArray' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @param array<string, int> $arr
                     * @param K $key
                     */
                    function foo(array $arr, $key): void {
                        $arr[$key] = 1;
                        echo count($arr);
                    }',
            ],
            'intOrStringOffsetAssignedToAnArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $arr
                     * @param int|string $key
                     */
                    function foo(array $arr, $key): void {
                        $arr[$key] = 1;
                        echo count($arr);
                    }',
            ],
            'appendToANestedElementOfASealedKeyedArray' => [
                'code' => '<?php
                    $conditions = ["A" => "B"];
                    $conditions[]["C"] = [];

                    $pair = ["A" => "B", "C" => "D"];
                    $pair[]["E"] = 1;

                    echo count($conditions) + count($pair);',
                'assertions' => [
                    '$conditions===' => "array{A: 'B', ...<int<0, max>, array{C: array<never, never>}>}",
                    '$pair===' => "array{A: 'B', C: 'D', ...<int<0, max>, array{E: 1}>}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'appendWithACompoundAssignmentReadsNoItem' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public array $numbers = [];

                        public function add(): void {
                            $this->numbers[] += 2;
                        }
                    }

                    /** @param list<string> $list */
                    function f(array $list, string $s): void {
                        $names = ["a"];
                        $names[] .= "b";

                        $numbers = [1];
                        $numbers[] += 2;
                        $numbers[] -= 2;

                        $empty = [];
                        $empty[] .= $s;

                        $nested = ["k" => ["a"]];
                        $nested["k"][] .= "z";

                        $list[] .= 1;
                        /** @psalm-check-type-exact $names = list{"a", "b"} */;
                        /** @psalm-check-type-exact $numbers = list{1, 2, -2} */;
                        /** @psalm-check-type-exact $empty = list{string} */;
                        /** @psalm-check-type-exact $list = non-empty-list<string> */;
                        echo $nested["k"][0];
                    }',
            ],
            'appendWithEachCompoundAssignmentTakesZero' => [
                'code' => '<?php
                    $list = [];
                    $list[] *= 5;
                    $list[] /= 5;
                    $list[] %= 5;
                    $list[] **= 5;
                    $list[] &= 5;
                    $list[] |= 5;
                    $list[] ^= 5;
                    $list[] <<= 5;
                    $list[] >>= 5;
                    /** @psalm-check-type-exact $list = list{0, 0, 0, 0, 0, 5, 5, 0, 0} */;',
            ],
            'nestedAppendToASealedListFillsTheAppendedItem' => [
                'code' => '<?php
                    $l = [1];
                    $l[]["C"] = [];

                    $m = [1, 2];
                    $m[][] = "x";',
                'assertions' => [
                    '$l===' => 'list{1, array{C: array<never, never>}}',
                    '$m===' => "list{1, 2, non-empty-list<'x'>}",
                ],
            ],
            'appendedElementsOfAnEmptyArrayHoldOnlyTheirOwnKeys' => [
                'code' => '<?php
                    $m = [];
                    $m[]["C"] = 1;
                    $m[]["C"] = 2;',
                'assertions' => [
                    '$m===' => 'list{array{C: 1}, ...<array{C: 1|2}>}',
                ],
            ],
            'keyOfAnArrayItemIsEvaluatedBeforeTheValue' => [
                'code' => '<?php
                    $i = 0;
                    $a = [];
                    $a[$i++] = $i;

                    $b = [];
                    $b[$k = "x"][$k . "y"] = $k;',
                'assertions' => [
                    '$a===' => 'array{0: 1}',
                    '$b===' => "array{x: array{xy: 'x'}}",
                ],
            ],
            'keysOfAnArrayItemAreEvaluatedInOrder' => [
                'code' => '<?php
                    $i = 0;
                    $a = [];
                    $a[$i + 0][$i++] = 42;

                    $j = 0;
                    $b = [];
                    $b[$j][$j++] = 42;',
                'assertions' => [
                    '$a===' => 'array{0: array{0: 42}}',
                    // a variable key is only read when the item is written
                    '$b===' => 'array{1: array{0: 42}}',
                ],
            ],
            'keyOfAnIncrementedArrayItemIsEvaluatedOnce' => [
                'code' => '<?php
                    $k = 0;
                    $l = 0;
                    $c = [[1, 2], [3, 4]];
                    $c[$k++][$l++]--;

                    $m = 0;
                    $d = [1, 2, 3];
                    $x = $d[$m++]++;
                    $y = ++$d[$m++];',
                'assertions' => [
                    '$k===' => '1',
                    '$l===' => '1',
                    '$c===' => 'list{list{0, 2}, list{3, 4}}',
                    '$m===' => '2',
                    '$d===' => 'list{2, 3, 3}',
                    '$x===' => '1',
                    '$y===' => '3',
                ],
            ],
            'callInTheKeyOfAnIncrementedArrayItemIsEvaluatedOnce' => [
                'code' => '<?php
                    $q = [0, 1, 2];
                    $a = [1, 2, 3];
                    $a[array_shift($q)]++;',
                'assertions' => [
                    '$q===' => 'list{1, 2}',
                    '$a===' => 'list{2, 2, 3}',
                ],
            ],
            'variableKeyOfAnIncrementedArrayItemIsReadWhenTheItemIsWritten' => [
                'code' => '<?php
                    $i = 0;
                    $a = [[1, 2], [3, 4]];
                    $a[$i][$i++]++;

                    $j = 0;
                    $b = [[1, 2], [3, 4]];
                    $x = $b[$j++][$j]++;',
                'assertions' => [
                    '$i===' => '1',
                    '$a===' => 'list{list{1, 2}, list{4, 4}}',
                    '$j===' => '1',
                    '$b===' => 'list{list{1, 3}, list{3, 4}}',
                    '$x===' => '2',
                ],
            ],
            'keysOfAnIncrementedArrayItemAreEvaluatedInOrder' => [
                'code' => '<?php
                    $i = 0;
                    $a = [[[1, 2, 3], [4, 5, 6]], [[7, 8, 9], [10, 11, 12]]];
                    $a[$i++][$i++][$i]++;',
                'assertions' => [
                    '$i===' => '2',
                    '$a===' => 'list{list{list{1, 2, 3}, list{4, 5, 7}}, list{list{7, 8, 9}, list{10, 11, 12}}}',
                ],
            ],
            'varAnnotationAppliesToTheKeysOfAnArrayItem' => [
                'code' => '<?php
                    /**
                     * @param mixed $i
                     * @param mixed $v
                     * @return array<int>
                     */
                    function f($i, $v): array {
                        $a = [];
                        /** @var int $i */
                        $a[$i++] = 0;
                        /** @var int */
                        $a[$i++] = $v;

                        return $a;
                    }',
            ],
            'variableAssignedInTheKeyOfAnArrayItemIsDefinedInTheValue' => [
                'code' => '<?php
                    function roots(object $node): array {
                        $roots = [];
                        $roots[spl_object_id($root = $node)] = $root;

                        return $roots;
                    }',
            ],
            'variableWrittenByReferenceInTheKeyOfAnArrayItemIsDefinedInTheValue' => [
                'code' => '<?php
                    /** @return array<int, array<string>> */
                    function matches(string $s): array {
                        $out = [];
                        $out[(int) preg_match("/(a)/", $s, $m)] = $m;

                        return $out;
                    }',
            ],
            'keyOfAnArrayItemWritingByReferenceIsEvaluatedBeforeTheValue' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function last(array &$list): int {
                        return array_pop($list) ?? 0;
                    }

                    final class Stack {
                        /** @param list<int> $list */
                        public function last(array &$list): int {
                            return array_pop($list) ?? 0;
                        }
                    }

                    /** @param non-empty-list<int> $list */
                    function builtin(array $list): array {
                        $out = [];
                        $out[array_pop($list)] = $list ? 1 : 2;

                        return $out;
                    }

                    /** @param non-empty-list<int> $list */
                    function ofTheProject(array $list): array {
                        $out = [];
                        $out[last($list)] = $list ? 1 : 2;

                        return $out;
                    }

                    /** @param non-empty-list<int> $list */
                    function method(array $list, Stack $stack): array {
                        $out = [];
                        $out[$stack->last($list)] = $list ? 1 : 2;

                        return $out;
                    }',
            ],
            'propertyWrittenByTheKeyOfAnArrayItemIsReadByTheValue' => [
                'code' => '<?php
                    final class Counter {
                        private int $i = 0;

                        private function next(): int {
                            return ++$this->i;
                        }

                        public function run(): array {
                            $this->i = 0;
                            $out = [];
                            $out[$this->next()] = $this->i === 0 ? "a" : "b";

                            return $out;
                        }
                    }',
            ],
            'variableWrittenByReferenceInADynamicPropertyNameIsDefinedInTheValue' => [
                'code' => '<?php
                    function f(stdClass $o, string $s): void {
                        $o->{"a" . (int) preg_match("/(a)/", $s, $m)} = $m;
                    }',
            ],
            'variableWrittenByReferenceInTheCallAPropertyIsReachedFromIsDefinedInTheValue' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                        public static int $j = 0;
                    }

                    /** @param-out int $n */
                    function a(?int &$n): A {
                        $n = 1;

                        return new A();
                    }

                    a($n)->i = $n;
                    a($m)::$j = $m;',
            ],
            'variableWrittenByReferenceInTheKeyOfAChainedAssignmentIsDefinedInTheValue' => [
                'code' => '<?php
                    /** @return array<int, array<string>> */
                    function matches(string $s): array {
                        $out = [];
                        $a = $out[(int) preg_match("/(a)/", $s, $m)] = $m;

                        return $out + [2 => $a];
                    }',
            ],
            'keysOfAChainedAssignmentAreEvaluatedOnceInOrder' => [
                'code' => '<?php
                    $i = 0;
                    $a = $b = [];
                    $a[$i++] = $b[$i++] = $i;',
                'assertions' => [
                    '$a===' => 'array{0: 2}',
                    '$b===' => 'array{1: 2}',
                    '$i===' => '2',
                ],
            ],
            'keyOfAnArrayItemReadsAVariableBeforeTheValueAssignsIt' => [
                'code' => '<?php
                    $i = 1;
                    $a = [];
                    $a[$i + 1] = $i = 5;',
                'assertions' => [
                    '$a===' => 'array{2: 5}',
                ],
            ],
            'propertyHoldingTheTargetIsReadAfterTheValue' => [
                'code' => '<?php
                    final class Node {
                        public ?Node $next = null;
                        public int $i = 0;
                        /** @var array<string, int> */
                        public array $items = [];
                    }

                    function f(Node $node, string $s): void {
                        $node->next = null;
                        $node->next->i = ($node->next = new Node())->i + 1;
                        $node->next = null;
                        $node->next->items[strtolower($s)] = ($node->next = new Node())->i + 1;
                    }',
            ],
            'keysOfADestructuringAreEvaluatedAfterTheValue' => [
                'code' => '<?php
                    $i = 0;
                    $a = [];
                    [$a[$i + 0]] = [$i = 3];',
                'assertions' => [
                    '$a===' => 'array{3: 3}',
                ],
            ],
            'offsetAssignedToAPossiblyUndefinedShapeMakesItsOtherOffsetsOptional' => [
                'code' => '<?php
                    function f(): void {
                        if (rand(0, 1)) {
                            $a = ["y" => 1];
                        }

                        $a["x"] = 2;

                        /** @psalm-check-type-exact $a = array{x: 2, y?: 1} */;
                    }

                    function g(): void {
                        if (rand(0, 1)) {
                            $a = ["y" => 1];
                        }

                        $a["y"] = 2;

                        /** @psalm-check-type-exact $a = array{y: 2} */;
                    }

                    function h(): void {
                        $c = ["y" => 1];
                        $c["x"] = 2;

                        /** @psalm-check-type-exact $c = array{x: 2, y: 1} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable'],
            ],
            'offsetAssignedToANullableShapeMakesItsOtherOffsetsOptional' => [
                'code' => '<?php
                    $a = rand(0, 1) ? ["y" => 1] : null;
                    $a["x"] = 2;

                    $b = rand(0, 1) ? ["x" => 1, "y" => 1] : null;
                    $b["x"] = 2;

                    $c = ["y" => 1];
                    $c["x"] = 2;',
                'assertions' => [
                    '$a===' => 'array{x: 2, y?: 1}',
                    '$b===' => 'array{x: 2, y?: 1}',
                    '$c===' => 'array{x: 2, y: 1}',
                ],
            ],
            'itemUnderALoopKeyNarrowedToOneValueIsOneTheArrayHas' => [
                'code' => '<?php
                    /** @param array<string, array{id: int, n?: string}> $x */
                    function f(array $x): void {
                        foreach ($x as $k => $_row) {
                            if ($k === "p") {
                                $x[$k]["n"] = "n";
                                echo $x[$k]["id"];
                            }
                        }
                    }',
            ],
            'arrayWrittenUnderALoopKeyNarrowedToOneValueKeepsItsType' => [
                'code' => '<?php
                    /**
                     * @param array<string, array{id: int, n?: string}> $x
                     * @return array<string, array{id: int, n?: string}>
                     */
                    function f(array $x): array {
                        foreach ($x as $k => $_row) {
                            if ($k === "p") {
                                $x[$k]["n"] = "n";
                            }
                        }
                        return $x;
                    }',
            ],
            'itemUnderALoopKeyNarrowedBySwitchIsOneTheArrayHas' => [
                'code' => '<?php
                    /** @param array<int, array{id: int, n?: string}> $x */
                    function f(array $x): void {
                        foreach ($x as $k => $_row) {
                            switch ($k) {
                                case 0:
                                    $x[$k]["n"] = "n";
                                    echo $x[$k]["id"];
                            }
                        }
                    }',
            ],
            'itemOfAnOptionalArrayOfKnownKeysLoopedOverIsOneItHolds' => [
                'code' => '<?php
                    /** @param array{a?: array{p: array{id: int, n?: string}, q: array{id: int, n?: string}}} $x */
                    function f(array $x): void {
                        foreach ($x["a"] ?? [] as $k => $_row) {
                            $x["a"][$k]["n"] = "n";
                            echo $x["a"][$k]["id"];
                        }
                    }

                    /** @param array{a?: array<"p"|"q", array{id: int, n?: string}>} $x */
                    function g(array $x): void {
                        foreach ($x["a"] ?? [] as $k => $_row) {
                            $x["a"][$k]["n"] = "n";
                        }
                        foreach ($x["a"] ?? [] as $row) {
                            echo $row["id"];
                        }
                    }',
            ],
            'itemOfAnOptionalArrayLoopedOverIsOneItHolds' => [
                'code' => '<?php
                    /** @param array{rows?: array<int, array{id: int, name?: string}>} $x */
                    function f(array $x): void {
                        foreach ($x["rows"] ?? [] as $k => $row) {
                            $x["rows"][$k]["name"] = "n" . $row["id"];
                            echo $x["rows"][$k]["id"];
                        }
                        foreach ($x["rows"] ?? [] as $row) {
                            echo $row["id"];
                        }
                        foreach (array_keys($x["rows"] ?? []) as $k) {
                            $x["rows"][$k]["name"] = "n";
                        }
                        foreach ($x["rows"] ?? [] as $row) {
                            echo $row["id"];
                        }
                    }',
            ],
            'writeUnderSeveralLiteralKeysOfAnOptionalItemTakesTheItemAsOneTheArrayHas' => [
                'code' => '<?php
                    /**
                     * @param array{a?: array{p: array{c: int, d: int}, q: array{c: int, d: int}}} $x
                     * @param "p"|"q" $k
                     */
                    function f(array $x, string $k): void {
                        $x["a"][$k]["c"] = 1;
                        /** @psalm-check-type-exact $x = array{a: array{p: array{c: int, d: int}, q: array{c: int, d: int}}|array{p?: array{c: 1, d: int}, q?: array{c: 1, d: int}}} */;
                    }',
            ],
            'offsetAssignedToAnOptionalItemMakesItsOtherOffsetsOptional' => [
                'code' => '<?php
                    /** @param array{a?: array{t: int}} $x */
                    function f(array $x): void {
                        $x["a"]["y"] = 2;

                        /** @psalm-check-type-exact $x = array{a: array{t?: int, y: 2}} */;
                    }

                    /** @param array{a?: array{t: int}} $x */
                    function g(array $x): void {
                        $x["a"]["b"]["y"] = 2;

                        /** @psalm-check-type-exact $x = array{a: array{b: array{y: 2}, t?: int}} */;
                    }

                    /** @param array{a: array{t: int}} $x */
                    function h(array $x): void {
                        $x["a"]["y"] = 2;

                        /** @psalm-check-type-exact $x = array{a: array{t: int, y: 2}} */;
                    }

                    function i(): void {
                        $a = [1 => ["flags" => [1], "options" => []]];
                        if (rand(0, 1)) {
                            $a[2] = ["flags" => [], "options" => []];
                        }
                        foreach ($a as $k => $d) {
                            $a[$k]["flags"] = array_merge($d["flags"], [3]);
                        }

                        /** @psalm-check-type-exact $a = array{1: array{flags: non-empty-list<1|3>, options: array<never, never>}, 2?: array{flags: list<1|3>, options: array<never, never>}} */;
                    }

                    $items = [];
                    try {
                        $items["a"]["b"]["t"] = random_int(0, 9);
                    } catch (Exception $_) {
                    }
                    $items["a"]["b"]["y"] = 2;',
                'assertions' => [
                    '$items===' => 'array{a: array{b: array{t?: int<0, 9>, y: 2}}}',
                ],
            ],
            'offsetsAssignedUnderAnOptionalOrNullItemMakeItsOtherOffsetsOptional' => [
                'code' => '<?php
                    /** @param array{a?: array{b: array{t: int}}} $x */
                    function deeper(array $x): void {
                        $x["a"]["b"]["y"] = 2;

                        /** @psalm-check-type-exact $x = array{a: array{b: array{t?: int, y: 2}}} */;
                    }

                    /** @param array{a?: array{t: int}} $x */
                    function appended(array $x): void {
                        $x["a"][] = 2;

                        /** @psalm-check-type-exact $x = array{a: array{t?: int, ...<int<0, max>, 2>}} */;
                    }

                    /** @param array{a?: array{t: int}} $x */
                    function underAComputedKey(array $x, string $k): void {
                        $x["a"][$k] = 2;

                        /** @psalm-check-type-exact $x = array{a: array{t?: int, ...<string, 2>}} */;
                    }

                    /** @param array{a: array{t: int}|null} $x */
                    function underAComputedKeyOfNull(array $x, string $k): void {
                        $x["a"][$k] = 2;

                        /** @psalm-check-type-exact $x = array{a: array{t?: int, ...<string, 2>}} */;
                    }

                    /** @param array{a: array{t: int}} $x */
                    function underAComputedKeyOfAnItemItHas(array $x, string $k): void {
                        $x["a"][$k] = 2;

                        /** @psalm-check-type-exact $x = array{a: array{t: int, ...<string, 2>}} */;
                    }',
            ],
            'appendUnderANullableArrayKeepsTheItemsItHas' => [
                'code' => '<?php
                    /** @param array{x: list<int>}|null $a */
                    function f(?array $a): bool {
                        $a["x"][] = 1;

                        /** @psalm-check-type-exact $a = array{x: non-empty-list<int>} */;

                        return $a["x"][0] === 5;
                    }

                    /** @param null|array{x: list<int>} $a */
                    function nullFirst(?array $a): void {
                        $a["x"][] = 1;

                        /** @psalm-check-type-exact $a = array{x: non-empty-list<int>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'appendUnderANullablePropertyKeepsTheItemsItHas' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, list<int>>|null */
                        private ?array $byName = null;

                        public function f(): void {
                            $this->byName["a"][] = 1;
                            foreach ($this->byName["a"] as $v) {
                                if ($v !== 1) {
                                    echo $v;
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'literalKeyWrittenUnderANullableArrayMakesTheOtherOffsetsOptional' => [
                'code' => '<?php
                    /** @param array{x: array{k: int, z: string}}|null $a */
                    function f(?array $a): void {
                        $a["x"]["k"] = 1;

                        /** @psalm-check-type-exact $a = array{x: array{k: 1, z?: string}} */;
                    }

                    /**
                     * @template T of array{x: array{k: int, z: string}}|null
                     * @param T $a
                     */
                    function ofATemplate($a): string {
                        $a["x"]["k"] = 1;

                        return $a["x"]["z"] ?? "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'writeOnANullToIgnoreKeepsTheOtherKeys' => [
                'code' => '<?php
                    /**
                     * @return array{a: string, b: string}|null
                     * @psalm-ignore-nullable-return
                     */
                    function row(): ?array {
                        return rand(0, 1) ? ["a" => "x", "b" => "y"] : null;
                    }

                    /**
                     * @return array{a: array{x: int, y: int}, b: int}|null
                     * @psalm-ignore-nullable-return
                     */
                    function nested(): ?array {
                        return rand(0, 1) ? ["a" => ["x" => 1, "y" => 2], "b" => 3] : null;
                    }

                    /**
                     * @return null
                     * @psalm-ignore-nullable-return
                     */
                    function onlyNull() {
                        return null;
                    }

                    /** @return array{a: string, b: string}|null */
                    function honest(): ?array {
                        return row();
                    }

                    $row = row();
                    $row["a"] = "z";

                    $nested = nested();
                    $nested["a"]["x"] = 5;

                    $only_null = onlyNull();
                    $only_null["a"] = "z";

                    $honest = honest();
                    $honest["a"] = "z";',
                'assertions' => [
                    '$row===' => "array{a: 'z', b: string}",
                    '$nested===' => 'array{a: array{x: 5, y: int}, b: int}',
                    '$only_null===' => "array{a: 'z'}",
                    '$honest===' => "array{a: 'z', b?: string}",
                ],
            ],
            'variableKeyWrittenInAnItemThatIsANullToIgnoreKeepsTheOtherKeys' => [
                'code' => '<?php
                    /**
                     * @return array{x: int, y: int, ...<string, int>}|null
                     * @psalm-ignore-nullable-return
                     */
                    function item(): ?array {
                        return rand(0, 1) ? ["x" => 1, "y" => 2] : null;
                    }

                    /** @return array{x: int, y: int, ...<string, int>}|null */
                    function honest(): ?array {
                        return item();
                    }

                    /**
                     * @return null
                     * @psalm-ignore-nullable-return
                     */
                    function onlyNull() {
                        return null;
                    }

                    function getKey(): string {
                        return (string) rand();
                    }

                    $item = ["i" => item()];
                    $item["i"][getKey()] = 5;

                    $honest = ["i" => honest()];
                    $honest["i"][getKey()] = 5;

                    $only_null = ["i" => onlyNull()];
                    $only_null["i"][getKey()] = 5;

                    $missing = rand(0, 1) ? ["i" => item()] : [];
                    $missing["i"][getKey()] = 5;',
                'assertions' => [
                    '$item===' => 'array{i: array{x: int, y: int, ...<string, int>}}',
                    '$honest===' => 'array{i: array{x?: int, y?: int, ...<string, int>}}',
                    '$only_null===' => 'array{i: non-empty-array<string, 5>}',
                    '$missing===' => 'array{i: array{x?: int, y?: int, ...<string, int>}}',
                ],
            ],
            'itemOfAWeakMapIsNotNull' => [
                'code' => '<?php
                    /** @param WeakMap<object, string> $map */
                    function getName(WeakMap $map, object $key): string {
                        $name = $map[$key];
                        /** @psalm-check-type-exact $name = string */;

                        return $name;
                    }

                    /** @param WeakMap<object, string> $map */
                    function getNameOrNull(WeakMap $map, object $key): ?string {
                        $name = $map[$key] ?? null;
                        /** @psalm-check-type-exact $name = string|null */;

                        return $name;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableKeyWrittenUnderANullableArrayKeepsTheOffsetsItHas' => [
                'code' => '<?php
                    /** @param array{x: array{z: string}}|null $a */
                    function underALiteralKey(?array $a, string $k): void {
                        $a["x"][$k] = 1;

                        /** @psalm-check-type-exact $a = array{x: array{z?: 1|string, ...<string, 1>}} */;
                    }

                    /** @param array<string, array{id: int, n?: string}>|null $x */
                    function underALoopKey(?array $x): void {
                        foreach ($x ?? [] as $k => $_row) {
                            $x[$k]["n"] = "n";
                            echo $x[$k]["id"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'writeSeveralLevelsUnderANullableArrayKeepsWhatEachLevelHolds' => [
                'code' => '<?php
                    /** @param array{x: array{y: list<int>, o: int}}|null $a */
                    function append(?array $a): void {
                        $a["x"]["y"][] = 1;

                        /** @psalm-check-type-exact $a = array{x: array{o?: int, y: non-empty-list<int>}} */;
                    }

                    /** @param array{x: array{y: array{k: int, z: string}, o: int}}|null $a */
                    function literalKey(?array $a): void {
                        $a["x"]["y"]["k"] = 1;

                        /** @psalm-check-type-exact $a = array{x: array{o?: int, y: array{k: 1, z?: string}}} */;
                    }

                    /** @param array{x: array{y: list<int>}|null} $a */
                    function nullInTheMiddle(array $a): void {
                        $a["x"]["y"][] = 1;

                        /** @psalm-check-type-exact $a = array{x: array{y: non-empty-list<int>}} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'nestedWriteIntoANullableArrayAccessKeepsTheItemsItHas' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, array<string, int>>|null $a */
                    function f(?ArrayAccess $a): void {
                        $a["x"]["y"] = 1;

                        /** @psalm-check-type-exact $a = ArrayAccess<string, array<string, int>>|array{x: array{y: 1, ...<string, int>}} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'writeIntoAnArrayAccessItemThatMayBeMissingKeepsTheObject' => [
                'code' => '<?php
                    /** @param array{x: ArrayObject<int, int>}|null $a */
                    function underNull(?array $a): void {
                        $a["x"][1] = 1;

                        /** @psalm-check-type-exact $a = array{x: ArrayObject<int, int>|array{1: 1}} */;
                    }

                    /** @param array{x?: ArrayObject<int, int>} $a */
                    function optional(array $a): void {
                        $a["x"][1] = 1;

                        /** @psalm-check-type-exact $a = array{x: ArrayObject<int, int>|array{1: 1}} */;
                    }

                    /** @param array{x: ArrayObject<int, int>}|null $a */
                    function underAKeyInAVariable(?array $a): void {
                        $k = "x";
                        $a[$k][1] = 1;

                        /** @psalm-check-type-exact $a = array{x: ArrayObject<int, int>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'writeIntoAnArrayAccessItemKnownToBeSetGivesTheObject' => [
                'code' => '<?php
                    /** @param array{x?: ArrayObject<int, int>} $a */
                    function f(array $a): void {
                        if (isset($a["x"])) {
                            $a["x"][1] = 1;
                            echo $a["x"]->count();
                        }
                    }

                    /** @param array{x?: ArrayObject<int, int>} $a */
                    function g(array $a): void {
                        $a["x"] ??= new ArrayObject([1]);
                        $a["x"][1] = 1;
                        echo $a["x"]->count();
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'writeUnderSeveralLiteralKeysOfANullableArrayKeepsTheItemsApart' => [
                'code' => '<?php
                    /**
                     * @param "x"|"y" $k
                     * @param array{x: list<int>, y: list<string>}|null $a
                     * @return list<int>
                     */
                    function append(?array $a, string $k): array {
                        $a[$k][] = 1;

                        return $a["x"] ?? [];
                    }

                    /**
                     * @param "x"|"y" $k
                     * @param array{x: array{i: int}, y: array{s: string}}|null $a
                     */
                    function literalKey(?array $a, string $k): void {
                        $a[$k]["n"] = 1;

                        /** @psalm-check-type-exact $a = array{x: array{i: int, n?: 1}, y: array{n?: 1, s: string}}|array{x?: array{n: 1}, y?: array{n: 1}} */;
                    }

                    /**
                     * @template T of array{x: list<int>, y: list<string>}|null
                     * @param T $a
                     * @param "x"|"y" $k
                     * @return list<int>
                     */
                    function ofATemplate($a, string $k): array {
                        $a[$k][] = 1;

                        return $a["x"] ?? [];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'objectKeyWrittenIntoAnOptionalObjectStorageKeepsOnlyTheObject' => [
                'code' => '<?php
                    /** @param array{x?: SplObjectStorage<object, int>} $a */
                    function optional(array $a, stdClass $o): int {
                        $a["x"][$o] = 1;

                        return $a["x"]->count();
                    }

                    /** @param array{x: SplObjectStorage<object, int>}|null $a */
                    function underNull(?array $a, stdClass $o): int {
                        $a["x"][$o] = 1;

                        return $a["x"]->count();
                    }

                    /**
                     * @template T of object
                     * @param array{x?: SplObjectStorage<T, int>} $a
                     * @param T $o
                     */
                    function ofATemplate(array $a, object $o): int {
                        $a["x"][$o] = 1;

                        return $a["x"]->count();
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'objectKeyWrittenIntoANullableObjectStorageKeepsOnlyTheObject' => [
                'code' => '<?php
                    final class A {
                        /** @var SplObjectStorage<object, int>|null */
                        private static ?SplObjectStorage $all = null;

                        /** @var SplObjectStorage<object, int>|null */
                        private ?SplObjectStorage $own = null;

                        public static function add(stdClass $o): int {
                            self::$all[$o] = 1;

                            return self::$all->count();
                        }

                        public function addOwn(stdClass $o): int {
                            $this->own[$o] = 1;

                            return isset($this->own[$o]) ? $this->own->count() : 0;
                        }
                    }

                    final class Items {
                        /** @var array<string, SplObjectStorage<object, int>|null> */
                        private static array $all = [];

                        /** @var array{m: SplObjectStorage<object, int>|null} */
                        private array $own = ["m" => null];

                        public static function add(string $k, stdClass $o): void {
                            self::$all[$k][$o] = 1;
                        }

                        public function addOwn(stdClass $o): int {
                            $this->own["m"][$o] = 1;

                            return $this->own["m"]->count();
                        }
                    }

                    /** @template T of object */
                    final class OfATemplate {
                        /** @var SplObjectStorage<T, int>|null */
                        private ?SplObjectStorage $own = null;

                        /** @param T $o */
                        public function addOwn(object $o): int {
                            $this->own[$o] = 1;

                            return $this->own->count();
                        }
                    }

                    /**
                     * @template T of SplObjectStorage<object, int>
                     * @param T|null $s
                     */
                    function ofATemplate(?SplObjectStorage $s, stdClass $o): int {
                        $s[$o] = 1;

                        return $s->count();
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'offsetZeroAssignedToANullableListKeepsItAList' => [
                'code' => '<?php
                    /** @return list<int>|null */
                    function getList(): ?array {
                        return rand(0, 1) ? [1] : null;
                    }

                    $a = getList();
                    $a[0] = 5;

                    $b = rand(0, 1) ? [1, 2] : null;
                    $b[0] = 5;

                    $c = rand(0, 1) ? [] : null;
                    $c[0] = 5;

                    /** @param list<int> $l */
                    function takesList(array $l): void {}

                    /** @param list<int>|null $l */
                    function f(?array $l): void {
                        $l[0] = 5;
                        takesList($l);
                    }',
                'assertions' => [
                    '$a===' => 'list{5, ...<int>}',
                    '$b===' => 'list{0: 5, 1?: 2}',
                    '$c===' => 'array{0: 5}',
                ],
            ],
            'offsetAssignedToANullableStringMakesTheNullAnArray' => [
                'code' => '<?php
                    $s = rand(0, 1) ? "abc" : null;
                    $s[0] = "x";

                    $a = ["k" => rand(0, 1) ? "abc" : null];
                    $a["k"][0] = "x";

                    /**
                     * @template T of string
                     * @param T|null $s
                     * @return T|"x"
                     */
                    function f($s) {
                        $s[0] = "x";
                        return is_array($s) ? $s[0] : $s;
                    }

                    /** @param decimal-int-string|null $s */
                    function g($s): string {
                        $s[0] = "1";
                        return is_array($s) ? $s[0] : $s;
                    }',
                'assertions' => [
                    '$s===' => '\'xbc\'|list{\'x\'}',
                    '$a===' => 'array{k: \'xbc\'|list{\'x\'}}',
                ],
            ],
            'assignToTheItemOfAnArrayAFunctionReturnsByReference' => [
                'code' => '<?php
                    function &ensureArray(array &$what): array {
                        return $what;
                    }

                    $f = [];
                    ensureArray($f)[] = "foobar";',
            ],
            'assignToTheItemOfAnArrayAMethodReturnsByReference' => [
                'code' => '<?php
                    final class Bag {
                        private array $items = [];

                        public function &items(): array {
                            return $this->items;
                        }

                        public static function &of(array &$what): array {
                            return $what;
                        }
                    }

                    $bag = new Bag();
                    $bag->items()[] = "foo";
                    $a = [];
                    Bag::of($a)["k"] = "bar";',
            ],
            'assignToTheItemOfAnArrayAMethodOfAMixedReceiverReturns' => [
                'code' => '<?php
                    final class Query
                    {
                        /** @var array<string, array<string, string>> */
                        private array $tables = [];

                        /** @return array<string, array<string, string>> */
                        public function &getTables(): array
                        {
                            return $this->tables;
                        }

                        /** @var array<string, int> */
                        private static array $shared = [];

                        /** @return array<string, int> */
                        public static function &shared(): array
                        {
                            return self::$shared;
                        }
                    }

                    /** @psalm-suppress MixedMethodCall, MixedArrayAssignment, MixedArrayAccess */
                    function nested(mixed $query, string $alias): void
                    {
                        $query->getTables()[$alias]["condition"] = "a = b";
                    }

                    /** @psalm-suppress MixedMethodCall, MixedArrayAssignment */
                    function oneLevel(mixed $query, string $alias): void
                    {
                        $query->getTables()[$alias] = ["condition" => "a = b"];
                    }

                    /** @psalm-suppress MixedMethodCall */
                    function ofAStaticCall(mixed $class, string $alias): void
                    {
                        $class::shared()[$alias] = 1;
                    }

                    /** @psalm-suppress MixedFunctionCall, MixedArrayAssignment */
                    function ofAClosure(mixed $callback, string $alias): void
                    {
                        $callback()[$alias] = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentAddsAKeyMissingFromASealedShape' => [
                'code' => '<?php
                    $e = ["a" => 1];
                    $e["b"] ??= 2;

                    $n = ["a" => 1];
                    $n["b"]["c"] ??= 2;

                    /** @param array<string, mixed> $r */
                    function f(array $r): array {
                        $r["k"] = ["a" => 1];
                        $r["k"]["b"] ??= 2;
                        return $r;
                    }',
                'assertions' => [
                    '$e===' => 'array{a: 1, b: 2}',
                    '$n===' => 'array{a: 1, b: array{c: 2}}',
                ],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'coalesceAssignmentKeepsTheValueOfAnOptionalKey' => [
                'code' => '<?php
                    /** @return array{a: int, b?: string} */
                    function get(): array {
                        return ["a" => 1];
                    }

                    $e = get();
                    $e["b"] ??= 2;',
                'assertions' => [
                    '$e===' => 'array{a: int, b: 2|string}',
                ],
            ],
            'coalesceAssignmentOnTwoOptionalKeysOfAnArrayWithAShapeIntersection' => [
                'code' => '<?php
                    /** @var array{name?: string, age?: int}&array $data */
                    $data = [];
                    $data["name"] ??= "noname";
                    $data["age"] ??= 90;',
                'assertions' => [
                    '$data' => 'array{age: int, name: string, ...<array-key, mixed>}',
                ],
            ],
            'arrayKeyOfAnIgnoredNullableReturnIsNotNullable' => [
                'code' => '<?php
                    class TestModel
                    {
                        /** @psalm-ignore-nullable-return */
                        public function getName(): ?string
                        {
                            return mt_rand(1, 100) > 1 ? "foo" : null;
                        }
                    }

                    $model = new TestModel();
                    $a = [$model->getName() => ["bar" => "baz"]];
                    $b = [$model->getName() => 1, "x" => 2];',
                'assertions' => [
                    '$a===' => 'non-empty-array<string, array{bar: \'baz\'}>',
                    '$b===' => 'array{x: 2, ...<string, 1>}',
                ],
            ],
            'keyedArrayWithKeysThatAreTypeOperators' => [
                'code' => '<?php
                    /**
                     * @param array{as?: string, of: int, is: bool} $shape
                     * @return array{as: string, of: int}
                     */
                    function read(array $shape): array {
                        return [
                            "as" => $shape["as"] ?? "x",
                            "of" => $shape["of"],
                        ];
                    }

                    /** @var array{as: int} $check */
                    $check = ["as" => 1];
                    $value = $check["as"];',
                'assertions' => ['$value===' => 'int'],
            ],
            'typeOperatorsAfterAShapeKeyStayOperators' => [
                'code' => '<?php
                    /**
                     * @template T as array{as: int}
                     * @param T $shape
                     * @return (T is array{as: 1} ? string : int)
                     */
                    function pick(array $shape): string|int {
                        return $shape["as"] === 1 ? "one" : 2;
                    }

                    $result = pick(["as" => 2]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixedOrStringOffsetAssignedToAnEmptyArrayMakesAnArrayKey' => [
                'code' => '<?php
                    /** @var list<mixed> $items */
                    $items = [];
                    $final = [];
                    foreach ($items as $value) {
                        if (!isset($value["bar"]) || !is_string($value["bar"])) {
                            continue;
                        }

                        $negative = $value["bar"];
                        $final[$negative] = "abc";
                    }',
                'assertions' => [
                    '$final' => 'array<array-key, string>',
                ],
                'ignored_issues' => [
                    'MixedArgument', 'MixedArrayAccess', 'MixedArrayOffset', 'MixedAssignment', 'MixedOperand',
                ],
            ],
            'mixedOrStringOffsetAssignedToAShapeMakesAnArrayKey' => [
                'code' => '<?php
                    /** @var list<mixed> $items */
                    $items = [];
                    $keyed = ["x" => 1];
                    foreach ($items as $value) {
                        if (!isset($value["bar"]) || !is_string($value["bar"])) {
                            continue;
                        }

                        $negative = $value["bar"];
                        $keyed[$negative] = 2;
                    }',
                'assertions' => [
                    '$keyed' => 'array{x: int, ...<array-key, int>}',
                ],
                'ignored_issues' => [
                    'MixedArgument', 'MixedArrayAccess', 'MixedArrayOffset', 'MixedAssignment', 'MixedOperand',
                ],
            ],
            'templateKeyInferredFromAMixedOrStringArgumentMakesAnArrayKey' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @param K $k
                     * @return array<K, int>
                     */
                    function mk($k): array {
                        return [$k => 1];
                    }

                    /** @var list<mixed> $items */
                    $items = [];
                    $made = [];
                    foreach ($items as $value) {
                        if (!isset($value["bar"]) || !is_string($value["bar"])) {
                            continue;
                        }

                        $negative = $value["bar"];
                        $made = mk($negative);
                    }',
                'assertions' => [
                    '$made' => 'array<array-key, int>',
                ],
                'ignored_issues' => [
                    'MixedArgument', 'MixedArrayAccess', 'MixedArrayOffset', 'MixedAssignment', 'MixedOperand',
                ],
            ],
            'floatLiteralKeysOutsideTheRangeOfAnIntAreInts' => [
                'code' => '<?php
                    $big = [1.0e30 => 1];
                    $notANumber = [NAN => 2];
                    $infinite = [INF => 3, -INF => 4];',
                'assertions' => [
                    '$big===' => 'non-empty-array<int, 1>',
                    '$notANumber===' => 'non-empty-array<int, 2>',
                    '$infinite===' => 'non-empty-array<int, 3|4>',
                ],
                'ignored_issues' => ['InvalidArrayOffset'],
            ],

            'decimalIntStringKeysAreInts' => [
                'code' => '<?php
                    /** @return decimal-int-string */
                    function decimalInt(): string {
                        return "12";
                    }

                    /** @return non-decimal-int-string */
                    function nonDecimalInt(): string {
                        return "abc";
                    }

                    /** @return array<decimal-int-string, string> */
                    function byId(): array {
                        return [];
                    }

                    $d = decimalInt();
                    $n = nonDecimalInt();
                    $a = [$d => 1];
                    $b = [$n => 1];
                    $c = [];
                    $c[$d] = 1;
                    $keys = array_keys(byId());
                    $e = byId()[$d] ?? null;
                    $f = (string) random_int(0, PHP_INT_MAX);
                    $g = (int) $d;
                    $h = null;
                    if ($d === "12") {
                        $h = $d;
                    }',
                'assertions' => [
                    '$a===' => 'non-empty-array<int, 1>',
                    '$b===' => 'non-empty-array<non-decimal-int-string, 1>',
                    '$c===' => 'non-empty-array<int, 1>',
                    '$keys===' => 'list<int>',
                    '$e===' => 'null|string',
                    '$f===' => 'decimal-int-string',
                    '$g===' => 'int',
                    '$h===' => "'12'|null",
                ],
            ],
            'decimalIntStringKeysOfInferredArraysAreInts' => [
                'code' => '<?php
                    /** @return decimal-int-string */
                    function decimalInt(): string {
                        return "12";
                    }

                    /** @return non-decimal-int-string */
                    function nonDecimalInt(): string {
                        return "abc";
                    }

                    $flipped = array_flip([decimalInt()]);
                    $filled = array_fill_keys([decimalInt()], 1);
                    $combined = array_combine([decimalInt()], [1]);
                    $kept = array_flip([nonDecimalInt()]);',
                'assertions' => [
                    '$flipped===' => 'non-empty-array<int, 0>',
                    '$filled===' => 'non-empty-array<int, 1>',
                    '$combined===' => 'false|non-empty-array<int, 1>',
                    '$kept===' => 'non-empty-array<non-decimal-int-string, 0>',
                ],
            ],
            'intStringKeyIsAbsorbedOnlyByUnboundedInts' => [
                'code' => '<?php
                    /**
                     * @param array<literal-int|\'5\', string> $literal
                     * @param array<int<0, 10>|\'5\', string> $range
                     * @param array<int|\'5\', string> $int
                     */
                    function f(array $literal, array $range, array $int): void {
                        /** @psalm-check-type-exact $literal = array<literal-int, string> */
                        /** @psalm-check-type-exact $range = array<5|int<0, 10>, string> */
                        /** @psalm-check-type-exact $int = array<int, string> */
                    }',
            ],
            'templateBoundedByDecimalIntStringsKeysAreInts' => [
                'code' => '<?php
                    /**
                     * @template T of decimal-int-string
                     * @param array<T, string> $a
                     * @param T $t
                     * @return list<int>
                     */
                    function keys(array $a, string $t): array {
                        $keys = [];
                        foreach ($a as $k => $_) {
                            /** @psalm-check-type-exact $k = int */
                            $keys[] = $k;
                        }
                        $b = [$t => 1];
                        /** @psalm-check-type-exact $b = non-empty-array<int, 1> */
                        $c = [];
                        $c[$t] = 1;
                        /** @psalm-check-type-exact $c = non-empty-array<int, 1> */
                        return $keys;
                    }

                    /**
                     * @template T of \'5\'|\'x\'
                     * @param array<T, string> $a
                     * @return list<5|T>
                     */
                    function literalKeys(array $a): array {
                        $keys = [];
                        foreach ($a as $k => $_) {
                            if (is_int($k)) {
                                /** @psalm-check-type-exact $k = 5 */
                            }
                            $keys[] = $k;
                        }
                        return $keys;
                    }

                    /** @param array<int, string> $a */
                    function takesInts(array $a): void {
                        keys($a, "5");
                    }',
            ],
            'decimalIntStringKeysAreIntsInEveryArrayType' => [
                'code' => '<?php
                    /**
                     * @psalm-type Id = decimal-int-string
                     */
                    final class A {
                        /** @return array<Id, int> */
                        public static function aliased(): array {
                            return [];
                        }
                    }

                    /** @return non-empty-array<decimal-int-string, int> */
                    function nonEmpty(): array {
                        return [1];
                    }

                    /** @return array{a: int, ...<decimal-int-string, int>} */
                    function unsealed(): array {
                        return ["a" => 1];
                    }

                    /** @return array<decimal-int-string|"a", int> */
                    function withLiteral(): array {
                        return [];
                    }

                    /** @return iterable<decimal-int-string, int> */
                    function generator(): iterable {
                        yield "1" => 1;
                    }

                    foreach (A::aliased() as $aliased => $_) {
                        /** @psalm-check-type-exact $aliased = int */
                    }
                    foreach (nonEmpty() as $non_empty => $_) {
                        /** @psalm-check-type-exact $non_empty = int */
                    }
                    foreach (unsealed() as $unsealed => $_) {
                        /** @psalm-check-type-exact $unsealed = "a"|int */
                    }
                    foreach (withLiteral() as $with_literal => $_) {
                        /** @psalm-check-type-exact $with_literal = "a"|int */
                    }
                    foreach (generator() as $yielded => $_) {
                        /** @psalm-check-type-exact $yielded = decimal-int-string */
                    }',
            ],
            'numericStringKeysCanBeInts' => [
                'code' => '<?php
                    /** @return numeric-string */
                    function numeric(): string {
                        return "12";
                    }

                    /** @return lowercase-string&numeric-string */
                    function lowercaseNumeric(): string {
                        return "12";
                    }

                    /** @return array<numeric-string, int> */
                    function byNumeric(): array {
                        return [];
                    }

                    $n = numeric();
                    $literal = [$n => 1];
                    $assigned = [];
                    $assigned[$n] = 1;
                    $nested = [];
                    $nested[$n]["y"] = 1;
                    $mixed_keys = [$n => 1, "5" => 2];
                    $lowercase = [lowercaseNumeric() => 1];
                    $flipped = array_flip([$n]);
                    $docblock_keys = array_keys(byNumeric());',
                'assertions' => [
                    '$literal===' => 'non-empty-array<int|numeric-string, 1>',
                    '$assigned===' => 'non-empty-array<int|numeric-string, 1>',
                    '$nested===' => 'non-empty-array<int|numeric-string, array{y: 1}>',
                    '$mixed_keys===' => 'array{5: 2, ...<int|numeric-string, 1>}',
                    '$lowercase===' => 'non-empty-array<int|lowercase-string&numeric-string, 1>',
                    '$flipped===' => 'non-empty-array<int|numeric-string, 0>',
                    '$docblock_keys===' => 'list<int|numeric-string>',
                ],
            ],
            'stringKeyReadFromAnArrayMayBeAnInt' => [
                'code' => '<?php
                    function takesInt(int $i): void {}
                    function takesString(string $s): void {}

                    /** @param array<string, int> $a */
                    function cast(array $a): void {
                        foreach ($a as $k => $_) {
                            takesString((string) $k);
                        }
                    }

                    /** @param array<string, int> $a */
                    function isInt(array $a): void {
                        foreach ($a as $k => $_) {
                            if (is_int($k)) {
                                takesInt($k);
                            } else {
                                takesString($k);
                            }
                        }
                    }

                    /** @param array<string, int> $a */
                    function isString(array $a): void {
                        foreach ($a as $k => $_) {
                            if (is_string($k)) {
                                takesString($k);
                            } else {
                                takesInt($k);
                            }
                        }
                    }

                    /** @param array<string, int> $a */
                    function identical(array $a, int $i): void {
                        foreach ($a as $k => $_) {
                            if ($k === 5 || $k === $i) {
                                takesInt($k);
                            }

                            if ($i === $k) {
                                takesInt($k);
                            }

                            if ($k !== 5 && $i !== $k) {
                                takesString((string) $k);
                            }
                        }
                    }',
            ],
            'stringKeyOfALocalArrayMayBeAnInt' => [
                'code' => '<?php
                    function f(string $s): void {
                        $a = [$s => 1];

                        foreach ($a as $k => $_) {
                            echo (string) $k;
                        }
                    }',
            ],
            'stringKeyOfATemplateShapeOrIterableMayBeAnInt' => [
                'code' => '<?php
                    /**
                     * @template K as string
                     * @param array<K, int> $a
                     */
                    function template(array $a): void {
                        foreach ($a as $k => $_) {
                            echo (string) $k;
                            echo is_int($k) ? 1 : 2;
                        }
                    }

                    /** @param array{a: int, ...<string, int>} $a */
                    function shape(array $a): void {
                        foreach ($a as $k => $_) {
                            echo (string) $k;
                        }
                    }

                    /** @param iterable<string, int> $a */
                    function iterate(iterable $a): void {
                        foreach ($a as $k => $_) {
                            echo (string) $k;
                        }
                    }',
            ],
            'stringKeyReturnedByAFunctionMayBeAnInt' => [
                'code' => '<?php
                    /** @param non-empty-array<string, int> $a */
                    function direct(array $a): void {
                        echo (string) array_key_first($a);
                        echo (string) array_key_last($a);
                        echo (string) array_rand($a);
                        echo is_int(array_key_first($a)) ? 1 : 2;
                        echo is_string(array_key_last($a)) ? 1 : 2;
                        echo is_int(array_rand($a)) ? 1 : 2;
                    }

                    /** @param array<string, int> $a */
                    function nullable(array $a): void {
                        $k = key($a);
                        if ($k !== null) {
                            echo (string) $k;
                        }

                        $k = array_search(5, $a, true);
                        if ($k !== false) {
                            echo (string) $k;
                        }

                        $k = array_find_key($a, fn(int $i): bool => $i > 1);
                        if ($k !== null) {
                            echo (string) $k;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'stringKeyOfAnArrayGivenToATemplatedIterableMayBeAnInt' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @param iterable<K, mixed> $values
                     * @return list<K>
                     */
                    function keysOf(iterable $values): array {
                        $keys = [];
                        foreach ($values as $k => $_) {
                            $keys[] = $k;
                        }
                        return $keys;
                    }

                    /**
                     * @param array<string, int> $array
                     * @param array{a: int, ...<string, int>} $shape
                     * @param iterable<string, int> $iterable
                     */
                    function f(array $array, array $shape, iterable $iterable): void {
                        foreach (keysOf($array) as $k) {
                            echo (string) $k;
                            echo is_int($k) ? 1 : 2;
                        }

                        foreach (keysOf($shape) as $k) {
                            echo (string) $k;
                            echo is_int($k) ? 1 : 2;
                        }

                        foreach (keysOf($iterable) as $k) {
                            echo (string) $k;
                            echo is_int($k) ? 1 : 2;
                        }
                    }',
            ],
            'stringKeysListedByArrayKeysMayBeInts' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        $keys = array_keys($a);

                        foreach ($keys as $k) {
                            echo (string) $k;
                            echo is_int($k) ? 1 : 2;
                        }

                        sort($keys);

                        foreach (array_unique($keys) as $k) {
                            echo (string) $k;
                        }

                        echo implode(",", array_map(fn($k) => (string) $k, $keys));
                    }

                    function knownCount(string $a, string $b): void {
                        echo (string) array_keys([$a => 1, $b => 2])[0];
                    }',
            ],
            'narrowedOrCopiedStringKeyMayBeAnInt' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function narrowed(array $a): void {
                        foreach ($a as $k => $_) {
                            if ($k === "" || $k === "x") {
                                continue;
                            }

                            echo (string) $k;
                        }
                    }

                    /** @param array<string, int> $a */
                    function copied(array $a, bool $b): void {
                        foreach ($a as $k => $_) {
                            $l = $b ? $k : "z";
                            echo (string) $l;
                        }
                    }

                    /** @param array<string, int> $a */
                    function inALoop(array $a, string $k): void {
                        while (rand(0, 1)) {
                            echo (string) $k;

                            foreach ($a as $k => $_) {
                            }
                        }
                    }',
            ],
            'stringKeyGivenToACallbackMayBeAnInt' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function sortKeys(array $a): void {
                        uksort($a, fn($x, $y) => strcmp((string) $x, (string) $y));
                    }

                    /** @param array<string, int> $a */
                    function walk(array $a): void {
                        array_walk($a, function (int $v, $k): void {
                            echo $v, (string) $k;
                        });
                    }

                    /**
                     * @param array<string, int> $a
                     * @return array<string, int>
                     */
                    function filter(array $a): array {
                        return array_filter($a, fn($k) => is_int($k), ARRAY_FILTER_USE_KEY);
                    }

                    /**
                     * @template K of array-key
                     * @param array<K, int> $a
                     * @return K|null
                     */
                    function firstKey(array $a) {
                        foreach ($a as $k => $_) {
                            return $k;
                        }

                        return null;
                    }

                    /** @param array<string, int> $a */
                    function generic(array $a): void {
                        echo is_int(firstKey($a)) ? 1 : 2;
                    }',
            ],
            'stringKeyGivenToACallbackParamThatAcceptsIntsMayBeAnInt' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $a
                     * @return list<string>
                     */
                    function union(array $a): array {
                        return array_map(fn(int|string $k): string => (string) $k, array_keys($a));
                    }

                    /**
                     * @param array<string, int> $a
                     * @return list<string>
                     */
                    function nullable(array $a): array {
                        return array_map(fn(int|string|null $k): string => (string) $k, array_keys($a));
                    }

                    /**
                     * @param array<string, int> $a
                     * @return list<string>
                     */
                    function mixed(array $a): array {
                        return array_map(fn(mixed $k): string => (string) $k, array_keys($a));
                    }

                    /** @return list<string> */
                    function localArray(string $s): array {
                        return array_map(fn(int|string $k): string => (string) $k, array_keys([$s => 1]));
                    }

                    /**
                     * @param array<string, int> $a
                     * @return array<string, int>
                     */
                    function filter(array $a): array {
                        return array_filter($a, fn(int|string $k): bool => is_int($k), ARRAY_FILTER_USE_KEY);
                    }

                    /** @param array<string, int> $a */
                    function sortKeys(array $a): void {
                        uksort($a, fn(int|string $x, int|string $y): int => strcmp((string) $x, (string) $y));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'stringKeyReadTwiceMayBeAnInt' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function first(array $a): void {
                        if (array_key_first($a) !== null) {
                            echo (string) array_key_first($a);
                        }
                    }',
            ],
            'stringKeysOfAnArrayUsedAsValuesMayBeInts' => [
                'code' => '<?php
                    /** @param array<string, string> $a */
                    function flip(array $a): void {
                        foreach (array_flip($a) as $k) {
                            echo (string) $k;
                        }
                    }

                    /** @param non-empty-array<string, int> $a */
                    function random(array $a): void {
                        foreach (array_rand($a, 2) as $k) {
                            echo (string) $k;
                        }
                    }',
            ],
            'looselyComparedStringKeyMayBeAnInt' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function literal(array $a): void {
                        foreach ($a as $k => $_) {
                            if ($k == "5") {
                                echo (string) $k;
                            }
                        }
                    }

                    /** @param array<string, int> $a */
                    function falsy(array $a): void {
                        foreach ($a as $k => $_) {
                            if (!$k) {
                                echo is_int($k) ? 1 : 2;
                            }
                        }
                    }',
            ],
            'stringKeyMayBeInAnArrayOfInts' => [
                'code' => '<?php
                    function takesInt(int $i): void {
                        echo $i;
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    /** @param array<string, int> $a */
                    function inInts(array $a): void {
                        foreach ($a as $k => $_) {
                            if (in_array($k, [1, 2], true)) {
                                takesInt($k);
                            }
                        }
                    }

                    /** @param array<string, int> $a */
                    function notInInts(array $a): void {
                        foreach ($a as $k => $_) {
                            if (!in_array($k, [1, 2], true)) {
                                takesString($k);
                            }
                        }
                    }

                    /** @param array<string, int> $a */
                    function inIntsAndStrings(array $a): void {
                        foreach ($a as $k => $_) {
                            if (in_array($k, [1, "a"], true)) {
                                echo is_int($k) ? 1 : 2;
                            }
                        }
                    }

                    /** @param array<string, int> $a */
                    function intInKeys(array $a, int $i): void {
                        if (in_array($i, array_keys($a), true)) {
                            takesInt($i);
                        }
                    }',
            ],
            'stringKeyMayBeIdenticalToANullableInt' => [
                'code' => '<?php
                    function takesInt(int $i): void {
                        echo $i;
                    }

                    /** @param array<string, int> $a */
                    function left(array $a, ?int $i): void {
                        foreach ($a as $k => $_) {
                            if ($k === $i) {
                                takesInt($k);
                            }
                        }
                    }',
            ],
            'stringKeyStaysAStringAfterACheck' => [
                'code' => '<?php
                    function takesString(string $s): void {
                        echo $s;
                    }

                    /** @param array<string, int> $a */
                    function check(array $a): void {
                        foreach ($a as $k => $_) {
                            if (is_int($k)) {
                                echo $k + 1;
                            }

                            takesString($k);
                        }
                    }',
            ],
            'stringKeyComparedWithAnotherStaysAString' => [
                'code' => '<?php
                    function takesString(string $s): void {
                        echo $s;
                    }

                    final class A {
                        /** @var array<string, int> */
                        public array $p = [];

                        /**
                         * @param array<string, int> $a
                         * @param array<string, int> $b
                         */
                        public function compare(array $a, array $b, string $s): void {
                            foreach ($a as $k => $v) {
                                foreach ($b as $l => $_) {
                                    if ($k !== $l) {
                                        takesString($k);
                                        $this->p[$k] = $v;
                                    }

                                    if ($k === $l) {
                                        takesString($k);
                                    }

                                    takesString($k);
                                    takesString($l);
                                }

                                if ($k === array_key_last($a) || $k === $s) {
                                    takesString($k);
                                    $this->p[$k] = $v;
                                }
                            }
                        }
                    }',
            ],
            'keyOrIntOrFloatCheckedNotToBeAStringIsStillAnInt' => [
                'code' => '<?php
                    function takesInt(int $i): void {
                        echo $i;
                    }

                    /** @param array<string, int|float|null> $a */
                    function check(array $a): void {
                        foreach ($a as $k => $v) {
                            $x = $v ?? $k;

                            if (is_string($x)) {
                                echo $x;
                            } elseif (is_float($x)) {
                                echo $x;
                            } else {
                                takesInt($x);
                            }
                        }
                    }',
            ],
            'intOrStringFoundAmongStringKeysIsAString' => [
                'code' => '<?php
                    function takesString(string $s): void {
                        echo $s;
                    }

                    /**
                     * @param array<string, int> $a
                     * @param int|string $id
                     */
                    function identical(array $a, $id): void {
                        foreach ($a as $k => $_) {
                            if ($id === $k) {
                                takesString($id);
                            }
                        }
                    }

                    /**
                     * @param array<string, int> $a
                     * @param int|string $id
                     */
                    function inKeys(array $a, $id): void {
                        if (in_array($id, array_keys($a), true)) {
                            takesString($id);
                        }
                    }',
            ],
            'keyOrObjectCheckedNotToBeAStringIsTheObject' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $a
                     * @param array<string, DateTime> $dates
                     */
                    function format(array $a, array $dates): void {
                        foreach ($a as $k => $_) {
                            $x = $dates[$k] ?? $k;

                            if (is_string($x)) {
                                echo $x;
                            } else {
                                echo $x->format("Y");
                            }
                        }
                    }',
            ],
            'numericStringKeysOfTemplatesCanBeInts' => [
                'code' => '<?php
                    /**
                     * @template T of numeric-string
                     * @param array<T, string> $a
                     * @param T $t
                     */
                    function keys(array $a, string $t): void {
                        foreach ($a as $k => $_) {
                            /** @psalm-check-type-exact $k = T|int */
                        }
                        $b = [$t => 1];
                        /** @psalm-check-type-exact $b = non-empty-array<T|int, 1> */
                    }

                    /**
                     * @template T of numeric-string
                     * @param T $key
                     * @return non-empty-array<T, int>
                     */
                    function wrap(string $key): array {
                        return [$key => 1];
                    }

                    final class Box {
                        /**
                         * @template T of numeric-string
                         * @param T $key
                         * @return non-empty-array<T, int>
                         */
                        public static function wrap(string $key): array {
                            return [$key => 1];
                        }
                    }

                    /** @return numeric-string */
                    function numeric(): string {
                        return "12";
                    }

                    $any = wrap(numeric());
                    $static_any = Box::wrap(numeric());',
                'assertions' => [
                    '$any===' => 'non-empty-array<int|numeric-string, int>',
                    '$static_any===' => 'non-empty-array<int|numeric-string, int>',
                ],
            ],
            'numericStringOffsetsCanFetchIntKeys' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $n
                     * @param array<int, string> $ints
                     * @param array<numeric-string, string> $numerics
                     */
                    function f(string $n, array $ints, array $numerics): void {
                        $from_int_keys = $ints[$n] ?? null;
                        $by_int = $numerics[5] ?? null;
                    }',
            ],
            'floatKeysAssignedAreInts' => [
                'code' => '<?php
                    function f(float $f): void {
                        $a = [];
                        $a[$f] = 1;
                        /** @psalm-check-type-exact $a = non-empty-array<int, 1> */
                        $b = ["x" => 1];
                        $b[$f] = 2;
                        /** @psalm-check-type-exact $b = array{x: 1, ...<int, 2>} */
                        $c = [];
                        $c[$f]["y"] = 1;
                        /** @psalm-check-type-exact $c = non-empty-array<int, array{y: 1}> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidArrayOffset'],
            ],
            'nestedWriteUnderAnIntOrFloatKeyGivesIntKeys' => [
                'code' => '<?php
                    /** @return int|float */
                    function code() { return 1.5; }

                    $code = code();

                    $groups = ["main" => ["items" => []]];
                    $groups["main"]["items"][$code]["qty"] = 1;
                    array_key_exists(1, $groups["main"]["items"]);

                    $in_a_loop = ["items" => []];
                    while (rand(0, 1)) {
                        $in_a_loop["items"][$code]["qty"] = 1;
                    }

                    $each_level = [];
                    $each_level[$code][$code][$code] = 1;

                    $append_above = ["items" => []];
                    $append_above["items"][][$code]["qty"] = 1;

                    $append_below = ["items" => []];
                    $append_below["items"][$code][] = 1;

                    $known_item = ["items" => ["a" => ["qty" => 0]]];
                    $known_item["items"][$code]["qty"] = 1;',
                'assertions' => [
                    '$groups===' => 'array{main: array{items: non-empty-array<int, array{qty: 1}>}}',
                    '$in_a_loop===' => 'array{items: array<int, array{qty: 1}>}',
                    '$each_level===' => 'non-empty-array<int, non-empty-array<int, non-empty-array<int, 1>>>',
                    '$append_above===' => 'array{items: non-empty-list<non-empty-array<int, array{qty: 1}>>}',
                    '$append_below===' => 'array{items: non-empty-array<int, non-empty-list<1>>}',
                    '$known_item===' => 'array{items: array{a: array{qty: 0}, ...<int, array{qty: 1}>}}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'nestedWriteOfEachKindUnderAnIntOrFloatKeyGivesIntKeys' => [
                'code' => '<?php
                    final class Report {
                        /** @var array<string, array<int, array<string, int>>> */
                        public array $groups = [];
                    }

                    /** @return int|float */
                    function code() { return 1.5; }

                    $code = code();

                    $report = new Report();
                    $report->groups = ["items" => []];
                    $report->groups["items"][$code]["qty"] = 1;
                    $property = $report->groups;

                    $coalesce = ["items" => []];
                    if (rand(0, 1)) {
                        $coalesce["items"][$code]["qty"] = 2;
                    }
                    $coalesce["items"][$code]["qty"] ??= 1;

                    $concat = ["items" => []];
                    $concat["items"][$code]["name"] = "a";
                    $concat["items"][$code]["name"] .= "b";

                    $sum = ["items" => []];
                    $sum["items"][$code]["qty"] = 1;
                    $sum["items"][$code]["qty"] += 1;

                    $destructured = ["items" => []];
                    [$destructured["items"][$code]["qty"]] = [1];

                    $by_reference = ["items" => []];
                    $items = &$by_reference["items"];
                    $items[$code]["qty"] = 1;
                    unset($items);

                    $qty = 1;
                    $bound = ["items" => []];
                    $bound["items"][$code]["qty"] = &$qty;',
                'assertions' => [
                    '$property===' => 'array{items: non-empty-array<int, array{qty: 1}>}',
                    '$coalesce===' => 'array{items: non-empty-array<int, array{qty: 1|2}>}',
                    '$concat===' => 'array{items: non-empty-array<int, array{name: \'ab\'}>}',
                    '$sum===' => 'array{items: non-empty-array<int, array{qty: 2}>}',
                    '$destructured===' => 'array{items: non-empty-array<int, array{qty: 1}>}',
                    '$by_reference===' => 'array{items: non-empty-array<int, array{qty: 1}>}',
                    '$bound===' => 'array{items: non-empty-array<int, array{qty: 1}>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'nestedWriteCastsItsKeyAsPhpDoes' => [
                'code' => '<?php
                    /** @return string|bool */
                    function stringOrBool() { return true; }

                    /** @return int|null */
                    function intOrNull() { return null; }

                    /** @return numeric-string */
                    function numericString() { return "1"; }

                    $bool = ["items" => []];
                    $bool["items"][stringOrBool()]["qty"] = 1;

                    $null = ["items" => []];
                    $null["items"][intOrNull()]["qty"] = 1;

                    $numeric_string = ["items" => []];
                    $numeric_string["items"][numericString()]["qty"] = 1;',
                'assertions' => [
                    '$bool===' => 'array{items: non-empty-array<0|1|string, array{qty: 1}>}',
                    '$null===' => 'array{items: non-empty-array<\'\'|int, array{qty: 1}>}',
                    '$numeric_string===' => 'array{items: non-empty-array<int|numeric-string, array{qty: 1}>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset', 'PossiblyNullArrayOffset'],
            ],
            'nestedWriteDropsAnObjectOrArrayKey' => [
                'code' => '<?php
                    /** @return int|stdClass */
                    function intOrObject() { return 1; }

                    /** @return string|array<string> */
                    function stringOrArray() { return "a"; }

                    $object = ["items" => []];
                    $object["items"][intOrObject()]["qty"] = 1;

                    $array = ["items" => []];
                    $array["items"][stringOrArray()]["qty"] = 1;',
                'assertions' => [
                    '$object===' => 'array{items: non-empty-array<int, array{qty: 1}>}',
                    '$array===' => 'array{items: non-empty-array<string, array{qty: 1}>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'writeCastsAResourceOrNumericKeyAndDropsAnIterableOne' => [
                'code' => '<?php
                    /** @return int|resource */
                    function intOrResource() { return 1; }

                    /** @return int|closed-resource */
                    function intOrClosedResource() { return 1; }

                    /** @return int|numeric */
                    function intOrNumeric() { return 1; }

                    /** @return int|iterable<string> */
                    function intOrIterable() { return 1; }

                    $resource = [];
                    $resource[intOrResource()] = 1;
                    array_key_exists(1, $resource);

                    $nested_resource = ["items" => []];
                    $nested_resource["items"][intOrResource()]["qty"] = 1;

                    $closed_resource = [];
                    $closed_resource[intOrClosedResource()] = 1;

                    $numeric = [];
                    $numeric[intOrNumeric()] = 1;

                    $nested_numeric = ["items" => []];
                    $nested_numeric["items"][intOrNumeric()]["qty"] = 1;

                    $iterable = [];
                    $iterable[intOrIterable()] = 1;

                    $nested_iterable = ["items" => []];
                    $nested_iterable["items"][intOrIterable()]["qty"] = 1;',
                'assertions' => [
                    '$resource===' => 'non-empty-array<int, 1>',
                    '$nested_resource===' => 'array{items: non-empty-array<int, array{qty: 1}>}',
                    '$closed_resource===' => 'non-empty-array<int, 1>',
                    '$numeric===' => 'non-empty-array<int|numeric-string, 1>',
                    '$nested_numeric===' => 'array{items: non-empty-array<int|numeric-string, array{qty: 1}>}',
                    '$iterable===' => 'non-empty-array<int, 1>',
                    '$nested_iterable===' => 'array{items: non-empty-array<int, array{qty: 1}>}',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'assignUnionOfLiterals' => [
                'code' => '<?php
                    $result = [];

                    foreach (["a", "b"] as $k) {
                        $result[$k] = true;
                    }

                    $resultOpt = [];

                    foreach (["a", "b"] as $k) {
                        if (random_int(0, 1)) {
                            continue;
                        }
                        $resultOpt[$k] = true;
                    }',
                'assertions' => [
                    '$result===' => 'array{a: true, b: true}',
                    '$resultOpt===' => 'array{a?: true, b?: true}',
                ],
            ],
            'writeInALoopOverAListOfLiteralsMayLeaveAKeyUnset' => [
                'code' => '<?php
                    /** @param list<"soup"|"cake"> $orders */
                    function summary(array $orders): string {
                        $served = [];
                        foreach ($orders as $dish) {
                            $served[$dish] = true;
                        }

                        if ($served === []) {
                            return "nothing";
                        }

                        return isset($served["cake"]) ? "dessert" : "no dessert";
                    }

                    /** @param non-empty-list<"soup"|"cake"> $orders */
                    function dessert(array $orders): string {
                        $served = [];
                        foreach ($orders as $dish) {
                            $served[$dish][] = 1;
                        }

                        return isset($served["cake"]) ? "dessert" : "no dessert";
                    }',
            ],
            'writeInAnInnerLoopThatMayNotRunMayLeaveAKeyUnset' => [
                'code' => '<?php
                    /** @param array{soup: list<int>, cake: list<int>} $orders */
                    function nested(array $orders): string {
                        $served = [];
                        foreach (["soup", "cake"] as $dish) {
                            foreach ($orders[$dish] as $order) {
                                $served[$dish][] = $order;
                            }
                        }

                        if ($served === []) {
                            return "nothing";
                        }

                        return isset($served["cake"]) ? "dessert" : "no dessert";
                    }

                    /** @param array{soup: list<int>, cake: list<int>} $orders */
                    function last(array $orders): string {
                        $served = [];
                        foreach ($orders as $dish => $numbers) {
                            foreach ($numbers as $number) {
                                $served[$dish] = $number;
                            }
                        }

                        if ($served === []) {
                            return "nothing";
                        }

                        return isset($served["cake"]) ? "dessert" : "no dessert";
                    }',
            ],
            'writeInALoopWhoseBodyChangesTheKeyOrTheArrayMayLeaveAKeyUnset' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b" $x
                     * @param-out "a"|"b" $x
                     */
                    function change(string &$x): void {
                        $x = "a";
                    }

                    function byRefArgument(): void {
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            change($k);
                            $r[$k] = 1;
                        }
                        /** @psalm-check-type-exact $r = non-empty-array{a?: 1, b?: 1} */;
                    }

                    function byRefValue(): void {
                        $keys = ["a", "b"];
                        $r = [];
                        foreach ($keys as &$k) {
                            $keys[1] = "a";
                            $r[$k] = 1;
                        }
                        /** @psalm-check-type-exact $r = non-empty-array{a?: 1, b?: 1} */;
                    }

                    function destructuredByRef(): void {
                        $rows = [["a", 1], ["b", 1]];
                        $r = [];
                        foreach ($rows as [&$k, $v]) {
                            $r[$k] = $v;
                        }
                        /** @psalm-check-type-exact $r = non-empty-array{a?: 1, b?: 1} */;
                    }

                    function reference(): void {
                        $k = "a";
                        $ref = &$k;
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            $ref = rand(0, 1) ? "a" : "b";
                            $r[$k] = 1;
                        }
                        /** @psalm-check-type-exact $r = non-empty-array{a?: 1, b?: 1} */;
                    }

                    function closure(): void {
                        $k = "a";
                        $f = function () use (&$k): void {
                            $k = rand(0, 1) ? "a" : "b";
                        };
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            $f();
                            $r[$k] = 1;
                        }
                        /** @psalm-check-type-exact $r = non-empty-array{a?: 1, b?: 1} */;
                    }

                    function left(): void {
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            $r[$k] = 1;
                            if (rand(0, 1)) {
                                goto end;
                            }
                        }
                        end:
                        /** @psalm-check-type-exact $r = non-empty-array{a?: 1, b?: 1} */;
                    }

                    function iteratedArray(): string {
                        $array = ["a" => 1, "b" => 2];
                        $r = [];
                        foreach ($array as $k => &$_) {
                            $r[$k] = 1;
                            unset($array["b"]);
                        }

                        return isset($r["b"]) ? "b" : "no b";
                    }

                    function emptied(): string {
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            if ($k === "b") {
                                $r = [];
                            }
                            $r[$k] = 1;
                        }

                        return isset($r["a"]) ? "a" : "no a";
                    }

                    function removed(): string {
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            unset($r["a"]);
                            $r[$k] = 1;
                        }

                        return isset($r["a"]) ? "a" : "no a";
                    }

                    function insideTheLoop(): void {
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            $r[$k] = 1;
                            echo isset($r["b"]) ? "b" : "no b";
                        }
                    }',
            ],
            'writeInALoopThatMayNotVisitEachKeyMayLeaveOneUnset' => [
                'code' => '<?php
                    /** @return list<"a"|"b"> */
                    function keys(): array {
                        return ["a"];
                    }

                    /** @return array{"a"|"b", "a"|"b"} */
                    function pair(): array {
                        return ["a", "a"];
                    }

                    $while = [];
                    while (rand(0, 1)) {
                        $while[rand(0, 1) ? "a" : "b"] = 1;
                    }

                    $inner = [];
                    foreach (["x", "y"] as $_) {
                        foreach (keys() as $k) {
                            $inner[$k] = 1;
                        }
                    }

                    $outer = [];
                    foreach (keys() as $k) {
                        foreach (["x", "y"] as $_) {
                            $outer[$k] = 1;
                        }
                    }

                    $other = [];
                    $key = rand(0, 1) ? "a" : "b";
                    foreach (["a", "b"] as $_) {
                        $other[$key] = 1;
                    }

                    $reassigned = [];
                    foreach (["a", "b"] as $k) {
                        $k = rand(0, 1) ? "a" : "b";
                        $reassigned[$k] = 1;
                    }

                    $items = [];
                    foreach (pair() as $k) {
                        $items[$k] = 1;
                    }

                    $left = [];
                    foreach (["a", "b"] as $k) {
                        $left[$k] = 1;
                        if (rand(0, 1)) {
                            break;
                        }
                    }

                    $continued = [];
                    foreach ([1, 2] as $_) {
                        foreach (["a", "b"] as $k) {
                            $continued[$k] = 1;
                            if (rand(0, 1)) {
                                continue 2;
                            }
                        }
                    }',
                'assertions' => [
                    '$while===' => 'array{a?: 1, b?: 1}',
                    '$inner===' => 'array{a?: 1, b?: 1}',
                    '$outer===' => 'array{a?: 1, b?: 1}',
                    '$other===' => 'non-empty-array{a?: 1, b?: 1}',
                    '$reassigned===' => 'non-empty-array{a?: 1, b?: 1}',
                    '$items===' => 'non-empty-array{a?: 1, b?: 1}',
                    '$left===' => 'array{a?: 1, b?: 1}',
                    '$continued===' => 'array{a?: 1, b?: 1}',
                ],
            ],
            'writeInALoopOverKnownItemsSetsEachKeyOfAnArrayBoundByReference' => [
                'code' => '<?php
                    /** @param array<string, array<string, mixed>> $info */
                    function alias(array &$info): int {
                        $info["x"]["raw"] = [];
                        $raw = &$info["x"]["raw"];
                        foreach (["a", "b"] as $k) {
                            $raw[$k] = strlen($k);
                        }

                        return $raw["a"];
                    }

                    /** @param-out array{a: int, b: int} $r */
                    function parameter(?array &$r): void {
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            $r[$k] = 1;
                        }
                    }

                    /** @return array{row: array{a: int, b: int}} */
                    function holder(): array {
                        $all = [];
                        $row = &$all["row"];
                        $row = [];
                        foreach (["a", "b"] as $k) {
                            $row[$k] = 1;
                        }

                        return $all;
                    }

                    function captured(): int {
                        $r = [];
                        $count = function () use (&$r): int {
                            return count($r);
                        };
                        foreach (["a", "b"] as $k) {
                            $r[$k] = 1;
                        }

                        return $r["a"] + $count();
                    }

                    /** @param-out array{a: int, b: int} $r */
                    function besideAnotherParameter(?array &$r, int &$count): void {
                        $r = [];
                        foreach (["a", "b"] as $k) {
                            $r[$k] = 1;
                            $count++;
                        }
                    }

                    function besideAnotherReference(): int {
                        $n = 0;
                        $m = &$n;
                        $all = [];
                        $row = &$all["row"];
                        $row = [];
                        foreach (["a", "b"] as $k) {
                            $row[$k] = 1;
                            $m = 5;
                        }

                        return $row["a"] + $n;
                    }

                    function besideAnotherItemOfTheHolder(): int {
                        $info = ["offset" => 0];
                        $raw = &$info["raw"];
                        $raw = [];
                        foreach (["a", "b"] as $k) {
                            $raw[$k] = 1;
                            $info["offset"] += 4;
                        }

                        return $raw["a"];
                    }

                    function emptiedThroughTheHolder(): string {
                        $info = [];
                        $raw = &$info["raw"];
                        $raw = [];
                        foreach (["a", "b"] as $k) {
                            $info["raw"] = [];
                            $raw[$k] = 1;
                        }

                        return isset($raw["a"]) ? "a" : "no a";
                    }

                    function emptiedThroughAReferenceToTheHolder(): string {
                        $info = [];
                        $other = &$info;
                        $raw = &$info["raw"];
                        $raw = [];
                        foreach (["a", "b"] as $k) {
                            $other["raw"] = [];
                            $raw[$k] = 1;
                        }

                        return isset($raw["a"]) ? "a" : "no a";
                    }

                    function emptiedThroughAReferenceToTheItem(): string {
                        $r = ["a" => [], "b" => []];
                        $item = &$r["a"];
                        foreach (["a", "b"] as $k) {
                            $item = [];
                            $r[$k]["x"] = 1;
                        }

                        return isset($r["a"]["x"]) ? "x" : "no x";
                    }

                    function emptiedThroughAReference(): string {
                        $r = [];
                        $alias = &$r;
                        foreach (["a", "b"] as $k) {
                            $alias = [];
                            $r[$k] = 1;
                        }

                        return isset($r["a"]) ? "a" : "no a";
                    }',
            ],
            'writeInEachBranchOfALoopOverKnownItemsSetsEachKey' => [
                'code' => '<?php
                    $branches = [];
                    foreach (["a", "b"] as $k) {
                        if (rand(0, 1)) {
                            $branches[$k] = 1;
                        } else {
                            $branches[$k] = "s";
                        }
                    }

                    $switch = [];
                    foreach (["a", "b"] as $k) {
                        switch ($k) {
                            case "a":
                                $switch[$k] = 1;
                                break;
                            default:
                                $switch[$k] = 2;
                        }
                    }',
                'assertions' => [
                    '$branches===' => "array{a: 's'|1, b: 's'|1}",
                    '$switch===' => 'array{a: 1, b: 1|2}|array{a: 1|2, b: 2}',
                ],
            ],
            'writeToAPropertyInALoopThatCallsAMethodMayLeaveAKeyUnset' => [
                'code' => '<?php
                    final class C {
                        /** @var array{a?: int, b?: int} */
                        public array $items = [];

                        /** @var array{a?: int, b?: int} */
                        public static array $shared = [];

                        public function reset(): void {
                            $this->items = [];
                        }

                        public static function resetShared(): void {
                            self::$shared = [];
                        }

                        public function key(): string {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k] = 1;
                                $this->reset();
                            }
                            $items = $this->items;

                            return isset($items["a"]) ? "a" : "no a";
                        }

                        public function computedKey(): string {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = 1;
                                $this->reset();
                            }
                            $items = $this->items;

                            return isset($items["a"]) ? "a" : "no a";
                        }

                        public function staticProperty(): string {
                            foreach (["a", "b"] as $k) {
                                self::$shared[$k] = 1;
                                self::resetShared();
                            }
                            $items = self::$shared;

                            return isset($items["a"]) ? "a" : "no a";
                        }

                        /** @psalm-mutation-free */
                        public function get(string $k): int {
                            return strlen($k);
                        }

                        public function maybeReset(): string {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = 1;
                                if (rand(0, 1)) {
                                    $this->reset();
                                }
                            }
                            $items = $this->items;

                            return isset($items["a"]) ? "a" : "no a";
                        }

                        public function resetThenRead(): string {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = 1;
                                $this->reset();
                                echo count($this->items);
                            }
                            $items = $this->items;

                            return isset($items["a"]) ? "a" : "no a";
                        }

                        public function methodWithoutMutation(): int {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = $this->get($k);
                            }

                            return $this->items["a"];
                        }

                        public function one(): int {
                            return 1;
                        }

                        public function methodThatChangesNothing(): int {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = $this->one();
                            }

                            return $this->items["a"];
                        }

                        public function newWithoutConstructor(): int {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = (new One())->value;
                            }

                            return $this->items["a"];
                        }

                        public function nullsafeMethodWithoutMutation(?self $other): int {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = $other?->get($k) ?? 1;
                            }

                            return $this->items["a"];
                        }

                        /** @param mixed $other */
                        public function partlyUnknownObject($other): string {
                            $object = rand(0, 1) ? $this : $other;
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = 1;
                                $object->get($k);
                            }
                            $items = $this->items;

                            return isset($items["a"]) ? "a" : "no a";
                        }

                        public function immutableObject(): int {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = (new DateTimeImmutable("now"))->getOffset();
                            }

                            return $this->items["a"];
                        }

                        public function builtinFunction(): int {
                            foreach (["a", "b"] as $k) {
                                $this->items[$k . ""] = strlen($k);
                            }

                            return $this->items["a"];
                        }
                    }

                    final class One {
                        public int $value = 1;
                    }

                    $holder = new C();
                    foreach (["a", "b"] as $k) {
                        $holder->items[$k . ""] = strlen($k);
                    }
                    echo $holder->items["a"];

                    foreach (["a", "b"] as $k) {
                        $holder->items[$k . ""] = 1;
                        array_map(static function (int $_) use ($holder): void { $holder->items = []; }, [1]);
                    }
                    $items = $holder->items;
                    echo isset($items["a"]) ? "a" : "no a";',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'writeInALoopUnderAKeyComputedFromKnownItemsSetsEachKey' => [
                'code' => '<?php
                    final class Map {
                        const NAMES = ["a" => "first", "b" => "second"];
                    }

                    $interpolated = [];
                    foreach (["width", "height"] as $side) {
                        $interpolated["max_$side"] = 10;
                    }

                    $prefixed = [];
                    $prefix = "max_";
                    foreach (["width", "height"] as $side) {
                        $prefixed[$prefix . $side] = 10;
                    }

                    $changing = [];
                    $changing_prefix = "";
                    foreach (["a", "b"] as $k) {
                        $changing[$changing_prefix . $k] = 1;
                        $changing_prefix = "x";
                    }

                    $concatenated = [];
                    foreach (["a" => "x", "b" => "y"] as $k => $v) {
                        $concatenated[$k . "_" . $v] = 1;
                    }

                    $copied = [];
                    foreach (["a", "b"] as $k) {
                        $key = "$k-1";
                        if (rand(0, 1)) {
                            $copied[$key] = 1;
                        } else {
                            $copied[$key] = 2;
                        }
                    }

                    $cast = [];
                    foreach (["a", 2] as $k) {
                        $cast[(string) $k] = 1;
                    }

                    $mapped = [];
                    foreach (["a", "b"] as $k) {
                        $mapped[Map::NAMES[$k]] = 1;
                    }

                    $below = [];
                    foreach (["a", "b"] as $k) {
                        $below["x_$k"]["y"] = 1;
                    }

                    $conditional = [];
                    foreach (["a", "b"] as $k) {
                        if (rand(0, 1)) {
                            $conditional["x_$k"] = 1;
                        }
                    }

                    $skipped = [];
                    foreach (["a", "b"] as $k) {
                        if (rand(0, 1)) {
                            continue;
                        }
                        $skipped["x_$k"] = 1;
                    }

                    $left = [];
                    foreach (["a", "b"] as $k) {
                        $left["x_$k"] = 1;
                        if (rand(0, 1)) {
                            break;
                        }
                    }

                    $removed = [];
                    foreach (["a", "b"] as $k) {
                        $removed["x_$k"] = 1;
                        unset($removed["x_a"]);
                    }

                    $late = [];
                    $late_key = rand(0, 1) ? "a" : "b";
                    foreach (["a", "b"] as $k) {
                        $late["x_$late_key"] = 1;
                        $late_key = $k;
                    }

                    $maybe_copied = [];
                    $maybe_key = rand(0, 1) ? "a" : "b";
                    foreach (["a", "b"] as $k) {
                        if (rand(0, 1)) {
                            $maybe_key = $k;
                        }
                        $maybe_copied["x_$maybe_key"] = 1;
                    }

                    $copied_twice = [];
                    foreach (["a", "b"] as $k) {
                        $twice_key = $k;
                        if (rand(0, 1)) {
                            $twice_key = "a";
                        }
                        $copied_twice[$twice_key] = 1;
                    }',
                'assertions' => [
                    '$interpolated===' => 'array{max_height: 10, max_width: 10}',
                    '$prefixed===' => 'array{max_height: 10, max_width: 10}',
                    '$changing===' => 'non-empty-array{a?: 1, b?: 1, xa?: 1, xb?: 1}',
                    '$concatenated' => 'array{a_x: int, a_y?: int, b_x?: int, b_y: int}',
                    '$copied===' => "array{'a-1': 1|2, 'b-1': 1|2}",
                    '$cast===' => 'array{2: 1, a: 1}',
                    '$mapped===' => 'array{first: 1, second: 1}',
                    '$below===' => 'array{x_a: array{y: 1}, x_b: array{y: 1}}',
                    '$conditional===' => 'array{x_a?: 1, x_b?: 1}',
                    '$skipped===' => 'array{x_a?: 1, x_b?: 1}',
                    '$left===' => 'array{x_a?: 1, x_b?: 1}',
                    '$removed===' => 'array{x_b?: 1}',
                    '$late===' => 'non-empty-array{x_a?: 1, x_b?: 1}',
                    '$maybe_copied===' => 'non-empty-array{x_a?: 1, x_b?: 1}',
                    '$copied_twice===' => 'non-empty-array{a?: 1, b?: 1}',
                ],
            ],
            'writeInALoopOverKnownItemsSetsEachKey' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "h";
                        case Spades = "s";
                    }

                    $keys = [];
                    foreach (["a" => 1, "b" => 2] as $k => $v) {
                        $keys[$k] = $v;
                    }

                    $rows = [];
                    foreach ([["name" => "a"], ["name" => "b"]] as $row) {
                        $rows[$row["name"]] = 1;
                    }

                    $destructured = [];
                    foreach ([["a", 1], ["b", 2]] as [$k, $v]) {
                        $destructured[$k] = $v;
                    }

                    $nested = [];
                    foreach (["a", "b"] as $k) {
                        foreach ([0, 5] as $i) {
                            $nested[$k][$i] = 1;
                        }
                    }

                    /** @return array{a: int, b: int, c?: int} */
                    function optional(): array {
                        return ["a" => 1, "b" => 2];
                    }

                    $optional = [];
                    foreach (optional() as $k => $_) {
                        $optional[$k] = 1;
                    }

                    $triple = [];
                    foreach (["a", "b"] as $k) {
                        foreach (["c", "d"] as $j) {
                            foreach (["e", "f"] as $i) {
                                $triple[$k][$j][$i] = 1;
                            }
                        }
                    }

                    $below = [];
                    foreach (["a", "b"] as $k) {
                        $below["x"][$k] = 1;
                    }

                    /** @var array{a?: string, b?: string, c: float} */
                    $replaced = ["c" => 1.5];
                    foreach (["a", "b"] as $k) {
                        $replaced[$k] = 1;
                    }

                    $maybe_empty = [];
                    if (rand(0, 1)) {
                        $maybe_empty = rand(0, 1) ? ["t" => 1] : ["t" => "x", "c" => null];
                    }
                    foreach (["a", "b"] as $k) {
                        $maybe_empty[$k] = 1;
                    }

                    $written_twice = [];
                    foreach (["a", "b"] as $k) {
                        $written_twice["a"] = "z";
                        $written_twice[$k] = 1;
                    }

                    $filled = [];
                    foreach (["a", "b"] as $k) {
                        $filled[$k] = [];
                        foreach (range(1, rand(1, 9)) as $i) {
                            $filled[$k][] = $i;
                        }
                    }

                    $values = [];
                    $names = [];
                    foreach (Suit::cases() as $suit) {
                        $values[$suit->value] = 1;
                        $names[$suit->name] = 1;
                    }',
                'assertions' => [
                    '$keys===' => 'array{a: 1|2, b: 1|2}',
                    '$rows===' => 'array{a: 1, b: 1}',
                    '$destructured===' => 'array{a: 1|2, b: 1|2}',
                    '$nested===' => 'array{a: array{0: 1, 5: 1}, b: array{0: 1, 5: 1}}',
                    '$optional===' => 'array{a: 1, b: 1, c?: 1}',
                    '$triple===' => 'array{a: array{c: array{e: 1, f: 1}, d: array{e: 1, f: 1}}, b: array{c: array{e: 1, f: 1}, d: array{e: 1, f: 1}}}',
                    '$below===' => 'array{x: array{a: 1, b: 1}}',
                    '$replaced===' => 'array{a: 1, b: 1, c: float}',
                    '$maybe_empty===' => "array{a: 1, b: 1, c?: null, t?: 'x'|1}",
                    '$written_twice===' => 'array{a: \'z\'|1, b: 1}',
                    '$filled' => 'array{a: non-empty-list<int>, b: non-empty-list<int>}',
                    '$values===' => 'array{h: 1, s: 1}',
                    '$names===' => 'array{Hearts: 1, Spades: 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assignedOffsetForgetsWhatWasKnownUnderIt' => [
                'code' => '<?php
                    /** @param array<string, string> $m */
                    function f(array $a, string $path, string $lang, array $m): void {
                        if (!empty($a[$lang][$path])) {
                            return;
                        }
                        $a[$lang] = $m;
                        if (!empty($a[$lang][$path])) {
                            return;
                        }
                    }

                    /** @param array<string, array<string, array<string, string>>> $a */
                    function nested(array $a, string $l, string $p, string $q): void {
                        if (!empty($a[$l][$p][$q])) {
                            return;
                        }
                        if (!empty($a[$l][$p][$q])) {
                            return;
                        }
                        $a[$l][$p] = ["x" => "y"];
                        if (!empty($a[$l][$p][$q])) {
                            return;
                        }
                    }

                    final class C {
                        /** @var array<string, array<string, string>> */
                        private array $noAlias = [];

                        /** @param array<string, string> $m */
                        public function f(string $path, string $lang, array $m): void {
                            if (!empty($this->noAlias[$lang][$path])) {
                                return;
                            }
                            if (!empty($this->noAlias[$lang][$path])) {
                                return;
                            }
                            $this->noAlias[$lang] = $m;
                            if (!empty($this->noAlias[$lang][$path])) {
                                return;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'appendUnderAnUnknownKeyForgetsTheOffsetsItMayGrow' => [
                'code' => '<?php
                    function f(int $i): string {
                        $a = [[1], [2]];
                        echo $a[0][0];
                        $a[$i][] = 5;
                        if (count($a[0]) > 1) {
                            return "grown";
                        }
                        return "same";
                    }

                    /** @param array<string, list<int>> $groups */
                    function group(array $groups, string $key): void {
                        if (isset($groups["x"]) && count($groups["x"]) === 1) {
                            $groups[$key][] = 3;
                            if (count($groups["x"]) > 1) {
                                echo "grown";
                            }
                        }
                    }

                    function g(int $i): void {
                        $a = [[1], [2]];
                        echo $a[0][0];
                        $a[$i][] = 5;
                        $grown = $a[0];
                        $kept = $a[0][0];
                        /** @psalm-check-type-exact $grown = list{0: 1|2|5, 1?: 5, ...<5>} */;
                        /** @psalm-check-type-exact $kept = 1 */;

                        $b = [[[1]], [[2]]];
                        echo $b[0][0][0];
                        $b[$i][][0] = 5;
                        $deeper_kept = $b[0][0];
                        /** @psalm-check-type-exact $deeper_kept = list{1} */;

                        $c = [[1], [2]];
                        echo $c[0][0];
                        $c[1][] = 5;
                        $other_literal_kept = $c[0];
                        /** @psalm-check-type-exact $other_literal_kept = list{1} */;
                    }',
            ],
            'unknownKeyAssignmentForgetsTheOffsetsItMayBe' => [
                'code' => '<?php
                    /** @var array<string, string> $a */
                    $a = [];
                    $a["x"] = 1;
                    $a[(string) rand()] = "b";
                    $b = $a["x"];
                    /** @psalm-check-type-exact $b = 1 */;
                    $a[str_repeat("x", rand(1, 3))] = "c";
                    $b2 = $a["x"];
                    /** @psalm-check-type-exact $b2 = \'c\'|1 */;

                    /** @var array<string, array<string, int|string>> $e */
                    $e = [];
                    $e["x"]["y"] = 1;
                    $e["x"][(string) rand()] = "b";
                    $f = $e["x"]["y"];
                    /** @psalm-check-type-exact $f = 1 */;
                    $e["x"][str_repeat("y", rand(1, 3))] = "c";
                    $f2 = $e["x"]["y"];
                    /** @psalm-check-type-exact $f2 = \'c\'|1 */;

                    $g = ["y" => 1];
                    $g["x"] = 1;
                    $g[] = "b";
                    $h = $g["x"];
                    /** @psalm-check-type-exact $h = 1 */;

                    /** @var array<string, int|string> $i */
                    $i = [];
                    $k = uniqid();
                    $i[$k] = 1;
                    $i["x"] = "b";
                    $j = $i[$k];
                    /** @psalm-check-type-exact $j = int|string */;',
            ],
            'keyAssignmentKeepsTheOffsetsItsTypeCannotBe' => [
                'code' => '<?php
                    /** @return int|false */
                    function f() {
                        return rand(0, 1) ? 1 : false;
                    }

                    function flat(array $p, int $i): void {
                        $p["b"] = f();
                        $p[$i] = 1;
                        $b = $p["b"];
                        /** @psalm-check-type-exact $b = false|int */;
                    }

                    function nested(array $p, int $i): void {
                        $p["b"] = f();
                        $p[$i]["x"] = 1;
                        $b = $p["b"];
                        /** @psalm-check-type-exact $b = false|int */;
                    }

                    /** @param array<array-key, array<string, int|string>> $p */
                    function underAKnownOffset(array $p, int $i): void {
                        $p["a"]["b"] = 1;
                        $p["a"][$i] = "s";
                        $b = $p["a"]["b"];
                        /** @psalm-check-type-exact $b = 1 */;
                    }

                    function decimalIntString(array $p): void {
                        $p["b"] = f();
                        $p[(string) rand()] = 1;
                        $b = $p["b"];
                        /** @psalm-check-type-exact $b = false|int */;
                    }

                    /** @param int<0, 5> $i */
                    function outOfRange(array $p, int $i): void {
                        $p[10] = f();
                        $p[$i] = 1;
                        $b = $p[10];
                        /** @psalm-check-type-exact $b = false|int */;
                    }

                    function knownVariableKey(array $p, int $i): void {
                        $p[$i] = f();
                        $p["b"] = 1;
                        $p["3b"] = 1;
                        $b = $p[$i];
                        /** @psalm-check-type-exact $b = false|int */;
                    }

                    /** @param mixed $p */
                    function mixedRoot($p): void {
                        $p["a"] = f();
                        $p["b"] = 1;
                        $b = $p["a"];
                        /** @psalm-check-type-exact $b = false|int */;
                    }

                    function untypedRoot($p): void {
                        $p["a"] = f();
                        $p["b"] = 1;
                        $b = $p["a"];
                        /** @psalm-check-type-exact $b = false|int */;
                    }

                    /** @param array<string, mixed> $p */
                    function mixedChild(array $p): void {
                        $p["x"]["a"] = f();
                        $p["x"]["b"] = 1;
                        $b = $p["x"]["a"];
                        /** @psalm-check-type-exact $b = false|int */;
                    }

                    function stringOffsets(string $s): void {
                        $s[0] = "x";
                        $s[1] = "y";
                        $b = $s[0];
                        /** @psalm-check-type-exact $b = \'x\' */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAssignment', 'MixedArrayAccess', 'MissingParamType'],
            ],
            'intKeyWrittenIntoAStringOrAnEmptyArrayAddsTheItemToTheArray' => [
                'code' => '<?php
                    /** @param \'abc\'|array{} $s */
                    function literal($s): void {
                        $s[0] = "x";
                        /** @psalm-check-type-exact $s = \'xbc\'|array{0: \'x\'} */;
                    }

                    /** @param string|array<string, int> $s */
                    function nonEmptyArray($s): void {
                        $s[0] = 1;
                        /** @psalm-check-type-exact $s = array{0: 1, ...<string, int>}|non-empty-string */;
                    }

                    /** @param \'abc\'|array{a: int} $s */
                    function sealedShape($s): void {
                        $s[0] = "x";
                        /** @psalm-check-type-exact $s = \'xbc\'|array{0: \'x\', a: int} */;
                    }

                    /** @param array{k: \'abc\'|array{}} $a */
                    function nested(array $a): void {
                        $a["k"][0] = "x";
                        /** @psalm-check-type-exact $a = array{k: \'xbc\'|array{0: \'x\'}} */;
                    }

                    /**
                     * @template T of \'abc\'|array{}
                     * @param T $s
                     */
                    function template($s): string {
                        $s[0] = "x";
                        return is_string($s) ? $s : $s[0];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'itemWrittenIntoAPossiblyUndefinedStringIsNoEmptyArray' => [
                'code' => '<?php
                    function f(): string {
                        if (rand(0, 1)) {
                            $s = "abc";
                        }
                        $s[0] = "x";
                        return is_string($s) ? $s : $s[0];
                    }',
            ],
            'literalKeyAssignmentKeepsTheOtherLiteralOffsetsOfAnArrayOrArrayAccess' => [
                'code' => '<?php
                    /** @param array|ArrayAccess $c */
                    function arrayOrArrayAccess(int $i, &$c): void {
                        $c["sandbox"]["progress"] = $i;
                        $c["finished"] = 1;
                        $b = $c["sandbox"]["progress"];
                        /** @psalm-check-type-exact $b = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedArrayAssignment', 'MixedAssignment'],
            ],
            'assignmentForgetsWhatWasKnownOfTheOffsetOfAnArrayAccess' => [
                'code' => '<?php
                    function step(): bool {
                        return rand(0, 1) === 1;
                    }

                    /** @param ArrayObject<string, bool> $state */
                    function object_(ArrayObject $state): void {
                        if (!$state["done"]) {
                            $state["done"] = step();

                            if ($state["done"]) {
                                echo "finished";
                            }
                        }
                    }

                    /** @param ArrayObject<string, int> $state */
                    function branch(ArrayObject $state): void {
                        if ($state["tries"] === 1) {
                            if (step()) {
                                $state["tries"] = 2;
                            }

                            if ($state["tries"] === 2) {
                                echo "second";
                            }
                        }
                    }

                    /** @param ArrayObject<string, int|string>|array<string, int|string> $value */
                    function union($value): void {
                        if (is_int($value["a"])) {
                            $value["a"] = "x";

                            if (is_string($value["a"])) {
                                echo "string";
                            }
                        }
                    }

                    /** @param array{state: ArrayObject<string, int>} $options */
                    function nested(array $options, string $key): void {
                        if ($options["state"][$key] === 1) {
                            $options["state"][$key] = 2;

                            if ($options["state"][$key] === 2) {
                                echo "two";
                            }
                        }
                    }',
            ],
            'callWritingAnArrayAccessForgetsWhatWasKnownOfItsOffsets' => [
                'code' => '<?php
                    /** @param ArrayObject<string, ?string> $d */
                    function viaOffsetSet(ArrayObject $d): void {
                        if ($d["a"] !== null) {
                            $d->offsetSet("a", null);
                            if ($d["a"] === null) {
                                echo "reached";
                            }
                        }
                    }

                    /** @param ArrayObject<string, ?string> $d */
                    function viaOffsetUnset(ArrayObject $d): void {
                        if ($d["a"] !== null) {
                            $d->offsetUnset("a");
                            if ($d["a"] === null) {
                                echo "reached";
                            }
                        }
                    }

                    /** @param ArrayAccess<string, ?string> $d */
                    function viaTheInterface(ArrayAccess $d): void {
                        if ($d["a"] !== null) {
                            $d->offsetSet("a", null);
                            if ($d["a"] === null) {
                                echo "reached";
                            }
                        }
                    }

                    /** @extends ArrayObject<string, ?string> */
                    class Bag extends ArrayObject {
                        public function viaParent(): void {
                            if ($this["a"] !== null) {
                                parent::offsetSet("a", null);
                                if ($this["a"] === null) {
                                    echo "reached";
                                }
                            }
                        }
                    }

                    /**
                     * @param ArrayObject<string, ?string> $d
                     * @param ArrayObject<string, ?string> $e
                     */
                    function callsThatWriteNothingOfTheObject(ArrayObject $d, ArrayObject $e): void {
                        if ($d["a"] !== null) {
                            echo $d->count();
                            $e->offsetSet("a", null);
                            echo strlen($d["a"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImmutableDependency'],
                'php_version' => '8.0',
            ],
            'explicitOffsetReadOfAnotherItemKeepsWhatWasKnownOfTheItems' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, int|string> $d */
                    function viaOffsetGet(ArrayAccess $d): void {
                        if (is_string($d["a"])) {
                            echo $d->offsetGet("b");
                            echo strlen($d["a"]);
                        }
                    }

                    /** @param ArrayAccess<string, int|string> $d */
                    function viaOffsetExists(ArrayAccess $d): void {
                        if (is_string($d["a"])) {
                            echo $d->offsetExists("b") ? 1 : 0;
                            echo strlen($d["a"]);
                        }
                    }

                    /** @param ArrayObject<string, int|string> $d */
                    function viaOffsetGetOfTheObject(ArrayObject $d): void {
                        if (is_string($d["a"])) {
                            echo $d->offsetGet("b");
                            echo strlen($d["a"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImmutableDependency'],
                'php_version' => '8.0',
            ],
            'offsetWriteOfAnotherLiteralItemKeepsWhatWasKnownOfTheOthers' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, int|string> $d */
                    function viaOffsetSet(ArrayAccess $d): void {
                        if (is_string($d["a"])) {
                            $d->offsetSet("b", 1);
                            echo strlen($d["a"]);
                        }
                    }

                    /** @param ArrayObject<string, int|string> $d */
                    function viaOffsetUnset(ArrayObject $d): void {
                        if (is_string($d["a"])) {
                            $d->offsetUnset("b");
                            echo strlen($d["a"]);
                        }
                    }

                    /** @param ArrayObject<string, int|string> $d */
                    function viaOffsetSetOfTheObject(ArrayObject $d): void {
                        if (is_string($d["a"])) {
                            $d->offsetSet("b", 1);
                            echo strlen($d["a"]);
                        }
                    }

                    /** @param ArrayObject<string, int|string> $d */
                    function aComputedKeyForgetsTheItems(ArrayObject $d, string $k): void {
                        if (is_string($d["a"])) {
                            $d->offsetSet($k, 1);
                            if (is_int($d["a"])) {
                                echo "overwritten";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImmutableDependency'],
                'php_version' => '8.0',
            ],
            'callInTheConditionForgetsTheItemsForTheRestOfTheCondition' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, ?string> */
                    final class Bag implements ArrayAccess {
                        /** @var array<string, ?string> */
                        private array $items = [];

                        public function offsetExists(mixed $offset): bool {
                            return isset($this->items[$offset]);
                        }

                        public function offsetGet(mixed $offset): ?string {
                            return $this->items[$offset] ?? null;
                        }

                        public function offsetSet(mixed $offset, mixed $value): void {
                            if (is_string($offset)) {
                                $this->items[$offset] = $value;
                            }
                        }

                        public function offsetUnset(mixed $offset): void {
                            unset($this->items[$offset]);
                        }

                        public function clear(): bool {
                            $this->items = [];

                            return true;
                        }
                    }

                    function f(Bag $d): void {
                        if ($d["a"] !== null && $d->clear() && $d["a"] === null) {
                            echo "cleared";
                        }
                    }

                    function inABranchOfATernary(Bag $d): void {
                        if (($d["a"] !== null ? $d->clear() : false) && $d["a"] === null) {
                            echo "cleared";
                        }
                    }

                    function afterAnOr(Bag $d): void {
                        if ($d["a"] === null || !$d->clear()) {
                            return;
                        }

                        if ($d["a"] === null) {
                            echo "cleared";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unknownKeyAssignmentReadsTheQuotesAndBracketsOfLiteralKeys' => [
                'code' => '<?php
                    /** @var array<string, array<string, int|string>> $d */
                    $d = [];
                    $d["q\']r"]["x"] = 1;
                    $d["q\']r"]["y"] = 2;
                    $d["a]b"]["x"] = 3;
                    $d["a]b"]["y"] = 4;
                    $d["back\\\\"]["x"] = 5;
                    $d["back\\\\"]["y"] = 6;
                    $d[str_repeat("a", rand(1, 3))]["x"] = "s";
                    $a = $d["q\']r"]["x"];
                    /** @psalm-check-type-exact $a = \'s\'|1 */;
                    $b = $d["q\']r"]["y"];
                    /** @psalm-check-type-exact $b = 2 */;
                    $c = $d["a]b"]["x"];
                    /** @psalm-check-type-exact $c = \'s\'|3 */;
                    $e = $d["a]b"]["y"];
                    /** @psalm-check-type-exact $e = 4 */;
                    $f = $d["back\\\\"]["x"];
                    /** @psalm-check-type-exact $f = \'s\'|5 */;
                    $g = $d["back\\\\"]["y"];
                    /** @psalm-check-type-exact $g = 6 */;',
            ],
            'writeUnderAKeyThatIsAnArrayItemInABranchKeepsTheOtherKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{theme: string} $def */
                    function f(array $def, bool $file): array {
                        $hooks = [];
                        $hooks[$def['theme']] = ['v' => 'b'];
                        $hooks[$def['theme']]['path'] = 'd';
                        if ($file) {
                            $hooks[$def['theme']]['file'] = 'f';
                        }
                        $hooks[$def['theme']]['path'] .= '/templates';
                        return $hooks;
                    }
                    PHP,
            ],
            'writeUnderAKeyThatIsANestedArrayItemInABranchKeepsTheOtherKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a: array{b: string}} $def */
                    function f(array $def, bool $file): string {
                        $hooks = ['z' => ['file' => 'z']];
                        $hooks[$def['a']['b']] = ['file' => 'f', 'path' => 'd'];
                        if ($file) {
                            $hooks[$def['a']['b']]['x'] = 'f';
                        }
                        return $hooks[$def['a']['b']]['path'];
                    }
                    PHP,
            ],
            'writeToAnotherKeyKeepsTheItemUnderAKeyThatIsAnArrayItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{theme: string, other: string} $def */
                    function f(array $def, string $s): string {
                        $hooks = ['z' => ['file' => 'z']];
                        $hooks[$def['theme']] = ['file' => 'f', 'path' => 'd'];
                        $def['other'] = $s;
                        return $hooks[$def['theme']]['path'];
                    }
                    PHP,
            ],
            'closureCapturingTheArrayOfAKeyKeepsTheItemUnderIt' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, string> $a
                     * @param array{k: string} $d
                     */
                    function f(array $a, array $d): void {
                        $a[$d['k']] = 'x';
                        /** @return non-empty-string */
                        $_f = function () use ($a, $d): string {
                            return $a[$d['k']];
                        };
                    }
                    PHP,
            ],
            'issetNarrowsTheItemUnderAKeyThatIsAnArrayItem' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, array{x?: int}> $a
                     * @param array{k: string} $d
                     */
                    function f(array $a, array $d): int {
                        if (isset($a[$d['k']]['x'])) {
                            return $a[$d['k']]['x'];
                        }
                        return 0;
                    }
                    PHP,
            ],
            'nullCheckNarrowsTheItemUnderAKeyThatIsAnItemOfAPropertyAndTheKeyIsNarrowedToo' => [
                'code' => <<<'PHP'
                    <?php
                    final class O {
                        /** @var array<string, string> */
                        public array $keys = [];
                    }
                    /** @param array<string, ?string> $a */
                    function f(array $a, O $o): string {
                        if ($o->keys['k'] === '' || $a[$o->keys['k']] === null) {
                            return '';
                        }
                        return $a[$o->keys['k']];
                    }
                    PHP,
            ],
            'nestedWriteComparesEachKeyWithTheOffsetAtItsOwnDepth' => [
                'code' => '<?php
                    /** @var array<string, array<string, int|string>> $a */
                    $a = [];
                    $k = uniqid();
                    $a["y"]["m"] = 6;
                    $a["x"]["m"] = 5;
                    $a["x"][$k] = "s";
                    $b = $a["x"]["m"];
                    /** @psalm-check-type-exact $b = \'s\'|5 */;
                    $c = $a["y"]["m"];
                    /** @psalm-check-type-exact $c = 6 */;

                    /** @var array<string, array<string, int|string>> $d */
                    $d = [];
                    $d["q"]["y"] = 5;
                    $d[$k]["x"] = 6;
                    $d["p"]["x"] = "s";
                    $e = $d["q"]["y"];
                    /** @psalm-check-type-exact $e = 5 */;
                    $f = $d[$k]["x"];
                    /** @psalm-check-type-exact $f = int|string */;',
            ],
            'nestedWriteComparesEachKeyWithTheOffsetAtItsOwnDepthThreeLevelsDown' => [
                'code' => '<?php
                    /** @var array<string, array<string, array<string, int|string>>> $a */
                    $a = [];
                    $k = uniqid();
                    $a["x"]["y"]["z"] = 1;
                    $a["x"]["z"]["y"] = 2;
                    $a["y"]["x"]["z"] = 3;
                    $a["x"][$k]["z"] = "t";
                    $b = $a["x"]["y"]["z"];
                    /** @psalm-check-type-exact $b = \'t\'|1 */;
                    $c = $a["x"]["z"]["y"];
                    /** @psalm-check-type-exact $c = 2 */;
                    $d = $a["y"]["x"]["z"];
                    /** @psalm-check-type-exact $d = 3 */;
                    $a["x"]["z"][$k] = "s";
                    $e = $a["x"]["z"]["y"];
                    /** @psalm-check-type-exact $e = int|string */;
                    $f = $a["x"]["y"]["z"];
                    /** @psalm-check-type-exact $f = \'t\'|1 */;',
            ],
            'unknownKeyAssignmentKeepsTheOffsetsItCannotBe' => [
                'code' => '<?php
                    /** @var array{x: array<string, int>, y: int} $a */
                    $a = ["x" => [], "y" => 1];
                    $a["z"] = "z";
                    $a["x"][uniqid()] = 1;
                    $b = $a["y"];
                    /** @psalm-check-type-exact $b = int */;
                    $c = $a["z"];
                    /** @psalm-check-type-exact $c = \'z\' */;

                    /** @var array<string, array<string, int|string>> $d */
                    $d = [];
                    $d["any"]["x"] = 5;
                    $d["any"]["y"] = 6;
                    $d[(string) rand()]["x"] = "s";
                    $e = $d["any"]["x"];
                    /** @psalm-check-type-exact $e = 5 */;
                    $d[str_repeat("a", rand(1, 3))]["x"] = "s";
                    $e2 = $d["any"]["x"];
                    /** @psalm-check-type-exact $e2 = \'s\'|5 */;
                    $f = $d["any"]["y"];
                    /** @psalm-check-type-exact $f = 6 */;

                    /** @var array<string, array<string, int|string>> $g */
                    $g = [];
                    $k = uniqid();
                    $g[$k]["other"] = 5;
                    $g[$k]["lit"] = 6;
                    $g["x"]["lit"] = "s";
                    $h = $g[$k]["other"];
                    /** @psalm-check-type-exact $h = 5 */;
                    $i = $g[$k]["lit"];
                    /** @psalm-check-type-exact $i = int|string */;

                    /** @var array<int, array<string, int|string>> $j */
                    $j = [];
                    $n = rand();
                    $j[$n]["x"] = 5;
                    $j[]["x"] = "s";
                    $l = $j[$n]["x"];
                    /** @psalm-check-type-exact $l = 5 */;',
            ],
            'assignUnionOfLiteralsClassKeys' => [
                'code' => '<?php
                    class a {}
                    class b {}

                    $result = [];

                    foreach ([a::class, b::class] as $k) {
                        $result[$k] = true;
                    }

                    foreach ($result as $k => $v) {
                        $vv = new $k;
                    }',
                'assertions' => [
                    '$result===' => 'array{a::class: true, b::class: true}',
                ],
            ],
            'writeUnderOneOfSeveralKeysKeepsTheOtherItems' => [
                'code' => '<?php
                    $k = rand(0, 1) ? "a" : "b";
                    $a = ["a" => null, "b" => null, "c" => null];
                    $a[$k] = 1;',
                'assertions' => [
                    '$a===' => 'array{a: 1|null, b: 1|null, c: null}',
                ],
            ],
            'writeUnderOneOfSeveralKeysOfDisjointShapesKeepsTheOtherItems' => [
                'code' => '<?php
                    $k = rand(0, 1) ? "a" : "b";
                    $a = rand(0, 1) ? ["a" => null, "b" => null] : ["a" => "x", "b" => "y", "c" => null];
                    $a[$k] = 1;',
                'assertions' => [
                    '$a===' => 'array{a: \'x\'|1, b: \'y\'|1, c: null}|array{a: 1|null, b: 1|null}',
                ],
            ],
            'writeUnderOneOfSeveralKeysMayLeaveAKeyTheShapeLacksUnset' => [
                'code' => '<?php
                    $k = rand(0, 1) ? "a" : "c";
                    $a = ["a" => 1, "t" => "t"];
                    $a[$k] = "x";

                    $l = [[1]];
                    $i = rand(0, 1) ? 0 : 1;
                    $l[$i][] = 2;',
                'assertions' => [
                    '$a===' => "array{a: 'x'|1, c?: 'x', t: 't'}",
                    '$l===' => 'list{0: list{1|2, ...<2>}, 1?: non-empty-list<2>}',
                ],
            ],
            'writeUnderOneOfSeveralKeysMayLeaveAnOptionalKeyUnset' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b" $k
                     * @param "a"|"b" $l
                     */
                    function twoWrites(string $k, string $l): void {
                        $counts = [];
                        $counts[$k] = 1;
                        $counts[$l] = 2;
                        /** @psalm-check-type-exact $counts = non-empty-array{a?: 1|2, b?: 1|2} */;

                        if (isset($counts["a"])) {
                            echo $counts["a"];
                        }
                    }

                    /** @param "a"|"b" $k */
                    function twoNestedWrites(string $k): void {
                        $groups = [];
                        $groups[$k][] = 1;
                        $groups[$k][] = 2;

                        if (isset($groups["a"])) {
                            echo count($groups["a"]);
                        }
                    }

                    /**
                     * @param array{a?: int, b?: int} $options
                     * @param "a"|"b" $k
                     * @return non-empty-array<"a"|"b", int>
                     */
                    function optionalKeys(array $options, string $k): array {
                        $options[$k] = 5;
                        /** @psalm-check-type-exact $options = non-empty-array{a?: int, b?: int} */;

                        return $options;
                    }',
            ],
            'writeInALoopThroughAReferenceToOneOfSeveralKeysMayLeaveAKeyUnset' => [
                'code' => '<?php
                    /** @param "a"|"b" $k */
                    function f(string $k): void {
                        $a = [];
                        $a[$k] = 1;
                        $r = &$a[$k];
                        foreach ([2, 3] as $i) {
                            $r = $i;
                        }
                        /** @psalm-check-type-exact $a = non-empty-array{a?: 1|2|3, b?: 1|2|3} */;

                        if (isset($a["a"])) {
                            echo $a["a"];
                        }
                    }',
            ],
            'nestedWriteUnderOneOfSeveralKeysWritesTheItemOfTheRestUnderAKeyTheShapeLacks' => [
                'code' => '<?php
                    /**
                     * @param array{a: array{z: int}, ...<string, array{z: int}>} $a
                     * @param "a"|"x" $k
                     */
                    function f(array $a, string $k): int {
                        $a[$k]["y"] = 2;
                        /** @psalm-check-type-exact $a = array{a: array{y?: 2, z: int}, x?: array{y?: 2, z: int}, ...<string, array{z: int}>} */;

                        if (isset($a["x"]["y"])) {
                            return $a["x"]["z"];
                        }

                        return 0;
                    }',
            ],
            'concatenationUnderOneOfSeveralKeysMayLeaveAKeyTheShapeLacksUnset' => [
                'code' => '<?php
                    /** @param "a"|"c" $k */
                    function f(string $k): void {
                        $a = ["a" => "1", "t" => "t"];
                        $a[$k] .= "x";
                        /** @psalm-check-type-exact $a = array{a: \'1\'|\'1x\', c?: \'1x\', t: \'t\'} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedOperand', 'PossiblyInvalidArrayOffset'],
            ],
            'appendOrReferenceUnderOneOfSeveralKeysMayLeaveAKeyTheShapeLacksUnset' => [
                'code' => '<?php
                    function addOne(array &$x): void {
                        $x[] = 1;
                    }

                    /** @param "a"|"b" $k */
                    function append(string $k): void {
                        $a = ["a" => [1]];
                        $a[$k][] = 2;
                        /** @psalm-check-type-exact $a = array{a: list{1|2, ...<2>}, b?: non-empty-list<2>} */;
                    }

                    /** @param "a"|"b" $k */
                    function reference(string $k): void {
                        $a = ["a" => [1]];
                        addOne($a[$k]);
                        /** @psalm-check-type-exact $a = array{a: array<array-key, mixed>, b?: array<array-key, mixed>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArgument'],
            ],
            'writeUnderOneOfSeveralKeysOfDisjointShapesMayLeaveAKeyAShapeLacksUnset' => [
                'code' => '<?php
                    $k = rand(0, 1) ? "a" : "c";
                    $a = rand(0, 1) ? ["a" => null] : ["a" => "x", "c" => null];
                    $a[$k] = 1;',
                'assertions' => [
                    '$a===' => "array{a: 'x'|1, c: 1|null}|array{a: 1|null, c?: 1}",
                ],
            ],
            'secondWriteUnderOneOfSeveralKeysOfDisjointShapesMayLeaveAKeyUnset' => [
                'code' => '<?php
                    $k = rand(0, 1) ? "a" : "b";
                    $a = rand(0, 1) ? ["t" => 1] : ["t" => "x", "c" => null];
                    $a[$k] = 1;
                    $a[$k] = 2;',
                'assertions' => [
                    '$a===' => "array{a?: 1|2, b?: 1|2, c: null, t: 'x'}|array{a?: 1|2, b?: 1|2, t: 1}",
                ],
            ],
            'writeUnderOneOfSeveralKeysOfDisjointShapesLeavesAnItem' => [
                'code' => '<?php
                    /**
                     * @param array{a?: int}|array{b?: int} $a
                     * @param "a"|"b" $k
                     * @return non-empty-array<string, int>
                     */
                    function f(array $a, string $k): array {
                        $a[$k] = 5;
                        return $a;
                    }',
            ],
            'nestedWriteUnderAKeyOnlySomeDisjointShapesHaveCreatesTheItemInTheOthers' => [
                'code' => '<?php
                    /** @param array{t: 1, x: string}|array{t: 2} $a */
                    function f(array $a): string {
                        $a["x"][0] = "z";
                        /** @psalm-check-type-exact $a = array{t: 1|2, x: list{"z"}|non-empty-string} */;
                        if (is_array($a["x"])) {
                            return "array";
                        }
                        return $a["x"];
                    }

                    /** @param array{t: 1, x: array{y: string}}|array{t: 2} $a */
                    function deeper(array $a): void {
                        $a["x"]["y"][0] = "z";
                        /** @psalm-check-type-exact $a = array{t: 1|2, x: array{y: list{"z"}|non-empty-string}} */;
                    }

                    /** @param list{array{x: string}}|list{array{y: int}} $a */
                    function inAList(array $a): void {
                        $a[0]["x"][0] = "z";
                        /** @psalm-check-type-exact $a = list{array{x: list{"z"}|non-empty-string, y?: int}} */;
                    }',
            ],
            'nestedWriteUnderOneOfSeveralKeysCanCreateAnArrayUnderAnOptionalStringKey' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): string {
                        $a[$k][0] = "z";
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderOneOfSeveralKeysCreatesOnlyTheItemWrittenInEachDisjointShape' => [
                'code' => '<?php
                    /**
                     * @param array{t: 1, x: string}|array{t: 2} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): void {
                        $a[$k][0] = "z";
                        /** @psalm-check-type-exact $a = array{t: 1, x: string, y?: list{"z"}}|array{t: 2, x?: list{"z"}, y?: list{"z"}} */;
                    }',
            ],
            'nestedCharacterWriteUnderOneOfSeveralExistingKeysKeepsStringItems' => [
                'code' => '<?php
                    /**
                     * @param array{x: string, y: string} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): string {
                        $a[$k][0] = "z";
                        return $a["x"] . $a["y"];
                    }',
            ],
            'nestedCharacterWriteUnderAnOptionalKeyCheckedWithIsset' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): string {
                        if (isset($a[$k])) {
                            $a[$k][0] = "z";
                        }
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedCharacterWriteUnderAnOptionalKeyCheckedWithArrayKeyExists' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): string {
                        if (array_key_exists($k, $a)) {
                            $a[$k][0] = "z";
                        }
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedCharacterWriteUnderAnOptionalKeyCheckedWithNotEmpty' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): string {
                        /** @psalm-suppress RiskyTruthyFalsyComparison */
                        if (!empty($a[$k])) {
                            $a[$k][0] = "z";
                        }
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedCharacterWriteAfterAnEarlyReturnOnAMissingKeyKeepsStringItems' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): string {
                        if (!isset($a[$k])) {
                            return "";
                        }
                        $a[$k][0] = "z";
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedCharacterWriteAfterAssigningTheSelectedItemKeepsStrings' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): string {
                        $a[$k] = "abc";
                        $a[$k][0] = "z";
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedCharacterWriteUnderALiteralIterationKeyCheckedWithIsset' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     */
                    function f(array $a): string {
                        foreach (["x", "y"] as $k) {
                            if (isset($a[$k])) {
                                $a[$k][0] = "z";
                            }
                        }
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedCharacterWriteUnderAKeyFromArrayKeysKeepsStringItems' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     */
                    function f(array $a): string {
                        foreach (array_keys($a) as $k) {
                            $a[$k][0] = "z";
                        }
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedCharacterWriteUnderAnAliasedArrayKeysValueKeepsStringItems' => [
                'code' => '<?php
                    namespace Test;
                    use function array_keys as keys;

                    /** @param array{x?: string, y?: string} $a */
                    function f(array $a): string {
                        foreach (keys(array: $a) as $index => $k) {
                            $a[$k][0] = "z";
                        }
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedWriteAfterRemovingAnArrayKeysItemCanCreateTheItem' => [
                'code' => '<?php
                    /** @param array{x?: string, y?: string} $a */
                    function f(array $a): string {
                        foreach (array_keys($a) as $k) {
                            unset($a[$k]);
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteAfterReplacingAnArrayKeysValueCanCreateTheItem' => [
                'code' => '<?php
                    /** @param array{x?: string, y?: string} $a */
                    function f(array $a): string {
                        foreach (array_keys($a) as $k) {
                            $k = rand(0, 1) ? "x" : "y";
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteAfterAnOffsetGuardAndUnsetCanCreateTheItem' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): string {
                        if (isset($a[$k])) {
                            unset($a[$k]);
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderAKeyFromANamespacedArrayKeysCanCreateTheItem' => [
                'code' => '<?php
                    namespace Test;

                    /**
                     * @param array{x?: string, y?: string} $a
                     * @return list<"x"|"y">
                     */
                    function array_keys(array $a): array {
                        return $a === [] ? ["x"] : ["y"];
                    }

                    /** @param array{x?: string, y?: string} $a */
                    function f(array $a): string {
                        foreach (array_keys($a) as $k) {
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderAnExistingNullFromArrayKeysCanCreateAnArray' => [
                'code' => '<?php
                    /** @param array{x?: string|null, y?: string|null} $a */
                    function f(array $a): string {
                        foreach (array_keys($a) as $k) {
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteAfterReplacingTheArrayOfAnArrayKeysSnapshotCanCreateTheItem' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param array{x?: string, y?: string} $other
                     */
                    function f(array $a, array $other): string {
                        foreach (array_keys($a) as $k) {
                            $a = $other;
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'arrayKeysListIndexWinsWhenForeachUsesTheSameVariable' => [
                'code' => '<?php
                    /** @param array{x: string} $a */
                    function f(array $a): string {
                        foreach (array_keys($a) as $k => $k) {
                            /** @psalm-check-type $k = int */;
                            $a[$k][0] = "z";
                        }
                        return $a["x"];
                    }',
            ],
            'nestedCharacterWriteUnderAnIteratedOptionalKeyKeepsStringItems' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     */
                    function f(array $a): string {
                        foreach ($a as $k => $_) {
                            $a[$k][0] = "z";
                        }
                        return $a["x"] ?? "";
                    }

                    /** @param array{x: string}|array{y: string} $a */
                    function disjoint(array $a): string {
                        foreach ($a as $k => $_) {
                            $a[$k][0] = "z";
                        }
                        return ($a["x"] ?? "") . ($a["y"] ?? "");
                    }',
            ],
            'nestedCharacterWriteAfterReadingTheIterationKeyKeepsStringItems' => [
                'code' => '<?php
                    /** @param array{x?: string, y?: string} $a */
                    function f(array $a): string {
                        foreach ($a as $k => $_) {
                            echo strlen($k);
                            $a[$k][0] = "z";
                        }
                        return $a["x"] ?? "";
                    }',
            ],
            'nestedCharacterWriteUnderACoalescedSourceKeyKeepsStringItems' => [
                'code' => '<?php
                    /** @param array{rows?: array{x?: string, y?: string}} $data */
                    function f(array $data): string {
                        foreach ($data["rows"] ?? [] as $k => $_) {
                            $data["rows"][$k][0] = "z";
                        }
                        return $data["rows"]["x"] ?? "";
                    }',
            ],
            'nestedWriteAfterReplacingAnIterationKeyByReferenceCanCreateTheItem' => [
                'code' => '<?php
                    /** @param-out "x"|"y" $key */
                    function reassign(string &$key): void {
                        $key = rand(0, 1) ? "x" : "y";
                    }

                    /** @param array{x?: string, y?: string} $a */
                    function f(array $a): string {
                        foreach ($a as $k => $_) {
                            reassign($k);
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderAKeyFromANonEmptyCoalesceFallbackCanCreateTheItem' => [
                'code' => '<?php
                    /** @param array{rows?: array{x?: string, y?: string}} $data */
                    function f(array $data): string {
                        foreach ($data["rows"] ?? ["x" => "one", "y" => "two"] as $k => $_) {
                            $data["rows"][$k][0] = "z";
                        }
                        if (isset($data["rows"]["x"]) && is_array($data["rows"]["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderOneOfSeveralKeysIteratedFromAnotherArrayCanCreateTheItem' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param list<"x"|"y"> $keys
                     */
                    function f(array $a, array $keys): string {
                        foreach ($keys as $k) {
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderOneOfSeveralRemovedIterationKeysCanCreateTheItem' => [
                'code' => '<?php
                    /** @param array{x?: string, y?: string} $a */
                    function f(array $a): string {
                        foreach ($a as $k => $_) {
                            unset($a[$k]);
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderOneOfSeveralReassignedIterationKeysCanCreateTheItem' => [
                'code' => '<?php
                    /** @param array{x?: string, y?: string} $a */
                    function f(array $a): string {
                        foreach ($a as $k => $_) {
                            $k = rand(0, 1) ? "x" : "y";
                            $a[$k][0] = "z";
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderAnOuterReassignedIterationKeyCanCreateTheItem' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param list<int> $iterations
                     */
                    function f(array $a, array $iterations): string {
                        foreach ($a as $k => $_) {
                            $k = rand(0, 1) ? "x" : "y";
                            foreach ($iterations as $i) {
                                $a[$k][0] = "z";
                            }
                        }
                        if (isset($a["x"]) && is_array($a["x"])) {
                            return "array";
                        }
                        return "no";
                    }',
            ],
            'nestedWriteUnderAKeyEachDisjointShapeHasWritesTheItems' => [
                'code' => '<?php
                    /** @param array{t: 1, x: array{k: int}}|array{t: 2, x: array{k: string}} $a */
                    function f(array $a): void {
                        $a["x"]["k"] = 5;
                        /** @psalm-check-type-exact $a = array{t: 1|2, x: array{k: 5}} */;
                    }

                    /** @param array{t: 1, x: list<string>}|array{t: 2} $a */
                    function push(array $a): void {
                        $a["x"][] = "z";
                        /** @psalm-check-type-exact $a = array{t: 1|2, x: non-empty-list<string>} */;
                    }',
            ],
            'loopWritingEachLiteralKeyOfDisjointShapesWritesAllOfThem' => [
                'code' => '<?php
                    $a = rand(0, 1) ? ["t" => 1] : ["t" => "x", "c" => null];
                    foreach (["a", "b"] as $k) {
                        $a[$k] = 1;
                    }',
                'assertions' => [
                    '$a===' => "array{a: 1, b: 1, c: null, t: 'x'}|array{a: 1, b: 1, t: 1}",
                ],
            ],
            'writeUnderOneOfSeveralRestKeysKeepsWhatTheRestHolds' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, ...<string, int>} $l
                     * @param "c"|"d" $k
                     */
                    function f(array $l, string $k): void {
                        $l[$k] = "x";
                        /** @psalm-check-type-exact $l = array{a: int, c?: \'x\'|int, d?: \'x\'|int, ...<string, int>} */;
                    }',
            ],
            'loopWritingEachLiteralKeyOfTheRestWritesAllOfThem' => [
                'code' => '<?php
                    /** @param array{required: bool, ...<string, mixed>} $values */
                    function top(array $values): void {
                        foreach (["label", "description"] as $key) {
                            $values[$key] = null;
                        }
                        /** @psalm-check-type-exact $values = array{description: null, label: null, required: bool, ...<string, mixed>} */;
                    }

                    /** @param array{required: bool, ...<string, mixed>} $values */
                    function withAKeyOfTheShape(array $values): void {
                        foreach (["required", "description"] as $key) {
                            $values[$key] = null;
                        }
                        /** @psalm-check-type-exact $values = array{description: null, required: bool|null, ...<string, mixed>} */;
                    }

                    /** @param array{required: bool, ...<string, mixed>} $values */
                    function nested(array $values): void {
                        foreach (["label", "description"] as $key) {
                            $values[$key]["n"] = 1;
                        }
                        /** @psalm-check-type-exact $values = array{description: mixed, label: mixed, required: bool, ...<string, mixed>} */;
                    }

                    /** @param list{int, ...<int>} $list */
                    function ofAList(array $list): void {
                        foreach ([1, 2] as $key) {
                            $list[$key] = "x";
                        }
                        /** @psalm-check-type-exact $list = array{0?: int, 1: \'x\', 2: \'x\', ...<int<0, max>, int>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
            ],
            'writeUnderOneOfSeveralKeysOfAListKeepsEachKey' => [
                'code' => '<?php
                    /**
                     * @param list{0: int, 1?: int} $l
                     * @param 1|2 $k
                     */
                    function afterAnItemThatMayBeMissing(array $l, int $k): void {
                        $l[$k] = "x";
                        /** @psalm-check-type-exact $l = array{0: int, 1?: \'x\'|int, 2?: \'x\'} */;
                    }

                    /**
                     * @param list{int, int} $l
                     * @param 1|2 $k
                     */
                    function afterTheLastItem(array $l, int $k): void {
                        $l[$k] = "x";
                        /** @psalm-check-type-exact $l = list{0: int, 1: \'x\'|int, 2?: \'x\'} */;
                    }',
            ],
            'writeUnderAKeyOfTheShapeInALoopKeepsTheOtherItems' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): void {
                        $found = ["a" => null, "b" => null];
                        foreach ($names as $name) {
                            if (array_key_exists($name, $found)) {
                                $found[$name] = 1;
                            }
                        }
                        /** @psalm-check-type-exact $found = array{a: 1|null, b: 1|null} */;
                    }',
            ],
            'genericArrayCreationWithSingleIntValue' => [
                'code' => '<?php
                    $out = [];

                    $out[] = 4;',
                'assertions' => [
                    '$out' => 'list{int}',
                ],
            ],
            'genericArrayCreationWithInt' => [
                'code' => '<?php
                    $out = [];

                    foreach ([1, 2, 3, 4, 5] as $value) {
                        $out[] = 4;
                    }',
                'assertions' => [
                    '$out' => 'non-empty-list<int>',
                ],
            ],
            'generic2dArrayCreation' => [
                'code' => '<?php
                    $out = [];

                    foreach ([1, 2, 3, 4, 5] as $value) {
                        $out[] = [4];
                    }',
                'assertions' => [
                    '$out' => 'non-empty-list<list{int}>',
                ],
            ],
            'generic2dArrayCreationAddedInIf' => [
                'code' => '<?php
                    $out = [];

                    $bits = [];

                    foreach ([1, 2, 3, 4, 5] as $value) {
                        if (rand(0,100) > 50) {
                            $out[] = $bits;
                            $bits = [];
                        }

                        $bits[] = 4;
                    }

                    $out[] = $bits;',
                'assertions' => [
                    '$out' => 'non-empty-list<list<int>>',
                ],
            ],
            'genericArrayCreationWithObjectAddedInIf' => [
                'code' => '<?php
                    class B {}

                    $out = [];

                    if (rand(0,10) === 10) {
                        $out[] = new B();
                    }',
                'assertions' => [
                    '$out' => 'list{0?: B}',
                ],
            ],
            'genericArrayCreationWithElementAddedInSwitch' => [
                'code' => '<?php
                    $out = [];

                    switch (rand(0,10)) {
                        case 5:
                            $out[] = 4;
                            break;

                        case 6:
                            // do nothing
                    }',
                'assertions' => [
                    '$out' => 'list{0?: int}',
                ],
            ],
            'genericArrayCreationWithElementsAddedInSwitch' => [
                'code' => '<?php
                    $out = [];

                    switch (rand(0,10)) {
                        case 5:
                            $out[] = 4;
                            break;

                        case 6:
                            $out[] = "hello";
                            break;
                    }',
                'assertions' => [
                    '$out' => 'list{0?: int|string}',
                ],
            ],
            'genericArrayCreationWithElementsAddedInSwitchWithNothing' => [
                'code' => '<?php
                    $out = [];

                    switch (rand(0,10)) {
                        case 5:
                            $out[] = 4;
                            break;

                        case 6:
                            $out[] = "hello";
                            break;

                        case 7:
                            // do nothing
                    }',
                'assertions' => [
                    '$out' => 'list{0?: int|string}',
                ],
            ],
            'implicit2dIntArrayCreation' => [
                'code' => '<?php
                    $foo = [];
                    $foo[][] = "hello";',
                'assertions' => [
                    '$foo' => 'non-empty-list<non-empty-list<string>>',
                ],
            ],
            'implicit3dIntArrayCreation' => [
                'code' => '<?php
                    $foo = [];
                    $foo[][][] = "hello";',
                'assertions' => [
                    '$foo' => 'non-empty-list<non-empty-list<non-empty-list<string>>>',
                ],
            ],
            'implicit4dIntArrayCreation' => [
                'code' => '<?php
                    $foo = [];
                    $foo[][][][] = "hello";',
                'assertions' => [
                    '$foo' => 'non-empty-list<non-empty-list<non-empty-list<non-empty-list<string>>>>',
                ],
            ],
            'implicitIndexedIntArrayCreation' => [
                'code' => '<?php
                    $foo = [];
                    $foo[0] = "a";
                    $foo[1] = "b";
                    $foo[2] = "c";

                    $bar = [0, 1, 2];

                    $bat = [];

                    foreach ($foo as $i => $text) {
                        $bat[$text] = $bar[$i];
                    }',
                'assertions' => [
                    '$foo' => 'array{0: string, 1: string, 2: string}',
                    '$bar' => 'list{int, int, int}',
                    '$bat' => 'array{a: int, b: int, c: int}',
                ],
            ],
            'implicitStringArrayCreation' => [
                'code' => '<?php
                    $foo = [];
                    $foo["bar"] = "hello";',
                'assertions' => [
                    '$foo' => 'array{bar: string}',
                    '$foo[\'bar\']' => 'string',
                ],
            ],
            'implicit2dStringArrayCreation' => [
                'code' => '<?php
                    $foo = [];
                    $foo["bar"]["baz"] = "hello";',
                'assertions' => [
                    '$foo' => 'array{bar: array{baz: string}}',
                    '$foo[\'bar\'][\'baz\']' => 'string',
                ],
            ],
            'implicit3dStringArrayCreation' => [
                'code' => '<?php
                    $foo = [];
                    $foo["bar"]["baz"]["bat"] = "hello";',
                'assertions' => [
                    '$foo' => 'array{bar: array{baz: array{bat: string}}}',
                    '$foo[\'bar\'][\'baz\'][\'bat\']' => 'string',
                ],
            ],
            'implicit4dStringArrayCreation' => [
                'code' => '<?php
                    $foo = [];
                    $foo["bar"]["baz"]["bat"]["bap"] = "hello";',
                'assertions' => [
                    '$foo' => 'array{bar: array{baz: array{bat: array{bap: string}}}}',
                    '$foo[\'bar\'][\'baz\'][\'bat\'][\'bap\']' => 'string',
                ],
            ],
            '2Step2dStringArrayCreation' => [
                'code' => '<?php
                    $foo = ["bar" => []];
                    $foo["bar"]["baz"] = "hello";',
                'assertions' => [
                    '$foo' => 'array{bar: array{baz: string}}',
                    '$foo[\'bar\'][\'baz\']' => 'string',
                ],
            ],
            '2StepImplicit3dStringArrayCreation' => [
                'code' => '<?php
                    $foo = ["bar" => []];
                    $foo["bar"]["baz"]["bat"] = "hello";',
                'assertions' => [
                    '$foo' => 'array{bar: array{baz: array{bat: string}}}',
                ],
            ],
            'conflictingTypesWithNoAssignment' => [
                'code' => '<?php
                    $foo = [
                        "bar" => ["a" => "b"],
                        "baz" => [1]
                    ];',
                'assertions' => [
                    '$foo' => 'array{bar: array{a: string}, baz: list{int}}',
                ],
            ],
            'implicitTKeyedArrayCreation' => [
                'code' => '<?php
                    $foo = [
                        "bar" => 1,
                    ];
                    $foo["baz"] = "a";',
                'assertions' => [
                    '$foo' => 'array{bar: int, baz: string}',
                ],
            ],
            'conflictingTypesWithAssignment' => [
                'code' => '<?php
                    $foo = [
                        "bar" => ["a" => "b"],
                        "baz" => [1]
                    ];
                    $foo["bar"]["bam"]["baz"] = "hello";',
                'assertions' => [
                    '$foo' => 'array{bar: array{a: string, bam: array{baz: string}}, baz: list{int}}',
                ],
            ],
            'conflictingTypesWithAssignment2' => [
                'code' => '<?php
                    $foo = [];
                    $foo["a"] = "hello";
                    $foo["b"][] = "goodbye";
                    $bar = $foo["a"];',
                'assertions' => [
                    '$foo' => 'array{a: string, b: non-empty-list<string>}',
                    '$foo[\'a\']' => 'string',
                    '$foo[\'b\']' => 'non-empty-list<string>',
                    '$bar' => 'string',
                ],
            ],
            'conflictingTypesWithAssignment3' => [
                'code' => '<?php
                    $foo = [];
                    $foo["a"] = "hello";
                    $foo["b"]["c"]["d"] = "goodbye";',
                'assertions' => [
                    '$foo' => 'array{a: string, b: array{c: array{d: string}}}',
                ],
            ],
            'nestedTKeyedArrayAssignment' => [
                'code' => '<?php
                    $foo = [];
                    $foo["a"]["b"] = "hello";
                    $foo["a"]["c"] = 1;',
                'assertions' => [
                    '$foo' => 'array{a: array{b: string, c: int}}',
                ],
            ],
            'conditionalTKeyedArrayAssignment' => [
                'code' => '<?php
                    $foo = ["a" => "hello"];
                    if (rand(0, 10) === 5) {
                        $foo["b"] = 1;
                    }
                    else {
                        $foo["b"] = 2;
                    }',
                'assertions' => [
                    '$foo' => 'array{a: string, b: int}',
                ],
            ],
            'arrayKey' => [
                'code' => '<?php
                    $a = ["foo", "bar"];
                    $b = $a[0];

                    $c = ["a" => "foo", "b"=> "bar"];
                    $d = "a";
                    $e = $c[$d];',
                'assertions' => [
                    '$b' => 'string',
                    '$e' => 'string',
                ],
            ],
            'conditionalCheck' => [
                'code' => '<?php
                    /**
                     * @param  array{b:string} $a
                     * @return null|string
                     */
                    function fooFoo($a) {
                        if ($a["b"]) {
                            return $a["b"];
                        }
                    }',
                'assertions' => [],
            ],
            'variableKeyArrayCreate' => [
                'code' => '<?php
                    $a = [];
                    $b = "boop";
                    $a[$b][] = "bam";

                    $c = [];
                    $c[$b][$b][] = "bam";',
                'assertions' => [
                    '$a' => 'array{boop: non-empty-list<string>}',
                    '$c' => 'array{boop: array{boop: non-empty-list<string>}}',
                ],
            ],
            'assignExplicitValueToGeneric' => [
                'code' => '<?php
                    /** @var array<string, array<string, string>> */
                    $a = [];
                    $a["foo"] = ["bar" => "baz"];',
                'assertions' => [
                    '$a' => 'array{foo: array{bar: string}, ...<string, array<string, string>>}',
                ],
            ],
            'additionWithEmpty' => [
                'code' => '<?php
                    $a = [];
                    $a += ["bar"];

                    $b = [] + ["bar"];',
                'assertions' => [
                    '$a' => 'list{string}',
                    '$b' => 'list{string}',
                ],
            ],
            'additionDifferentType' => [
                'code' => '<?php
                    $a = ["bar"];
                    $a += [1];

                    $b = ["bar"] + [1];',
                'assertions' => [
                    '$a' => 'array{0: string}',
                    '$b' => 'array{0: string}',
                ],
            ],
            'present1dArrayTypeWithVarKeys' => [
                'code' => '<?php
                    /** @var array<string, array<int, string>> */
                    $a = [];

                    $foo = "foo";

                    $a[$foo][] = "bat";',
                'assertions' => [],
            ],
            'present2dArrayTypeWithVarKeys' => [
                'code' => '<?php
                    /** @var array<string, array<string, array<int, string>>> */
                    $b = [];

                    $foo = "foo";
                    $bar = "bar";

                    $b[$foo][$bar][] = "bat";',
                'assertions' => [],
            ],
            'objectLikeWithIntegerKeys' => [
                'code' => '<?php
                    /** @var array{0: string, 1: int} **/
                    $a = ["hello", 5];
                    $b = $a[0]; // string
                    $c = $a[1]; // int
                    list($d, $e) = $a; // $d is string, $e is int',
                'assertions' => [
                    '$b' => 'string',
                    '$c' => 'int',
                    '$d' => 'string',
                    '$e' => 'int',
                ],
            ],
            'objectLikeArrayAdditionNotNested' => [
                'code' => '<?php
                    $foo = [];
                    $foo["a"] = 1;
                    $foo += ["b" => [2, 3]];',
                'assertions' => [
                    '$foo' => 'array{a: int, b: list{int, int}}',
                ],
            ],
            'objectLikeArrayIsNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param array{a?: string, b: string} $arg
                     * @return non-empty-array<string, string>
                     */
                    function test(array $arg): array {
                        return $arg;
                    }
                ',
            ],
            'nestedTKeyedArrayAddition' => [
                'code' => '<?php
                    $foo = [];
                    $foo["root"]["a"] = 1;
                    $foo["root"] += ["b" => [2, 3]];',
                'assertions' => [
                    '$foo' => 'array{root: array{a: int, b: list{int, int}}}',
                ],
            ],
            'arrayUnionOfAnItemLeavesTheArrayAsItIs' => [
                'code' => '<?php
                    /** @var array{db: array{host: string}} $config */
                    $config = ["db" => ["host" => "x"]];
                    $db = $config["db"] + ["port" => 3306];

                    /** @var list<array{a: int}> $rows */
                    $rows = [["a" => 1]];
                    $first = $rows[0] + ["b" => 2];

                    /** @var array<string, array<string, int>> $sections */
                    $sections = [];
                    $section = $sections["k"] + ["name" => "str"];',
                'assertions' => [
                    '$config===' => 'array{db: array{host: string}}',
                    '$db===' => 'array{host: string, port: 3306}',
                    '$rows===' => 'list<array{a: int}>',
                    '$first===' => 'array{a: int, b: 2}',
                    '$sections===' => 'array<string, array<string, int>>',
                ],
            ],
            'arrayUnionOfAPropertyItemDoesNotAssignTheProperty' => [
                'code' => '<?php
                    final class Options {
                        /** @var array{db: array{host: string}} */
                        public array $config = ["db" => ["host" => "x"]];

                        /** @var array{db: array{host: string}} */
                        public static array $defaults = ["db" => ["host" => "x"]];

                        /** @param array<string, array<string, int>> $sections */
                        public function __construct(private readonly array $sections) {}

                        /** @return array<string, int> */
                        public function section(string $name): array {
                            return $this->sections[$name] + ["enabled" => 1];
                        }

                        /** @return array{host: string, port: int} */
                        public function db(): array {
                            return $this->config["db"] + ["port" => 3306];
                        }

                        /** @return array{host: string, port: int} */
                        public static function defaultDb(): array {
                            return self::$defaults["db"] + ["port" => 3306];
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @return array{host: string, port: int}
                         */
                        public function readOnlyDb(): array {
                            return $this->config["db"] + ["port" => 3306];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'updateStringIntKey1' => [
                'code' => '<?php
                    $a = [];

                    $a["a"] = 5;
                    $a[0] = 3;',
                'assertions' => [
                    '$a' => 'array{0: int, a: int}',
                ],
            ],
            'updateStringIntKey2' => [
                'code' => '<?php
                    $string = "c";

                    $b = [];

                    $b[$string] = 5;
                    $b[0] = 3;',
                'assertions' => [
                    '$b' => 'array{0: int, c: int}',
                ],
            ],
            'updateStringIntKey3' => [
                'code' => '<?php
                    $string = "c";

                    $c = [];

                    $c[0] = 3;
                    $c[$string] = 5;',
                'assertions' => [
                    '$c' => 'array{0: int, c: int}',
                ],
            ],
            'updateStringIntKey4' => [
                'code' => '<?php
                    $int = 5;

                    $d = [];

                    $d[$int] = 3;
                    $d["a"] = 5;',
                'assertions' => [
                    '$d' => 'array{5: int, a: int}',
                ],
            ],
            'updateStringIntKey5' => [
                'code' => '<?php
                    $string = "c";
                    $int = 5;

                    $e = [];

                    $e[$int] = 3;
                    $e[$string] = 5;',
                'assertions' => [
                    '$e' => 'array{5: int, c: int}',
                ],
            ],
            'updateStringIntKeyWithIntRootAndNumberOffset' => [
                'code' => '<?php
                    $string = "c";
                    $int = 5;

                    $a = [];

                    $a[0]["a"] = 5;
                    $a[0][0] = 3;',
                'assertions' => [
                    '$a' => 'array{0: array{0: int, a: int}}',
                ],
            ],
            'updateStringIntKeyWithIntRoot' => [
                'code' => '<?php
                    $string = "c";
                    $int = 5;

                    $b = [];

                    $b[0][$string] = 5;
                    $b[0][0] = 3;

                    $c = [];

                    $c[0][0] = 3;
                    $c[0][$string] = 5;

                    $d = [];

                    $d[0][$int] = 3;
                    $d[0]["a"] = 5;

                    $e = [];

                    $e[0][$int] = 3;
                    $e[0][$string] = 5;',
                'assertions' => [
                    '$b' => 'array{0: array{0: int, c: int}}',
                    '$c' => 'array{0: array{0: int, c: int}}',
                    '$d' => 'array{0: array{5: int, a: int}}',
                    '$e' => 'array{0: array{5: int, c: int}}',
                ],
            ],
            'updateStringIntKeyWithTKeyedArrayRootAndNumberOffset' => [
                'code' => '<?php
                    $string = "c";
                    $int = 5;

                    $a = [];

                    $a["root"]["a"] = 5;
                    $a["root"][0] = 3;',
                'assertions' => [
                    '$a' => 'array{root: array{0: int, a: int}}',
                ],
            ],
            'updateStringIntKeyWithTKeyedArrayRoot' => [
                'code' => '<?php
                    $string = "c";
                    $int = 5;

                    $b = [];

                    $b["root"][$string] = 5;
                    $b["root"][0] = 3;

                    $c = [];

                    $c["root"][0] = 3;
                    $c["root"][$string] = 5;

                    $d = [];

                    $d["root"][$int] = 3;
                    $d["root"]["a"] = 5;

                    $e = [];

                    $e["root"][$int] = 3;
                    $e["root"][$string] = 5;',
                'assertions' => [
                    '$b' => 'array{root: array{0: int, c: int}}',
                    '$c' => 'array{root: array{0: int, c: int}}',
                    '$d' => 'array{root: array{5: int, a: int}}',
                    '$e' => 'array{root: array{5: int, c: int}}',
                ],
            ],
            'mixedArrayAssignmentWithStringKeys' => [
                'code' => '<?php
                    /** @psalm-suppress MixedArgument */
                    function foo(array $a) : array {
                        /** @psalm-suppress MixedArrayAssignment */
                        $a["b"]["c"] = 5;
                        /** @psalm-suppress MixedArrayAccess */
                        echo $a["b"]["d"];
                        echo $a["a"];
                        return $a;
                    }',
            ],
            'nestedKeyAddedToKeyedArrayUnderMixed' => [
                'code' => '<?php
                    /**
                     * @param mixed $element
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f(&$element): void {
                        $element["upload"] = ["#name" => "n", "#type" => "file"];
                        $element["upload"]["#attached"]["ds"] = "y";
                    }',
            ],
            'deeplyNestedKeyAddedToKeyedArrayUnderMixed' => [
                'code' => '<?php
                    /**
                     * @param mixed $element
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f(&$element): void {
                        $element["upload"] = ["#name" => "n", "#type" => "file"];
                        $element["upload"]["#attached"]["ds"]["file"]["el"] = "y";
                    }',
            ],
            'deeplyNestedConstantKeyAddedToKeyedArrayUnderMixed' => [
                'code' => '<?php
                    final class K {
                        const A = "att";
                        const B = "ds";

                        /**
                         * @param mixed $element
                         * @psalm-suppress MixedArrayAssignment
                         */
                        public static function f(&$element): void {
                            $element["upload"] = ["#name" => "n"];
                            $element["upload"][self::A][self::B]["file"]["el"] = "y";
                        }
                    }',
            ],
            'nestedKeyUnderUnknownOffsetOfKeyedArrayUnderMixed' => [
                'code' => '<?php
                    final class T {}

                    /**
                     * @param mixed $form
                     * @param list<int> $ids
                     * @psalm-suppress MixedArrayAccess
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f($form, array $ids): void {
                        $form["links"] = ["#empty" => new T(), "#attributes" => ["id" => "s"]];
                        foreach ($ids as $id) {
                            $form["links"][$id]["#attributes"]["class"][] = "draggable";
                            $form["links"][$id]["#weight"] = 1;
                        }
                    }',
            ],
            'nestedKeyAddedToKeyedArrayUnderMixedHasItsType' => [
                'code' => '<?php
                    /** @return mixed */
                    function g() {
                        return 1;
                    }
                    $m = g();
                    $m["a"] = ["b" => 1];
                    $m["a"]["c"]["d"] = 1;
                    $x = $m["a"];',
                'assertions' => [
                    '$x===' => 'array{b: 1, c: array{d: 1}}',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAssignment'],
            ],
            'nestedAppendToKeyedArrayUnderMixedHasItsType' => [
                'code' => '<?php
                    /** @return mixed */
                    function g() {
                        return 1;
                    }
                    $m = g();
                    $m["a"] = ["b" => 1];
                    $m["a"]["c"][] = 1;
                    $x = $m["a"];',
                'assertions' => [
                    '$x===' => 'array{b: 1, c: non-empty-list<1>}',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAssignment'],
            ],
            'possiblyUndefinedKeyWrittenUnderMixed' => [
                'code' => '<?php
                    /**
                     * @param mixed $m
                     * @param array{k?: array{z: int}} $arr
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f($m, array $arr): void {
                        $m["a"] = $arr;
                        $m["a"]["k"]["y"] = 1;
                    }',
            ],
            'nestedKeyAddedByDestructuringUnderMixed' => [
                'code' => '<?php
                    /**
                     * @param mixed $e
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f($e): void {
                        $e["upload"] = ["#name" => "n"];
                        [$e["upload"]["#attached"]["ds"]] = ["y"];
                    }',
            ],
            'mixedArrayCoercion' => [
                'code' => '<?php
                    /** @param int[] $arg */
                    function expect_int_array($arg): void { }
                    /** @return array */
                    function generic_array() { return []; }

                    /** @psalm-suppress MixedArgumentTypeCoercion */
                    expect_int_array(generic_array());

                    function expect_int(int $arg): void {}

                    /** @return mixed */
                    function return_mixed() { return 2; }

                    /** @psalm-suppress MixedArgument */
                    expect_int(return_mixed());',
            ],
            'suppressMixedObjectOffset' => [
                'code' => '<?php
                    function getThings(): array {
                      return [];
                    }

                    $arr = [];

                    foreach (getThings() as $a) {
                      $arr[$a->id] = $a;
                    }

                    echo $arr[0];',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedPropertyFetch', 'MixedArrayOffset', 'MixedArgument'],
            ],
            'changeTKeyedArrayType' => [
                'code' => '<?php
                    $a = ["b" => "c"];
                    $a["d"] = ["e" => "f"];
                    $a["b"] = 4;
                    $a["d"]["e"] = 5;',
                'assertions' => [
                    '$a[\'b\']' => 'int',
                    '$a[\'d\']' => 'array{e: int}',
                    '$a[\'d\'][\'e\']' => 'int',
                    '$a' => 'array{b: int, d: array{e: int}}',
                ],
            ],
            'changeTKeyedArrayTypeInIf' => [
                'code' => '<?php
                    $a = [];

                    if (rand(0, 5) > 3) {
                      $a["b"] = new stdClass;
                    } else {
                      $a["b"] = ["e" => "f"];
                    }

                    if ($a["b"] instanceof stdClass) {
                      $a["b"] = [];
                    }

                    $a["b"]["e"] = "d";',
                'assertions' => [
                    '$a' => 'array{b: array{e: string}}',
                    '$a[\'b\']' => 'array{e: string}',
                    '$a[\'b\'][\'e\']' => 'string',
                ],
            ],
            'implementsArrayAccess' => [
                'code' => '<?php
                    /**
                     * @implements \ArrayAccess<array-key, mixed>
                     */
                    class A implements \ArrayAccess {
                        /**
                         * @param  string|int $offset
                         * @param  mixed $value
                         */
                        public function offsetSet($offset, $value): void {}

                        /** @param string|int $offset */
                        public function offsetExists($offset): bool {
                            return true;
                        }

                        /** @param string|int $offset */
                        public function offsetUnset($offset): void {}

                        /**
                         * @param  string $offset
                         * @return mixed
                         */
                        public function offsetGet($offset) {
                            return 1;
                        }
                    }

                    $a = new A();
                    $a["bar"] = "cool";
                    $a["bar"]->foo();',
                'assertions' => [
                    '$a' => 'A',
                ],
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'mixedSwallowsArrayAssignment' => [
                'code' => '<?php
                    /** @psalm-suppress MixedAssignment */
                    $a = $GLOBALS["foo"];

                    /** @psalm-suppress MixedArrayAssignment */
                    $a["bar"] = "cool";

                    /** @psalm-suppress MixedMethodCall */
                    $a->offsetExists("baz");',
            ],
            'implementsArrayAccessInheritingDocblock' => [
                'code' => '<?php
                    /**
                     * @implements \ArrayAccess<string, mixed>
                     */
                    class A implements \ArrayAccess
                    {
                        /**
                         * @var array<string, mixed>
                         */
                        protected $data = [];

                        /**
                         * @param array<string, mixed> $data
                         */
                        public function __construct(array $data = [])
                        {
                            $this->data = $data;
                        }

                        /**
                         * @param  string $offset
                         */
                        public function offsetExists($offset): bool
                        {
                            return isset($this->data[$offset]);
                        }

                        /**
                         * @param  string $offset
                         */
                        public function offsetGet($offset)
                        {
                            return $this->data[$offset];
                        }

                        /**
                         * @param  string $offset
                         * @param  mixed  $value
                         */
                        public function offsetSet($offset, $value): void
                        {
                            $this->data[$offset] = $value;
                        }

                        /**
                         * @param  string $offset
                         */
                        public function offsetUnset($offset): void
                        {
                            unset($this->data[$offset]);
                        }
                    }

                    class B extends A {
                        /**
                         * {@inheritdoc}
                         */
                        public function offsetSet($offset, $value): void
                        {
                            echo "some log";
                            $this->data[$offset] = $value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedReturnStatement'],
            ],
            'assignToNullDontDie' => [
                'code' => '<?php
                    $a = null;
                    $a[0][] = 1;',
                'assertions' => [
                    '$a' => 'array{0: non-empty-list<int>}',
                ],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'stringAssignment' => [
                'code' => '<?php
                    $str = "hello";
                    $str[0] = "i";',
                'assertions' => [
                    '$str' => 'string',
                ],
            ],
            'ignoreInvalidArrayOffset' => [
                'code' => '<?php
                    $a = [
                        "b" => [],
                    ];

                    $a["b"]["c"] = 0;

                    foreach ([1, 2, 3] as $i) {
                        /**
                         * @psalm-suppress InvalidArrayOffset
                         * @psalm-suppress MixedOperand
                         * @psalm-suppress PossiblyUndefinedArrayOffset
                         * @psalm-suppress MixedAssignment
                         */
                        $a["b"]["d"] += $a["b"][$i];
                    }',
                'assertions' => [],
            ],
            'keyedIntOffsetArrayValues' => [
                'code' => '<?php
                    $a = ["hello", 5];
                    /** @psalm-suppress RedundantFunctionCall */
                    $a_values = array_values($a);
                    $a_keys = array_keys($a);',
                'assertions' => [
                    '$a' => 'list{string, int}',
                    '$a_values' => 'non-empty-list<int|string>',
                    '$a_keys' => 'non-empty-list<int<0, 1>>',
                ],
            ],
            'changeIntOffsetKeyValuesWithDirectAssignment' => [
                'code' => '<?php
                    $b = ["hello", 5];
                    $b[0] = 3;',
                'assertions' => [
                    '$b' => 'list{int, int}',
                ],
            ],
            'changeIntOffsetKeyValuesAfterCopy' => [
                'code' => '<?php
                    $b = ["hello", 5];
                    $c = $b;
                    $c[0] = 3;',
                'assertions' => [
                    '$b' => 'list{string, int}',
                    '$c' => 'list{int, int}',
                ],
            ],
            'mergeIntOffsetValues' => [
                'code' => '<?php
                    $d = array_merge(["hello", 5], []);
                    $e = array_merge(["hello", 5], ["hello again"]);',
                'assertions' => [
                    '$d' => 'list{string, int}',
                    '$e' => 'list{string, int, string}',
                ],
            ],
            'addIntOffsetToEmptyArray' => [
                'code' => '<?php
                    $f = [];
                    $f[0] = "hello";',
                'assertions' => [
                    '$f' => 'array{0: string}',
                ],
            ],
            'dontIncrementIntOffsetForKeyedItems' => [
                'code' => '<?php
                    $a = [1, "a" => 2, 3];',
                'assertions' => [
                    '$a' => 'array{0: int, 1: int, a: int}',
                ],
            ],
            'assignArrayOrSetNull' => [
                'code' => '<?php
                    $a = [];

                    if (rand(0, 1)) {
                        $a[] = 4;
                    }

                    if (!$a) {
                        $a = null;
                    }',
                'assertions' => [
                    '$a===' => 'list{4}|null',
                ],
            ],
            'assignArrayOrSetNullInElseIf' => [
                'code' => '<?php
                    $a = [];

                    if (rand(0, 1)) {
                        $a[] = 4;
                    }

                    if ($a) {
                    } elseif (rand(0, 1)) {
                        $a = null;
                    }',
                'assertions' => [
                    '$a' => 'list{0?: int}|null',
                ],
            ],
            'assignArrayOrSetNullInElse' => [
                'code' => '<?php
                    $a = [];

                    if (rand(0, 1)) {
                        $a[] = 4;
                    }

                    if ($a) {
                    } else {
                        $a = null;
                    }',
                'assertions' => [
                    '$a' => 'list{int}|null',
                ],
            ],
            'mixedMethodCallArrayAccess' => [
                'code' => '<?php
                    function foo(object $obj) : array {
                        $ret = [];
                        $ret["a"][$obj->foo()] = 1;
                        return $ret["a"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedArrayOffset'],
            ],
            'mixedAccessNestedKeys' => [
                'code' => '<?php
                    function takesString(string $s) : string { return "hello"; }
                    function updateArray(array $arr) : array {
                        foreach ($arr as $i => $item) {
                            $arr[$i]["a"]["b"] = 5;
                            $arr[$i]["a"]["c"] = takesString($arr[$i]["a"]["c"]);
                        }

                        return $arr;
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedArrayAccess', 'MixedAssignment', 'MixedArrayOffset', 'MixedArrayAssignment', 'MixedArgument',
                ],
            ],
            'possiblyUndefinedArrayAccessWithIsset' => [
                'code' => '<?php
                    if (rand(0,1)) {
                      $a = ["a" => 1];
                    } else {
                      $a = [2, 3];
                    }

                    if (isset($a[0])) {
                        echo $a[0];
                    }',
            ],
            'accessArrayAfterSuppressingBugs' => [
                'code' => '<?php
                    $a = [];

                    foreach (["one", "two", "three"] as $key) {
                        $a[$key] ??= 0;
                        $a[$key] += rand(0, 10);
                    }

                    $a["four"] = true;

                    if ($a["one"]) {}',
            ],
            'noDuplicateImplicitIntArrayKey' => [
                'code' => '<?php
                    $arr = [1 => 0, 1, 2, 3];
                    $arr = [1 => "one", 2 => "two", "three"];',
            ],
            'noDuplicateImplicitIntArrayKeyLargeOffset' => [
                'code' => '<?php
                    $arr = [
                        48 => "A",
                        95 => "a", "b",
                    ];',
            ],
            'constArrayAssignment' => [
                'code' => '<?php
                    const BAR = 2;
                    $arr = [1 => 2];
                    $arr[BAR] = [6];
                    $bar = $arr[BAR][0];',
            ],
            'castToArray' => [
                'code' => '<?php
                    $a = (array) (rand(0, 1) ? [1 => "one"] : 0);
                    $b = (array) null;',
                'assertions' => [
                    '$a' => 'array{1: string}|list{int}',
                    '$b' => 'array<never, never>',
                ],
            ],
            'getOnCoercedArray' => [
                'code' => '<?php
                    function getArray() : array {
                        return rand(0, 1) ? ["attr" => []] : [];
                    }

                    $out = getArray();
                    $out["attr"] = (array) ($out["attr"] ?? []);
                    $out["attr"]["bar"] = 1;',
                'assertions' => [
                    '$out[\'attr\'][\'bar\']' => 'int',
                ],
            ],
            'arrayAssignmentOnMixedArray' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        $arr["a"] = 1;

                        foreach ($arr["b"] as $b) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'implementsArrayAccessAllowNullOffset' => [
                'code' => '<?php
                    /**
                     * @template-implements ArrayAccess<?int, string>
                     */
                    class C implements ArrayAccess {
                        public function offsetExists(mixed $offset) : bool { return true; }

                        public function offsetGet($offset) : string { return "";}

                        public function offsetSet(mixed $offset, mixed $value) : void {}

                        public function offsetUnset(mixed $offset) : void { }
                    }

                    $c = new C();
                    $c[] = "hello";',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'checkEmptinessAfterConditionalArrayAdjustment' => [
                'code' => '<?php
                    class A {
                        public array $arr = [];

                        public function foo() : void {
                            if (rand(0, 1)) {
                                $this->arr["a"] = "hello";
                            }

                            if (!$this->arr) {}
                        }
                    }',
            ],
            'arrayAssignmentAddsTypePossibilities' => [
                'code' => '<?php
                    function bar(array $value): void {
                        $value["b"] = "hello";
                        $value = $value + ["a" => 0];
                        if (is_int($value["a"])) {}
                    }',
            ],
            'coercePossiblyNullKeyToEmptyString' => [
                'code' => '<?php
                    function string_or_null(): ?string {
                      return rand(0, 1) !== 0 ? "aaa" : null;
                    }

                    /**
                     * @return array<string, null>
                     */
                    function foo(): array {
                        $array = [];
                        /** @psalm-suppress PossiblyNullArrayOffset */
                        $array[string_or_null()] = null;
                        return $array;
                    }',
            ],
            'coerceNullKeyToEmptyString' => [
                'code' => '<?php
                    /**
                     * @return array<string, null>
                     */
                    function foo(): array {
                        $array = [];
                        /** @psalm-suppress NullArrayOffset */
                        $array[null] = null;
                        return $array;
                    }',
            ],
            'listUsedAsArray' => [
                'code' => '<?php
                    function takesArray(array $arr) : void {}

                    $a = [];
                    $a[] = 1;
                    $a[] = 2;

                    takesArray($a);',
                'assertions' => [
                    '$a' => 'list{int, int}',
                ],
            ],
            'listTakesEmptyArray' => [
                'code' => '<?php
                    /** @param list<int> $arr */
                    function takesList(array $arr) : void {}

                    $a = [];

                    takesList($a);',
                'assertions' => [
                    '$a' => 'array<never, never>',
                ],
            ],
            'listCreatedInSingleStatementUsedAsArray' => [
                'code' => '<?php
                    function takesArray(array $arr) : void {}

                    /** @param list<int> $arr */
                    function takesList(array $arr) : void {}

                    $a = [1, 2];

                    takesArray($a);
                    takesList($a);

                    $a[] = 3;

                    takesArray($a);
                    takesList($a);

                    $b = $a;

                    $b[] = rand(0, 10);',
                'assertions' => [
                    '$a' => 'list{int, int, int}',
                    '$b' => 'list{int, int, int, int<0, 10>}',
                ],
            ],
            'listMergedWithTKeyedArrayList' => [
                'code' => '<?php
                    /** @param list<int> $arr */
                    function takesAnotherList(array $arr) : void {}

                    /** @param list<int> $arr */
                    function takesList(array $arr) : void {
                        if (rand(0, 1)) {
                            $arr = [1, 2, 3];
                        }

                        takesAnotherList($arr);
                    }',
            ],
            'listMergedWithTKeyedArrayListAfterAssertion' => [
                'code' => '<?php
                    /** @param list<int> $arr */
                    function takesAnotherList(array $arr) : void {}

                    /** @param list<int> $arr */
                    function takesList(array $arr) : void {
                        if ($arr) {
                            $arr = [4, 5, 6];
                        }

                        takesAnotherList($arr);
                    }',
            ],
            'nonEmptyAssertionOnListElement' => [
                'code' => '<?php
                    /** @param list<array<string, string>> $arr */
                    function takesList(array $arr) : void {
                        if (!empty($arr[0])) {
                            foreach ($arr[0] as $k => $v) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'nonEmptyAssignmentToListElement' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<string> $arr
                     * @return non-empty-list<string>
                     */
                    function takesList(array $arr) : array {
                        $arr[0] = "food";

                        return $arr;
                    }',
            ],
            'unpackedArgIsList' => [
                'code' => '<?php
                    final class Values
                    {
                        /**
                         * @psalm-var list<int>
                         */
                        private $ints = [];

                        /** @no-named-arguments */
                        public function set(int ...$ints): void {
                            $this->ints = $ints;
                        }
                    }',
            ],
            'assignStringFirstChar' => [
                'code' => '<?php
                    /** @param non-empty-list<string> $arr */
                    function foo(array $arr) : string {
                        $arr[0][0] = "a";
                        return $arr[0];
                    }',
            ],
            'characterWrittenIntoALiteralStringIsWrittenAtItsOffset' => [
                'code' => '<?php
                    /** @return 0|1 */
                    function offset(): int {
                        return rand(0, 1);
                    }

                    $s = "abcd";
                    $s[2] = "X";

                    $a = ["k" => "abcd"];
                    $a["k"][2] = "X";

                    $from_the_end = "abcd";
                    $from_the_end[-1] = "X";

                    $first_character = "abcd";
                    $first_character[0] = "XYZ";

                    $either = rand(0, 1) ? "ab" : "cd";
                    $either[1] = "X";

                    $at_an_unknown_offset = "abcd";
                    $at_an_unknown_offset[offset()] = "X";

                    $of_an_unknown_character = "abcd";
                    $of_an_unknown_character[1] = (string) rand(0, 9);',
                'assertions' => [
                    '$s===' => '\'abXd\'',
                    '$a===' => 'array{k: \'abXd\'}',
                    '$from_the_end===' => '\'abcX\'',
                    '$first_character===' => '\'Xbcd\'',
                    '$either===' => '\'aX\'|\'cX\'',
                    '$at_an_unknown_offset===' => 'non-empty-literal-string',
                    '$of_an_unknown_character===' => 'non-empty-literal-string',
                ],
            ],
            'characterWrittenPastTheEndOfALiteralStringPadsItWithSpaces' => [
                'code' => '<?php
                    $s = "ab";
                    $s[4] = "X";',
                'assertions' => [
                    '$s===' => '\'ab  X\'',
                ],
                // #15889
                'ignored_issues' => ['InvalidArrayOffset'],
            ],
            'characterWrittenIntoAStringPropertyOrAsAnIntMakesItNonEmpty' => [
                'code' => '<?php
                    final class C {
                        public string $s = "";
                        public static string $t = "";
                    }

                    $c = new C();
                    $c->s[1] = "X";
                    $property = $c->s;
                    C::$t[0] = "Z";
                    $static_property = C::$t;

                    /** @var string $i */
                    $i = "";
                    $i[0] = 5;',
                'assertions' => [
                    '$property===' => 'non-empty-string',
                    '$static_property===' => 'non-empty-string',
                    '$i===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'characterWrittenIntoAStringItemAtAnUnknownOffset' => [
                'code' => '<?php
                    /** @var int $i */
                    $i = 0;
                    /** @var array{x: string} $row */
                    $row = ["x" => ""];
                    $row["x"][$i] = "z";

                    /** @var array{row: array{x: lowercase-string}} $nested */
                    $nested = ["row" => ["x" => ""]];
                    $nested["row"]["x"][$i] = "z";

                    /** @var array{t: 1, x: string}|array{t: 2} $shapes */
                    $shapes = ["t" => 2];
                    $shapes["x"][$i] = "z";

                    /** @var array{x: string} $known */
                    $known = ["x" => ""];
                    $k = "x";
                    $known[$k][$i] = "z";

                    /** @var array{x: string, y: string} $pair */
                    $pair = ["x" => "", "y" => ""];
                    /** @var "x"|"y" $either */
                    $either = "x";
                    $pair[$either][$i] = "z";

                    /** @var array{x?: string} $optional */
                    $optional = [];
                    $optional["x"][$i] = "z";

                    /** @var list<string> $list */
                    $list = [];
                    $list[0][$i] = "z";

                    /** @var non-empty-list<string> $first */
                    $first = [""];
                    $first[0][$i] = "z";

                    /** @var list<array{x: string}> $rows */
                    $rows = [];
                    $rows[0]["x"][$i] = "z";

                    /** @var array{x: int|string} $union */
                    $union = ["x" => ""];
                    /** @psalm-suppress PossiblyInvalidArrayAssignment */
                    $union["x"][$i] = "z";

                    /** @var array{x: string|null} $nullable */
                    $nullable = ["x" => null];
                    $nullable["x"][$i] = "z";

                    /** @var array<string, string> $map */
                    $map = [];
                    /** @var string $key */
                    $key = "x";
                    $map[$key][$i] = "z";',
                'assertions' => [
                    '$row===' => 'array{x: non-empty-string}',
                    '$nested===' => 'array{row: array{x: non-empty-lowercase-string}}',
                    '$shapes===' => 'array{t: 1|2, x: non-empty-array<int, \'z\'>|string}',
                    '$known===' => 'array{x: non-empty-string}',
                    '$pair===' => 'array{x: string, y: string}',
                    '$optional===' => 'array{x: non-empty-array<int, \'z\'>|string}',
                    '$list===' => 'list{non-empty-array<int, \'z\'>|string, ...<string>}',
                    '$first===' => 'list{non-empty-string, ...<string>}',
                    '$rows===' => 'list{array{x: non-empty-array<int, \'z\'>|string}, ...<array{x: string}>}',
                    '$union===' => 'array{x: int|string}',
                    '$nullable===' => 'array{x: non-empty-array<int, \'z\'>|string}',
                    '$map===' => 'non-empty-array<string, non-empty-array<int, \'z\'>|string>',
                ],
            ],
            'characterWrittenIntoAStringKeepsTheLiteralAndLowercaseFlavoursItKeeps' => [
                'code' => '<?php
                    /** @var int $i */
                    $i = 0;
                    /** @var string $any */
                    $any = "";

                    /** @var lowercase-string $lower */
                    $lower = "abc";
                    $lower[0] = "q";
                    $lower_at_an_offset = $lower;

                    /** @var lowercase-string $lower_unknown */
                    $lower_unknown = "abc";
                    $lower_unknown[$i] = "q";

                    /** @var lowercase-string $upper */
                    $upper = "abc";
                    $upper[0] = "Q";

                    /** @var lowercase-string $upper_unknown */
                    $upper_unknown = "abc";
                    $upper_unknown[$i] = "Q";

                    /** @var lowercase-string $non_ascii */
                    $non_ascii = "abc";
                    $non_ascii[0] = "é";

                    /** @var literal-string $literal */
                    $literal = "abc";
                    $literal[0] = "Z";

                    /** @var literal-string $literal_unknown */
                    $literal_unknown = "abc";
                    $literal_unknown[$i] = "Z";

                    /** @var literal-string $literal_of_any */
                    $literal_of_any = "abc";
                    $literal_of_any[0] = $any;

                    /** @var numeric-string $numeric */
                    $numeric = "12";
                    $numeric[0] = "a";',
                'assertions' => [
                    '$lower_at_an_offset===' => 'non-empty-lowercase-string',
                    '$lower_unknown===' => 'non-empty-lowercase-string',
                    '$upper===' => 'non-empty-string',
                    '$upper_unknown===' => 'non-empty-string',
                    '$non_ascii===' => 'non-empty-string',
                    '$literal===' => 'non-empty-literal-string',
                    '$literal_unknown===' => 'non-empty-literal-string',
                    '$literal_of_any===' => 'non-empty-string',
                    '$numeric===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'lowercaseCharacterWrittenIntoANonFalsyLowercaseStringKeepsItLowercase' => [
                'code' => '<?php
                    /**
                     * @param lowercase-string&non-falsy-string $string
                     * @param lowercase-string&non-falsy-string $character
                     */
                    function f(string $string, string $character): void {
                        $literal_written = $string;
                        $literal_written[0] = "0";
                        /** @psalm-check-type-exact $literal_written = non-empty-lowercase-string */
                        $string[0] = $character;
                        /** @psalm-check-type-exact $string = non-empty-lowercase-string */
                    }',
            ],
            'characterWrittenIntoAPropertyOfAFlavourKeepsItsType' => [
                'code' => '<?php
                    final class P {
                        /** @var non-empty-lowercase-string */
                        public string $l = "abc";
                        /** @var literal-string */
                        public string $ls = "abc";
                    }

                    function f(P $p): void {
                        $p->l[0] = "a";
                        $p->ls[0] = "z";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'characterIsWrittenIntoAStringOnlyAtAnIntegerKey' => [
                'code' => '<?php
                    /** @return array<string, string>|string */
                    function stringOrArray() {
                        return "";
                    }

                    $at_a_name = stringOrArray();
                    $at_a_name["name"] = "X";
                    $at_an_integer_string = stringOrArray();
                    $at_an_integer_string["1"] = "X";',
                'assertions' => [
                    '$at_a_name===' => 'array{name: \'X\', ...<string, string>}|string',
                    '$at_an_integer_string===' => 'array{1: \'X\', ...<string, string>}|non-empty-string',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'arraySpread' => [
                'code' => '<?php
                    $arrayA = [1, 2, 3];
                    $arrayB = [4, 5];
                    $result = [0, ...$arrayA, ...$arrayB, 6 ,7];

                    $arr1 = [3 => 1, 1 => 2, 3];
                    $arr2 = [...$arr1];
                    $arr3 = [1 => 0, ...$arr1];',
                'assertions' => [
                    '$result' => 'list{int, int, int, int, int, int, int, int}',
                    '$arr2' => 'list{int, int, int}',
                    '$arr3' => 'array{1: int, 2: int, 3: int, 4: int}',
                ],
            ],
            'arraySpreadWithString' => [
                'code' => '<?php
                    $x = [
                        "a" => 0,
                        ...["a" => 1],
                        ...["b" => 2]
                    ];',
                'assertions' => [
                    '$x===' => 'array{a: 1, b: 2}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constantArraySpreadWithString' => [
                'code' => '<?php
                    class BaseClass {
                        public const KEYS = [
                            "a" => "a",
                            "b" => "b",
                        ];
                    }

                    class ChildClass extends BaseClass {
                        public const A = [
                            ...parent::KEYS,
                            "c" => "c",
                        ];
                    }

                    $a = ChildClass::A;',
                'assertions' => [
                    '$a===' => "array{a: 'a', b: 'b', c: 'c'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'listPropertyAssignmentAfterIsset' => [
                'code' => '<?php
                    class Collection {
                        /** @var list<string> */
                        private $list = [];

                        public function override(int $offset): void {
                            if (isset($this->list[$offset])) {
                                $this->list[$offset] = "a";
                            }
                        }
                    }',
            ],
            'propertyAssignmentToTKeyedArrayIntKeys' => [
                'code' => '<?php
                    class Bar {
                        /** @var array{0: string, 1:string} */
                        private array $baz = ["a", "b"];

                        public function append(string $str) : void {
                            $this->baz[rand(0, 1) ? 0 : 1] = $str;
                        }
                    }',
            ],
            'propertyAssignmentToTKeyedArrayStringKeys' => [
                'code' => '<?php
                    class Bar {
                        /** @var array{a: string, b:string} */
                        private array $baz = ["a" => "c", "b" => "d"];

                        public function append(string $str) : void {
                            $this->baz[rand(0, 1) ? "a" : "b"] = $str;
                        }
                    }',
            ],
            'arrayMixedMixedNotAllowedFromObject' => [
                'code' => '<?php
                    function foo(ArrayObject $a) : array {
                        $arr = [];

                        /**
                         * @psalm-suppress MixedAssignment
                         */
                        foreach ($a as $k => $v) {
                            $arr[$k] = $v;
                        }

                        return $arr;
                    }',
            ],
            'arrayMixedMixedNotAllowedFromMixed' => [
                'code' => '<?php
                    /** @psalm-suppress MissingParamType */
                    function foo($a) : array {
                        $arr = ["a" => "foo"];

                        /**
                         * @psalm-suppress MixedAssignment
                         * @psalm-suppress MixedArrayOffset
                         */
                        foreach ($a as $k => $v) {
                            $arr[$k] = $v;
                        }

                        return $arr;
                    }',
            ],
            'assignNestedKey' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedAssignment
                     * @psalm-suppress MixedArrayOffset
                     *
                     * @psalm-return array<true>
                     */
                    function getAutoComplete(array $data): array {
                        $response = ["s" => []];

                        foreach ($data as $suggestion) {
                            $response["s"][$suggestion] = true;
                        }

                        return $response["s"];
                    }',
            ],
            'assignArrayUnion' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedArrayOffset
                     */
                    function foo(array $out) : array {
                        $key = 1;

                        if (rand(0, 1)) {
                            /** @var mixed */
                            $key = null;
                        }

                        $out[$key] = 5;
                        return $out;
                    }',
            ],
            'mergeWithNestedMixed' => [
                'code' => '<?php
                    function getArray() : array {
                        return [];
                    }

                    $arr = getArray();

                    if (rand(0, 1)) {
                        /** @psalm-suppress MixedArrayAssignment */
                        $arr["hello"]["goodbye"] = 5;
                    }',
                'assertions' => [
                    '$arr' => 'array<array-key, mixed>',
                ],
            ],
            'dontUpdateMixedArrayWithStringKey' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @psalm-suppress MixedArgument
                     */
                    function run1(array $arguments): void {
                        if (rand(0, 1)) {
                            $arguments["c"] = new A();
                        }

                        if ($arguments["b"]) {
                            echo $arguments["b"];
                        }
                    }',
            ],
            'manipulateArrayTwice' => [
                'code' => '<?php
                    /** @var array */
                    $options = [];
                    $options[\'a\'] = 1;
                    /** @psalm-suppress MixedArrayAssignment */
                    $options[\'b\'][\'c\'] = 2;',
                'assertions' => [
                    '$options[\'b\']' => 'mixed',
                ],
            ],
            'assignWithLiteralStringKey' => [
                'code' => '<?php
                    /**
                     * @param array<int, array{internal: bool, ported: bool}> $i
                     * @return array<int, array{internal: bool, ported: bool}>
                     */
                    function addOneEntry(array $i, int $id): array {
                        $i[$id][rand(0, 1) ? "internal" : "ported"] = true;
                        return $i;
                    }',
            ],
            'binaryOperation' => [
                'code' => '<?php
                    $a = array_map(
                        function (string $x) {
                            return new RuntimeException($x);
                        },
                        ["c" => ""]
                    );

                    $a += ["e" => new RuntimeException()];',
                'assertions' => [
                    '$a' => 'array{c: RuntimeException, e: RuntimeException}',
                ],
            ],
            'mergeArrayKeysProperly' => [
                'code' => '<?php
                    interface EntityInterface {}

                    class SomeEntity implements EntityInterface {}

                    /**
                     * @param array<class-string<EntityInterface>, bool> $arr
                     * @return array<class-string<EntityInterface>, bool>
                     */
                    function createForEntity(array $arr)
                    {
                        $arr[SomeEntity::class] = true;

                        return $arr;
                    }',
            ],
            'lowercaseStringMergeWithLiteral' => [
                'code' => '<?php
                    /**
                     * @param array<lowercase-string, bool> $foo
                     * @return array<lowercase-string, bool>
                     */
                    function foo(array $foo) : array {
                        $foo["hello"] = true;
                        return $foo;
                    }',
            ],
            'updateListValueAndMaintainListnessAfterGreaterThanOrEqual' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @return list<int>
                     */
                    function takesList(array $l) {
                        if (count($l) < 2) {
                            throw new \Exception("bad");
                        }

                        $l[1] = $l[1] + 1;

                        return $l;
                    }',
            ],
            'updateListValueAndMaintainListnessAfterNotIdentical' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @return list<int>
                     */
                    function takesList(array $l) {
                        if (count($l) !== 2) {
                            throw new \Exception("bad");
                        }

                        $l[1] = $l[1] + 1;

                        return $l;
                    }',
            ],
            'unpackTypedIterableIntoArray' => [
                'code' => '<?php

                /**
                 * @param iterable<int, string> $data
                 * @return list<string>
                 */
                function unpackIterable(iterable $data): array
                {
                    return [...$data];
                }',
            ],
            'unpackTypedTraversableIntoArray' => [
                'code' => '<?php

                /**
                 * @param Traversable<int, string> $data
                 * @return list<string>
                 */
                function unpackIterable(Traversable $data): array
                {
                    return [...$data];
                }',
            ],
            'unpackEmptyArrayIsEmpty' => [
                'code' => '<?php
                    $x = [];
                    $y = [];

                    $x = [...$x, ...$y];
                ',
                'assertions' => ['$x===' => 'array<never, never>'],
            ],
            'unpackListCanBeEmpty' => [
                'code' => '<?php
                    /** @var list<int> */
                    $x = [];
                    /** @var list<int> */
                    $y = [];

                    $x = [...$x, ...$y];
                ',
                'assertions' => ['$x===' => 'list<int>'],
            ],
            'unpackNonEmptyListIsNotEmpty' => [
                'code' => '<?php
                    /** @var non-empty-list<int> */
                    $x = [];
                    /** @var non-empty-list<int> */
                    $y = [];

                    $x = [...$x, ...$y];
                ',
                'assertions' => ['$x===' => 'non-empty-list<int>'],
            ],
            'unpackEmptyKeepsCorrectKeys' => [
                'code' => '<?php
                    $a = [];
                    $b = [1];
                    $c = [];
                    $d = [2];

                    $e = [...$a, ...$b, ...$c, ...$d, 3];
                ',
                'assertions' => ['$e===' => 'list{1, 2, 3}'],
            ],
            'unpackArrayCanBeEmpty' => [
                'code' => '<?php
                    /** @var array<array-key, int> */
                    $x = [];
                    /** @var array<array-key, int> */
                    $y = [];

                    $x = [...$x, ...$y];
                ',
                'assertions' => ['$x===' => 'array<array-key, int>'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackNonEmptyArrayIsNotEmpty' => [
                'code' => '<?php
                    /** @var non-empty-array<array-key, int> */
                    $x = [];
                    /** @var non-empty-array<array-key, int> */
                    $y = [];

                    $x = [...$x, ...$y];
                ',
                'assertions' => ['$x===' => 'non-empty-array<array-key, int>'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackIntKeyedArrayResultsInList' => [
                'code' => '<?php
                    /** @var array<int, int> */
                    $x = [];
                    /** @var array<int, int> */
                    $y = [];

                    $x = [...$x, ...$y];
                ',
                'assertions' => ['$x===' => 'list<int>'],
            ],
            'unpackStringKeyedArrayPhp8.1' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $x = [];
                    /** @var array<array-key, int> */
                    $y = [];

                    $x = [...$x, ...$y];
                ',
                'assertions' => ['$x===' => 'array<array-key, int>'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackLiteralStringKeyedArrayPhp8.1' => [
                'code' => '<?php
                    /** @var array<"foo"|"bar", int> */
                    $x = [];
                    /** @var array<"baz", int> */
                    $y = [];

                    $x = [...$x, ...$y];
                ',
                'assertions' => ['$x===' => "array<'bar'|'baz'|'foo', int>"],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackArrayShapesUnionsLaterUnpacks' => [
                'code' => '<?php
                    $shape = ["foo" => 1, "bar" => 2, 10 => 3];
                    /** @var array<int, 4> */
                    $a = [];
                    /** @var list<5> */
                    $b = [];
                    /** @var array<array-key, 6> */
                    $c = [];

                    $x = [...$a, ...$b, ...$c, ...$shape]; // Shape is last so it overrides previous
                    $y = [...$shape, ...$a, ...$b, ...$c]; // Shape is first, but only possibly matching keys union their values
                ',
                'assertions' => [
                    '$x===' => 'array{bar: 2, foo: 1, ...<array-key, 3|4|5|6>}',
                    '$y===' => 'array{0: 3, bar: 2|6, foo: 1|6, ...<array-key, 4|5|6>}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackListAfterLiteralItemsKeepsThem' => [
                'code' => '<?php
                    final class X {}

                    /** @var list<X> */
                    $objects = [];
                    /** @var list<string> */
                    $strings = [];

                    $a = ["OR", ...$objects];
                    $b = ["OR", ...$strings];
                    $c = ["OR", "AND", ...$strings];
                ',
                'assertions' => [
                    '$a===' => "list{'OR', ...<X>}",
                    '$b===' => "list{'OR', ...<string>}",
                    '$c===' => "list{'OR', 'AND', ...<string>}",
                ],
            ],
            'unpackListAfterLiteralItemKeepsShapeAccepted' => [
                'code' => '<?php
                    /** @param array{0: "OR"|"AND"|"NOT", ...<int, string|array>} $where */
                    function takesWhere(array $where): void {}

                    /** @param list<list{string, string}> $conditions */
                    function orWhere(array $conditions): void {
                        takesWhere(["OR", ...$conditions]);
                    }
                ',
            ],
            'itemsAfterUnpackedListOfUnknownLengthGoToTheRest' => [
                'code' => '<?php
                    /** @var list<string> */
                    $strings = [];
                    /** @var non-empty-list<int> */
                    $ints = [];

                    $a = ["OR", "AND", ...$strings, "x"];
                    $b = ["OR", ...$ints, "x"];
                    $c = ["OR", ...$ints, ...["a", "b"]];
                    $d = [...$strings, "x"];
                ',
                'assertions' => [
                    '$a===' => "list{'OR', 'AND', ...<string>}",
                    '$b===' => "list{'OR', int, ...<'x'|int>}",
                    '$c===' => "list{'OR', int, ...<'a'|'b'|int>}",
                    '$d===' => 'non-empty-list<string>',
                ],
            ],
            'itemsAfterUnpackedListOfKnownLengthKeepTheirSlots' => [
                'code' => '<?php
                    $a = ["OR", ...["a", "b"], "x"];
                ',
                'assertions' => [
                    '$a===' => "list{'OR', 'a', 'b', 'x'}",
                ],
            ],
            'unpackedArrayWithTheKeysOfAClassTemplateAtItsConstruction' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items) {}

                        /** @return array<TKey, TValue> */
                        public function all(): array {
                            return $this->items;
                        }
                    }

                    /** @param list<int> $a */
                    function listUnpack(array $a): array {
                        return [...(new Coll($a))->all()];
                    }

                    /** @param array<string, int> $a */
                    function keyedUnpack(array $a): array {
                        return ["first" => 0, ...(new Coll($a))->all()];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invalidKeysNextToKnownKeysAreTheKeysPhpMakesOfThem' => [
                'code' => '<?php
                    final class UserId {}
                    /** @return mixed */
                    function anything() { return 1; }
                    function ratio(): float { return 1.5; }
                    function name(): ?string { return null; }
                    function flag(): bool { return true; }

                    $scores = ["total" => 0, new UserId() => 1];
                    $flags = ["enabled" => true, anything() => false];
                    $ratios = ["unit" => "%", ratio() => "ratio"];
                    $names = ["id" => 1, name() => "x"];
                    $flagged = ["id" => 1, flag() => "x"];
                    $onlyName = [name() => "x"];
                ',
                'assertions' => [
                    '$scores===' => 'array{total: 0, ...<array-key, 1>}',
                    '$flags===' => 'array{enabled: bool, ...<array-key, false>}',
                    '$ratios===' => "array{unit: '%', ...<int, 'ratio'>}",
                    '$names===' => "array{id: 'x'|1, ...<string, 'x'>}",
                    '$flagged===' => "array{id: 1, ...<0|1, 'x'>}",
                    '$onlyName===' => "non-empty-array<string, 'x'>",
                ],
                'ignored_issues' => ['InvalidArrayOffset', 'MixedArrayOffset'],
            ],
            'itemWithAKeyOfUnknownValueMayOverwriteTheKnownKeysAndMovesTheNextKey' => [
                'code' => '<?php
                    function name(): string { return "class"; }
                    function start(): int { return 5; }
                    /** @return int<10, 20> */
                    function tens(): int { return 10; }
                    /** @return \'min\'|\'max\' */
                    function bound(): string { return "min"; }
                    /** @return array<class-string, string> */
                    function labels(): array { return []; }
                    /** @return \'05\'|\'x\' */
                    function stringKey(): string { return "x"; }

                    $attrs = ["class" => "btn", name() => "x"];
                    $range = ["min" => 0, "max" => 10, bound() => "n/a"];
                    $numbered = [5 => "a", name() => "b"];
                    $rows = [start() => "first", "second"];
                    $tenRows = [tens() => "first", "second"];
                    $afterAString = [name() => "first", "second"];
                    $labelled = [stdClass::class => 1, ...labels()];
                    $afterStringsOnly = [stringKey() => "first", "second"];
                ',
                'assertions' => [
                    '$attrs===' => "array{class: 'btn'|'x', ...<string, 'x'>}",
                    '$range===' => "array{max: 'n/a'|10, min: 'n/a'|0, ...<'max'|'min', 'n/a'>}",
                    '$numbered===' => "array{5: 'a'|'b', ...<string, 'b'>}",
                    '$rows===' => "non-empty-array<int, 'first'|'second'>",
                    '$tenRows===' => "non-empty-array<int<10, max>, 'first'|'second'>",
                    '$afterAString===' => "non-empty-array<int|string, 'first'|'second'>",
                    '$labelled===' => 'array{stdClass::class: 1|string, ...<class-string, string>}',
                    '$afterStringsOnly===' => "array{0: 'second', ...<'05'|'x', 'first'>}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'knownKeyMayBeOverwrittenByAnUnpackedArrayWithTemplateKeys' => [
                'code' => '<?php
                    /**
                     * @template K of string
                     * @param array<K, string> $overrides
                     */
                    function mode(array $overrides): string {
                        $options = ["mode" => "default", ...$overrides];
                        return $options["mode"] === "default" ? "default" : "custom";
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackNonObjectlike' => [
                'code' => '<?php
                    /** @return list<mixed> */
                    function test(): array {
                        return [];
                    }

                    $x = [...test(), "a" => "b"];
                ',
                'assertions' => ['$x===' => "array{a: 'b', ...<int<0, max>, mixed>}"],
            ],
            'unpackOfAnInvalidOperandKeepsItsItems' => [
                'code' => '<?php
                    function rows(): iterable { return []; }
                    function traversable(): Traversable { return new ArrayIterator([]); }
                    function gen(): Generator { yield 1; }
                    /** @return mixed */
                    function anything() { return 1; }

                    $all = [...rows()];
                    $withSentinel = [...traversable(), "END"];
                    $fromGenerator = [...gen()];
                    $fromMixed = [...anything(), "END"];
                    $overwritten = ["a" => 1, ...anything()];
                    /** @return list<int>|null */
                    function maybeRows(): ?array { return null; }
                    $afterNullable = ["a" => 1, ...maybeRows()];
                ',
                'assertions' => [
                    '$all===' => 'array<array-key, mixed>',
                    '$withSentinel===' => "non-empty-array<array-key, 'END'|mixed>",
                    '$fromGenerator===' => 'array<array-key, mixed>',
                    '$fromMixed===' => "non-empty-array<array-key, 'END'|mixed>",
                    '$overwritten===' => 'array{a: 1|mixed, ...<array-key, mixed>}',
                    '$afterNullable===' => 'array{a: 1, ...<array-key, int|mixed>}',
                ],
                'ignored_issues' => ['InvalidOperand'],
                'php_version' => '8.1',
            ],
            'unpackOfKeysPhpDoesNotAcceptKeepsTheOthers' => [
                'code' => '<?php
                    /** @return iterable<int|false, string> */
                    function intOrFalseKeys(): iterable { return []; }
                    /** @return iterable<string|false, string> */
                    function stringOrFalseKeys(): iterable { return []; }
                    /** @return iterable<float|null, string> */
                    function floatOrNullKeys(): iterable { return []; }

                    $intKeys = [...intOrFalseKeys()];
                    $stringKeys = [...stringOrFalseKeys()];
                    $noKeys = [1, ...floatOrNullKeys()];
                ',
                'assertions' => [
                    '$intKeys===' => 'list<string>',
                    '$stringKeys===' => 'array<string, string>',
                    '$noKeys===' => 'list{1}',
                ],
                'ignored_issues' => ['InvalidOperand'],
                'php_version' => '8.1',
            ],
            'unpackOfOnlyStringKeysBeforePhp81IsEmpty' => [
                'code' => '<?php
                    $shape = [...["a" => 1]];
                    /** @var non-empty-array<string, int> $array */
                    $array = ["a" => 1];
                    $generic = [...$array];
                ',
                'assertions' => [
                    '$shape===' => 'array<never, never>',
                    '$generic===' => 'array<never, never>',
                ],
                'ignored_issues' => ['DuplicateArrayKey'],
                'php_version' => '8.0',
            ],
            'unpackOfStringKeysBeforePhp81KeepsOnlyItsIntegerKeys' => [
                'code' => '<?php
                    /** @return iterable<array-key, int> */
                    function ints(): iterable { return []; }
                    /** @return iterable<string, string> */
                    function strings(): iterable { return []; }
                    /** @return iterable<string|false, string> */
                    function stringOrFalseKeys(): iterable { return []; }
                    function rows(): iterable { return []; }

                    $keyed = [...["a" => 1, 5 => 2], "c"];
                    $iterable = ["x" => "ok", ...ints()];
                    $onlyStrings = ["x" => "ok", ...strings()];
                    $invalidKeys = ["x" => "ok", ...stringOrFalseKeys()];
                    $anyKeys = [...rows()];
                ',
                'assertions' => [
                    '$keyed===' => "list{2, 'c'}",
                    '$iterable===' => "array{x: 'ok', ...<int, int>}",
                    '$onlyStrings===' => "array{x: 'ok'}",
                    '$invalidKeys===' => "array{x: 'ok'}",
                    '$anyKeys===' => 'list<mixed>',
                ],
                'ignored_issues' => ['DuplicateArrayKey', 'InvalidOperand'],
                'php_version' => '8.0',
            ],
            'checkTraversableUnpackTemplatesCorrectly' => [
                'code' => '<?php
                    /**
                     * @template T1
                     * @template T2
                     * @template TKey
                     * @template TValue
                     * @extends Traversable<TKey, TValue>
                     */
                    interface Foo extends Traversable {}

                    /**
                     * @param Foo<"a"|"b", "c"|"d", "e"|"f", "g"|"h"> $foo
                     * @return array<"e"|"f", "g"|"h">
                     */
                    function foobar(Foo $foo): array
                    {
                        return [...$foo];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackIncorrectlyExtendedInterface' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue of scalar
                     * @extends Traversable<TKey, TValue>
                     */
                    interface Foo extends Traversable {}

                    /**
                     * @psalm-suppress MissingTemplateParam
                     * @template TKey
                     * @extends Foo<TKey>
                     */
                    interface Bar extends Foo {}

                    /**
                     * @param Bar<int> $bar
                     * @return list<scalar>
                     */
                    function foobar(Bar $bar): array
                    {
                        $unpacked = [...$bar];
                        return $unpacked;
                    }
                ',
            ],
            'unpackGrandchildOfTraversable' => [
                'code' => '<?php
                    /**
                     * @template T1
                     * @template T2
                     * @template TKey
                     * @template TValue
                     * @extends Traversable<TKey, TValue>
                     */
                    interface Foo extends Traversable {}

                    /** @extends Foo<"a", "b", "c", "d"> */
                    interface Bar extends Foo {}

                    /**
                     * @return array<"c", "d">
                     */
                    function foobar(Bar $bar): array
                    {
                        return [...$bar];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackNonGenericGrandchildOfTraversable' => [
                'code' => '<?php
                    /** @extends Traversable<string, string> */
                    interface Foo extends Traversable {}

                    interface Bar extends Foo {}

                    /**
                     * @return array<string, string>
                     */
                    function foobar(Bar $bar): array
                    {
                        return [...$bar];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackTNamedObjectShouldUseTemplateConstraints' => [
                'code' => '<?php
                    /**
                     * @template TKey of "a"|"b"
                     * @template TValue of "c"|"d"
                     * @extends Traversable<TKey, TValue>
                     */
                    interface Foo extends Traversable {}

                    /**
                     * @return array<"a"|"b", "c"|"d">
                     */
                    function foobar(Foo $foo): array
                    {
                        return [...$foo];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackTemplateNarrowedToAnArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return array<mixed>
                     */
                    function toArray(mixed $value): array
                    {
                        if (is_array($value)) {
                            return [...$value];
                        }

                        return [$value];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackTemplateAsItsBound' => [
                'code' => '<?php
                    /**
                     * @template TShape of array{string, int}
                     * @template TNested of TShape
                     * @template TTraversable of Traversable<int, string>
                     * @template TObject of object
                     * @template TArray of array<int, string>
                     * @param TShape $shape
                     * @param TNested $nested
                     * @param TTraversable $traversable
                     * @param TObject&Traversable<int, int> $intersection
                     * @param TArray|array<int, int> $union
                     * @return array{
                     *     array{1, string, int},
                     *     array{string, int},
                     *     list<string>,
                     *     list<int>,
                     *     list<int|string>,
                     * }
                     */
                    function unpack_all(
                        array $shape,
                        array $nested,
                        Traversable $traversable,
                        object $intersection,
                        array $union,
                    ): array {
                        return [[1, ...$shape], [...$nested], [...$traversable], [...$intersection], [...$union]];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackIntersectionWithATraversable' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /**
                     * @template T1
                     * @template T2
                     */
                    interface Pair {}

                    interface Named {}

                    /**
                     * @param Box<float>&Traversable<string, int> $box
                     * @return array<string, int>
                     */
                    function box(object $box): array {
                        return [...$box];
                    }

                    /**
                     * @param Pair<float, bool>&Traversable<string, int> $pair
                     * @return array<string, int>
                     */
                    function pair(object $pair): array {
                        return [...$pair];
                    }

                    /**
                     * @param Named&Traversable<string, int> $named
                     * @return array<string, int>
                     */
                    function named(object $named): array {
                        return [...$named];
                    }

                    /**
                     * @param Named&IteratorAggregate<string, int> $aggregate
                     * @return array<string, int>
                     */
                    function aggregate(object $aggregate): array {
                        return [...$aggregate];
                    }

                    /**
                     * @param Traversable<string, int>&Named $last
                     * @return array<string, int>
                     */
                    function traversableFirst(object $last): array {
                        return [...$last];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackIntersectionOfTraversablesReadsTheOneThatTells' => [
                'code' => '<?php
                    /**
                     * @param Iterator&Traversable<string, int> $iterator
                     * @return array<string, int>
                     */
                    function bareFirst(object $iterator): array {
                        return [...$iterator];
                    }

                    /**
                     * @param Traversable<string, int>&Iterator $iterator
                     * @return array<string, int>
                     */
                    function bareLast(object $iterator): array {
                        return [...$iterator];
                    }

                    /**
                     * @template T
                     * @param Traversable<string, T>&Iterator $iterator
                     * @return array<string, T>
                     */
                    function template(object $iterator): array {
                        return [...$iterator];
                    }

                    /**
                     * @template T
                     * @param Iterator&Traversable<string, T> $iterator
                     * @return array<string, T>
                     */
                    function templateLast(object $iterator): array {
                        return [...$iterator];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.1',
            ],
            'unpackGenericIteratorsThatDoNotSayWhatTheyIterateOver' => [
                'code' => '<?php
                    /** @template T */
                    class Box implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            return new ArrayIterator([1]);
                        }
                    }

                    /**
                     * @template T1
                     * @template T2
                     */
                    class Pair implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            return new ArrayIterator([1]);
                        }
                    }

                    /**
                     * @param Box<float> $box
                     * @param Pair<string, float> $pair
                     */
                    function unpack_both(Box $box, Pair $pair): void {
                        $_box = [...$box];
                        /** @psalm-check-type-exact $_box = array<array-key, mixed> */
                        $_pair = [...$pair];
                        /** @psalm-check-type-exact $_pair = array<array-key, mixed> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidOperand', 'MissingTemplateParam'],
                'php_version' => '8.1',
            ],
            'unpackShapeOrTraversable' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b?: string}|Traversable<string, float> $named
                     * @param list{int, int}|Traversable<int, string> $positional
                     */
                    function unpack_either(array|Traversable $named, array|Traversable $positional): void {
                        $_named = [...$named];
                        /** @psalm-check-type-exact $_named = array{a?: float|int, b?: float|string, ...<string, float>} */
                        $_after = ["a" => true, ...$named];
                        /** @psalm-check-type-exact $_after = array{a: float|int|true, b?: float|string, ...<string, float>} */
                        $_set_after = [...$named, "a" => true];
                        /** @psalm-check-type-exact $_set_after = array{a: true, b?: float|string, ...<string, float>} */
                        $_positional = [...$positional];
                        /** @psalm-check-type-exact $_positional = list<int|string> */
                        $_suffixed = [...$positional, true];
                        /** @psalm-check-type-exact $_suffixed = non-empty-list<int|string|true> */

                        if (is_string([...$positional, true][0])) {
                            echo "from the Traversable";
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackShapeOrNull' => [
                'code' => '<?php
                    /** @param array{a: int}|null $shape */
                    function unpack_nullable(?array $shape): int {
                        return [...$shape]["a"];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidOperand'],
                'php_version' => '8.1',
            ],
            'unpackRenumbersTheIntKeys' => [
                'code' => '<?php
                    /** @param array<positive-int, string> $positive */
                    function f(array $positive): void {
                        $unpacked = ["id" => 1, ...$positive];
                        /** @psalm-check-type-exact $unpacked = array{id: 1, ...<int<0, max>, string>} */;
                        foreach ($unpacked as $key => $_) {
                            if ($key === 0) {
                            }
                        }

                        $after_int_key = [10 => "a", ...$positive];
                        /** @psalm-check-type-exact $after_int_key = array{10: "a", ...<int<11, max>, string>} */;
                        $after_negative_key = [-5 => "a", ...$positive];
                        /** @psalm-check-type-exact $after_negative_key = array{-5: "a", ...<int<-4, max>, string>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'unpackKeepsClassStringKeys' => [
                'code' => '<?php
                    final class A {}
                    final class Registry {
                        public const BASE = [A::class => 1];
                        public const ALL = [...self::BASE, "x" => 2];
                        public const GENERIC = [...self::BASE, PHP_INT_SIZE => 2];
                    }

                    /** @param array<class-string, int> $_classes */
                    function takes_classes(array $_classes): void {}

                    /** @param array{A::class?: int} $optional */
                    function unpack_optional(array $optional): void {
                        takes_classes([...$optional]);
                    }

                    takes_classes([...[A::class => 1]]);
                    $literal = array_key_first([...[A::class => 1]]);
                    $constant = array_key_first(Registry::ALL);
                    $generic = Registry::GENERIC;
                ',
                'assertions' => [
                    '$literal===' => 'A::class',
                    '$constant===' => "'x'|A::class",
                    '$generic===' => 'non-empty-array<4|8|A::class, 1|2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackStringKeysAfterAListItem' => [
                'code' => '<?php
                    /** @var array<string, int> $options */
                    $options = [];
                    $args = ["a", ...$options];
                ',
                'assertions' => [
                    '$args===' => "array{0: 'a', ...<string, int>}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'itemsAtKeysOfATemplate' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "h";
                        case Spades = "s";
                    }

                    /**
                     * @template T of Suit
                     * @param T $suit
                     * @return array<string, T>
                     */
                    function by_value(Suit $suit): array {
                        return [$suit->value => $suit];
                    }

                    /**
                     * @template T of array{id: string, position: int}
                     * @template K of key-of<U>
                     * @template U of array<string, int>
                     * @param T["id"] $id
                     * @param U[K] $value
                     * @return list<array>
                     */
                    function by_item($id, $value): array {
                        $written = [];
                        $written[$id] = 1;
                        $written[$value] = 1;

                        return [[$id => 1], [$value => 1], $written];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackTemplateIntoAnArrayFunction' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $values
                     * @param list<int> $pushed
                     * @param list<int> $unshifted
                     * @return array{list<int|string>, array<int, int|string>}
                     */
                    function add(array $values, array $pushed, array $unshifted): array
                    {
                        array_push($pushed, ...$values);
                        array_unshift($unshifted, ...$values);

                        return [$pushed, $unshifted];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],

            'ArrayOffsetNumericSupPHPINTMAX' => [
                'code' => '<?php
                    $_a = [
                        "9223372036854775808" => 1,
                        "9223372036854775809" => 2
                    ];
                ',
            ],
            'swapItemsOfAListUnderItsForeachKeysKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        foreach ($rows as $i => $_) {
                            $min = $i;
                            foreach ($rows as $j => $row) {
                                if ($j > $i && $row < $rows[$min]) {
                                    $min = $j;
                                }
                            }
                            $item = $rows[$i];
                            $rows[$i] = $rows[$min];
                            $rows[$min] = $item;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheForeachKeyOfAListWhenAVariableHoldingItTooIsReassignedInABranchKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        foreach ($rows as $i => $_) {
                            $previous = $i;
                            if ($i === 0) {
                                $previous = 7;
                            }
                            $rows[$i] = $previous;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheKeyOfAListWhenAVariableHoldingItTooIsReassignedInALoopKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        $j = array_key_first($rows);
                        while (rand(0, 1)) {
                            if ($i === 0) {
                                $j = 3;
                            }
                        }
                        $rows[$i] = $j;

                        return $rows;
                    }',
            ],
            'writeUnderTheForeachKeysOfAListCollectedInAnArrayKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $keys = [];
                        foreach ($rows as $i => $_) {
                            $keys[] = $i;
                        }
                        foreach ($keys as $i) {
                            $rows[$i] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheKeyOfAListKeptInAShapeKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $keys = ["last" => array_key_last($rows)];
                        $rows[$keys["last"]] = 1;

                        return $rows;
                    }',
            ],
            'writeUnderAnIntComparedWithTheKeyOfAListKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @param int<0, max> $n
                     * @return list<int>
                     */
                    function f(array $rows, int $n): array {
                        $i = array_key_last($rows);
                        $same = $n === $i;
                        if ($same) {
                            $rows[$n] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheKeyOfAReplacedListTakenAgainThenNarrowedKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        if (rand(0, 1)) {
                            $rows = [1, ...$rows];
                            $i = array_key_last($rows);
                            if ($i < 1) {
                                return [];
                            }
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
            ],
            'writeUnderANarrowedKeyOfAListKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        if ($i > 3) {
                            $rows[$i] = 1;
                        }
                        if ($i !== 0) {
                            $rows[$i] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheForeachKeyOfAListOrItsFirstOffsetKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $max = 0;
                        foreach ($rows as $i => $row) {
                            if ($row > $rows[$max]) {
                                $max = $i;
                            }
                        }
                        $rows[$max] = 1;

                        return $rows;
                    }',
            ],
            'writeUnderTheLastKeyOfAListOrItsFirstOffsetKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows) ?? 0;
                        $rows[$i] = 1;

                        return $rows;
                    }',
            ],
            'writeUnderTheLastKeyOfAListOfAtMostOneItemOrItsFirstOffsetKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list{0?: int} $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows) ?? 0;
                        $rows[$i] = 1;

                        return $rows;
                    }',
            ],
            'assignToNestedKeyOfListWithForeachKey' => [
                'code' => '<?php
                    /**
                     * @param list<array{name: string}> $list
                     * @return list<array{name: string}>
                     */
                    function setNames(array $list): array {
                        foreach ($list as $index => $value) {
                            if ($value["name"] === "bar") {
                                $list[$index]["name"] = "baz";
                            }
                        }

                        return $list;
                    }

                    /**
                     * @param list<list<int>> $list
                     * @return list<list<int>>
                     */
                    function appendToItems(array $list): array {
                        foreach ($list as $index => $value) {
                            $list[$index][] = 1;
                        }

                        return $list;
                    }',
            ],
            'writeUnderTheForeachKeysOfANestedListKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<list<int>> $rows
                     * @return list<list<int>>
                     */
                    function f(array $rows): array {
                        foreach ($rows as $i => $row) {
                            foreach ($rows[$i] as $j => $_) {
                                $rows[$i][$j] = 1;
                            }
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheForeachKeysOfANestedListOrAnEmptyArrayKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheForeachKeysOfAListUnderALiteralKeyKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param array{a: list<int>} $rows
                     * @return array{a: list<int>}
                     */
                    function f(array $rows): array {
                        foreach ($rows["a"] as $i => $_) {
                            $rows["a"][$i] = 1;
                        }

                        return $rows;
                    }',
            ],
            'nestedWriteUnderTheForeachKeysOfANestedListKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<list<array{n: int}>> $rows
                     * @return list<list<array{n: int}>>
                     */
                    function f(array $rows, int $i): array {
                        if (isset($rows[$i])) {
                            foreach ($rows[$i] as $j => $_) {
                                $rows[$i][$j]["n"] = 1;
                            }
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheLastKeyOfANestedListKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k): array {
                        if (isset($rows[$k])) {
                            $rows[$k][array_key_last($rows[$k])] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheCountOfAListMinusOneKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<string> $rows
                     * @return non-empty-list<string>
                     */
                    function f(array $rows): array {
                        $rows[count($rows) - 1] .= ".";
                        $rows[\sizeof($rows) - 1] = "a";
                        $rows[count($rows, COUNT_NORMAL) - 1] = "b";

                        return $rows;
                    }',
            ],
            'writeUnderAVariableHoldingTheCountOfAListMinusOneKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $last = count($rows) - 1;
                        $rows[] = 1;
                        $rows[$last] = 2;

                        return $rows;
                    }',
            ],
            'writeUnderTheCountOfAListMinusOneCheckedNotNegativeKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $last = count($rows) - 1;
                        if ($last >= 0) {
                            $rows[$last] = 1;
                        }

                        return $rows;
                    }

                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function g(array $rows): array {
                        $last = count($rows) - 1;
                        if ($last === -1) {
                            return $rows;
                        }
                        $rows[$last] = 1;

                        return $rows;
                    }

                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function h(array $rows): array {
                        $key = count($rows) - 2;
                        if ($key > -1) {
                            $rows[$key] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheCountOfAListOfAPropertyMinusOneCheckedNotNegativeKeepsItAList' => [
                'code' => '<?php
                    final class Lines {
                        /** @var list<list<string>> */
                        public array $lines = [];

                        public function close(): void {
                            $last = count($this->lines) - 1;
                            if ($last >= 0) {
                                $this->lines[$last][] = "end";
                            }
                        }
                    }',
            ],
            'writeUnderTheCountOfAListTakenIntoAVariableMinusOneKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        $rows[$n - 1] = 1;

                        return $rows;
                    }',
            ],
            'writeUnderTheCountOfAListMinusOneAfterACheckOfTheCountKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function greaterThanZero(array $rows): array {
                        $n = count($rows);
                        if ($n > 0) {
                            $rows[$n - 1] = 1;
                        }

                        return $rows;
                    }

                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function notZero(array $rows): array {
                        $n = count($rows);
                        if ($n !== 0) {
                            $rows[$n - 1] = 1;
                        }

                        return $rows;
                    }

                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function truthy(array $rows): array {
                        $n = count($rows);
                        if ($n) {
                            $rows[$n - 1] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeAtTheCountOfAListTakenIntoAVariableAppendsToIt' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getList(): array {
                        return [];
                    }

                    $a = getList();
                    $n = count($a);
                    $a[$n] = 1;
                    $item = $a[$n];',
                'assertions' => [
                    '$a===' => 'non-empty-list<int>',
                    '$item===' => '1',
                ],
            ],
            'writeAtTheCountOfAListAfterANestedWriteUnderItsLastKeyAppendsToIt' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<list<int>> $rows
                     * @return non-empty-list<list<int>>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        $rows[$n - 1][] = 1;
                        $rows[$n] = [];
                        return $rows;
                    }',
            ],
            'writeAtTheCountOfAListAfterANestedWriteUnderAKeyItHasAppendsToIt' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<list<int>> $rows
                     * @return non-empty-list<list<int>>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        $rows[0][] = 1;
                        $rows[$n] = [];
                        return $rows;
                    }',
            ],
            'writeAtTheCountOfAListPropertyTakenIntoAVariableKeepsItAList' => [
                'code' => '<?php
                    final class Test {
                        /** @var list<int> */
                        public array $list = [];

                        public function add(int $v): void {
                            $n = count($this->list);
                            $this->list[$n] = $v;
                        }
                    }',
            ],
            'writeUnderTheCountOfAListMinusOneInALoopKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @param list<int> $items
                     * @return list<int>
                     */
                    function f(array $rows, array $items): array {
                        foreach ($items as $item) {
                            if ($rows === [] || $item > 5) {
                                $rows[] = $item;
                            } else {
                                $rows[count($rows) - 1] += $item;
                            }
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheCountOfAListMinusTwoWhenItHasTwoItemsKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param list{int, int, ...<int>} $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $rows[count($rows) - 2] = 1;

                        return $rows;
                    }',
            ],
            'writeUnderTheCountOfANestedListMinusOneKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<array{n: int}>> $rows
                     * @return array<string, non-empty-list<array{n: int}>>
                     */
                    function f(array $rows, string $k): array {
                        if (isset($rows[$k])) {
                            $rows[$k][count($rows[$k]) - 1]["n"] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheCountOfAListOfAPropertyMinusOneKeepsItAList' => [
                'code' => '<?php
                    final class Lines {
                        /** @var list<string> */
                        public array $lines = [];

                        public function close(): void {
                            if ($this->lines !== []) {
                                $this->lines[count($this->lines) - 1] = "end";
                            }
                        }
                    }',
            ],
            'writeUnderTheKeyOfAListReplacedWithItsKeyInABranch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, array $other): array {
                        $i = array_key_last($rows);
                        if ($other !== []) {
                            $rows = [1, 2];
                            $i = array_key_last($rows);
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
            ],
            'writeUnderTheKeyOfAListReplacedWithItsKeyInALoop' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        while (rand(0, 1)) {
                            $rows[$i] = 1;
                            $rows = [1, 2];
                            $i = array_key_last($rows);
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
            ],
            'writeUnderTheKeyOfAListReplacedInTheSameCondition' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @param list<int> $other
                     * @return list<int>
                     */
                    function f(array $rows, array $other, int $x): array {
                        echo (string) array_key_last($rows);
                        if (($rows = $other) && ($i = array_key_last($rows)) !== $x) {
                            $rows[$i] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheKeyOfANestedListTakenAgainAfterItsKeyChanged' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        if (rand(0, 1) && isset($rows[$x])) {
                            $k = $x;
                            $i = array_key_last($rows[$k]);
                        }
                        $rows[$k][$i] = 1;

                        return $rows;
                    }',
            ],
            'writeToAnItemOfANestedListAfterIssetKeepsItAList' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k, int $i): array {
                        if (isset($rows[$k][$i])) {
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheForeachKeysOfANestedListShapeKeepsIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, list{0: int, 1?: int}> $rows
                     * @return array<string, list{0: int, 1?: int}>
                     */
                    function f(array $rows, string $k): array {
                        if (isset($rows[$k])) {
                            foreach ($rows[$k] as $i => $_) {
                                $rows[$k][$i] = 1;
                            }
                        }

                        return $rows;
                    }',
            ],
            'writeUnderTheForeachKeysOfANestedListOfAPropertyKeepsItAList' => [
                'code' => '<?php
                    final class Foo {
                        /** @var array<string, list<int>> */
                        public array $lists = [];

                        /** @var list<int> */
                        public array $list = [];

                        public function write(string $k): void {
                            foreach ($this->lists[$k] ?? [] as $i => $_) {
                                $this->lists[$k][$i] = 1;
                            }
                        }
                    }

                    /** @param array<string, Foo> $foos */
                    function write(array $foos, string $k): void {
                        if (isset($foos[$k])) {
                            foreach ($foos[$k]->list as $i => $_) {
                                $foos[$k]->list[$i] = 1;
                            }
                        }
                    }',
            ],
            'assignWithStaticClassOffsetKeepsTheKeyTypeOfTheProperty' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class Singleton {
                        /** @var array<class-string<static>, static> */
                        private static array $instances = [];

                        protected function __construct() {}

                        public static function getInstance(): static {
                            return self::$instances[static::class] ??= new static();
                        }
                    }',
            ],
            'assignToListWithForeachKey' => [
                'code' => '<?php
                    /**
                     * @param list<string> $list
                     * @return list<string>
                     */
                    function getList(array $list): array {
                        foreach ($list as $key => $value) {
                            $list[$key] = $value . "!";
                        }

                        return $list;
                    }',
            ],
            'ArrayCreateTemplateArrayKey' => [
                'code' => '<?php
                /**
                  * @template K of array-key
                  * @param K $key
                  */
                function with($key): void
                {
                    [$key => 123];
                }',
            ],
            'assignStringIndexed' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $array
                     * @return array<string, mixed>
                     */
                    function getArray(array $array): array {
                        if (rand(0, 1)) {
                            $array["a"] = 2;
                        } else {
                            $array["b"] = 1;
                        }
                        return $array;
                    }',
            ],
            'castPossiblyArray'  => [
                'code' => '<?php
                    /**
                     * @psalm-param string|list<string> $a
                     * @return list<string>
                     */
                    function addHeaders($a): array {
                        return (array)$a;
                    }',
            ],
            'ClassConstantAsKey'  => [
                'code' => '<?php
                    /**
                     * @property Foo::C_* $aprop
                     */
                    class Foo {
                        public const C_ONE = 1;
                        public const C_TWO = 2;

                        public function __get(string $prop) {
                            if ($prop === "aprop")
                                return self::C_ONE;
                            throw new \RuntimeException("Unsupported property: $prop");
                        }

                        /** @return array<Foo::C_*, string> */
                        public static function getNames(): array {
                            return [
                                self::C_ONE => "One",
                                self::C_TWO => "Two",
                            ];
                        }

                        public function getThisName(): string {
                            $names = self::getNames();
                            $aprop = $this->aprop;

                            return $names[$aprop];
                        }
                    }',
            ],
            'AddTwoSealedArrays'  => [
                'code' => '<?php
                    final class Token
                    {
                        public const ONE = [
                            16 => 16,
                        ];

                        public const TWO = [
                            17 => 17,
                        ];

                        public const THREE = [
                            18 => 18,
                        ];
                    }
                    $_a = Token::ONE + Token::TWO + Token::THREE;
                    ',
                'assertions' => ['$_a===' => 'array{16: 16, 17: 17, 18: 18}'],
            ],
            'unpackShapeWithOptionalStringKeysKeepsTheShape' => [
                'code' => '<?php
                    /** @var array{function: string, file?: string, line?: int} $frame */
                    $frame = ["function" => "f"];
                    /** @var array{x?: int} $optional */
                    $optional = [];

                    $defaulted = [...["file" => "", "line" => ""], ...$frame];
                    $overridden = [...$frame, ...["file" => "x"]];
                    $merged = [...["x" => "a"], ...$optional];
                    $still_optional = [...$optional];
                    $set_after = [...$optional, "x" => 1];',
                'assertions' => [
                    '$defaulted===' => 'array{file: string, function: string, line: \'\'|int}',
                    '$overridden===' => 'array{file: \'x\', function: string, line?: int}',
                    '$merged===' => 'array{x: \'a\'|int}',
                    '$still_optional===' => 'array{x?: int}',
                    '$set_after===' => 'array{x: 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackShapeWithOptionalKeysKeepsTheValuesOfAnArrayUnpackedBefore' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $counts
                     * @param array{total?: string} $options
                     * @param list<float> $list
                     */
                    function f(array $counts, array $options, array $list, string $key): void {
                        $merged = [...$counts, ...$options];
                        /** @psalm-check-type-exact $merged = array{total?: int|string, ...<string, int>} */;
                        if (isset($merged["total"]) && is_int($merged["total"])) {}

                        $after_item = [$key => true, ...$options];
                        /** @psalm-check-type-exact $after_item = non-empty-array{total?: string|true, ...<string, true>} */;

                        $after_list = [...$list, ...$options];
                        if (isset($after_list["total"])) {
                            $total = $after_list["total"];
                            /** @psalm-check-type-exact $total = string */;
                        }

                        $list_first = [...$list, ...$counts, ...$options];
                        if (isset($list_first["total"])) {
                            $total = $list_first["total"];
                            /** @psalm-check-type-exact $total = int|string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackTypedIterableWithStringKeysIntoArray' => [
                'code' => '<?php

                /**
                 * @param iterable<string, string> $data
                 * @return array<string, string>
                 */
                function unpackIterable(iterable $data): array
                {
                    return [...$data];
                }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackTypedTraversableWithStringKeysIntoArray' => [
                'code' => '<?php

                    /**
                     * @param Traversable<string, string> $data
                     * @return array<string, string>
                     */
                    function unpackIterable(Traversable $data): array
                    {
                        return [...$data];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackArrayWithArrayKeyIntoArray' => [
                'code' => '<?php

                /**
                 * @param array<array-key, mixed> $data
                 * @return array<array-key, mixed>
                 */
                function unpackArray(array $data): array
                {
                    return [...$data];
                }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackArrayWithTwoTypesNotObjectLike' => [
                'code' => '<?php
                    function int(): int
                    {
                        return 0;
                    }

                    /**
                     * @return list<positive-int>
                     */
                    function posiviteIntegers(): array
                    {
                        return [1];
                    }

                    $_a = [...posiviteIntegers(), int()];
                    /** @psalm-check-type $_a = non-empty-list<int> */
                ',
            ],
            'unpackNonListShapeWithIntKeys' => [
                'code' => '<?php
                    final class UnpackedConstShape {
                        /** @var array{5: int, 3: string} */
                        public const IN = [3 => "x", 5 => 1];
                        public const OUT = [...self::IN];
                        public const OUT_WITH_SUFFIX = [...self::IN, "last"];
                        /** @var array{5: int, ...<int, string>} */
                        public const UNSEALED = [5 => 1];
                        public const OUT_UNSEALED = [...self::UNSEALED];
                        /** @var array{a: int, ...<never, never>} */
                        public const NEVER_REST_STR = ["a" => 1];
                        public const OUT_NEVER_REST_STR = [...self::NEVER_REST_STR, "z"];
                        /** @var array{5: int, 3: string, ...<never, never>} */
                        public const NEVER_REST_MULTI = [3 => "x", 5 => 1];
                        public const OUT_NEVER_REST_MULTI = [...self::NEVER_REST_MULTI];
                    }

                    /**
                     * @param array{5: int, 3: string} $sealed
                     * @param array{0: int, 1: string} $nonListSequential
                     * @param array{5: int, 3?: string} $withOptionalInt
                     * @param array{5: int, ...<int, string>} $withIntRest
                     * @param array{5: int} $singleInt
                     * @param array{a: bool, 5: int} $singleIntWithString
                     * @param array{5: int, ...<string, bool>} $singleIntWithStringRest
                     * @param array{5: int, 3: string, ...<string, bool>} $multiIntWithStringRest
                     * @param array{5: int, 3: string, ...<never, never>} $multiIntWithNeverRest
                     * @param array{5: int, ...<never, never>} $singleIntWithNeverRest
                     * @param array{a: bool, 5: int, 3: string} $mixed
                     * @param array{a?: bool, 5: int, 3: string} $optionalStringWithMultiInt
                     * @param array{a?: bool, 5: int, ...<int, string>} $optionalStringWithIntRest
                     * @param array{a: int, ...<string, bool>} $namedWithStringRest
                     * @param array{5: int, 3: string}|array{a: bool} $unionShape
                     * @param list{int, string} $list
                     */
                    function f(
                        array $sealed,
                        array $nonListSequential,
                        array $withOptionalInt,
                        array $withIntRest,
                        array $singleInt,
                        array $singleIntWithString,
                        array $singleIntWithStringRest,
                        array $multiIntWithStringRest,
                        array $multiIntWithNeverRest,
                        array $singleIntWithNeverRest,
                        array $mixed,
                        array $optionalStringWithMultiInt,
                        array $optionalStringWithIntRest,
                        array $namedWithStringRest,
                        array $unionShape,
                        array $list,
                    ): void {
                        $_sealed = [...$sealed];
                        /** @psalm-check-type-exact $_sealed = list{int|string, int|string} */
                        $_nonListSequential = [...$nonListSequential];
                        /** @psalm-check-type-exact $_nonListSequential = list{int|string, int|string} */
                        $_withOptionalInt = [...$withOptionalInt];
                        /** @psalm-check-type-exact $_withOptionalInt = non-empty-list<int|string> */
                        $_withIntRest = [...$withIntRest];
                        /** @psalm-check-type-exact $_withIntRest = non-empty-list<int|string> */
                        $_singleInt = [...$singleInt];
                        /** @psalm-check-type-exact $_singleInt = list{int} */
                        $_singleIntWithString = [...$singleIntWithString];
                        /** @psalm-check-type-exact $_singleIntWithString = array{0: int, a: bool} */
                        $_singleIntWithStringRestFirst = [...$singleIntWithStringRest][0];
                        /** @psalm-check-type-exact $_singleIntWithStringRestFirst = int */
                        $_multiIntWithStringRest = [...$multiIntWithStringRest];
                        $_multiIntWithStringRestFirst = $_multiIntWithStringRest[0];
                        /** @psalm-check-type-exact $_multiIntWithStringRestFirst = int|string */
                        $_multiIntWithStringRestSecond = $_multiIntWithStringRest[1];
                        /** @psalm-check-type-exact $_multiIntWithStringRestSecond = int|string */
                        $_multiIntWithNeverRest = [...$multiIntWithNeverRest];
                        /** @psalm-check-type-exact $_multiIntWithNeverRest = list{int|string, int|string} */
                        $_singleIntWithNeverRest = [...$singleIntWithNeverRest, "x"];
                        /** @psalm-check-type-exact $_singleIntWithNeverRest = list{int, \'x\'} */
                        $_mixed = [...$mixed];
                        /** @psalm-check-type-exact $_mixed = array{0: int|string, 1: int|string, a: bool} */
                        $_optionalStringWithMultiInt = [...$optionalStringWithMultiInt];
                        /** @psalm-check-type-exact $_optionalStringWithMultiInt = array{0: int|string, 1: int|string, a?: bool} */
                        $_optionalStringWithIntRest = [...$optionalStringWithIntRest];
                        /** @psalm-check-type-exact $_optionalStringWithIntRest = non-empty-array{a?: bool, ...<int, int|string>} */
                        $_namedWithStringRestA = [...$namedWithStringRest]["a"];
                        /** @psalm-check-type-exact $_namedWithStringRestA = int */
                        $_negativePrefixed = [-5 => "a", ...$sealed];
                        /** @psalm-check-type-exact $_negativePrefixed = array{-5: \'a\', -4: int|string, -3: int|string} */
                        $_singleThenSealed = [...$singleIntWithString, ...$sealed];
                        /** @psalm-check-type-exact $_singleThenSealed = array{0: int, 1: int|string, 2: int|string, a: bool} */
                        $_unionShape = [...$unionShape];
                        /** @psalm-check-type-exact $_unionShape = array{a: bool}|list{int|string, int|string} */
                        $_prefixed = ["first", ...$sealed];
                        /** @psalm-check-type-exact $_prefixed = list{\'first\', int|string, int|string} */
                        $_suffixed = [...$sealed, "last"];
                        /** @psalm-check-type-exact $_suffixed = list{int|string, int|string, \'last\'} */
                        $_list = [...$list];
                        /** @psalm-check-type-exact $_list = list{int, string} */
                        $_constOut = UnpackedConstShape::OUT;
                        /** @psalm-check-type-exact $_constOut = list{int|string, int|string} */
                        $_constOutWithSuffix = UnpackedConstShape::OUT_WITH_SUFFIX;
                        /** @psalm-check-type-exact $_constOutWithSuffix = list{int|string, int|string, \'last\'} */
                        $_constOutUnsealed = UnpackedConstShape::OUT_UNSEALED;
                        /** @psalm-check-type-exact $_constOutUnsealed = non-empty-list<int|string> */
                        $_constOutNeverRestStr = UnpackedConstShape::OUT_NEVER_REST_STR;
                        /** @psalm-check-type-exact $_constOutNeverRestStr = array{0: \'z\', a: int} */
                        $_constOutNeverRestMulti = UnpackedConstShape::OUT_NEVER_REST_MULTI;
                        /** @psalm-check-type-exact $_constOutNeverRestMulti = list{int|string, int|string} */
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullableDestructuring' => [
                'code' => '<?php
                    /**
                     * @return array{"foo", "bar"}|null
                     */
                    function foobar(): ?array
                    {
                        return null;
                    }

                    [$_foo, $_bar] = foobar();
                    ',
                'assertions' => [
                    '$_foo' => 'null|string',
                    '$_bar' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'allowsArrayAccessNullOffset' => [
                'code' => '<?php
                    /**
                     * @template-implements ArrayAccess<int, string>
                     */
                    class C implements ArrayAccess {
                        public function offsetExists(mixed $offset) : bool { return true; }

                        public function offsetGet($offset) : string { return "";}

                        public function offsetSet(mixed $offset, mixed $value) : void {}

                        public function offsetUnset(mixed $offset) : void { }
                    }

                    $c = new C();
                    $c[] = "hello";',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalRestrictedDocblockKeyAssignment' => [
                'code' => '<?php


                /**
                 * @return array{booking: array{active: false, icon: "settings"}, phones: array{active: false, icon: "phone-tube"}, stat: array{active: false, icon: "review"}, support: array{active: false, icon: "help"}}
                 */
                function getSections(): array {
                    return [
                            "phones" => [
                                "active" => false,
                                "icon" => "phone-tube",
                            ],
                            "stat" => [
                                "active" => false,
                                "icon" => "review",
                            ],
                            "booking" => [
                                "active" => false,
                                "icon" => "settings",
                            ],
                            "support" => [
                                "active" => false,
                                "icon" => "help",
                            ],
                    ];
                }
                $items = getSections();
                /** @var string */
                $currentAction = "";
                if (\array_key_exists($currentAction, $items)) {
                    $items[$currentAction]["active"] = true;
                }',
            ],
            'listAppendShape' => [
                'code' => '<?php
                    $a = [];
                    $a[]= 0;
                    $a[]= 1;
                    $a[]= 2;

                    $b = [0];
                    $b[]= 1;
                    $b[]= 2;',
                'assertions' => [
                    '$a===' => 'list{0, 1, 2}',
                    '$b===' => 'list{0, 1, 2}',
                ],
            ],
            'listAppendKeepsKnownItems' => [
                'code' => '<?php
                    final class X {}

                    /** @var list<X> */
                    $items = [];

                    $a = ["OR"];
                    foreach ($items as $item) {
                        $a[] = $item;
                    }

                    $b = ["OR", "AND"];
                    foreach ($items as $_) {
                        $b[] = "x";
                    }

                    /** @var list{"OR", ...<X>} */
                    $c = ["OR"];
                    foreach ($items as $item) {
                        $c[] = $item;
                    }

                    /** @var list{0: "OR", 1?: "AND"} */
                    $d = ["OR"];
                    foreach ($items as $item) {
                        $d[] = $item;
                    }

                    /** @var list{"OR", ...<X>} */
                    $e = ["OR"];
                    $e[] = new X;
                ',
                'assertions' => [
                    '$a===' => "list{0: 'OR', 1?: X, ...<X>}",
                    '$b===' => "list{0: 'OR', 1: 'AND', 2?: 'x', ...<'x'>}",
                    '$c===' => "list{'OR', ...<X>}",
                    '$d===' => "list{0: 'OR', 1?: 'AND'|X, 2?: X, ...<X>}",
                    '$e===' => "list{'OR', ...<X>}",
                ],
            ],
            'listAppendInLoopKeepsShapeAccepted' => [
                'code' => '<?php
                    /** @param array{0: "OR"|"AND"|"NOT", ...<int, string|array>} $where */
                    function takesWhere(array $where): void {}

                    /** @param list<list{string, string}> $periods */
                    function orWhere(array $periods): void {
                        $conditions = ["OR"];
                        foreach ($periods as $period) {
                            $conditions[] = $period;
                        }
                        takesWhere($conditions);
                    }
                ',
            ],
            'appendValuesToMap' => [
                'code' => '<?php
                    /**
                     * @return array{foo:numeric-string}&array<non-empty-string,non-empty-string>
                     */
                    function defaultQueryParams(): array
                    {
                        return [
                           "foo" => "123",
                           "bar" => "baz",
                        ];
                    }

                    /**
                     * @return array<non-empty-string, non-empty-string>
                     */
                    function getQueryParams(): array
                    {
                        $queryParams = defaultQueryParams();
                        $queryParams["a"] = "zzz";
                        return $queryParams;
                    }',
            ],
            'AssignListToNonEmptyList' => [
                'code' => '<?php
                    /** @var array<int, non-empty-list<string>> $l*/
                    $l = [];
                    $l[] = [];',
                'assertions' => [
                    '$l===' => 'non-empty-array<int, list<string>>',
                ],
            ],
            'stringIntKeys' => [
                'code' => '<?php
                    /**
                     * @param array<15|"17"|"hello", string> $arg
                     * @return bool
                     */
                    function foo($arg) {
                        foreach ($arg as $k => $v) {
                            if ( $k === 15 ) {
                                return true;
                            }

                            if ( $k === 17 ) {
                                return false;
                            }
                        }

                        return true;
                    }

                    $x = ["15" => "a", 17 => "b"];
                    foo($x);',
            ],
            'nestedAppendToExistingOffsetOfListKeepsList' => [
                'code' => '<?php
                    /**
                     * @param list<list<int>> $l
                     * @return list<list<int>>
                     */
                    function foo(array $l, int $i): array {
                        if (isset($l[$i])) {
                            $l[$i][] = 1;
                        }

                        return $l;
                    }',
            ],
            'nestedAppendToExistingOffsetOfPropertyListKeepsList' => [
                'code' => '<?php
                    final class Foo
                    {
                        /** @var list<array> */
                        public array $list = [];

                        public function modifyItem(int $i): void
                        {
                            if (!array_key_exists($i, $this->list)) {
                                throw new InvalidArgumentException("unknown key");
                            }

                            $this->list[$i][] = [];
                        }
                    }',
            ],
            'twoLevelNestedAppendToExistingOffsetsKeepsLists' => [
                'code' => '<?php
                    /**
                     * @param list<list<list<int>>> $l
                     * @return list<list<list<int>>>
                     */
                    function foo(array $l, int $i, int $j): array {
                        if (isset($l[$i][$j])) {
                            $l[$i][$j][] = 1;
                        }

                        return $l;
                    }',
            ],
            'nestedAppendToUnknownOffsetOfListIsNotAList' => [
                'code' => '<?php
                    /**
                     * @param list<list<int>> $l
                     * @return non-empty-array<int, list<int>>
                     */
                    function foo(array $l, int $i): array {
                        $l[$i][] = 1;

                        return $l;
                    }',
            ],
            'nestedAssignmentWithAnOffsetCreatesNonEmptyArrays' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';
                    /** @var int $i */
                    $i = 1;

                    $a = [];
                    $a[$k][$i] = 1;

                    $b = [];
                    $b[$k][$j][$i] = 1;

                    $c = [];
                    $c[][][] = 1;

                    $d = [];
                    $d[][$k] = 1;

                    $e = [];
                    if (rand(0, 1)) {
                        $e[$k][$i] = 1;
                    }
                PHP,
                'assertions' => [
                    '$a===' => 'non-empty-array<string, non-empty-array<int, 1>>',
                    '$b===' => 'non-empty-array<string, non-empty-array<string, non-empty-array<int, 1>>>',
                    '$c===' => 'non-empty-list<non-empty-list<non-empty-list<1>>>',
                    '$d===' => 'non-empty-list<non-empty-array<string, 1>>',
                    '$e===' => 'array<string, non-empty-array<int, 1>>',
                ],
            ],
            'severalNestedWritesUnderOneComputedKeyKeepTheirKeysDefined' => [
                'code' => '<?php
                    /**
                     * @param list<string> $jobs
                     */
                    function f(array $jobs, string $c, string $q): void {
                        $groups = [];
                        foreach ($jobs as $job) {
                            $groups[$c . ":" . $q]["connection"] = $c;
                            $groups[$c . ":" . $q]["queue"] = $q;
                            $groups[$c . ":" . $q]["jobs"][] = $job;
                        }
                        foreach ($groups as $group) {
                            echo $group["queue"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedWritesAroundAnIfUnderAForgottenKeyKeepTheirKeysDefined' => [
                'code' => <<<'PHP'
                    <?php
                    final class Row {
                        public int $id = 0;
                        public function load(): string {
                            return (string) $this->id++;
                        }
                    }

                    /** @param list<Row> $rows */
                    function f(array $rows): void {
                        $names = [];
                        foreach ($rows as $row) {
                            $names[$row->id]["first"] = "a";
                            $last = $row->load();
                            if ($last === "1") {
                                echo "one";
                            }
                            $names[$row->id]["last"] = $last;
                        }
                        foreach ($names as $name) {
                            echo $name["last"];
                        }
                    }
                PHP,
            ],
            'arrayCreatedByANestedAssignmentInALoopIsNotEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<list<string>> $groups */
                    function f(array $groups): int {
                        $by_name = [];
                        foreach ($groups as $i => $names) {
                            foreach ($names as $name) {
                                $by_name[$name][$i] = $name;
                            }
                        }
                        foreach ($by_name as $entries) {
                            return array_key_first($entries);
                        }
                        return 0;
                    }
                PHP,
            ],
            'offsetWriteKeepsTheValuesOfTheOtherKeysPossiblyEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, array<int, int>> */
                    function getArrays(): array {
                        return [];
                    }
                    /** @return array<string, list<int>> */
                    function getLists(): array {
                        return [];
                    }
                    /** @return array<string, non-empty-list<int>> */
                    function getNonEmptyLists(): array {
                        return [];
                    }
                    /** @return array<string, array{x?: int}> */
                    function getShapes(): array {
                        return [];
                    }
                    /** @return array<string, array<string, list<int>>> */
                    function getNestedLists(): array {
                        return [];
                    }
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';

                    $a = getArrays();
                    $a[$k] = [1];

                    $b = getLists();
                    $b[$k] = [1];

                    $c = getShapes();
                    $c[$k] = ['x' => 1];

                    $e = getNonEmptyLists();
                    $e[$k] = [];

                    $d = getNestedLists();
                    $d[$j][$k] = [1];
                PHP,
                'assertions' => [
                    '$a===' => 'non-empty-array<string, array<int, int>>',
                    '$b===' => 'non-empty-array<string, list<int>>',
                    '$c===' => 'non-empty-array<string, array{x?: int}>',
                    '$d===' => 'non-empty-array<string, array<string, list<int>>>',
                    '$e===' => 'non-empty-array<string, list<int>>',
                ],
            ],
            'nestedWriteKeepsTheOtherItemsPossiblyEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, list<int>> */
                    function getLists(): array {
                        return [];
                    }
                    /** @return array<string, array<string, int>> */
                    function getArrays(): array {
                        return [];
                    }
                    /** @return array<string, array<string, list<int>>> */
                    function getNestedLists(): array {
                        return [];
                    }
                    /** @return array<string, array{errors: list<int>}> */
                    function getShapes(): array {
                        return [];
                    }
                    /** @return list<list<int>> */
                    function getListOfLists(): array {
                        return [];
                    }
                    /** @return array<string, non-empty-list<int>> */
                    function getNonEmptyLists(): array {
                        return [];
                    }
                    /** @return array<string, array<string, int>|null> */
                    function getNullableArrays(): array {
                        return [];
                    }
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';

                    $append = getLists();
                    $append[$k][] = 1;

                    $untracked_key = getLists();
                    $untracked_key[$k . ':' . $j][] = 1;

                    $key = getArrays();
                    $key[$k]['x'] = 1;

                    $unknown_key = getArrays();
                    $unknown_key[$k][$j] = 1;

                    $deep = getNestedLists();
                    $deep[$k][$j][] = 1;

                    $deep_untracked_key = getNestedLists();
                    $deep_untracked_key[$k . ':'][$j . ':'][] = 1;

                    $shape = getShapes();
                    $shape[$k]['errors'][] = 1;

                    $new_item = getListOfLists();
                    $new_item[][] = 1;

                    $checked = getLists();
                    if (isset($checked[$k])) {
                        $checked[$k][] = 1;
                    }

                    $non_empty = getNonEmptyLists();
                    $non_empty[$k][] = 1;

                    $nullable = getNullableArrays();
                    $nullable[$k][$j] = 1;
                PHP,
                'assertions' => [
                    '$append===' => 'non-empty-array<string, list<int>>',
                    '$untracked_key===' => 'non-empty-array<string, list<int>>',
                    '$key===' => 'non-empty-array<string, array<string, int>>',
                    '$unknown_key===' => 'non-empty-array<string, array<string, int>>',
                    '$deep===' => 'non-empty-array<string, array<string, list<int>>>',
                    '$deep_untracked_key===' => 'non-empty-array<string, array<string, list<int>>>',
                    '$shape===' => 'non-empty-array<string, array{errors: list<int>}>',
                    '$new_item===' => 'non-empty-list<list<int>>',
                    '$checked===' => 'array<string, list<int>>',
                    '$non_empty===' => 'non-empty-array<string, non-empty-list<int>>',
                    '$nullable===' => 'non-empty-array<string, array<string, int>|null>',
                ],
            ],
            'appendToOneRowDoesNotFillTheOtherRows' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, list<string>> $messagesByUser */
                    function notify(array $messagesByUser, int $admin): void
                    {
                        $messagesByUser[$admin][] = 'report';

                        foreach ($messagesByUser as $user => $messages) {
                            if ($messages === []) {
                                echo "nothing for user $user";
                            }
                        }
                    }
                PHP,
            ],
            'appendInOneShapeKeepsTheShapesOfTheOtherItemsApart' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, array{t: 'a', v: int, l: list<int>}|array{t: 'b', v: string, l: list<int>}> $rows */
                    function f(array $rows, string $k): void
                    {
                        $rows[$k]['l'][] = 1;

                        foreach ($rows as $row) {
                            if ($row['t'] === 'a') {
                                echo $row['v'] + 1;
                            }
                            if ($row['l'] === []) {
                                echo 'empty';
                            }
                        }
                    }
                PHP,
            ],
            'appendUnderAnUnknownKeyOfASealedShapeAddsANonEmptyList' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array{a: list<int>, b: non-empty-list<int>} */
                    function getShape(): array {
                        return ['a' => [], 'b' => [1]];
                    }
                    /** @var string $k */
                    $k = 'a';
                    $a = getShape();
                    $a[$k][] = 1;
                PHP,
                'assertions' => [
                    '$a===' => 'array{a: list<int>, b: non-empty-list<int>, ...<string, non-empty-list<int>>}',
                ],
            ],
            'appendAfterTheKeyChangedKeepsTheItemOfTheFormerKeyPossiblyEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, non-empty-list<int>> $a */
                    function f(array $a, string $k, string $j): void
                    {
                        $a[$k] = [];
                        $k = $j;
                        if (!isset($a[$k])) {
                            return;
                        }
                        $a[$k][] = 1;

                        foreach ($a as $l) {
                            if ($l === []) {
                                echo 'empty';
                            }
                        }
                    }
                PHP,
            ],
            'appendAfterAWriteToAnotherItemInATernaryOrByReferenceKeepsThatItemPossiblyEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, non-empty-list<int>> $a */
                    function ternary(array $a, string $k, string $j, bool $b): void
                    {
                        $a[$k] = [];
                        $written = $b ? ($a[$j] = []) : null;
                        $a[$k][] = 1;

                        foreach ($a as $l) {
                            if ($l === []) {
                                echo $written === null ? 'a' : 'b';
                            }
                        }
                    }

                    /** @param array<string, non-empty-list<int>> $a */
                    function reference(array $a, string $k, string $j): void
                    {
                        $a[$k] = [];
                        $item = &$a[$j];
                        $item = [];
                        unset($item);
                        $a[$k][] = 1;

                        foreach ($a as $l) {
                            if ($l === []) {
                                echo 'empty';
                            }
                        }
                    }
                PHP,
            ],
            'nestedWritesAroundAReferenceToTheItemKeepTheirKeysDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<array{string, int}> */
                    function getRows(): array {
                        return [];
                    }

                    $a = [];
                    foreach (getRows() as [$k, $v]) {
                        $a[$k]['n'] = $k;
                        $item = &$a[$k];
                        $a[$k]['z'] = $v;
                        unset($item);
                        $a[$k]['y'] = $v;
                    }
                PHP,
                'assertions' => [
                    '$a===' => 'array<string, array{n: string, y: int, z: int}>',
                ],
            ],
            'nestedWritesAfterAnIfInAnotherIfOrBeforeAnUnrelatedIfFillTheItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<array{string, string, int}> */
                    function getRows(): array {
                        return [];
                    }

                    $inner = [];
                    $else = [];
                    $first = [];
                    $second = [];
                    $unrelated = [];
                    foreach (getRows() as [$k, $j, $v]) {
                        if ($v > 2) {
                            if (!isset($inner[$k])) {
                                $inner[$k] = [];
                            }
                            $inner[$k][] = $k;
                        } else {
                            if (empty($else[$k])) {
                                $else[$k] = [];
                            }
                            $else[$k][] = $k;
                        }

                        if (empty($first[$k])) {
                            $first[$k] = [];
                        }
                        if (empty($second[$j])) {
                            $second[$j] = [];
                        }
                        $first[$k][] = $j;
                        $second[$j][] = $k;

                        if (empty($unrelated[$k])) {
                            $unrelated[$k] = [];
                        }
                        if ($v > 2) {
                            echo $v;
                        }
                        $unrelated[$k][] = $j;
                    }
                PHP,
                'assertions' => [
                    '$inner===' => 'array<string, non-empty-list<string>>',
                    '$else===' => 'array<string, non-empty-list<string>>',
                    '$first===' => 'array<string, non-empty-list<string>>',
                    '$second===' => 'array<string, non-empty-list<string>>',
                    '$unrelated===' => 'array<string, non-empty-list<string>>',
                ],
            ],
            'appendAfterAnAppendToAnotherItemKeepsThatItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';
                    /** @var int $v */
                    $v = 1;

                    $a = [];
                    $a[$k][] = $v;
                    $a[$j][] = $v;
                    $a[$k][] = $v;

                    $b = [];
                    $b[$k][] = $v;
                    $b = [$j => [$v]];
                    $b[$k][] = $v;
                PHP,
                'assertions' => [
                    '$a===' => 'non-empty-array<string, non-empty-list<int>>',
                    '$b===' => 'non-empty-array<string, list{0: int, 1?: int, ...<int>}>',
                ],
            ],
            'appendToOneItemOfAnArrayInitializedWithEmptyArraysDoesNotFillTheOthers' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $users */
                    function notify(array $users, string $admin): void
                    {
                        $messages_by_user = [];
                        foreach ($users as $user) {
                            $messages_by_user[$user] = [];
                        }
                        $messages_by_user[$admin][] = 'report';
                        $messages_by_user[strtolower($admin)][] = 'report';

                        foreach ($messages_by_user as $user => $messages) {
                            if ($messages === []) {
                                echo "nothing for user $user";
                            }
                        }
                    }
                PHP,
            ],
            'nestedWritesAfterAnIfThatCreatesTheItemFillTheItemsOfAnArrayBuiltFromEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<array{string, string, int}> */
                    function getRows(): array {
                        return [];
                    }

                    $lists = [];
                    $shapes = [];
                    $deep = [];
                    $empty = [];
                    $coalesce = [];
                    $elseif = [];
                    $else = [];
                    foreach (getRows() as [$k, $j, $v]) {
                        if (!isset($lists[$k])) {
                            $lists[$k] = [];
                        }
                        $lists[$k][] = $v;

                        if (!isset($shapes[$k])) {
                            $shapes[$k] = ['total' => 0, 'items' => []];
                        }
                        $shapes[$k]['items'][] = $v;

                        if (!isset($deep[$k][$j])) {
                            $deep[$k][$j] = [];
                        }
                        $deep[$k][$j][] = $v;

                        if (empty($empty[$k])) {
                            $empty[$k] = [];
                        }
                        $empty[$k][] = $v;

                        if (!($coalesce[$k] ?? null)) {
                            $coalesce[$k] = [];
                        }
                        $coalesce[$k][] = $v;

                        if (isset($elseif[$k])) {
                            echo 'known';
                        } elseif ($v > 1) {
                            $elseif[$k] = [];
                        } else {
                            $elseif[$k] = [0];
                        }
                        $elseif[$k][] = $v;

                        if (isset($else[$k])) {
                            $else[$k][] = $v;
                        } else {
                            $else[$k] = [$v];
                        }
                    }
                PHP,
                'assertions' => [
                    '$lists===' => 'array<string, non-empty-list<int>>',
                    '$shapes===' => 'array<string, array{items: non-empty-list<int>, total: 0}>',
                    '$deep===' => 'array<string, non-empty-array<string, non-empty-list<int>>>',
                    '$empty===' => 'array<string, non-empty-list<int>>',
                    '$coalesce===' => 'array<string, non-empty-list<int>>',
                    '$elseif===' => 'array<string, list{0: int, 1?: int, ...<int>}>',
                    '$else===' => 'array<string, non-empty-list<int>>',
                ],
            ],
            'nestedWriteAfterAnIfThatWritesToAnotherItemKeepsTheItemsPossiblyEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, list<int>> */
                    function getLists(): array {
                        return [];
                    }
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';

                    $other_item = getLists();
                    if (!isset($other_item[$j])) {
                        $other_item[$j] = [];
                    }
                    $other_item[$k][] = 1;

                    $declared = getLists();
                    if (!isset($declared[$k])) {
                        $declared[$k] = [];
                    }
                    $declared[$k][] = 1;

                    $branch_adds_empty = [];
                    if (!isset($branch_adds_empty[$k])) {
                        $branch_adds_empty[$j] = [];
                        $branch_adds_empty[$k] = [];
                    }
                    $branch_adds_empty[$k][] = 1;
                PHP,
                'assertions' => [
                    '$other_item===' => 'non-empty-array<string, list<int>>',
                    '$declared===' => 'non-empty-array<string, list<int>>',
                    '$branch_adds_empty===' => 'non-empty-array<string, list<1>>',
                ],
            ],
            'offsetWriteKeepsTheEmptyArraysOfTheOtherKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<int, array{}> */
                    function getEmptyArrays(): array {
                        return [];
                    }
                    /** @return array<string, array{}> */
                    function getEmptyArraysByString(): array {
                        return [];
                    }
                    /** @return list<array{}> */
                    function getListOfEmptyArrays(): array {
                        return [];
                    }
                    /** @return array{a: array{}, ...<string, array{}>} */
                    function getShapeOfEmptyArrays(): array {
                        return ['a' => []];
                    }
                    /** @return array{a: array{}} */
                    function getSealedShape(): array {
                        return ['a' => []];
                    }
                    /** @return array<int, array<string, array{}>> */
                    function getNestedEmptyArrays(): array {
                        return [];
                    }
                    /** @var int $i */
                    $i = 0;
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';

                    $a = getEmptyArrays();
                    $a[$i] = ['c' => true];

                    $b = getEmptyArraysByString();
                    $b[$k] = ['c' => true];

                    $c = getListOfEmptyArrays();
                    $c[] = [1];

                    $d = getShapeOfEmptyArrays();
                    $d[$k] = [1];

                    $e = getSealedShape();
                    $e[$k] = [1];

                    $f = getNestedEmptyArrays();
                    $f[$i][$k] = ['c' => true];

                    $o = [];
                    $o[$k] = [];
                    $o[$j] = [];
                    $o[$k] = [1];
                PHP,
                'assertions' => [
                    '$a===' => 'non-empty-array<int, array{c?: true}>',
                    '$b===' => 'non-empty-array<string, array{c?: true}>',
                    '$c===' => 'non-empty-list<list{0?: 1}>',
                    '$d===' => 'array{a: list{0?: 1}, ...<string, list{0?: 1}>}',
                    '$e===' => 'array{a: list{0?: 1}, ...<string, list{1}>}',
                    '$f===' => 'non-empty-array<int, array<string, array{c?: true}>>',
                    '$o===' => 'non-empty-array<string, list{0?: 1}>',
                ],
            ],
            'nestedWritesUnderAComputedKeyKeepTheWrittenKeysOptionalInTheOtherItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, array{x: int}|array{}> */
                    function getItems(): array {
                        return [];
                    }
                    /** @return array<string, array{x?: int}> */
                    function getShapes(): array {
                        return [];
                    }
                    /** @var string $k */
                    $k = 'a';

                    $a = getItems();
                    $a[$k]["a"] = 1;
                    $a[$k]["b"] = 2;

                    $b = getShapes();
                    $b[$k]["a"] = 1;
                    $b[$k]["b"] = 2;
                PHP,
                'assertions' => [
                    '$a===' => 'non-empty-array<string, array{a?: 1, b?: 2, x?: int}>',
                    '$b===' => 'non-empty-array<string, array{a?: 1, b?: 2, x?: int}>',
                ],
            ],
            'nestedWritesUnderAComputedKeyOfAnArrayBuiltFromEmptyDefineTheWrittenKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @var string $id
                     * @var string $name
                     * @var string $email
                     * @var int $age
                     */
                    $rows = [];
                    $rows[$id]["name"] = $name;
                    $rows[$id]["email"] = $email;
                    $rows[$id]["age"] = $age;
                PHP,
                'assertions' => [
                    '$rows===' => 'non-empty-array<string, array{age: int, email: string, name: string}>',
                ],
            ],
            'nestedWritesUnderAComputedKeyOfAShapeKeepItsOtherKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @var string $key
                     * @var bool $flag
                     */
                    $rows = ["total" => ["n" => 0]];
                    $rows[$key]["a"] = 1;
                    $rows[$key]["b"] = 2;
                    $x = isset($rows["x"]);

                    $branches = ["total" => ["n" => 0]];
                    if ($flag) {
                        $branches[$key]["a"] = 1;
                    } else {
                        $branches[$key]["a"] = 3;
                    }
                    $branches[$key]["b"] = 2;

                    /** @var array{total: array{n: int}} $known */
                    $known = ["total" => ["n" => 0]];
                    if (isset($known[$key])) {
                        $known[$key]["a"] = 1;
                        $known[$key]["b"] = 2;
                    }

                    $conditional = ["total" => ["n" => 0]];
                    if ($flag) {
                        $conditional[$key]["a"] = 1;
                    }
                    if (isset($conditional[$key])) {
                        $conditional[$key]["b"] = 2;
                        $y = isset($conditional["x"]);
                    }
                PHP,
                'assertions' => [
                    '$rows===' => 'array{total: array{a?: 1, b?: 2, n: 0}, ...<string, array{a: 1, b: 2, n: 0}>}',
                    '$branches===' => 'array{total: array{a?: 1|3, b?: 2, n: 0}, ...<string, array{a: 1|3, b: 2, n: 0}>}',
                    '$known===' => 'array{total: array{a?: 1, b?: 2, n: int}}',
                    '$conditional===' => 'array{total: array{a?: 1, b?: 2, n: 0}, ...<string, array{a: 1, n: 0}|array{a?: 1, b: 2, n: 0}>}',
                ],
            ],
            'writeUnderACheckedComputedKeyOfAListInATryAndInItsCatchKeepsTheList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<array{n: int}> $rows
                     * @return non-empty-list<array{n: int}>
                     */
                    function f(array $rows, int $i, int $n, bool $flag): array {
                        try {
                            if ($flag) {
                                throw new RuntimeException();
                            }
                            if (!isset($rows[$i])) {
                                return $rows;
                            }
                            $rows[$i]["n"] = $n;
                        } catch (RuntimeException $_) {
                            if (isset($rows[$i])) {
                                $rows[$i]["n"] = $n;
                            }
                        }

                        return $rows;
                    }',
            ],
            'nestedWriteInACatchUnderAKeyCheckedOnlyInTheTryAddsTheKey' => [
                'code' => <<<'PHP'
                    <?php
                    function mayThrow(): void {
                        if (random_int(0, 1) === 1) {
                            throw new RuntimeException();
                        }
                    }

                    function f(string $key): bool {
                        $rows = ["total" => ["n" => 0]];
                        try {
                            mayThrow();
                            if (!isset($rows[$key])) {
                                return false;
                            }
                            mayThrow();
                        } catch (RuntimeException $_) {
                            $rows[$key]["b"] = 2;
                            /** @psalm-check-type-exact $rows = array{total: array{b?: 2, n: 0}, ...<string, array{b: 2, n: 0}>} */
                            return isset($rows["x"]);
                        }
                        return true;
                    }
                PHP,
            ],
            'writeInACatchUnderAKeyOfAListCheckedOnlyInTheTryDoesNotKeepTheList' => [
                'code' => <<<'PHP'
                    <?php
                    function mayThrow(): void {
                        if (random_int(0, 1) === 1) {
                            throw new RuntimeException();
                        }
                    }

                    /** @param non-empty-list<int> $rows */
                    function f(array $rows, int $key): void {
                        try {
                            mayThrow();
                            if (!isset($rows[$key])) {
                                return;
                            }
                            mayThrow();
                        } catch (RuntimeException $_) {
                            $rows[$key] = 2;
                            /** @psalm-check-type-exact $rows = non-empty-array<int, int> */
                        }
                    }
                PHP,
            ],
            'writeInACatchUnderAKeyOfAListCheckedAgainInItKeepsTheList' => [
                'code' => <<<'PHP'
                    <?php
                    function mayThrow(): void {
                        if (random_int(0, 1) === 1) {
                            throw new RuntimeException();
                        }
                    }

                    /** @param non-empty-list<int> $rows */
                    function f(array $rows, int $key): void {
                        try {
                            mayThrow();
                            if (!isset($rows[$key])) {
                                return;
                            }
                            mayThrow();
                        } catch (RuntimeException $_) {
                            if (array_key_exists($key, $rows)) {
                                $rows[$key] = 2;
                                /** @psalm-check-type-exact $rows = non-empty-list<int> */
                            }
                        }
                    }
                PHP,
            ],
            'writeInACatchUnderAKeyKnownBeforeTheTryDoesNotAddTheKey' => [
                'code' => <<<'PHP'
                    <?php
                    function mayThrow(): void {
                        if (random_int(0, 1) === 1) {
                            throw new RuntimeException();
                        }
                    }

                    function shape(string $key): void {
                        $rows = ["total" => ["n" => 0]];
                        if (!isset($rows[$key])) {
                            return;
                        }
                        try {
                            mayThrow();
                            if (!isset($rows[$key]["n"])) {
                                return;
                            }
                            mayThrow();
                        } catch (RuntimeException $_) {
                            $rows[$key]["b"] = 2;
                            /** @psalm-check-type-exact $rows = array{total: array{b?: 2, n: 0}} */
                        }
                    }

                    /** @param non-empty-list<int> $rows */
                    function items(array $rows): void {
                        foreach ($rows as $key => $row) {
                            try {
                                mayThrow();
                                $rows[$key] = $row + 1;
                                mayThrow();
                            } catch (RuntimeException $_) {
                                $rows[$key] = 2;
                                /** @psalm-check-type-exact $rows = non-empty-list<int> */
                            }
                        }
                    }
                PHP,
            ],
            'writeUnderACheckedComputedKeyOfAListInALoopKeepsTheList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<string> $params
                     * @param array<string, int> $names
                     * @param array<string, string> $bounds
                     * @return non-empty-list<string>
                     */
                    function bind(array $params, array $names, array $bounds): array {
                        foreach (array_keys($names) as $i => $name) {
                            $bound = $bounds[$name] ?? null;
                            if ($bound !== null && isset($params[$i])) {
                                $params[$i] = $bound;
                            }
                        }
                        /** @psalm-check-type-exact $params = non-empty-list<string> */;
                        return $params;
                    }',
            ],
            'writeAfterATryToTheItemWrittenInItKeepsTheWrittenKeyDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<array{k: string, j: string}> */
                    function getRows(): array {
                        return [];
                    }
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';

                    // `t` stays required after the try although its write may have thrown: that is the existing
                    // behaviour for a literal key (`$a["t"] = ...` in a try), not the precise shape of #17280
                    $deep = [];
                    foreach (getRows() as $row) {
                        try {
                            $deep[$row["k"]][$row["j"]]["t"] = random_int(0, 9);
                        } catch (Exception $_) {
                            echo "failed";
                        }
                        $deep[$row["k"]][$row["j"]]["y"] = 2;
                    }

                    $nested = [];
                    try {
                        $nested[$k][$j]["t"] = 1;
                    } catch (Exception $_) {
                        echo "failed";
                    }
                    $nested[$k][$j]["y"] = 2;

                    $single = [];
                    try {
                        $single[$k]["t"] = 1;
                    } catch (Exception $_) {
                        echo "failed";
                    }
                    $single[$k]["y"] = 2;

                    $catch_writes = [];
                    try {
                        $catch_writes[$k]["t"] = 1;
                    } catch (Exception $_) {
                        $catch_writes[$k]["u"] = 1;
                    }
                    $catch_writes[$k]["y"] = 2;

                    $with_finally = [];
                    try {
                        $with_finally[$k]["t"] = 1;
                    } catch (Exception $_) {
                        echo "failed";
                    } finally {
                        echo "done";
                    }
                    $with_finally[$k]["y"] = 2;
                PHP,
                'assertions' => [
                    '$deep===' => 'array<string, non-empty-array<string, array{t: int<0, 9>, y: 2}>>',
                    '$nested===' => 'non-empty-array<string, non-empty-array<string, array{t: 1, y: 2}>>',
                    '$single===' => 'non-empty-array<string, array{t: 1, y: 2}>',
                    '$catch_writes===' => 'non-empty-array<string, array{t: 1, u?: 1, y: 2}>',
                    '$with_finally===' => 'non-empty-array<string, array{t: 1, y: 2}>',
                ],
            ],
            'writeAfterATryToAnItemOnlyTheCatchWroteKeepsTheWrittenKeyDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $k */
                    $k = 'a';

                    $only_catch = [];
                    try {
                        echo "try";
                    } catch (Exception $_) {
                        $only_catch[$k]["u"] = 1;
                    }
                    $only_catch[$k]["y"] = 2;
                PHP,
                'assertions' => [
                    '$only_catch===' => 'non-empty-array<string, array{u: 1, y: 2}>',
                ],
            ],
            'writeAfterATryToAnItemTheCatchReplacedKeepsTheWrittenKeyOptional' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';
                    /** @var string $l */
                    $l = 'c';

                    $replaced = [];
                    try {
                        $replaced[$k]["t"] = 1;
                    } catch (Exception $_) {
                        $replaced = ["o" => ["q" => 1]];
                    }
                    $replaced[$k]["y"] = 2;

                    $key_changed = [];
                    try {
                        $key_changed[$k]["t"] = 1;
                    } catch (Exception $_) {
                        $k = $l;
                    }
                    $key_changed[$k]["y"] = 2;

                    $thrown = [];
                    try {
                        $thrown[$k][$l]["x"] = 1;
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                        $thrown[$k][$j]["t"] = 1;
                    } catch (Exception $_) {
                    }
                    $thrown[$k][$j]["y"] = 2;
                PHP,
                'assertions' => [
                    '$replaced===' => 'non-empty-array<string, array{q: 1, y?: 2}|array{t: 1, y: 2}>',
                    '$key_changed===' => 'non-empty-array<string, array{t: 1, y?: 2}>',
                    '$thrown===' => 'non-empty-array<string, non-empty-array<string, array{t?: 1, x: 1, y?: 2}>>',
                ],
            ],
            'writeAfterAnIfToTheNestedItemWrittenInItKeepsTheWrittenKeyDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $k */
                    $k = 'a';
                    /** @var string $j */
                    $j = 'b';

                    $items = [];
                    if (rand(0, 1)) {
                        $items[$k][$j]["t"] = 1;
                    }
                    $items[$k][$j]["y"] = 2;
                PHP,
                'assertions' => [
                    '$items===' => 'non-empty-array<string, non-empty-array<string, array{t: 1, y: 2}>>',
                ],
            ],
            'nestedWriteInALoopToAnItemCheckedUnderACallKeepsTheOtherKeysDefined' => [
                'code' => <<<'PHP'
                    <?php
                    function getKey(string $name): string {
                        return strtoupper($name);
                    }
                    /** @return list<string> */
                    function getNames(): array {
                        return [];
                    }

                    $isset = [];
                    foreach (getNames() as $name) {
                        if (isset($isset[getKey($name)])) {
                            $isset[getKey($name)]["lengths"][] = strlen($name);
                            continue;
                        }
                        $isset[getKey($name)] = ["first" => $name, "lengths" => [strlen($name)]];
                    }

                    $not_empty = [];
                    foreach (getNames() as $name) {
                        if (!empty($not_empty[getKey($name)])) {
                            $not_empty[getKey($name)]["last"] = $name;
                        } else {
                            $not_empty[getKey($name)] = ["first" => $name, "last" => $name];
                        }
                    }

                    $key_exists = [];
                    foreach (getNames() as $name) {
                        if (array_key_exists(getKey($name), $key_exists)) {
                            $key_exists[getKey($name)]["last"] = $name;
                        } else {
                            $key_exists[getKey($name)] = ["first" => $name, "last" => $name];
                        }
                    }
                PHP,
                'assertions' => [
                    '$isset===' => 'array<string, array{first: string, lengths: list{0: int<0, max>, 1?: int<0, max>, ...<int<0, max>>}}>',
                    '$not_empty===' => 'array<string, array{first: string, last: string}>',
                    '$key_exists===' => 'array<string, array{first: string, last: string}>',
                ],
            ],
            'nestedWriteInALoopUnderTheLastKeyKeepsTheOtherKeysDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<string> */
                    function getLines(): array {
                        return [];
                    }

                    $sections = [];
                    foreach (getLines() as $line) {
                        if ($line === "---") {
                            $last = array_key_last($sections);
                            if ($last !== null) {
                                $sections[$last]["closed"] = true;
                            }
                            continue;
                        }
                        $sections[] = ["title" => $line, "closed" => false];
                    }
                    PHP,
                'assertions' => [
                    '$sections===' => 'list<array{closed: bool, title: string}>',
                ],
            ],
            'nestedWriteInALoopUnderAKeyCheckedInAnotherWayKeepsTheOtherKeysDefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<string> */
                    function getLines(): array {
                        return [];
                    }

                    $call = [];
                    foreach (getLines() as $line) {
                        if ($line !== "---") {
                            $call[] = ["title" => $line, "closed" => false];
                        } elseif (array_key_last($call) !== null) {
                            $call[array_key_last($call)]["closed"] = true;
                        }
                    }

                    $is_int = [];
                    foreach (getLines() as $line) {
                        $first = array_key_first($is_int);
                        if ($line !== "---") {
                            $is_int[] = ["title" => $line, "closed" => false];
                        } elseif (is_int($first)) {
                            $is_int[$first]["closed"] = true;
                        }
                    }

                    $map = [];
                    $previous = null;
                    foreach (getLines() as $line) {
                        if ($line !== "---") {
                            $map[$line] = ["title" => $line, "closed" => false];
                            $previous = $line;
                        } elseif ($previous !== null) {
                            $map[$previous]["closed"] = true;
                        }
                    }

                    $nested = ["rows" => []];
                    foreach (getLines() as $line) {
                        $last = array_key_last($nested["rows"]);
                        if ($line !== "---") {
                            $nested["rows"][] = ["title" => $line, "closed" => false];
                        } elseif ($last !== null) {
                            $nested["rows"][$last]["closed"] = true;
                        }
                    }
                    PHP,
                'assertions' => [
                    '$call===' => 'list<array{closed: bool, title: string}>',
                    '$is_int===' => 'list<array{closed: bool, title: string}>',
                    '$map===' => 'array<string, array{closed: bool, title: string}>',
                    '$nested===' => 'array{rows: list<array{closed: bool, title: string}>}',
                ],
            ],
            'nestedWriteInALoopUnderTheLastKeyOfAPropertyKeepsTheOtherKeysDefined' => [
                'code' => <<<'PHP'
                    <?php
                    final class Sections {
                        /** @var list<array{closed: bool, title: string}> */
                        public array $rows = [];

                        /** @param list<string> $lines */
                        public function read(array $lines): void {
                            $this->rows = [];
                            foreach ($lines as $line) {
                                if ($line === "---") {
                                    $last = array_key_last($this->rows);
                                    if ($last !== null) {
                                        $this->rows[$last]["closed"] = true;
                                    }
                                    continue;
                                }
                                $this->rows[] = ["title" => $line, "closed" => false];
                            }
                        }
                    }
                    PHP,
            ],
            'writeUnderAKeyThatCannotBeLeavesTheArrayAsItIs' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, array<string, int>> */
                    function getRows(): array {
                        return [];
                    }

                    $shape = ["a" => 1];
                    $rows = getRows();
                    $key = array_key_last([]);
                    if ($key !== null) {
                        $shape[$key] = "x";
                        $rows["a"][$key] = 1;
                    }
                    PHP,
                'assertions' => [
                    '$shape===' => 'array{a: 1}',
                    '$rows===' => 'array<string, array<string, int>>',
                ],
                'ignored_issues' => ['DocblockTypeContradiction', 'NoValueGivenDocblockType'],
            ],
            'nestedWriteInALoopUnderAKeyTheArrayMayLackMakesTheOtherKeysOptional' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<string> */
                    function getLines(): array {
                        return [];
                    }

                    $sections = [];
                    foreach (getLines() as $line) {
                        if ($line === "---") {
                            $sections[array_key_last($sections) ?? 0]["closed"] = true;
                            continue;
                        }
                        $sections[] = ["title" => $line, "closed" => false];
                    }
                    PHP,
                'assertions' => [
                    '$sections===' => 'array<int, array{closed: false, title: string}|array{closed: true, title?: string}>',
                ],
            ],
            'offsetWriteKeepsAnEmptyCheckOnAnotherKey' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, array<int, int>> $d */
                    function f(array $d, string $k, string $j): void {
                        $d[$k] = [1];
                        if (isset($d[$j]) && empty($d[$j])) {
                            echo "empty";
                        }
                    }
                PHP,
            ],
            'propertyOffsetWriteKeepsAnEmptyCheckOnAnotherKey' => [
                'code' => <<<'PHP'
                    <?php
                    final class C {
                        /** @var array<string, list<int>> */
                        public array $p = [];

                        public function f(string $k, string $j): void {
                            $this->p[$k] = [1];
                            if (isset($this->p[$j]) && empty($this->p[$j])) {
                                echo "empty";
                            }
                        }
                    }
                PHP,
            ],
            'offsetWriteOverwritesTheEmptyArrayOfTheWrittenKey' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $k */
                    $k = 'a';

                    $a = [];
                    $a[$k] = [];
                    $a[$k][] = 1;

                    $o = [];
                    $o[$k] = [];
                    $o[$k] = [1];

                    /** @var list<string> $names */
                    $names = [];
                    $b = [];
                    foreach ($names as $name) {
                        if (!isset($b[$name])) {
                            $b[$name] = [];
                        }
                        $b[$name][] = $name;
                    }

                    $c = [];
                    foreach ($names as $name) {
                        $c[$name] ??= [];
                        $c[$name][] = $name;
                    }
                PHP,
                'assertions' => [
                    '$a===' => 'non-empty-array<string, non-empty-list<1>>',
                    '$o===' => 'non-empty-array<string, list{1}>',
                    '$b===' => 'array<string, non-empty-list<string>>',
                    '$c===' => 'array<string, non-empty-list<string>>',
                ],
            ],
            'classStringKeyStaysAClassStringWhenMergedWithClassStringKeys' => [
                'code' => <<<'PHP'
                    <?php
                    interface Visitor {}

                    /**
                     * @param array<class-string, string> $extra
                     * @return array<class-string, string>
                     */
                    function tags(array $extra): array
                    {
                        $mapping = [Visitor::class => 'visitor'];
                        foreach ($extra as $class => $tag) {
                            $mapping[$class] = $tag;
                        }
                        return $mapping;
                    }
                PHP,
            ],
            'literalStringKeyStaysALiteralWhenMergedWithClassStringKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<class-string, string> $extra
                     * @return array<class-string|'Visitor', string>
                     */
                    function tags(array $extra): array
                    {
                        $mapping = ['Visitor' => 'visitor'];
                        foreach ($extra as $class => $tag) {
                            $mapping[$class] = $tag;
                        }
                        /** @psalm-check-type-exact $mapping = array{Visitor: string, ...<class-string, string>} */
                        return $mapping;
                    }
                PHP,
            ],
            'itemWrittenUnderAMixedKeyIsKeptWhenTheKeyIsNarrowed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<array-key, mixed> $form
                     * @param mixed $value
                     */
                    function f(array $form, $value): int {
                        /** @psalm-suppress MixedArrayOffset */
                        $form[$value] = ['a' => 1];
                        if ($value != 'value') {
                            unset($form['value']);
                        }
                        return count($form[$value]);
                    }
                PHP,
            ],
            'itemWrittenUnderANarrowedKeyInALoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, array<int, mixed>> $r */
                    function f(bool $b, array $r, string $k, int $i, string $s): array {
                        while ($b) {
                            $r[$k][$i] = ['offset' => 1];
                            if ($k === 'scot') {
                                $r[$k][$i]['data'] = $s;
                            }
                            $b = false;
                        }
                        return $r;
                    }
                PHP,
            ],
            'writeToAShapeInAUnionWithAnObjectUpdatesTheShape' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, string>|array{scheme?: string} $p */
                    function optionalKey($p): void {
                        $p["scheme"] = "redis";
                        /** @psalm-check-type-exact $p = ArrayAccess<string, string>|array{scheme: \'redis\'} */;
                    }

                    /** @param ArrayAccess<string, string>|array{scheme: string} $p */
                    function requiredKey($p): void {
                        $p["scheme"] = "redis";
                        /** @psalm-check-type-exact $p = ArrayAccess<string, string>|array{scheme: \'redis\'} */;
                    }

                    /** @param ArrayAccess<string, array{a?: int}>|array{k: array{a?: int}} $p */
                    function nestedKey($p): void {
                        $p["k"]["a"] = 1;
                        /** @psalm-check-type-exact $p = ArrayAccess<string, array{a?: int}>|array{k: array{a: 1}} */;
                    }

                    /** @param ArrayAccess<string, string> $p */
                    function objectOnly(ArrayAccess $p): void {
                        $p["scheme"] = "redis";
                        /** @psalm-check-type-exact $p = ArrayAccess<string, string> */;
                    }',
            ],
            'writeToAnOffsetOfATemplateBoundedByAnArrayAccessOrAShape' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<string, int>|array{a?: int}
                     * @param T $p
                     */
                    function f($p): void {
                        $p["a"] = 3;
                    }',
            ],
            'appendToATemplateBoundedByAnArrayAccessOrAList' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<string, int>|list<int>
                     * @param T $p
                     */
                    function f($p): void {
                        $p[] = 3;
                    }',
            ],
            'writeToANestedOffsetOfATemplateBoundedByAnArrayAccessOrAShape' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<string, array<string, int>>|array{a?: array<string, int>}
                     * @param T $p
                     */
                    function f($p): void {
                        $p["a"]["b"] = 1;
                    }',
            ],
            'writeToAnOffsetOfATemplateBoundedByAnArrayOrNull' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>|null
                     * @param T $p
                     */
                    function f($p): void {
                        $p["a"] = 3;
                    }',
            ],
            'nonEmptyListStaysNonEmptyAfterAConditionalWriteUnderAnUnknownKeyAndALiteralKey' => [
                'code' => '<?php
                    /** @var non-empty-list<string> $p */
                    $p = ["a"];
                    /** @var int $j */
                    $j = 0;
                    if (rand(0, 1)) {
                        $p[$j] = "x";
                        $p[1] = "y";
                    }',
                'assertions' => [
                    '$p===' => 'non-empty-array<int, string>',
                ],
            ],
            'nonEmptyListStaysNonEmptyAfterAConditionalWriteInALoop' => [
                'code' => '<?php
                    /** @var non-empty-list<string> $pieces */
                    $pieces = ["a"];
                    for ($k = 1, $count = count($pieces); $k < $count; ++$k) {
                        if (rand(0, 1)) {
                            $pieces[$k - 1] .= "x";
                            $pieces[$k] = strtoupper($pieces[$k]);
                        }
                    }',
                'assertions' => [
                    '$pieces===' => 'list{0: string, 1?: string, ...<string>}',
                ],
            ],
            'listThatMayBeEmptyStaysPossiblyEmptyAfterAConditionalWriteUnderAnUnknownKeyAndALiteralKey' => [
                'code' => '<?php
                    /** @var list<string> $q */
                    $q = [];
                    /** @var int $j */
                    $j = 0;
                    if (rand(0, 1)) {
                        $q[$j] = "x";
                        $q[1] = "y";
                    }',
                'assertions' => [
                    '$q===' => 'array{0?: string, 1?: string, ...<int, string>}',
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
            'readOfAKeyAWriteUnderOneOfSeveralKeysMayHaveLeftUnset' => [
                'code' => '<?php
                    /** @param "a"|"c" $k */
                    function f(string $k): string {
                        $a = ["a" => "1", "t" => "t"];
                        $a[$k] = "x";

                        return $a["c"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'readOfAKeyAWriteUnderATemplateKeyMayHaveLeftUnset' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"c"
                     * @param K $k
                     */
                    function f(string $k): string {
                        $a = ["a" => "1", "t" => "t"];
                        $a[$k] = "x";

                        return $a["c"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'variableSetToNullByReferenceInTheKeyOfAnArrayItem' => [
                'code' => '<?php
                    /** @param-out null $s */
                    function clear(?string &$s): int {
                        $s = null;

                        return 1;
                    }

                    function f(string $s): array {
                        $a = [];
                        $a[clear($s)] = strlen($s);

                        return $a;
                    }',
                'error_message' => 'NullArgument',
            ],
            'writeUnderANullableStringKeyGivesTheShapeAStringKey' => [
                'code' => '<?php
                    /** @param array{a: int} $a */
                    function f(array $a, ?string $k): int {
                        $a[$k] = "q";
                        return $a;
                    }',
                'error_message' => "array{a: 'q'|int, ...<string, 'q'>}' does not match",
                'error_levels' => ['PossiblyNullArrayOffset'],
            ],
            'unsetKeyOfTheLastItemOfAListIsNotAppendedTo' => [
                'code' => '<?php
                    $days = ["friday", "saturday", "monday"];
                    unset($days[2]);
                    $days[] = "sunday";
                    echo $days[2];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'unsetUnderOneOfSeveralKeysMayRemoveEach' => [
                'code' => '<?php
                    /** @param array{a: int, b: int, c: string} $x */
                    function f(array $x, bool $b): int {
                        unset($x[$b ? "a" : "b"]);
                        return $x["b"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'unsetFromADocblockArrayKeepsItsTypeFromADocblock' => [
                'code' => '<?php
                    /** @param array{a: int, b: string} $x */
                    function f($x): void {
                        unset($x["a"]);
                        if (is_array($x)) {
                            echo $x["b"];
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'unsetFromANonEmptyDocblockArrayKeepsItsTypeFromADocblock' => [
                'code' => '<?php
                    /** @param non-empty-array<string, int> $x */
                    function f($x): void {
                        unset($x["a"]);
                        if (is_array($x)) {
                            echo count($x);
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'unsetFromADocblockListKeepsItsTypeFromADocblock' => [
                'code' => '<?php
                    /** @param list{int, int} $x */
                    function f(array $x): void {
                        unset($x[1]);
                        if (array_is_list($x)) {
                            echo $x[0];
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsetOfANestedOffsetForgetsTheResultsOfCallsGivenTheArray' => [
                'code' => '<?php
                    /**
                     * @param array{k: array{x?: string}} $a
                     * @psalm-pure
                     */
                    function getX(array $a): ?string {
                        return $a["k"]["x"] ?? null;
                    }
                    /** @param array{k: array{x?: string}} $a */
                    function f(array $a): string {
                        $r = &$a;
                        if (getX($r) !== null) {
                            unset($a["k"]["x"]);
                            return getX($r);
                        }
                        return "";
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'unsetOfAStringOffsetIsInvalid' => [
                'code' => '<?php
                    function f(string $s, int $i): void {
                        unset($s[$i]);
                    }',
                'error_message' => 'InvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:31 - Cannot unset an offset of a string',
            ],
            'unsetOfALiteralStringOffsetIsInvalid' => [
                'code' => '<?php
                    $s = "abcdefghijkl";
                    unset($s[0]);',
                'error_message' => 'InvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27',
            ],
            'unsetOfAnOffsetOfAStringOrAnArrayIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param string|array<int, int> $u */
                    function f($u): void {
                        unset($u[0]);
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:31',
            ],
            'nestedWriteToAListOffsetOtherThanTheOneIsset' => [
                'code' => '<?php
                    /**
                     * @param list<array{id: int, name: string}> $list
                     * @return list<array{id: int, name: string}>
                     */
                    function renameItem(array $list, int $index, int $other, string $name): array {
                        if (isset($list[$index])) {
                            $list[$other]["name"] = $name;
                        }
                        return $list;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'nestedWriteToAListOffsetChangedAfterIsset' => [
                'code' => '<?php
                    /**
                     * @param list<array{id: int, name: string}> $list
                     * @return list<array{id: int, name: string}>
                     */
                    function renameItem(array $list, int $index, string $name): array {
                        if (isset($list[$index])) {
                            $index++;
                            $list[$index]["name"] = $name;
                        }
                        return $list;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'nestedWriteToAListOffsetUnsetAfterIsset' => [
                'code' => '<?php
                    /**
                     * @param list<array{id: int, name: string}> $list
                     * @return list<array{id: int, name: string}>
                     */
                    function renameItem(array $list, int $index, string $name): array {
                        if (isset($list[$index])) {
                            unset($list[$index]);
                            $list[$index]["name"] = $name;
                        }
                        return $list;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'nestedWriteToAListOffsetOnlyTheOuterOneIsset' => [
                'code' => '<?php
                    /**
                     * @param list<array{id: int, tags: list<array{t: string}>}> $list
                     * @return list<array{id: int, tags: list<array{t: string}>}>
                     */
                    function retag(array $list, int $i, int $j): array {
                        if (isset($list[$i])) {
                            $list[$i]["tags"][$j]["t"] = "x";
                        }
                        return $list;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'compoundAssignmentToAnItemOfAnUndefinedVariableReadsIt' => [
                'code' => '<?php
                    function f(): void {
                        $list["k"] .= "x";
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Cannot find'
                    . ' referenced variable $list',
            ],
            'typeAfterTheEllipsisOfAShapeIsAnInvalidDocblock' => [
                'code' => '<?php
                    final class LocalizedStrings {
                        /** @param array{"en-US": string, ...array<string, string>} $localized */
                        public function __construct(public array $localized) {}
                    }',
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coalesceAssignmentToAKeyMissingFromASealedShapeIsAlwaysTaken' => [
                'code' => '<?php
                    $e = ["a" => 1];
                    $e["b"] ??= 2;',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Type null for $e["b"] is never isset',
            ],
            'nestedWriteUnderAKeyThatMayBeAListedOneIsChecked' => [
                'code' => '<?php
                    /** @param array{cases: int, ...} $table */
                    function f(array $table): void {
                        $section = rand(0, 1) ? "thead" : "cases";
                        $table[$section]["height"] = 0;
                    }',
                'error_message' => 'InvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25',
            ],
            'nestedWriteUnderKeysTheMixedFallbackCannotHold' => [
                'code' => '<?php
                    /** @param array{cases: int, ...<int, mixed>} $table */
                    function f(array $table): void {
                        $section = rand(0, 1) ? "thead" : "tbody";
                        $table[$section]["height"] = 0;
                        echo $table[$section]["tr"];
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:30',
            ],
            'nestedWriteUnderAnUnlistedKeyOfAShapeWithAMixedFallback' => [
                'code' => '<?php
                    /** @param array{meta: array, ...} $payload */
                    function addId(array $payload): array {
                        $payload["other"]["id"] = "foo";

                        return $payload;
                    }',
                'error_message' => 'MixedArrayAssignment',
            ],
            'objectKeyNextToAKnownKey' => [
                'code' => '<?php
                    final class UserId {}

                    function countScores(UserId $id): int {
                        $scores = ["total" => 0, $id => 1];
                        return count($scores);
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'mixedKeyNextToAKnownKey' => [
                'code' => '<?php
                    /** @param mixed $key */
                    function countFlags($key): int {
                        $flags = ["enabled" => true, $key => false];
                        return count($flags);
                    }',
                'error_message' => 'MixedArrayOffset',
            ],
            'floatKeyNextToAKnownKey' => [
                'code' => '<?php
                    /** @return array<array-key, string> */
                    function ratios(float $ratio): array {
                        return ["unit" => "%", $ratio => "ratio"];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'nullKeyNextToAKnownKey' => [
                'code' => '<?php
                    function names(?string $name): int {
                        $names = ["id" => 1, $name => "x"];
                        return count($names);
                    }',
                'error_message' => 'PossiblyNullArrayOffset',
            ],
            'falseOrStringKeyOfAnArrayLiteralIsPossiblyInvalid' => [
                'code' => '<?php
                    function names(string|false $name): array {
                        return [$name => 1];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intOrFloatKeyOfAnArrayLiteralIsPossiblyInvalid' => [
                'code' => '<?php
                    function numbers(int|float $number): array {
                        return [$number => 1];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nullOrStringKeyOfAnArrayLiteralIsPossiblyNull' => [
                'code' => '<?php
                    function names(?string $name): array {
                        return [$name => 1];
                    }',
                'error_message' => 'PossiblyNullArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'keyOfAnArrayLiteralThatIsValidInNoPartOfItsTypeIsInvalid' => [
                'code' => '<?php
                    function names(float|false $name): array {
                        return [$name => 1];
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'keyThatIsValidInNoPartOfItsTypeNextToAKeyThatIsValidIsInvalid' => [
                'code' => '<?php
                    function f(string $s, false $f): array {
                        return [$s => 1, $f => 2];
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'numericKeyOfAnArrayLiteralIsPossiblyInvalid' => [
                'code' => '<?php
                    function f(mixed $n): array {
                        if (is_numeric($n)) {
                            return [$n => 1];
                        }

                        return [];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nestedWriteUnderAnIntOrFloatKeyIsStillReported' => [
                'code' => '<?php
                    /** @param int|float $code */
                    function f($code): void {
                        $groups = ["items" => []];
                        $groups["items"][$code]["qty"] = 1;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25',
            ],
            'trueKeyNextToAKnownKey' => [
                'code' => '<?php
                    $flags = ["id" => 1, true => "x"];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'falseKeyNextToAKnownKey' => [
                'code' => '<?php
                    $flags = ["id" => 1, false => "x"];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'knownKeyOverwrittenByAnItemWithAKeyOfUnknownValue' => [
                'code' => '<?php
                    /** @param \'min\'|\'max\' $bound */
                    function width(string $bound): int {
                        $range = ["min" => 0, "max" => 10, $bound => "n/a"];
                        return $range["max"] - $range["min"];
                    }',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'invalidArrayOffsetShowsTheFullKeyType' => [
                'code' => '<?php
                    $a = [[1] => 2];',
                'error_message' => 'Cannot create offset of type list{1}, expecting array-key',
            ],
            'writeUnderATemplateKeyMayReplaceAStringItem' => [
                'code' => '<?php
                    /**
                     * @template K of string
                     * @param K $k
                     */
                    function readBack($k): int {
                        $a = ["name" => 1];
                        $a[$k] = "v";
                        return $a["name"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'offsetUnsetInABranchAfterALoopWritingItIsPossiblyUndefined' => [
                'code' => '<?php
                    /**
                     * @param array{a?: array<string>} $t
                     */
                    function f(array $t): void {
                        $a = $t["a"] ?? [];
                        $t["a"] = [];

                        foreach ($a as $b) {
                            $t["a"][] = $b;
                        }
                        if (0 === count($t["a"])) {
                            unset($t["a"]);
                        }

                        foreach ($t["a"] as $_) {
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'otherOffsetOfAnOptionalItemWrittenUnderAnotherOffsetIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a?: array{t: int}} $x */
                    function f(array $x): int {
                        $x["a"]["y"] = 2;

                        return $x["a"]["t"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'otherOffsetOfAnItemUnderAnOptionalItemWrittenUnderAnotherOffsetIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a?: array{b: array{t: int}}} $x */
                    function f(array $x): int {
                        $x["a"]["b"]["y"] = 2;

                        return $x["a"]["b"]["t"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'otherOffsetOfAnItemWrittenUnderANullableArrayIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{x: array{k: int, z: string}}|null $a */
                    function f(?array $a): string {
                        $a["x"]["k"] = 1;

                        return $a["x"]["z"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => ['PossiblyNullArrayAssignment'],
            ],
            'nestedWriteUnderAComputedKeyDoesNotDefineTheWrittenKeyInTheOtherItems' => [
                'code' => '<?php
                    /** @param array<string, array{x: int}|array{}> $ary */
                    function f(array $ary, string $k): void {
                        $ary[$k]["a"] = 1;
                        $ary[$k]["b"] = 2;
                        if (isset($ary["other"])) {
                            echo $ary["other"]["a"];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'nestedWriteUnderTwoComputedKeysDoesNotDefineTheWrittenKeyInTheOtherItems' => [
                'code' => '<?php
                    /** @param array<string, array<string, array{x: int}|array{}>> $ary */
                    function f(array $ary, string $k, string $m): void {
                        $ary[$k][$m]["a"] = 1;
                        $ary[$k][$m]["b"] = 2;
                        if (isset($ary[$k]["other"])) {
                            echo $ary[$k]["other"]["a"];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'nestedWriteUnderAComputedKeyInALoopDoesNotDefineTheWrittenKeyInTheOtherItems' => [
                'code' => '<?php
                    /**
                     * @param array<string, array{x: int}|array{}> $ary
                     * @param list<string> $keys
                     */
                    function f(array $ary, array $keys): void {
                        foreach ($keys as $k) {
                            $ary[$k]["a"] = 1;
                            $ary[$k]["b"] = 2;
                            if (isset($ary["other"])) {
                                echo $ary["other"]["a"];
                            }
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'byReferenceArgumentUnderAKeyTheListDoesNotHaveIsNull' => [
                'code' => '<?php
                    function takesArray(array &$x): void {}

                    $l = [1];
                    takesArray($l["y"]);',
                'error_message' => 'NullArgument',
            ],
            'plainReadUnderAKeyTheListDoesNotHaveIsStillReported' => [
                'code' => '<?php
                    $l = [[1]];
                    echo $l["x"][0];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'pushWithFloatOrStringKey' => [
                'code' => '<?php
                    /**
                     * @param string|float $key
                     */
                    function f(array $arr, $key): array {
                        $arr[$key][] = 1;
                        return $arr;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'assignWithObjectOrStringKey' => [
                'code' => '<?php
                    /**
                     * @param string|DateTime $key
                     */
                    function f(array $arr, $key): array {
                        $arr[$key] = 1;
                        return $arr;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'assignWithATemplateKeyBoundedByAnObjectOrInt' => [
                'code' => '<?php
                    /**
                     * @template K of int|stdClass
                     * @param K $k
                     * @param array<int, string> $s
                     */
                    function f($k, array $s): array {
                        $s[$k] = "x";
                        return $s;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25',
            ],
            'assignWithATemplateKeyBoundedByATemplateBoundedByAnObjectOrInt' => [
                'code' => '<?php
                    /**
                     * @template K of int|stdClass
                     * @template L of K
                     * @param L $l
                     * @param array<int, string> $s
                     */
                    function f($l, array $s): array {
                        $s[$l] = "x";
                        return $s;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25',
            ],
            'assignWithAFloatOrIntKeyToANullableArray' => [
                'code' => '<?php
                    /**
                     * @param int|float $k
                     * @param ?array<int, string> $s
                     */
                    function f($k, ?array $s): array {
                        $s[$k] = "x";
                        return $s;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'literalWithATemplateKeyBoundedByAnObjectOrInt' => [
                'code' => '<?php
                    /**
                     * @template K of int|stdClass
                     * @param K $k
                     */
                    function f($k): array {
                        return [$k => 1];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'literalWithATemplateKeyBoundedByIntOrNull' => [
                'code' => '<?php
                    /**
                     * @template K of int|null
                     * @param K $k
                     */
                    function f($k): array {
                        return [$k => 1];
                    }',
                'error_message' => 'PossiblyNullArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'literalWithATemplateKeyBoundedByIntOrBool' => [
                'code' => '<?php
                    /**
                     * @template K of int|bool
                     * @param K $k
                     */
                    function f($k): array {
                        return [$k => 1];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'literalWithATemplateKeyBoundedByNumeric' => [
                'code' => '<?php
                    /**
                     * @template K of numeric
                     * @param K $k
                     */
                    function f($k): array {
                        return [$k => 1];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'readWithAnIntOrFalseOffsetOfANullableArray' => [
                'code' => '<?php
                    /**
                     * @param int|false $k
                     * @param ?array<int, string> $s
                     */
                    function f($k, ?array $s): ?string {
                        return $s[$k];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
                'error_levels' => ['PossiblyNullArrayAccess'],
            ],
            'writeWithAnIntOrFalseOffsetToANullableArray' => [
                'code' => '<?php
                    /**
                     * @param int|false $k
                     * @param ?array<int, string> $s
                     */
                    function f($k, ?array $s): array {
                        $s[$k] = "x";
                        return $s;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'writeWithATemplateOffsetBoundedByIntOrFalse' => [
                'code' => '<?php
                    /**
                     * @template K of int|false
                     * @param K $k
                     * @param array<int, string> $s
                     */
                    function f($k, array $s): array {
                        $s[$k] = "x";
                        return $s;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25',
            ],
            'readWithABoolOffsetOfANullableArray' => [
                'code' => '<?php
                    /**
                     * @param ?array<int, string> $s
                     */
                    function f(bool $b, ?array $s): ?string {
                        return $s[$b];
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32',
                'error_levels' => ['PossiblyNullArrayAccess'],
            ],
            'coalescedReadWithABoolOffsetOfANullableArray' => [
                'code' => '<?php
                    /**
                     * @param ?array<int, string> $s
                     */
                    function f(bool $b, ?array $s): string {
                        return $s[$b] ?? "d";
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32',
            ],
            'issetWithABoolOffsetOfANullableArray' => [
                'code' => '<?php
                    /**
                     * @param ?array<int, string> $s
                     */
                    function f(bool $b, ?array $s): bool {
                        return isset($s[$b]);
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:38',
            ],
            'assignWithFloatOrStringKey' => [
                'code' => '<?php
                    /**
                     * @param string|float $key
                     */
                    function f(array $arr, $key): array {
                        $arr[$key] = 1;
                        return $arr;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'assignedOffsetKeepsWhatIsKnownUnderAnotherLiteralKey' => [
                'code' => '<?php
                    function f(array $a): void {
                        if (!empty($a["x"]["p"])) {
                            return;
                        }
                        $a["y"] = [];
                        if (!empty($a["x"]["p"])) {
                            return;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7',
            ],
            'undefinedOuterOffsetOfNestedAssignmentUnderMixed' => [
                'code' => '<?php
                    /**
                     * @param mixed $m
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f($m): void {
                        $m[$k]["a"]["b"] = 1;
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'undefinedInnerOffsetOfNestedAssignmentUnderMixed' => [
                'code' => '<?php
                    /**
                     * @param mixed $m
                     * @psalm-suppress MixedArrayAccess
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f($m): void {
                        $m["a"]["b"][$k] = 1;
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'nullableObjectWrittenThroughUnderMixed' => [
                'code' => '<?php
                    /**
                     * @param mixed $m
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f($m, ?ArrayObject $o): int {
                        $m["a"] = ["b" => $o];
                        $m["a"]["b"]["c"] = 1;
                        return $m["a"]["b"]->count();
                    }',
                'error_message' => 'PossiblyInvalidMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:46',
            ],
            'methodCallAfterAWriteIntoANullableArrayAccessObject' => [
                'code' => '<?php
                    /** @param ArrayObject<string, string>|null $r */
                    function f(?ArrayObject $r): int {
                        $r["x"] = "y";
                        return $r->count();
                    }',
                'error_message' => 'PossiblyInvalidMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
            ],
            'objectKeyWrittenIntoTheNullPartOfAnArrayAccessObject' => [
                'code' => '<?php
                    /** @param WeakMap<stdClass, int>|null $w */
                    function f(?WeakMap $w, stdClass $k): void {
                        $w[$k] = 1;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectKeyOfATemplateWrittenIntoTheNullPartOfAnArrayAccessObject' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param SplObjectStorage<T, int>|null $s
                     * @param T $k
                     */
                    function f(?SplObjectStorage $s, object $k): void {
                        $s[$k] = 1;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25',
            ],
            'objectKeyWrittenIntoTheArrayPartOfAnArrayAccessObject' => [
                'code' => '<?php
                    /** @param array<string, int>|SplObjectStorage<object, int> $s */
                    function f($s, stdClass $k): void {
                        $s[$k] = 1;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'objectKeyWrittenIntoANullableSimpleXmlElement' => [
                'code' => '<?php
                    function f(?SimpleXMLElement $x, stdClass $k): void {
                        $x[$k] = "a";
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'objectKeyWrittenIntoANullableArray' => [
                'code' => '<?php
                    /** @param array<string, int>|null $a */
                    function f(?array $a, stdClass $k): void {
                        $a[$k] = 1;
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'writeIntoANullableArrayAccessObjectProperty' => [
                'code' => '<?php
                    final class A {
                        /** @var ArrayObject<string, int>|null */
                        public ?ArrayObject $p = null;

                        public function w(): void {
                            $this->p["x"] = 1;
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
            ],
            'writeIntoAnOptionalArrayAccessItemOfAPropertyMayMakeAnArrayOfIt' => [
                'code' => '<?php
                    final class A {
                        /** @var array{x?: ArrayObject<int, int>} */
                        public array $q = [];

                        public function w(): void {
                            $this->q["x"][1] = 1;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'missingKeyReadAfterNestedAssignmentUnderMixed' => [
                'code' => '<?php
                    /**
                     * @param mixed $element
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f(&$element): void {
                        $element["upload"] = ["#name" => "n", "#type" => "file"];
                        $element["upload"]["#attached"]["ds"] = "y";
                        echo $element["upload"]["#missing"];
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:30 - Cannot access value on variable $element[\'upload\'] using offset value of \'#missing\', expecting \'#name\', \'#type\' or \'#attached',
            ],
            'possiblyInvalidArrayOffsetWhenAssigningInALoop' => [
                'code' => '<?php
                    /**
                     * @param array<array|int|string> $arg
                     */
                    function foo($arg): array {
                        $new = [];
                        foreach ($arg as $element) {
                            $new[$element] = rand(0, 10);
                        }

                        return $new;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'possiblyInvalidArrayOffsetWhenAssigningToAnEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param array|int|string $key
                     */
                    function foo($key): array {
                        $new = [];
                        $new[$key] = 1;

                        return $new;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - '
                    . 'Cannot access value on variable $new using a array<array-key, mixed>|int|string offset',
            ],
            'possiblyInvalidArrayOffsetWhenAssigningToANonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $arr
                     * @param array|int|string $key
                     */
                    function foo(array $arr, $key): array {
                        $arr[$key] = 1;

                        return $arr;
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - '
                    . 'Cannot access value on variable $arr using a array<array-key, mixed>|int|string offset',
            ],
            'invalidArrayOffsetWhenAssigningToANonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $arr
                     * @param array $key
                     */
                    function foo(array $arr, array $key): array {
                        $arr[$key] = 1;

                        return $arr;
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - '
                    . 'Cannot access value on variable $arr using a array<array-key, mixed> offset',
            ],
            'assignToTheItemOfAnArrayAFunctionReturnsByValue' => [
                'code' => '<?php
                    function getArray(array $what): array {
                        return $what;
                    }

                    $f = [];
                    getArray($f)[] = "foobar";',
                'error_message' => 'InvalidArrayAssignment',
            ],
            'assignToNestedKeyOfListWithUnrelatedKeyIsNotAList' => [
                'code' => '<?php
                    /**
                     * @param list<array{name: string}> $list
                     * @return list<array{name: string}>
                     */
                    function setName(array $list, int $key): array {
                        $list[$key]["name"] = "baz";

                        return $list;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfAnotherNestedList' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            $rows[$x][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfANestedListAfterItsKeyChanged' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            $k = $x;
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfANestedListAfterItsIntKeyWasIncremented' => [
                'code' => '<?php
                    /**
                     * @param array<int, list<int>> $rows
                     * @return array<int, list<int>>
                     */
                    function f(array $rows, int $k): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            $k++;
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfANestedListAfterTheOuterArrayWasReplaced' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            $rows = ["a" => [1]];
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfANestedListAfterItWasReplaced' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            $rows[$k] = [1];
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfANestedListAfterAnItemThatMayBeItWasReplaced' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            $rows[$x] = [1];
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfANestedListAfterItShrank' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            array_pop($rows[$k]);
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheCountMinusOneOfAListThatMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $rows[count($rows) - 1] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32',
            ],
            'writeUnderTheCountMinusTwoOfAListThatMayHaveOneItem' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $rows[count($rows) - 2] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32',
            ],
            'writeUnderTheCountOfAListPlusOne' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $rows[count($rows) + 1] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32',
            ],
            'writeUnderTheCountOfAnotherListMinusOne' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @param non-empty-list<int> $other
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, array $other): array {
                        $rows[count($other) - 1] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'writeUnderTheCountMinusOneOfAListThatShrankSince' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $last = count($rows) - 1;
                        array_pop($rows);
                        $rows[$last] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
            ],
            'writeAtTheCountOfAListTakenIntoAVariableAfterTheListWasReplaced' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        $rows = array_slice($rows, 1);
                        $rows[$n] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
            ],
            'writeAtTheCountOfAListPropertyTakenIntoAVariableAfterACallResetIt' => [
                'code' => '<?php
                    final class Test {
                        /** @var list<int> */
                        public array $list = [];

                        public function add(int $v): void {
                            $n = count($this->list);
                            $this->reset();
                            $this->list[$n] = $v;
                        }

                        public function reset(): void {
                            $this->list = [];
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29',
            ],
            'writeAtTheCountOfAnotherListTakenIntoAVariable' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @param list<int> $other
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, array $other): array {
                        $n = count($other);
                        $rows[$n] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
            ],
            'writeAtTheCountOfEitherOfTwoListsTakenIntoAVariable' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @param list<int> $other
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, array $other, bool $c): array {
                        $n = $c ? count($rows) : count($other);
                        $rows[$n] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
            ],
            'writeAtTheCountOfAListTakenBeforeAnAppend' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        $rows[] = 1;
                        $rows[$n] = 2;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
            ],
            'writeAtTheCountOfAListCapturedByAClosure' => [
                'code' => '<?php
                    final class Rows {
                        /** @var list<int> */
                        public array $list = [];

                        public function deferred(): Closure {
                            $n = count($this->list);
                            return function () use ($n): void {
                                $this->list[$n] = 1;
                            };
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33',
            ],
            'writeAtAKeyOfAListCapturedByAClosure' => [
                'code' => '<?php
                    final class Rows {
                        /** @var list<int> */
                        public array $list = [];

                        public function deferred(): Closure {
                            $last = array_key_last($this->list);
                            if ($last === null) {
                                return function (): void {};
                            }
                            return function () use ($last): void {
                                $this->list[$last] = 1;
                            };
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:33',
            ],
            'writeAtTheCountsOfListsAClosureReturns' => [
                'code' => '<?php
                    /**
                     * @param list<list<int>> $rows
                     * @param list<int> $row
                     * @return list<int>
                     */
                    function f(array $rows, array $row): array {
                        $counts = array_map(fn(array $row): int => count($row), $rows);
                        foreach ($counts as $c) {
                            $row[$c] = 1;
                        }
                        return $row;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
            ],
            'writeAtTheCountOfAListAfterANestedWriteThatMayAddAnItem' => [
                'code' => '<?php
                    /**
                     * @param list<list<int>> $rows
                     * @return list<list<int>>
                     */
                    function f(array $rows, int $i): array {
                        $n = count($rows);
                        $rows[$i][] = 1;
                        $rows[$n] = [];
                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'writeAtTheCountOfAListAfterArrayPop' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        array_pop($rows);
                        $rows[$n] = 1;
                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'writeAtTheCountOfAListAfterAppendsInALoop' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        for ($i = 0; $i < 3; $i++) {
                            $rows[] = $i;
                        }
                        $rows[$n] = 1;
                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
            ],
            'writeAtTheCountOfAListTakenBeforeAnAppendThroughAReference' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $r = &$rows;
                        $n = count($rows);
                        $r[] = 1;
                        $rows[$n] = 2;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
            ],
            'writeAtTheRecursiveCountOfAListTakenIntoAVariable' => [
                'code' => '<?php
                    /**
                     * @param list<list<int>> $rows
                     * @return non-empty-list<list<int>>
                     */
                    function f(array $rows): array {
                        $n = count($rows, COUNT_RECURSIVE);
                        $rows[$n] = [];

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'writeAtTheCountOfAListTakenIntoAVariableAndIncremented' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        $n++;
                        $rows[$n] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
            ],
            'writeAtTheCountOfAListTakenBeforeAnAppendInABranch' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, bool $c): array {
                        $n = count($rows);
                        if ($c) {
                            $rows[] = 1;
                        }
                        $rows[$n] = 2;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
            ],
            'writeAtTheCountOfAListIncrementedInTheKey' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $n = count($rows);
                        $rows[++$n] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'writeUnderAVariableHoldingTheCountMinusOneOfAListThatMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $last = count($rows) - 1;
                        $rows[$last] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'writeUnderTheCountMinusOneCheckedNotNegativeOfAListThatShrankSince' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $last = count($rows) - 1;
                        if ($last >= 0) {
                            array_pop($rows);
                            $rows[$last] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
            ],
            'writeUnderTheCountMinusOneCheckedNotNegativeOfAnotherList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @param list<int> $other
                     * @return list<int>
                     */
                    function f(array $rows, array $other): array {
                        $last = count($other) - 1;
                        if ($last >= 0) {
                            $rows[$last] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
            ],
            'writeUnderTheRecursiveCountOfAListMinusOne' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<list<int>> $rows
                     * @return non-empty-list<list<int>>
                     */
                    function f(array $rows): array {
                        $rows[count($rows, COUNT_RECURSIVE) - 1] = [];

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32',
            ],
            'writeUnderTheCountOfTheListUnpackedFromAnotherMinusOne' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<list<int>>
                     */
                    function f(array $rows): array {
                        $args = [$rows];
                        $args[count(...$args) - 1] = [];

                        return $args;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'writeUnderTheResultOfANamespacedCountFunctionMinusOne' => [
                'code' => '<?php
                    namespace Foo;

                    /** @return int<1, max> */
                    function count(array $a): int {
                        return \count($a) + 5;
                    }

                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $rows[count($rows) - 1] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:32',
            ],
            'writeUnderTheForeachKeysOfANestedListAfterItWasUnset' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            unset($rows[$k]);
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListTakenInABranchAfterItsKeyChanged' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (isset($rows[$k])) {
                            $i = array_key_last($rows[$k]);
                        } else {
                            return [];
                        }
                        $k = $x;
                        $rows[$k][$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListAfterItsKeyWasPassedByReference' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k): array {
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            change($k);
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }

                    function change(string &$k): void {
                        $k .= "a";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyLeftByTheForeachOverANestedListOfAnOuterForeach' => [
                'code' => '<?php
                    /**
                     * @param list<list<int>> $rows
                     * @return list<list<int>>
                     */
                    function f(array $rows): array {
                        $j = 5;
                        foreach ($rows as $i => $_) {
                            foreach ($rows[$i] as $j => $_) {
                            }
                            $rows[$i][$j] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyLeftByAForeachThatMayNotRun' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $i = 5;
                        foreach ($rows as $i => $_) {
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfAListUnderAKeyThatMayBeReplaced' => [
                'code' => '<?php
                    /**
                     * @param array<int, list<int>> $rows
                     * @param array<string, int> $keys
                     * @return array<int, list<int>>
                     */
                    function f(array $rows, array $keys, string $x): array {
                        if (isset($keys["a"], $rows[$keys["a"]])) {
                            foreach ($rows[$keys["a"]] as $i => $_) {
                                $keys[$x] = 7;
                                $rows[$keys["a"]][$i] = 1;
                            }
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListReplacedAtTheEndOfALoop' => [
                'code' => '<?php
                    /**
                     * @param list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        foreach ($rows as $i => $_) {
                            $rows[$i] = 1;
                            if (rand(0, 1)) {
                                $rows = [1];
                            }
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListAfterItsKeyChangedAtTheEndOfALoop' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        while (rand(0, 1)) {
                            $rows[$k][$i] = 1;
                            $k = $x;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListAfterItsKeyChangedBeforeAContinue' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        while (rand(0, 1)) {
                            $rows[$k][$i] = 1;
                            if (rand(0, 1)) {
                                $k = $x;
                                continue;
                            }
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListAfterItsKeyChangedBeforeAContinueOutOfASwitch' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        while (rand(0, 1)) {
                            $rows[$k][$i] = 1;
                            switch (rand(0, 1)) {
                                case 1:
                                    $k = $x;
                                    continue 2;
                                default:
                                    echo "a";
                            }
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListTakenInAConditionAfterItsKeyChanged' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (isset($rows[$k]) && ($i = array_key_last($rows[$k])) !== null) {
                            $k = $x;
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListAfterItsKeyMayHaveChangedInACondition' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        if (rand(0, 1) && ($k = $x) !== "") {
                            echo "a";
                        }
                        $rows[$k][$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListInTheBodyOfAConditionThatChangedItsKey' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        if (rand(0, 1) && ($k = $x) !== "") {
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListAfterItsKeyChangedForOneItem' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        if ($i === 0) {
                            $k = $x;
                        }
                        $rows[$k][$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListThatReplacedTheOneItIsUnder' => [
                'code' => '<?php
                    /**
                     * @param array<int, list<int>> $rows
                     * @return array<int, list<int>>
                     */
                    function f(array $rows, int $i): array {
                        foreach ($rows[$i] ?? [] as $i => $_) {
                            $rows[$i][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListAfterItsKeyChangedThroughAReference' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        $r = &$k;
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        $r = $x;
                        $rows[$k][$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListReplacedThroughAReference' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<non-empty-list<int>> $rows
                     * @return non-empty-list<non-empty-list<int>>
                     */
                    function f(array $rows): array {
                        $r = &$rows[0];
                        $i = array_key_last($rows[0]);
                        $r = [1];
                        $rows[0][$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyLeftByTheForeachesOverSeveralNestedLists' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<non-empty-list<int>> $rows
                     * @return non-empty-list<non-empty-list<int>>
                     */
                    function f(array $rows): array {
                        foreach ($rows as $i => $_) {
                            if (rand(0, 1)) {
                                continue;
                            }
                            foreach ($rows[$i] as $j => $_) {
                            }
                        }
                        if (isset($j)) {
                            $rows[$i][$j] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAReplacedListMaybeTakenAgain' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        if (rand(0, 1)) {
                            $rows = [1];
                            if (rand(0, 1)) {
                                $i = array_key_last($rows);
                            }
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListReplacedInALoopMaybeTakenAgain' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        while (rand(0, 1)) {
                            $rows = [1];
                            if (rand(0, 1)) {
                                $i = array_key_last($rows);
                            }
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListTakenAgainOnlyBeforeABreak' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        foreach ([1, 2] as $_) {
                            $rows = [1];
                            if (rand(0, 1)) {
                                $i = array_key_last($rows);
                                break;
                            }
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListTakenAgainOnlyAfterABreak' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        while (rand(0, 1)) {
                            $rows = [1];
                            if (rand(0, 1)) {
                                break;
                            }
                            $i = array_key_last($rows);
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListTakenAgainOnlyAfterABreakOutOfASwitch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        switch (rand(0, 2)) {
                            case 1:
                                $rows = [1];
                                if (rand(0, 1)) {
                                    break;
                                }
                                $i = array_key_last($rows);
                                break;
                            default:
                                echo "a";
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListTakenAgainOnlyAfterAContinue' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        while (rand(0, 1)) {
                            $rows[$i] = 1;
                            if (rand(0, 1)) {
                                return $rows;
                            }
                            $rows = [1];
                            if (rand(0, 1)) {
                                continue;
                            }
                            $i = array_key_last($rows);
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListReplacedWithAnotherIntInABranch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, array $other): array {
                        $i = array_key_last($rows);
                        if ($other !== []) {
                            $i = count($other);
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfAListCollectedInAnArrayAfterItWasReplaced' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $keys = [];
                        foreach ($rows as $i => $_) {
                            $keys[] = $i;
                        }
                        $rows = [1];
                        foreach ($keys as $i) {
                            $rows[$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfAListCollectedInAnArrayAfterItWasReplacedInABranch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $keys = [];
                        foreach ($rows as $i => $_) {
                            $keys[] = $i;
                        }
                        if (rand(0, 1)) {
                            $rows = [1];
                        }
                        foreach ($keys as $i) {
                            $rows[$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListKeptInAShapeAfterItWasReplaced' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $keys = ["last" => array_key_last($rows)];
                        $rows = [1];
                        $rows[$keys["last"]] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderAnIntComparedWithTheKeyOfAReplacedList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @param int<0, max> $n
                     * @return list<int>
                     */
                    function f(array $rows, int $n): array {
                        $i = array_key_last($rows);
                        $same = $n === $i;
                        $rows = [1];
                        if ($same) {
                            $rows[$n] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderAnIntComparedWithTheKeyOfAListReplacedInABranch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @param int<0, max> $n
                     * @return list<int>
                     */
                    function f(array $rows, int $n): array {
                        $i = array_key_last($rows);
                        $same = $n === $i;
                        if (rand(0, 1)) {
                            $rows = [1];
                        }
                        if ($same) {
                            $rows[$n] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderAnIntComparedWithTheKeyOfAListReplacedInACatch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @param int<0, max> $n
                     * @return list<int>
                     */
                    function f(array $rows, int $n): array {
                        $i = array_key_last($rows);
                        $same = $n === $i;
                        try {
                            echo random_int(0, 1);
                        } catch (Exception $e) {
                            $rows = [1];
                        }
                        if ($same) {
                            $rows[$n] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderAnIntComparedWithTheKeyOfAListReplacedInATry' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @param int<0, max> $n
                     * @return list<int>
                     */
                    function f(array $rows, int $n): array {
                        $i = array_key_last($rows);
                        $same = $n === $i;
                        try {
                            $rows = [random_int(0, 1)];
                        } catch (Exception $e) {
                            echo 1;
                        }
                        if ($same) {
                            $rows[$n] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderAnIntComparedWithTheKeyOfAListReplacedInALoop' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @param int<0, max> $n
                     * @return list<int>
                     */
                    function f(array $rows, int $n): array {
                        $i = array_key_last($rows);
                        $same = $n === $i;
                        foreach ([1, 2] as $_) {
                            $rows = [1];
                        }
                        if ($same) {
                            $rows[$n] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListMaybeTakenAgainAfterItsKeyChanged' => [
                'code' => '<?php
                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        while (rand(0, 1)) {
                            $rows[$k][$i] = 1;
                            $k = $x;
                            if (rand(0, 1) && isset($rows[$k])) {
                                $i = array_key_last($rows[$k]);
                            }
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAReplacedListTakenBeforeAContinue' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, int $n): array {
                        do {
                            if ($n > 1) {
                                $i = array_key_last($rows);
                                continue;
                            }
                            return $rows;
                        } while (rand(0, 1));
                        $rows = [1];
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAReplacedListTakenBeforeABreakOutOfASwitch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, int $n): array {
                        switch ($n) {
                            case 1:
                                if (rand(0, 1)) {
                                    $i = array_key_last($rows);
                                    break;
                                }
                                return $rows;
                            default:
                                return $rows;
                        }
                        $rows = [1];
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAReplacedListTakenInACatch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return non-empty-list<int>
                     */
                    function f(array $rows, int $n): array {
                        try {
                            echo intdiv(1, $n);
                            return $rows;
                        } catch (ArithmeticError $e) {
                            $i = array_key_last($rows);
                        }
                        $rows = [1];
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfANestedListChangedByReferenceInABranch' => [
                'code' => '<?php
                    /** @param-out int<0, max> $i */
                    function change(int &$i): void {
                        $i = 7;
                    }

                    /**
                     * @param array<string, non-empty-list<int>> $rows
                     * @return array<string, non-empty-list<int>>
                     */
                    function f(array $rows, string $k): array {
                        if (!isset($rows[$k])) {
                            return $rows;
                        }
                        $i = array_key_last($rows[$k]);
                        if (rand(0, 1)) {
                            change($i);
                        }
                        $rows[$k][$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeyOfAListChangedByAClosureInABranch' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $rows
                     * @return list<int>
                     */
                    function f(array $rows): array {
                        $i = array_key_last($rows);
                        $change = function () use (&$i, $rows): void {
                            $i = count($rows);
                        };
                        if (rand(0, 1)) {
                            $change();
                        }
                        $rows[$i] = 1;

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheForeachKeysOfANestedListAfterAClosureChangedItsKey' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k, string $x): array {
                        $change = function () use (&$k, $x): void {
                            $k = $x;
                        };
                        foreach ($rows[$k] ?? [] as $i => $_) {
                            $change();
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeUnderTheKeysOfTheWrongCoalesceOperand' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $rows
                     * @return array<string, list<int>>
                     */
                    function f(array $rows, string $k): array {
                        foreach ($rows[$k] ?? [1, 2] as $i => $_) {
                            $rows[$k][$i] = 1;
                        }

                        return $rows;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'arrayKeyOfAnIgnoredNullableReturnDoesNotHideAnotherNullableKey' => [
                'code' => '<?php
                    class TestModel
                    {
                        /** @psalm-ignore-nullable-return */
                        public function getName(): ?string
                        {
                            return mt_rand(1, 100) > 1 ? "foo" : null;
                        }
                    }

                    function f(TestModel $model, ?string $key): array
                    {
                        return [$model->getName() => 1, $key => 2];
                    }',
                'error_message' => 'PossiblyNullArrayOffset',
            ],
            'arrayKeyOfANullableReturnIsInvalid' => [
                'code' => '<?php
                    class TestModel
                    {
                        public function getName(): ?string
                        {
                            return mt_rand(1, 100) > 1 ? "foo" : null;
                        }
                    }

                    $model = new TestModel();
                    $a = [$model->getName() => 1];',
                'error_message' => 'PossiblyNullArrayOffset',
            ],
            'arrayUnionOfAnItemDoesNotAddTheKeysToTheArray' => [
                'code' => '<?php
                    /** @param array{db: array{host: string}} $config */
                    function f(array $config): void {
                        $db = $config["db"] + ["port" => 3306];
                        echo $db["port"];
                        echo $config["db"]["port"];
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:30',
            ],
            'templateBoundedByDecimalIntStringIsNotItsKeyType' => [
                'code' => '<?php
                    /**
                     * @template T of decimal-int-string
                     * @param array<T, string> $a
                     * @return T|null
                     */
                    function firstKey(array $a): ?string {
                        foreach ($a as $k => $_) {
                            return $k;
                        }
                        return null;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'decimalIntLiteralIsNotNonDecimalIntString' => [
                'code' => '<?php
                    /** @param non-decimal-int-string $n */
                    function f(string $n): void {
                        if ($n === "12") {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'nonCanonicalLiteralIsNotDecimalIntString' => [
                'code' => '<?php
                    /** @param decimal-int-string $d */
                    function f(string $d): void {}

                    f("012");',
                'error_message' => 'InvalidArgument',
            ],
            'numericStringKeyIsNotAlwaysAString' => [
                'code' => '<?php
                    declare(strict_types=1);

                    function takesString(string $s): void {}

                    /** @param numeric-string $n */
                    function f(string $n): void {
                        $a = [$n => 1];
                        foreach ($a as $k => $_) {
                            takesString($k);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'castOfANonDecimalIntStringKeyIsRedundant' => [
                'code' => '<?php
                    /** @param array<non-decimal-int-string, int> $a */
                    function f(array $a): void {
                        foreach ($a as $k => $_) {
                            echo (string) $k;
                        }
                    }',
                'error_message' => 'RedundantCastGivenDocblockType',
            ],
            'castOfAClassStringKeyIsRedundant' => [
                'code' => '<?php
                    /** @param array<class-string, int> $a */
                    function f(array $a): void {
                        foreach ($a as $k => $_) {
                            echo (string) $k;
                        }
                    }',
                'error_message' => 'RedundantCastGivenDocblockType',
            ],
            'castOfAKeyThatIsNoIntIsRedundant' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        foreach ($a as $k => $_) {
                            if (!is_int($k)) {
                                echo (string) $k;
                            }
                        }
                    }',
                'error_message' => 'RedundantCastGivenDocblockType',
            ],
            'castOfAKeyCheckedToBeAStringIsRedundant' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        foreach ($a as $k => $_) {
                            if (is_string($k)) {
                                echo (string) $k;
                            }
                        }
                    }',
                'error_message' => 'RedundantCast',
            ],
            'castOfACastKeyIsRedundant' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        foreach ($a as $k => $_) {
                            $s = (string) $k;
                            echo (string) $s;
                        }
                    }',
                'error_message' => 'RedundantCastGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'stringKeyIsNeverABool' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        foreach ($a as $k => $_) {
                            echo is_bool($k) ? 1 : 2;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'castOfAStringParamGivenKeysIsRedundant' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        array_map(static function (string $k): void { echo (string) $k; }, array_keys($a));
                    }',
                'error_message' => 'RedundantCastGivenDocblockType',
            ],
            'castOfANullableStringParamGivenKeysIsRedundant' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        array_map(static function (?string $k): void { echo (string) $k; }, array_keys($a));
                    }',
                'error_message' => 'RedundantCastGivenDocblockType',
            ],
            'castOfAStringValueGivenToAParamThatAcceptsIntsIsRedundant' => [
                'code' => '<?php
                    /** @param list<string> $a */
                    function f(array $a): void {
                        array_map(static function (int|string $v): void { echo (string) $v; }, $a);
                    }',
                'error_message' => 'RedundantCastGivenDocblockType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'intKeyOfAnArrayWithStringKeysIsNotAString' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        foreach ($a as $k => $_) {
                            if (is_int($k)) {
                                takesString($k);
                            }
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'stringKeyOfAGeneratorGivenToATemplatedIterableIsNoInt' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @param iterable<K, mixed> $values
                     * @return list<K>
                     */
                    function keysOf(iterable $values): array {
                        $keys = [];
                        foreach ($values as $k => $_) {
                            $keys[] = $k;
                        }
                        return $keys;
                    }

                    /** @param Generator<string, int> $generator */
                    function f(Generator $generator): void {
                        foreach (keysOf($generator) as $k) {
                            echo is_int($k) ? 1 : 2;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'stringKeyCheckedForItsTypeMayBeAnIntAfterTheCheck' => [
                'code' => '<?php
                    function takesString(string $s): void {
                        echo $s;
                    }

                    /** @param array<string, int> $a */
                    function check(array $a): void {
                        foreach ($a as $k => $_) {
                            if (is_string($k) && $k !== "") {
                                echo $k;
                            }

                            takesString($k);
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'numericStringTemplateKeyIsNotAlwaysAString' => [
                'code' => '<?php
                    declare(strict_types=1);

                    function takesString(string $s): void {}

                    /**
                     * @template T of numeric-string
                     * @param array<T, int> $a
                     */
                    function f(array $a): void {
                        foreach ($a as $k => $_) {
                            takesString($k);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'numericStringKeyedArrayIsNotAnIterableOfNumericStrings' => [
                'code' => '<?php
                    /** @param iterable<numeric-string, int> $i */
                    function takesNumericKeys(iterable $i): void {}

                    /** @param array<numeric-string, int> $a */
                    function f(array $a): void {
                        takesNumericKeys($a);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'numericStringDocblockKeyIsNotAlwaysAString' => [
                'code' => '<?php
                    /** @param array<numeric-string, int> $a */
                    function f(array $a): string {
                        foreach ($a as $k => $_) {
                            return $k;
                        }
                        return "";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unknownKeyAssignmentForgetsTheSameOffsetUnderAnyParent' => [
                'code' => '<?php
                    /** @param array<string, array<string, int|string>> $a */
                    function f(array $a, string $k): int {
                        $a["any"]["x"] = 5;
                        $a[$k]["x"] = "s";
                        return $a["any"]["x"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'literalKeyAssignmentForgetsTheOffsetsOfAnUnknownParentItMayBe' => [
                'code' => '<?php
                    /** @param array<string, array<string, int|string>> $a */
                    function f(array $a, string $k): int {
                        $a[$k]["x"] = 5;
                        $a["y"]["x"] = "s";
                        return $a[$k]["x"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'closureParamIsNotTheVariableOfTheSameNameInAKey' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, string> $a
                     * @param array{k: string} $d
                     */
                    function f(array $a, array $d): void {
                        $a[$d['k']] = 'x';
                        /**
                         * @param array{k: string} $d
                         * @return non-empty-string
                         */
                        $_f = function (array $d) use ($a): string {
                            return $a[$d['k']];
                        };
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:16',
            ],
            'twoKeysThatAreArrayItemsMayDiffer' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a: string, b: string} $def
                     */
                    function f(array $def): string {
                        $hooks = ['z' => ['file' => 'z']];
                        $hooks[$def['a']] = ['path' => 'd'];
                        $hooks[$def['b']] = ['file' => 'f'];
                        return $hooks[$def['a']]['path'];
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:12'
                    . ' - Possibly undefined array key $hooks[$def[\'a\']][\'path\'] on array',
            ],
            'literalKeyAssignmentForgetsTheItemUnderTheKeyItWrites' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a: string} $def
                     */
                    function f(array $def, string $s): string {
                        $hooks = ['z' => ['file' => 'z']];
                        $hooks[$def['a']] = ['file' => 'f', 'path' => 'd'];
                        $def['a'] = $s;
                        return $hooks[$def['a']]['path'];
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:12'
                    . ' - Possibly undefined array key $hooks[$def[\'a\']][\'path\'] on array',
            ],
            'unknownKeyAssignmentForgetsTheItemUnderTheKeyItMayWrite' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, string> $def
                     */
                    function f(array $def, string $k, string $s): string {
                        $hooks = ['z' => ['file' => 'z']];
                        $hooks[$def['a']] = ['file' => 'f', 'path' => 'd'];
                        $def[$k] = $s;
                        return $hooks[$def['a']]['path'];
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:12'
                    . ' - Possibly undefined array key $hooks[$def[\'a\']][\'path\'] on array',
            ],
            'nestedUnknownKeyAssignmentForgetsTheItemUnderTheKeyItMayWrite' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{l: array<string, string>} $def
                     */
                    function f(array $def, string $k, string $s): string {
                        $hooks = ['z' => ['file' => 'z']];
                        $hooks[$def['l']['a']] = ['file' => 'f', 'path' => 'd'];
                        $def['l'][$k] = $s;
                        return $hooks[$def['l']['a']]['path'];
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:12'
                    . ' - Possibly undefined array key $hooks[$def[\'l\'][\'a\']][\'path\'] on array',
            ],
            'writeThroughAReferenceForgetsTheItemUnderAKeyTakenFromTheArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, array{path?: string}> $a
                     * @param array{k: string} $d
                     */
                    function f(array $a, array $d): string {
                        $r = &$d;
                        $a[$d["k"]] = ["path" => "x"];
                        $r["k"] = "y";
                        return $a[$d["k"]]["path"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'writeToAnArrayForgetsTheItemUnderAKeyTakenFromAReferenceToItsItem' => [
                'code' => '<?php
                    /**
                     * @param array<string, array{path?: string}> $a
                     * @param array{l: array{k: string}} $d
                     */
                    function f(array $a, array $d): string {
                        $r = &$d["l"];
                        $a[$r["k"]] = ["path" => "x"];
                        $d["l"]["k"] = "y";
                        return $a[$r["k"]]["path"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'arrayAssignmentForgetsTheItemUnderAKeyTakenFromIt' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a: string} $def
                     * @param array{a: string} $other
                     */
                    function f(array $def, array $other): string {
                        $hooks = ['z' => ['file' => 'z']];
                        $hooks[$def['a']] = ['file' => 'f', 'path' => 'd'];
                        $def = $other;
                        return $hooks[$def['a']]['path'];
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:12'
                    . ' - Possibly undefined array key $hooks[$def[\'a\']][\'path\'] on array',
            ],
            'itemUnderAKeyTakenFromAnArrayAccessIsNotRemembered' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param ArrayAccess<string, string> $def
                     */
                    function f(ArrayAccess $def): string {
                        $hooks = ['z' => ['file' => 'z']];
                        $hooks[(string) $def['a']] = ['file' => 'f'];
                        $hooks[$def['a']] = ['file' => 'f', 'path' => 'd'];
                        return $hooks[$def['a']]['path'];
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:12'
                    . ' - Possibly undefined array key $hooks[$def[\'a\']][\'path\'] on array',
                'error_levels' => ['PossiblyNullArrayOffset'],
            ],
            'offsetWriteOfAComputedKeyForgetsWhatWasKnownOfTheItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param ArrayAccess<string, int|string> $d */
                    function f(ArrayAccess $d, string $k): void {
                        if (is_string($d["a"])) {
                            $d->offsetSet($k, 1);
                            echo strlen($d["a"]);
                        }
                    }
                    PHP,
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignmentUnderAKeyTakenFromTheSameArrayMayChangeThatKey' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, string> $a
                     * @return non-empty-string
                     */
                    function f(array $a): string {
                        $a[$a['k']] = 'z';
                        return $a[$a['k']];
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:12',
            ],
            'possiblyUndefinedKeyUnderAFunctionCallIsNamedInTheMessage' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, array{path?: string}> $a */
                    function f(array $a, string $k): ?string {
                        return $a[strrev($k)]['path'];
                    }
                    PHP,
                'error_message' => 'Possibly undefined array key $a[strrev($k)][\'path\'] on array',
            ],
            'stringKeyAssignmentForgetsTheIntOffsetsItMayBe' => [
                'code' => '<?php
                    /** @param array<array-key, int|string> $a */
                    function f(array $a, string $s): int {
                        $a[3] = 5;
                        $a[$s] = "s";
                        return $a[3];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'boolKeyAssignmentForgetsTheIntOffsetItIsCastTo' => [
                'code' => '<?php
                    /** @param array<array-key, int|string> $a */
                    function f(array $a, bool $b): int {
                        $a[1] = 5;
                        $a[$b] = "s";
                        return $a[1];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['InvalidArrayOffset'],
            ],
            'floatKeyAssignmentForgetsTheIntOffsetsItMayBeCastTo' => [
                'code' => '<?php
                    /** @param array<array-key, int|string> $a */
                    function f(array $a, float $f): int {
                        $a[1] = 5;
                        $a[$f] = "s";
                        return $a[1];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['InvalidArrayOffset'],
            ],
            'intKeyAssignmentForgetsTheOffsetOfAStringVariableItMayBe' => [
                'code' => '<?php
                    /** @param array<array-key, int|string> $a */
                    function f(array $a, string $s): int {
                        $a[$s] = 5;
                        $a[3] = "s";
                        return $a[$s];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'templateStringKeyAssignmentForgetsTheIntOffsetsItMayBe' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param array<array-key, int|string> $a
                     * @param T $k
                     */
                    function f(array $a, string $k): int {
                        $a[3] = 5;
                        $a[$k] = "s";
                        return $a[3];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'intKeyAssignmentForgetsTheOffsetOfATemplateStringItMayBe' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param array<array-key, int|string> $a
                     * @param T $k
                     */
                    function f(array $a, string $k): int {
                        $a[$k] = 5;
                        $a[3] = "s";
                        return $a[$k];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'negativeStringOffsetAssignmentForgetsThePositiveOffsets' => [
                'code' => '<?php
                    /** @return "x" */
                    function f(): string {
                        $s = "ab";
                        $s[1] = "x";
                        $i = -1;
                        $s[$i] = "y";
                        return $s[1];
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'outOfRangeDecimalKeyAssignmentForgetsTheSameStringOffset' => [
                'code' => '<?php
                    /** @param array<array-key, int|string> $a */
                    function f(array $a, string $s): int {
                        $a["9223372036854775808"] = 5;
                        $k = "9223372036854775808";
                        $a[$k] = "s";
                        return $a["9223372036854775808"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'assignToTheItemOfAnArrayAMethodOfAKnownReceiverReturnsByValue' => [
                'code' => '<?php
                    final class Query
                    {
                        /** @var array<string, array<string, string>> */
                        private array $tables = [];

                        /** @return array<string, array<string, string>> */
                        public function getTables(): array
                        {
                            return $this->tables;
                        }
                    }

                    function alter(Query $query, string $alias): void
                    {
                        $query->getTables()[$alias]["condition"] = "a = b";
                    }',
                'error_message' => 'InvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:25',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectAssignment' => [
                'code' => '<?php
                    class A {}
                    (new A)["b"] = 1;',
                'error_message' => 'InvalidArrayAssignment',
            ],
            'invalidArrayAccess' => [
                'code' => '<?php
                    $a = 5;
                    $a[0] = 5;',
                'error_message' => 'InvalidArrayAssignment',
            ],
            'possiblyUndefinedArrayAccess' => [
                'code' => '<?php
                    if (rand(0,1)) {
                      $a = ["a" => 1];
                    } else {
                      $a = [2, 3];
                    }

                    echo $a[0];',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'mixedStringOffsetAssignment' => [
                'code' => '<?php
                    /** @var mixed */
                    $a = 5;
                    "hello"[0] = $a;',
                'error_message' => 'MixedStringOffsetAssignment',
                'error_levels' => ['MixedAssignment'],
            ],
            'mixedArrayArgument' => [
                'code' => '<?php
                    /** @param array<mixed, int|string> $foo */
                    function fooFoo(array $foo): void { }

                    function barBar(array $bar): void {
                        fooFoo($bar);
                    }

                    barBar([1, "2"]);',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'arrayPropertyAssignment' => [
                'code' => '<?php
                    class A {
                        /** @var string[] */
                        public $strs = ["a", "b", "c"];

                        /** @return void */
                        public function bar() {
                            $this->strs = [new stdClass()]; // no issue emitted
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'incrementalArrayPropertyAssignment' => [
                'code' => '<?php
                    class A {
                        /** @var string[] */
                        public $strs = ["a", "b", "c"];

                        /** @return void */
                        public function bar() {
                            $this->strs[] = new stdClass(); // no issue emitted
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'duplicateStringArrayKey' => [
                'code' => '<?php
                    $arr = [
                        "a" => 1,
                        "b" => 2,
                        "c" => 3,
                        "c" => 4,
                    ];',
                'error_message' => 'DuplicateArrayKey',
            ],
            'duplicateIntArrayKey' => [
                'code' => '<?php
                    $arr = [
                        0 => 1,
                        1 => 2,
                        2 => 3,
                        2 => 4,
                    ];',
                'error_message' => 'DuplicateArrayKey',
            ],
            'duplicateImplicitIntArrayKey' => [
                'code' => '<?php
                    $arr = [
                        1,
                        2,
                        3,
                        2 => 4,
                    ];',
                'error_message' => 'DuplicateArrayKey',
            ],
            'mixedArrayAssignmentOnVariable' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        $arr["foo"][0] = "5";
                    }',
                'error_message' => 'MixedArrayAssignment',
            ],
            'storageKeyMustBeObject' => [
                'code' => '<?php
                    $key = [1,2,3];
                    $storage = new \SplObjectStorage();
                    $storage[$key] = "test";',
                'error_message' => 'IncompatibleTypeParameters',
            ],
            'listUsedAsArrayWrongType' => [
                'code' => '<?php
                    /** @param string[] $arr */
                    function takesArray(array $arr) : void {}

                    $a = [];
                    $a[] = 1;
                    $a[] = 2;

                    takesArray($a);',
                'error_message' => 'InvalidArgument',
            ],
            'listUsedAsArrayWrongListType' => [
                'code' => '<?php
                    /** @param list<string> $arr */
                    function takesArray(array $arr) : void {}

                    $a = [];
                    $a[] = 1;
                    $a[] = 2;

                    takesArray($a);',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyAssignmentToListElementChangeType' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<string> $arr
                     * @return non-empty-list<string>
                     */
                    function takesList(array $arr) : array {
                        $arr[0] = 5;

                        return $arr;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventArrayAssignmentOnReturnValue' => [
                'code' => '<?php
                    class A {
                        public function foo() : array {
                            return [1, 2, 3];
                        }
                    }

                    (new A)->foo()[3] = 5;',
                'error_message' => 'InvalidArrayAssignment',
            ],
            'mergeIntWithMixed' => [
                'code' => '<?php
                    function getCachedMixed(array $cache, string $locale) : string {
                        if (!isset($cache[$locale])) {
                            $cache[$locale] = 5;
                        }

                        /**
                         * @psalm-suppress MixedReturnStatement
                         */
                        return $cache[$locale];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mergeIntWithNestedMixed' => [
                'code' => '<?php
                    function getCachedMixed(array $cache, string $locale) : string {
                        if (!isset($cache[$locale][$locale])) {
                            /**
                             * @psalm-suppress MixedArrayAssignment
                             */
                            $cache[$locale][$locale] = 5;
                        }

                        /**
                         * @psalm-suppress MixedArrayAccess
                         * @psalm-suppress MixedReturnStatement
                         */
                        return $cache[$locale][$locale];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mergeWithDeeplyNestedArray' => [
                'code' => '<?php
                    function getTwoPartsLocale(array $cache, string $a, string $b) : string
                    {
                        if (!isset($cache[$b])) {
                            $cache[$b] = array();
                        }

                        if (!isset($cache[$b][$a])) {
                            if (rand(0, 1)) {
                                /** @psalm-suppress MixedArrayAssignment */
                                $cache[$b][$a] = "hello";
                            } else {
                                /** @psalm-suppress MixedArrayAssignment */
                                $cache[$b][$a] = rand(0, 1) ? "string" : null;
                            }
                        }

                        /**
                         * @psalm-suppress MixedArrayAccess
                         * @psalm-suppress MixedReturnStatement
                         */
                        return $cache[$b][$a];
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'ArrayCreateOffsetObject' => [
                'code' => '<?php
                    $_a = [new stdClass => "a"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayDimOffsetObject' => [
                'code' => '<?php
                    $_a = [];
                    $_a[new stdClass] = "a";
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayCreateOffsetResource' => [
                'code' => '<?php
                    $_a = [fopen("", "") => "a"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayDimOffsetResource' => [
                'code' => '<?php
                    $_a = [];
                    $_a[fopen("", "")] = "a";
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayCreateOffsetBool' => [
                'code' => '<?php
                    $_a = [true => "a"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayDimOffsetBool' => [
                'code' => '<?php
                    $_a = [];
                    $_a[true] = "a";
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayCreateOffsetStringable' => [
                'code' => '<?php
                    $a = new class{public function __toString(){return "";}};
                    $_a = [$a => "a"];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayCreateOffsetOfAConstantThatDoesNotExist' => [
                'code' => '<?php
                    final class C {
                        /** @param self::MISSING $c */
                        public function f($c): array { return [$c => 1]; }
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => ['UndefinedConstant'],
            ],
            'ArrayDimOffsetOfAConstantThatDoesNotExist' => [
                'code' => '<?php
                    final class C {
                        /** @param self::MISSING $c */
                        public function f($c): void {
                            $_a = [];
                            $_a[$c] = 1;
                        }
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => ['UndefinedConstant'],
            ],
            'ArrayCreateOffsetMixedOrNull' => [
                'code' => '<?php
                    /** @param mixed|null $a */
                    function foo($a): array {
                        return [$a => "a"];
                    }',
                'error_message' => 'PossiblyNullArrayOffset',
                'error_levels' => ['MixedArrayOffset'],
            ],
            'arrayCreateOffsetFalseThatIsNotIgnored' => [
                'code' => '<?php
                    /** @return string|false */
                    function f() {
                        return rand(0, 1) ? "a" : false;
                    }

                    $a = [f() => 1];',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:26'
                    . ' - Cannot create offset of type false|string',
            ],
            'ArrayCreateOffsetObjectWithToString' => [
                'code' => '<?php
                    /** @param object{a: int} $a */
                    function foo(object $a): array {
                        if (method_exists($a, "__toString")) {
                            return [$a => "a"];
                        }

                        return [];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayCreateOffsetTemplateOfObject' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $a
                     */
                    function foo(object $a): array {
                        return [$a => "a"];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayCreateOffsetValueOfTemplateOfObjects' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, object>
                     * @param value-of<T> $a
                     */
                    function foo(object $a): array {
                        return [$a => "a"];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'ArrayDimOffsetStringable' => [
                'code' => '<?php
                    $_a = [];
                    $a = new class{public function __toString(){return "";}};
                    $_a[$a] = "a";',
                'error_message' => 'InvalidArrayOffset',
            ],
            'coerceListToArray' => [
                'code' => '<?php
                    /**
                     * @param list<int> $_bar
                     */
                    function foo(array $_bar) : void {}

                    /**
                     * @param list<int> $bar
                     */
                    function baz(array $bar) : void {
                        foo((array) $bar);
                    }',
                'error_message' => 'RedundantCast',
            ],
            'arrayValuesOnList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $a
                     * @return list<int>
                     */
                    function foo(array $a) : array {
                        return array_values($a);
                    }',
                'error_message' => 'RedundantFunctionCall',
            ],
            'assignToListWithUpdatedForeachKey' => [
                'code' => '<?php
                    /**
                     * @param list<string> $list
                     * @return list<string>
                     */
                    function getList(array $list): array {
                        foreach ($list as $key => $value) {
                            $list[$key + 1] = $value . "!";
                        }

                        return $list;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'SKIPPED-assignToListWithAlteredForeachKeyVar' => [ // #13920
                'code' => '<?php
                    /**
                     * @param list<string> $list
                     * @return list<string>
                     */
                    function getList(array $list): array {
                        foreach ($list as $key => $value) {
                            if (rand(0, 1)) {
                                array_pop($list);
                            }

                            $list[$key] = $value . "!";
                        }

                        return $list;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'createArrayWithMixedOffset' => [
                'code' => '<?php
                    /**
                     * @param mixed $index
                     */
                    function test($index): array {
                        $arr = [$index => 5];
                        return $arr;
                    }',
                'error_message' => 'MixedArrayOffset',
            ],
            'falseArrayAssignment' => [
                'code' => '<?php
                    function foo(): array {
                        $array = [];
                        $array[false] = "";
                        echo $array[0];
                        return $array;
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'TemplateAsKey' => [
                'code' => '<?php

                class Foo {

                    /**
                     * @psalm-template T of array
                     * @param T $offset
                     * @param array<array, string> $weird_array
                     */
                    public function getThisName($offset, $weird_array): string {
                        return $weird_array[$offset];
                    }
                }',
                'error_message' => 'MixedArrayAccess',
                'error_levels' => ['InvalidDocblock'],
            ],
            'unpackTypedIterableWithStringKeysIntoArray' => [
                'code' => '<?php
                    /**
                     * @param iterable<string, string> $data
                     * @return list<string>
                     */
                    function unpackIterable(iterable $data): array
                    {
                        return [...$data];
                    }
                ',
                'error_message' => 'DuplicateArrayKey',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackTypedTraversableWithStringKeysIntoArray' => [
                'code' => '<?php
                    /**
                     * @param Traversable<string, string> $data
                     * @return list<string>
                     */
                    function unpackIterable(Traversable $data): array
                    {
                        return [...$data];
                    }
                ',
                'error_message' => 'DuplicateArrayKey',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackArrayWithArrayKeyIntoArray' => [
                'code' => '<?php
                    /**
                     * @param array<array-key, mixed> $data
                     * @return list<mixed>
                     */
                    function unpackArray(array $data): array
                    {
                        return [...$data];
                    }
                ',
                'error_message' => 'DuplicateArrayKey',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackNonIterable' => [
                'code' => '<?php
                    class Foo {}
                    $foo = new Foo();
                    $arr = [...$foo];
                ',
                'error_message' => 'InvalidOperand',
            ],
            'unpackOfAUnionWithANonIterablePart' => [
                'code' => '<?php
                    /** @param array<int, int>|int $value */
                    function foo($value): array
                    {
                        return [...$value];
                    }
                ',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
            ],
            'unpackTemplateBoundToANonIterable' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $value
                     */
                    function foo(int $value): array
                    {
                        return [...$value];
                    }
                ',
                'error_message' => 'InvalidOperand',
            ],
            'cantUnpackWhenKeyIsntArrayKey' => [
                'code' => '<?php
                    /** @var Traversable<object, object> */
                    $foo = [];
                    $bar = [...$foo];
                ',
                'error_message' => 'InvalidOperand',
            ],
            'unpackTraversableWithKeyOmitted' => [
                'code' => '<?php
                    /** @extends Traversable<int> */
                    interface Foo extends Traversable {}

                    /**
                     * @return array<int, mixed>
                     */
                    function foobar(Foo $foo): array
                    {
                        return [...$foo];
                    }
                ',
                'error_message' => 'InvalidOperand',
            ],
            'unpackNonListShapeWithSeveralIntKeysDoesNotKeepOrder' => [
                'code' => '<?php
                    /** @param array{5: int, 3: string} $sealed */
                    function f(array $sealed): int {
                        $r = [...$sealed];
                        return $r[0];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedOffsetOfAWriteIsNamed' => [
                'code' => '<?php
                    /** @param mixed $index */
                    function f(array $data, $index): void {
                        $data[$index] = 1;
                    }',
                'error_message' => 'MixedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25'
                    . ' - Cannot access value on variable $data using mixed offset $index',
            ],
            'arrayUnderAComputedOffsetOfANestedWriteIsNamedByItsOffsets' => [
                'code' => '<?php
                    final class S {
                        /** @var array<int, array<string, int>> */
                        public array $slots = [];
                        public function current(): int { return 1; }
                        /** @param mixed $name */
                        public function set($name): void {
                            $this->slots[$this->current()][$name] = 1;
                        }
                    }',
                'error_message' => 'Cannot access value on variable $this->slots[int] using mixed offset $name',
            ],
            'itemUnderAKeyNarrowedToALiteralTheArrayCantHave' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<0, int> $a */
                    function f(array $a, int $k): void {
                        $x = $a[$k];
                        if ($k === 1) {
                            echo $a[$k];
                        }
                    }
                PHP,
                'error_message' => "InvalidArrayOffset - src" . DIRECTORY_SEPARATOR . "somefile.php:6:18 - Cannot access value on variable \$a using offset \$k of value '1', expecting 0",
            ],
            'nestedKeyUnderOffsetThatMayBeAnObjectOfKeyedArrayUnderMixed' => [
                'code' => '<?php
                    final class T {}

                    /**
                     * @param mixed $form
                     * @param list<int|string> $ids
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function f($form, array $ids): void {
                        $form["links"] = ["#empty" => new T(), "#attributes" => ["id" => "s"]];
                        foreach ($ids as $id) {
                            $form["links"][$id]["#weight"] = 1;
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29',
            ],
            'itemUnderAKeyNarrowedToATypeTheArrayCantHave' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, int> $a */
                    function f(array $a, string|int $k): void {
                        if (isset($a[$k])) {
                            if (is_int($k)) {
                                echo $a[$k];
                            }
                        }
                    }
                PHP,
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'itemUnderAKeyNarrowedToAnIntLikeStringTheArrayCantHave' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, int|string> $a */
                    function f(array $a, string $k): void {
                        $x = $a[$k];
                        if ($k === '1') {
                            echo $a[$k];
                        }
                    }
                PHP,
                'error_message' => "InvalidArrayOffset - src" . DIRECTORY_SEPARATOR . "somefile.php:6:18 - Cannot access value on variable \$a using offset \$k of value '1', expecting string",
            ],
            'itemUnderAKeyNarrowedToANumericStringTheArrayMayNotHave' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, int|string> $a */
                    function f(array $a, string $k): void {
                        $x = $a[$k];
                        if (is_numeric($k)) {
                            echo $a[$k];
                        }
                    }
                PHP,
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'nestedWriteUnderANullableItemNamesTheArrayThatMayBeNull' => [
                'code' => '<?php
                    /** @param array{a: array{b: null|array{c: int}}} $x */
                    function f(array $x): array {
                        $x["a"]["b"]["c"]["d"] = 1;
                        return $x;
                    }',
                'error_message' => 'PossiblyNullArrayAssignment - src' . DIRECTORY_SEPARATOR . "somefile.php:4:25 - Cannot access array value on possibly null variable \$x['a']['b'] of type array{c: int}|null",
            ],
            'writeToAnOffsetOfATemplateBoundedByAnArrayOrAnInt' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>|int
                     * @param T $p
                     */
                    function f($p): void {
                        $p["a"] = 3;
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . "somefile.php:7:25 - Cannot access array value on non-array variable \$p of type int",
            ],
            'writeToAnOffsetOfATemplateBoundedByAnIterable' => [
                'code' => '<?php
                    /**
                     * @template T of iterable<string, int>
                     * @param T $p
                     */
                    function f($p): void {
                        $p["a"] = 3;
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . "somefile.php:7:25 - Cannot access array value on non-array variable \$p of type Traversable",
            ],
            'writeOfAWrongValueToATemplateBoundedByAnArrayAccessOrAShape' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<string, int>|array{a?: int}
                     * @param T $p
                     */
                    function f($p): void {
                        $p["a"] = "s";
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . "somefile.php:7:35 - Argument 2 of ArrayAccess::offsetSet expects int, but 's' provided",
            ],
            'writeToAnOffsetOfATemplateBoundedByMixedOrNothing' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $p
                     */
                    function f($p): void {
                        $p["a"] = 3;
                    }',
                'error_message' => 'MixedArrayAssignment',
            ],
            'shapeMergedWithANonEmptyListKeepsItsKeyAndValueAssociation' => [
                'code' => '<?php
                    /** @param array{a: int}|non-empty-list<string> $u */
                    function takesU(array $u): void {}
                    takesU(["a" => "not an int"]);',
                'error_message' => 'InvalidArgument',
            ],
            'shapeMergedWithANonEmptyListRejectsAListOfTheWrongItem' => [
                'code' => '<?php
                    /** @param array{a: int}|non-empty-list<string> $u */
                    function takesU(array $u): void {}
                    takesU([5]);',
                'error_message' => 'InvalidArgument',
            ],
        ];
    }
}
