<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function implode;

use const DIRECTORY_SEPARATOR;

final class DisjointArrayShapesTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    private const TEN_TAGGED_SHAPES = '<?php
        /**
         * @param array{type: 1, a: int}|array{type: 2, b: int}|array{type: 3, c: int}|array{type: 4, d: int}
         *     |array{type: 5, e: int}|array{type: 6, f: int}|array{type: 7, g: int}|array{type: 8, h: int}
         *     |array{type: 9, i: int}|array{type: 10, j: int} $x
         */
        function f(array $x): int {
            if ($x["type"] === 1) {
                return $x["a"];
            }
            return 0;
        }';

    /**
     * Shapes nested in shapes share their types: rebuilding them for each shape would be exponential in the depth
     */
    public function testShapesWithNoTemplateAreKeptWhenTheTemplatesOfTheArrayAreReplaced(): void
    {
        $tree = Type::getInt();
        for ($i = 0; $i < 3; $i++) {
            $tree = TypeCombiner::combine([
                TKeyedArray::make(['a' => Type::getTrue(), 'next' => $tree]),
                TKeyedArray::make(['a' => Type::getFalse(), 'next' => $tree]),
            ]);
        }

        $array = TKeyedArray::make([
            'value' => new Union([new TTemplateParam('T', Type::getMixed(), 'fn-f')]),
            'tree' => $tree,
        ]);

        $replaced = $array->replaceTemplateTypesWithArgTypes(
            new TemplateResult(['T' => ['fn-f' => Type::getMixed()]], ['T' => ['fn-f' => Type::getString()]]),
            null,
        );

        $this->assertInstanceOf(TKeyedArray::class, $replaced);
        $this->assertSame('string', $replaced->properties['value']->getId());
        $this->assertSame($tree, $replaced->properties['tree']);
    }

    /**
     * A union of 10 shapes narrows by its tag when maxDisjointShapes keeps 10 apart
     */
    public function testMaxDisjointShapesKeepsThatManyShapesApart(): void
    {
        $this->testConfig->max_disjoint_shapes = 10;
        $this->addFile('somefile.php', self::TEN_TAGGED_SHAPES);
        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * A tagged union may have TypeCombiner::TAGGED_SHAPES_FACTOR times maxDisjointShapes shapes apart, not more
     */
    public function testMoreTaggedShapesThanTheirLimitCombine(): void
    {
        $this->testConfig->max_disjoint_shapes = 2;
        $this->addFile('somefile.php', self::TEN_TAGGED_SHAPES);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedArrayOffset');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testShapesOfAFunctionTemplateAreKeptApartUpToMaxDisjointShapes(): void
    {
        $this->testConfig->max_disjoint_shapes = 9;
        $this->addFile('somefile.php', '<?php
            /**
             * @template T
             * @param T $v
             * @return array{a: T}|array{b: T}|array{c: T}|array{d: T}|array{e: T}|array{f: T}|array{g: T}
             *     |array{h: T}|array{i: T}
             */
            function wrap($v): array {
                return ["a" => $v];
            }

            $r = wrap(5);');
        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $this->assertSame(
            'array{a: 5}|array{b: 5}|array{c: 5}|array{d: 5}|array{e: 5}|array{f: 5}|array{g: 5}|array{h: 5}'
                . '|array{i: 5}',
            $context->vars_in_scope['$r']->getId(),
        );
    }

    public function testExactCountKeepsTheKeySetsApartUpToMaxDisjointShapes(): void
    {
        $this->testConfig->max_disjoint_shapes = 10;
        $this->addFile('somefile.php', '<?php
            /** @return array{a?: int, b?: int, c?: int, d?: int, e?: int} */
            function f(): array {
                return [];
            }

            $x = f();
            $y = null;
            if (count($x) === 2) {
                $y = $x;
            }');
        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $this->assertSame(
            'array{a: int, b: int}|array{a: int, c: int}|array{a: int, d: int}|array{a: int, e: int}'
                . '|array{b: int, c: int}|array{b: int, d: int}|array{b: int, e: int}|array{c: int, d: int}'
                . '|array{c: int, e: int}|array{d: int, e: int}|null',
            $context->vars_in_scope['$y']->getId(),
        );
    }

    public function testTruthyShapeKeepsTheShapesOfOneKeyApartUpToMaxDisjointShapes(): void
    {
        $this->testConfig->max_disjoint_shapes = 9;
        $this->addFile('somefile.php', '<?php
            /** @return array{a?: int, b?: int, c?: int, d?: int, e?: int, f?: int, g?: int, h?: int, i?: int} */
            function f(): array {
                return [];
            }

            $x = f();
            $y = null;
            if ($x) {
                $y = $x;
            }');
        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $keys = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i'];
        $shapes = [];
        foreach ($keys as $set_key) {
            $properties = [];
            foreach ($keys as $key) {
                $properties[] = $key . ($key === $set_key ? '' : '?') . ': int';
            }
            $shapes[] = 'array{' . implode(', ', $properties) . '}';
        }
        $this->assertSame(implode('|', $shapes) . '|null', $context->vars_in_scope['$y']->getId());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'unionOfShapesIsKeptApart' => [
                'code' => '<?php
                    /** @return array{a: int}|array{b: string} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();',
                'assertions' => [
                    '$x===' => 'array{a: int}|array{b: string}',
                ],
            ],
            'moreTaggedShapesThanMaxDisjointShapesAreKeptApart' => [
                'code' => '<?php
                    const ITEMS = [
                        "a" => ["type" => "t0", "f0" => "x", "url" => "u"],
                        "b" => ["type" => "t1", "f1" => "x", "url" => "u"],
                        "c" => ["type" => "t2", "f2" => "x", "url" => "u"],
                        "d" => ["type" => "t3", "f3" => "x", "url" => "u"],
                        "e" => ["type" => "t4", "f4" => "x", "url" => "u"],
                        "f" => ["type" => "t5", "f5" => "x", "url" => "u"],
                        "g" => ["type" => "t6", "f6" => "x", "url" => "u"],
                        "h" => ["type" => "t7", "f7" => "x", "url" => "u"],
                        "i" => ["type" => "t8", "f8" => "x", "url" => "u"],
                    ];

                    function f(): string {
                        $s = "";
                        foreach (ITEMS as $item) {
                            switch ($item["type"]) {
                                case "t0":
                                    $s .= $item["f0"];
                                    break;
                                case "t8":
                                    $s .= $item["f8"];
                                    break;
                            }
                        }
                        return $s;
                    }',
            ],
            'unionOfShapesGivenInExtendsIsKeptApart' => [
                'code' => '<?php
                    /** @template T */
                    class Doc {}

                    /** @extends Doc<array{kind: "a", a: string}|array{kind: "b", b: int}> */
                    final class MyDoc extends Doc {}

                    /**
                     * @template T
                     * @param Doc<T> $doc
                     * @return T
                     */
                    function run(Doc $doc) { throw new RuntimeException(); }

                    $x = run(new MyDoc());',
                'assertions' => [
                    '$x===' => 'array{a: string, kind: \'a\'}|array{b: int, kind: \'b\'}',
                ],
            ],
            'unionOfShapesHoldingStaticGivenInExtendsIsKeptApart' => [
                'code' => '<?php
                    /** @template T */
                    class Doc {
                        /** @return T */
                        public function get() { throw new RuntimeException(); }
                    }

                    /** @extends Doc<array{kind: "a", a: static}|array{kind: "b", b: int}> */
                    final class MyDoc extends Doc {}

                    /**
                     * @template T
                     * @param Doc<T> $doc
                     * @return T
                     */
                    function run(Doc $doc) { return $doc->get(); }

                    $x = run(new MyDoc());',
                'assertions' => [
                    '$x===' => 'array{a: MyDoc, kind: \'a\'}|array{b: int, kind: \'b\'}',
                ],
            ],
            'nonEmptyShapeGivenInExtendsKeepsNonEmpty' => [
                'code' => '<?php
                    /** @template T */
                    class Doc {}

                    /** @extends Doc<non-empty-array{a?: int, b?: int}> */
                    final class MyDoc extends Doc {}

                    /**
                     * @template T
                     * @param Doc<T> $doc
                     * @return T
                     */
                    function run(Doc $doc) { throw new RuntimeException(); }

                    $x = run(new MyDoc());',
                'assertions' => [
                    '$x===' => 'non-empty-array{a?: int, b?: int}',
                ],
            ],
            'nonEmptyShapeHoldingStaticGivenInExtendsStaysNonEmpty' => [
                'code' => '<?php
                    /** @template T */
                    class Doc {
                        /** @return T */
                        public function get() { throw new RuntimeException(); }
                    }

                    /** @extends Doc<non-empty-array{a?: static, b?: int}> */
                    final class MyDoc extends Doc {}

                    /**
                     * @template T
                     * @param Doc<T> $doc
                     * @return T
                     */
                    function run(Doc $doc) { return $doc->get(); }

                    $x = run(new MyDoc());',
                'assertions' => [
                    '$x===' => 'non-empty-array{a?: MyDoc, b?: int}',
                ],
            ],
            'shapesBesideTheEmptyArrayAreKeptApart' => [
                'code' => '<?php
                    /** @return array<never, never>|array{b: 1, t: "b"}|array{c: 1, t: "c"} */
                    function g(): array { return []; }

                    $y = g();',
                'assertions' => [
                    '$y===' => 'array<never, never>|array{b: 1, t: \'b\'}|array{c: 1, t: \'c\'}',
                ],
            ],
            'shapeBesideTheEmptyArrayIsKeptApart' => [
                'code' => '<?php
                    /** @return array{a: int, b: string}|array{} */
                    function g(): array { return []; }

                    $y = g();',
                'assertions' => [
                    '$y===' => 'array<never, never>|array{a: int, b: string}',
                ],
            ],
            'shapeIsNotEmptyAfterTruthiness' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{} $x */
                    function f(array $x): string {
                        if ($x) {
                            /** @psalm-check-type-exact $x = array{a: int, b: string} */;
                            return $x["b"] . $x["a"];
                        }

                        return "";
                    }',
            ],
            'shapeIsNotEmptyAfterComparisonsWithTheEmptyArray' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{} $x */
                    function f(array $x): void {
                        if ($x !== []) {
                            /** @psalm-check-type-exact $x = array{a: int, b: string} */;
                        }
                        if (count($x) > 0) {
                            /** @psalm-check-type-exact $x = array{a: int, b: string} */;
                        }
                        if (!empty($x)) {
                            /** @psalm-check-type-exact $x = array{a: int, b: string} */;
                        }
                        if ($x === []) {
                            return;
                        }
                        /** @psalm-check-type-exact $x = array{a: int, b: string} */;
                    }',
            ],
            'keyOfAShapeBesideTheEmptyArrayPicksTheShape' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{} $x */
                    function f(array $x): void {
                        if (isset($x["a"])) {
                            /** @psalm-check-type-exact $x = array{a: int, b: string} */;
                        } else {
                            /** @psalm-check-type-exact $x = array<never, never> */;
                        }
                        if (array_key_exists("b", $x)) {
                            /** @psalm-check-type-exact $x = array{a: int, b: string} */;
                        }
                    }',
            ],
            'literalOfAShapeBesideTheEmptyArrayPicksTheShape' => [
                'code' => '<?php
                    /** @param array<never, never>|array{b: int, t: "b"}|array{c: string, t: "c"} $x */
                    function f(array $x): void {
                        if ($x !== [] && $x["t"] === "b") {
                            /** @psalm-check-type-exact $x = array{b: int, t: "b"} */;
                        }
                    }',
            ],
            'shapeBesideTheEmptyArrayIsInferredFromBranches' => [
                'code' => '<?php
                    function f(bool $c): array {
                        return $c ? ["a" => 1, "b" => "x"] : [];
                    }

                    $x = rand(0, 1) ? ["a" => 1, "b" => "x"] : [];',
                'assertions' => [
                    '$x===' => 'array<never, never>|array{a: 1, b: \'x\'}',
                ],
            ],
            'shapeOfOneKeyBesideTheEmptyArrayIsOneShape' => [
                'code' => '<?php
                    /** @return array{a: int}|array{} */
                    function g(): array { return []; }

                    $y = g();',
                'assertions' => [
                    '$y===' => 'array{a?: int}',
                ],
            ],
            'shapeThatMayBeEmptyHoldsTheEmptyArray' => [
                'code' => '<?php
                    /** @return array{a?: int}|array{b: string}|array{} */
                    function g(): array { return []; }

                    $y = g();',
                'assertions' => [
                    '$y===' => 'array{a?: int}|array{b: string}',
                ],
            ],
            'emptyArrayAssignedFirstStaysBesideTheShapes' => [
                'code' => '<?php
                    $x = [];
                    if (rand(0, 1)) {
                        $x = ["a" => 1, "b" => "x"];
                    } elseif (rand(0, 1)) {
                        $x = ["c" => true];
                    }',
                'assertions' => [
                    '$x===' => 'array<never, never>|array{a: 1, b: \'x\'}|array{c: true}',
                ],
            ],
            'unionsOfShapesBesideTheEmptyArrayAreCombinedShapeByShape' => [
                'code' => '<?php
                    /** @var array{a: int, b: string}|array{c: int, d: int}|array{} $x */
                    $x = [];
                    /** @var array{e: int, f: int}|array{c: int, d: int}|array{} $y */
                    $y = [];
                    $m = rand(0, 1) ? $x : $y;
                    $l = [];
                    $l[] = $x;',
                'assertions' => [
                    '$m===' => 'array<never, never>|array{a: int, b: string}|array{c: int, d: int}|array{e: int, f: int}',
                    '$l===' => 'list{array<never, never>|array{a: int, b: string}|array{c: int, d: int}}',
                ],
            ],
            'countOfShapesBesideTheEmptyArrayIsAtMostTheirSize' => [
                'code' => '<?php
                    /** @var array{a: int, b: string}|array{c: bool, d: int}|array{} $x */
                    $x = [];
                    $c = count($x);',
                'assertions' => [
                    '$c===' => 'int<0, 2>',
                ],
            ],
            'emptyArrayOfTheItemsIsKeptWhenAnEmptyArrayIsOverwritten' => [
                'code' => '<?php
                    /** @var list<array{a: int, b: string}|array{}> */
                    $l = [];
                    $m = array_merge($l, $l);',
                'assertions' => [
                    '$m===' => 'list<array<never, never>|array{a: int, b: string}>',
                ],
            ],
            'arraysOfAShapeBesideTheEmptyArrayAreAccepted' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{} $x */
                    function take(array $x): void {}

                    /**
                     * @param array{a: int, b: string}|array{} $x
                     * @param array{a: int, b: string} $y
                     */
                    function f(array $x, array $y): void {
                        take($x);
                        take($y);
                        take([]);
                        take(["a" => 1, "b" => "x"]);
                    }',
            ],
            'shapesOfAListBesideTheEmptyArrayFitAnArrayOfThemOneByOne' => [
                'code' => '<?php
                    /** @return array<int, list{array{a: string, b: string}|array{}}> */
                    function f(): array {
                        return [
                            [[]],
                            [["a" => "1", "b" => "1"]],
                            [["a" => "2", "b" => "2"]],
                            [["a" => "3", "b" => "3"]],
                            [["a" => "4", "b" => "4"]],
                            [["a" => "5", "b" => "5"]],
                            [["a" => "6", "b" => "6"]],
                            [["a" => "7", "b" => "7"]],
                            [["a" => "8", "b" => "8"]],
                            [["a" => "9", "b" => "9"]],
                        ];
                    }',
            ],
            'shapesBesideTheEmptyArrayFitAnArrayOfThemOneByOne' => [
                'code' => '<?php
                    /** @return array<int, array{a: string, b: string}|array{}> */
                    function f(): array {
                        return [
                            [],
                            ["a" => "1", "b" => "1"],
                            ["a" => "2", "b" => "2"],
                            ["a" => "3", "b" => "3"],
                            ["a" => "4", "b" => "4"],
                            ["a" => "5", "b" => "5"],
                            ["a" => "6", "b" => "6"],
                            ["a" => "7", "b" => "7"],
                            ["a" => "8", "b" => "8"],
                            ["a" => "9", "b" => "9"],
                        ];
                    }',
            ],
            'shapesBeforeTheEmptyArrayFitAnArrayOfThem' => [
                'code' => '<?php
                    /** @return array<int, list{array{a: string, b: string}|array{}}> */
                    function f(): array {
                        return [
                            [["a" => "1", "b" => "1"]],
                            [["a" => "2", "b" => "2"]],
                            [["a" => "3", "b" => "3"]],
                            [["a" => "4", "b" => "4"]],
                            [["a" => "5", "b" => "5"]],
                            [["a" => "6", "b" => "6"]],
                            [["a" => "7", "b" => "7"]],
                            [["a" => "8", "b" => "8"]],
                            [["a" => "9", "b" => "9"]],
                            [[]],
                        ];
                    }',
            ],
            'shapeOfOptionalKeysIsSplitAgainstTheEmptyArray' => [
                'code' => '<?php
                    /** @param array{a: int, b?: string}|array{} $x */
                    function take(array $x): void {}

                    /** @param array{a?: int} $y */
                    function f(array $y): void {
                        take($y);
                    }',
            ],
            'templateKeepsTheShapeBesideTheEmptyArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function id($x) { return $x; }

                    /** @return array{a: int, b: string}|array{} */
                    function g(): array { return []; }

                    $y = id(g());',
                'assertions' => [
                    '$y===' => 'array<never, never>|array{a: int, b: string}',
                ],
            ],
            'templateInAShapeBesideTheEmptyArrayIsReplaced' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @return array{a: T, b: string}|array{}
                     */
                    function wrap($v): array {
                        return rand(0, 1) ? ["a" => $v, "b" => "x"] : [];
                    }

                    $y = wrap(1);',
                'assertions' => [
                    '$y===' => 'array<never, never>|array{a: 1, b: string}',
                ],
            ],
            'arrayMapKeepsTheEmptyArrayBesideTheShape' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: int}|array{} $x
                     * @return array{a: int, b: int}|array{}
                     */
                    function f(array $x): array {
                        return array_map(static fn(int $v): int => $v + 1, $x);
                    }

                    $y = array_map(static fn(int $v): int => $v + 1, f([]));',
                'assertions' => [
                    '$y===' => 'array<never, never>|array{a: int, b: int}',
                ],
            ],
            'arrayMergeAndSpreadKeepTheEmptyArrayBesideTheShape' => [
                'code' => '<?php
                    /** @return array{a: int, b: int}|array{} */
                    function g(): array { return []; }

                    $m = array_merge(g(), ["c" => 1]);
                    $s = [...g(), "c" => 1];',
                'assertions' => [
                    '$m===' => 'array{a: int, b: int, c: 1}|array{c: 1}',
                    '$s===' => 'array{a: int, b: int, c: 1}|array{c: 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'listOfOptionalItemsIsSplitAgainstTheEmptyArray' => [
                'code' => '<?php
                    /** @param list{int}|list{int, int}|array{} $x */
                    function take(array $x): void {}

                    /** @param list{0?: int} $y */
                    function f(array $y): void {
                        take($y);
                    }',
            ],
            'listOfOptionalItemsIsSplitAgainstListsOfEachLength' => [
                'code' => '<?php
                    /** @param list{int}|list{int, string}|list{int, string, bool} $x */
                    function take(array $x): void {}

                    /** @param list{0: int, 1?: string, 2?: bool} $y */
                    function f(array $y): void {
                        take($y);
                    }',
            ],
            'sealedAssertedShapeOfNoCommonKeyKeepsTheEmptyArrayBothMayBe' => [
                'code' => '<?php
                    /** @psalm-assert-if-true array{b?: string} $v */
                    function isB(array $v): bool {
                        return $v === [] || isset($v["b"]);
                    }

                    /** @param array{a?: int}|array{b: string} $x */
                    function f(array $x): void {
                        if (isB($x)) {
                            /** @psalm-check-type-exact $x = array{b?: string} */;
                            if ($x === []) {}
                        }
                    }',
            ],
            'sealedAssertedShapeKeepsTheEmptyArrayBesideTheShapes' => [
                'code' => '<?php
                    /** @psalm-assert-if-true array{b?: string} $v */
                    function isB(array $v): bool {
                        return $v === [] || isset($v["b"]);
                    }

                    /** @param array{a: int, c: bool}|array{b: string, d: int}|array{} $x */
                    function f(array $x): void {
                        if (isB($x)) {
                            /** @psalm-check-type-exact $x = array{b?: string} */;
                            if ($x === []) {}
                        }
                    }',
            ],
            'writeToShapesBesideTheEmptyArraySetsTheOffset' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{c: int, d: int}|array{} $x */
                    function f(array $x): int {
                        $x["e"] = 1;
                        return $x["e"];
                    }',
            ],
            'shapeOfListKeysIsNotHeldByTheListOfThem' => [
                'code' => '<?php
                    /** @return list{int, string}|array{0: int, 1: string}|array{a: bool} */
                    function f(): array {
                        return [1, "x"];
                    }

                    /** @return array{0: int, 1: string}|list{int, string}|array{a: bool} */
                    function g(): array {
                        return [1, "x"];
                    }

                    $x = f();
                    $y = g();',
                'assertions' => [
                    '$x===' => 'array{0: int, 1: string}|array{a: bool}',
                    '$y===' => 'array{0: int, 1: string}|array{a: bool}',
                ],
            ],
            'listsOfDifferentLengthsStayApartWhenAnotherListIsAdded' => [
                'code' => '<?php
                    $a = rand(0, 1) === 1;
                    $b = rand(0, 1) === 1;
                    $x = $b ? ($a ? ["pipe", "r"] : ["file", "y", "w"]) : ["file", "x", "w"];',
                'assertions' => [
                    '$x===' => 'list{\'file\', \'x\'|\'y\', \'w\'}|list{\'pipe\', \'r\'}',
                ],
            ],
            'returnsOfListsOfDifferentLengthsFitTheirUnion' => [
                'code' => '<?php
                    /** @return list{"pipe", "r"}|list{"file", string, "w"} */
                    function f(bool $a, bool $b): array {
                        if ($a) {
                            return ["pipe", "r"];
                        }
                        if ($b) {
                            return ["file", "y", "w"];
                        }
                        return ["file", "x", "w"];
                    }',
            ],
            'branchesAssigningDifferentShapesAreKeptApart' => [
                'code' => '<?php
                    $x = rand(0, 1) ? ["a" => 1] : ["b" => "x"];',
                'assertions' => [
                    '$x===' => "array{a: 1}|array{b: 'x'}",
                ],
            ],
            'offsetComparedToFalsePicksTheShape' => [
                'code' => '<?php
                    /** @param array{valid: false}|array{valid: true, moreStuff: int} $input */
                    function f(array $input): int {
                        if ($input["valid"] === false) {
                            return 0;
                        }

                        return $input["moreStuff"];
                    }',
            ],
            'tagPicksTheShapeInIfElse' => [
                'code' => '<?php
                    /** @param array{type: "a", a: int}|array{type: "b", b: string}|array{type: "c"} $x */
                    function f(array $x): string {
                        if ($x["type"] === "a") {
                            return (string) $x["a"];
                        } elseif ($x["type"] === "b") {
                            return $x["b"];
                        }

                        return $x["type"];
                    }',
            ],
            'tagPicksTheShapeInSwitch' => [
                'code' => '<?php
                    /** @param array{type: "a", a: int}|array{type: "b", b: string}|array{type: "c"} $x */
                    function f(array $x): string {
                        switch ($x["type"]) {
                            case "a":
                                return (string) $x["a"];
                            case "b":
                                return $x["b"];
                        }

                        return "";
                    }',
            ],
            'assertedSealedShapeRulesOutTheShapesOfNoCommonKey' => [
                'code' => '<?php
                    /** @psalm-assert-if-true array{world: string} $arg */
                    function isWorld(array $arg): bool {
                        return isset($arg["world"]);
                    }

                    /** @return array{hello: string}|array{world: string} */
                    function f(): array {
                        return ["hello" => "x"];
                    }

                    $x = f();
                    $a = null;
                    if (isWorld($x)) {
                        $a = $x;
                    }',
                'assertions' => [
                    '$a===' => 'array{world: string}|null',
                ],
            ],
            'assertedTemplateOfASealedShapeRulesOutTheShapesOfNoCommonKey' => [
                'code' => '<?php
                    /**
                     * @template T of array{world: string}
                     * @param array{hello: string}|T $arg
                     * @psalm-assert-if-true T $arg
                     */
                    function isWorld(array $arg): bool {
                        return isset($arg["world"]);
                    }

                    /** @return array{hello: string}|array{world: string} */
                    function f(): array {
                        return ["hello" => "x"];
                    }

                    $x = f();
                    $a = null;
                    if (isWorld($x)) {
                        $a = $x;
                    }',
                'assertions' => [
                    '$a===' => 'array{world: string}|null',
                ],
            ],
            'assertedSealedShapeOfAKeyNoShapeHasNarrowsTheShapesAsOne' => [
                'code' => '<?php
                    /** @psalm-assert-if-true array{other: string} $arg */
                    function isOther(array $arg): bool {
                        return isset($arg["other"]);
                    }

                    /** @return array{hello: string}|array{world: string} */
                    function f(): array {
                        return ["hello" => "x"];
                    }

                    $x = f();
                    $a = null;
                    if (isOther($x)) {
                        $a = $x;
                    }',
                'assertions' => [
                    '$a===' => 'array{hello?: string, other: string, world?: string}|null',
                ],
            ],
            'issetOfAnOffsetPicksTheShape' => [
                'code' => '<?php
                    /** @param array{string}|array{value: string} $a */
                    function f(array $a): string {
                        if (isset($a["value"])) {
                            return $a["value"];
                        }

                        return $a[0];
                    }',
            ],
            'arrayKeyExistsPicksTheShape' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: string} $x */
                    function f(array $x): string {
                        if (array_key_exists("a", $x)) {
                            return (string) $x["a"];
                        }

                        return $x["b"];
                    }',
            ],
            'shapesOfATypeAliasAreKeptApart' => [
                'code' => '<?php
                    /**
                     * @psalm-type Result = array{ok: true, value: int}|array{ok: false, error: string}
                     */
                    final class A {
                        /** @return Result */
                        public function get(): array {
                            return ["ok" => true, "value" => 1];
                        }

                        public function value(): int {
                            $result = $this->get();
                            if (!$result["ok"]) {
                                throw new Exception($result["error"]);
                            }

                            return $result["value"];
                        }
                    }',
            ],
            'shapesOfAFunctionTemplateAreKeptApart' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @return array{ok: true, value: T}|array{ok: false, error: string}
                     */
                    function wrap($v): array {
                        return ["ok" => true, "value" => $v];
                    }

                    $r = wrap(5);
                    $v = $r["ok"] ? $r["value"] : $r["error"];',
                'assertions' => [
                    '$r===' => 'array{error: string, ok: false}|array{ok: true, value: 5}',
                    '$v===' => '5|string',
                ],
            ],
            'shapesOfAClassTemplateAreKeptApart' => [
                'code' => '<?php
                    /** @template T */
                    final class Res {
                        /** @param T $v */
                        public function __construct(private $v) {}

                        /** @return array{ok: true, value: T}|array{ok: false, error: string} */
                        public function get(): array {
                            return ["ok" => true, "value" => $this->v];
                        }
                    }

                    /** @param Res<int> $res */
                    function f(Res $res): int {
                        $r = $res->get();
                        /** @psalm-check-type-exact $r = array{ok: true, value: int}|array{ok: false, error: string} */;
                        return $r["ok"] ? $r["value"] : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'shapesOfATemplateOfAParentClassAreKeptApart' => [
                'code' => '<?php
                    /** @template R */
                    abstract class Base {
                        /** @var R */
                        public $res;

                        /** @param R $res */
                        public function __construct($res) {
                            $this->res = $res;
                        }

                        /** @return R */
                        public function get() {
                            return $this->res;
                        }
                    }

                    /**
                     * @template T
                     * @extends Base<array{ok: true, value: T}|array{ok: false, error: string}>
                     */
                    abstract class Child extends Base {}

                    /** @extends Child<int> */
                    final class IntChild extends Child {}

                    /** @param Child<int> $c */
                    function f(Child $c): int {
                        $r = $c->get();
                        /** @psalm-check-type-exact $r = array{ok: true, value: int}|array{ok: false, error: string} */;
                        $p = $c->res;
                        /** @psalm-check-type-exact $p = array{ok: true, value: int}|array{ok: false, error: string} */;
                        return $r["ok"] ? $r["value"] : 0;
                    }

                    function g(IntChild $c): int {
                        $r = $c->get();
                        /** @psalm-check-type-exact $r = array{ok: true, value: int}|array{ok: false, error: string} */;
                        return $r["ok"] ? $r["value"] : 0;
                    }',
            ],
            'shapesThatBecomeTheSameOnceTemplatesAreReplacedAreOneShape' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @return array{a: T, b: int}|array{a: int, b: T}
                     */
                    function f($v): array {
                        return ["a" => $v, "b" => 1];
                    }

                    function i(): int {
                        return 1;
                    }

                    $r = f(i());',
                'assertions' => [
                    '$r===' => 'array{a: int, b: int}',
                ],
            ],
            'templateIsInferredFromAUnionOfShapesPassedToAUnionOfShapes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{ok: true, value: T}|array{ok: false, error: string} $r
                     * @return T|null
                     */
                    function unwrap(array $r) {
                        return $r["ok"] ? $r["value"] : null;
                    }

                    /** @return array{ok: true, value: int}|array{ok: false, error: string} */
                    function get(): array {
                        return ["ok" => true, "value" => 1];
                    }

                    $a = unwrap(get());',
                'assertions' => [
                    '$a===' => 'int|null',
                ],
            ],
            'templateOfOneShapeIsNotInferredFromTheOtherShapesOfTheArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{k: "x", a: T}|array{k: "y", a: int} $x
                     * @return T
                     */
                    function bound(array $x) {
                        /** @var T */
                        return $x["a"];
                    }

                    /** @return array{k: "x", a: string}|array{k: "y", a: int} */
                    function get(): array {
                        return ["k" => "x", "a" => "s"];
                    }

                    $t = bound(get());',
                'assertions' => [
                    '$t===' => 'string',
                ],
            ],
            'shapesOfATemplatedCallableParamAreKeptApart' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @param callable(array{ok: true, value: T}|array{ok: false, error: string}): void $cb
                     */
                    function run($v, callable $cb): void {}

                    run(5, function ($r): void {
                        /** @psalm-check-type-exact $r = array{ok: true, value: 5}|array{ok: false, error: string} */;
                        if ($r["ok"]) {
                            echo $r["value"];
                        }
                    });',
            ],
            'callableTakingTheExpectedShapesInfersTheTemplateFromItsOwnShape' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(array{k: "a", v: T}|array{k: "b", v: string}): void $cb
                     * @return T
                     */
                    function run(callable $cb) {
                        throw new RuntimeException();
                    }

                    /** @param array{k: "a", v: int}|array{k: "b", v: string} $r */
                    function takesIntOrString(array $r): void {}

                    $t = run("takesIntOrString");',
                'assertions' => [
                    '$t===' => 'int',
                ],
            ],
            'callableTakingTheExpectedShapesInfersTheTemplateFromTheShapeWithoutOtherKeys' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(array{v: T}|array{v: string, x: int}): void $cb
                     * @return T
                     */
                    function run(callable $cb) {
                        throw new RuntimeException();
                    }

                    /** @param array{v: int}|array{v: string, x: int} $r */
                    function takesShapes(array $r): void {}

                    $t = run("takesShapes");',
                'assertions' => [
                    '$t===' => 'int',
                ],
            ],
            'callableTakingTheExpectedListsInfersTheTemplateFromTheListOfItsLength' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(list{T}|list{string, string}): void $cb
                     * @return T
                     */
                    function run(callable $cb) {
                        throw new RuntimeException();
                    }

                    /** @param list{int}|list{string, string} $r */
                    function takesLists(array $r): void {}

                    $t = run("takesLists");',
                'assertions' => [
                    '$t===' => 'int',
                ],
            ],
            'callableTakingTheExpectedShapesInfersTheTemplateFromTheShapeOfItsNullKey' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(array{error: null, value: T}|array{error: string, value: null}): void $cb
                     * @return T
                     */
                    function run(callable $cb) {
                        throw new RuntimeException();
                    }

                    /** @param array{error: null, value: int}|array{error: string, value: null} $r */
                    function takesResult(array $r): void {}

                    $t = run("takesResult");',
                'assertions' => [
                    '$t===' => 'int',
                ],
            ],
            'callableTakingTheExpectedShapesInfersTheTemplateFromTheShapeOfItsEnumCase' => [
                'code' => '<?php
                    enum Kind {
                        case A;
                        case B;
                    }

                    /**
                     * @template T
                     * @param callable(array{kind: Kind::A, v: T}|array{kind: Kind::B, v: string}): void $cb
                     * @return T
                     */
                    function run(callable $cb) {
                        throw new RuntimeException();
                    }

                    /** @param array{kind: Kind::A, v: int}|array{kind: Kind::B, v: string} $r */
                    function takesKinds(array $r): void {}

                    $t = run("takesKinds");',
                'assertions' => [
                    '$t===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableTakingTheExpectedShapesInfersTheTemplateFromTheShapeOfItsKeyType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(array{id: int, data: T}|array{id: string, data: string}): void $cb
                     * @return T
                     */
                    function run(callable $cb) {
                        throw new RuntimeException();
                    }

                    /** @param array{id: int, data: int}|array{id: string, data: string} $r */
                    function takesIds(array $r): void {}

                    $t = run("takesIds");',
                'assertions' => [
                    '$t===' => 'int',
                ],
            ],
            'callableTakingTheExpectedShapesInfersTheTemplateFromTheShapeOfItsClassString' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /**
                     * @template T
                     * @param callable(array{type: Foo::class, v: T}|array{type: Bar::class, v: string}): void $cb
                     * @return T
                     */
                    function run(callable $cb) {
                        throw new RuntimeException();
                    }

                    /** @param array{type: Foo::class, v: int}|array{type: Bar::class, v: string} $r */
                    function takesTypes(array $r): void {}

                    $t = run("takesTypes");',
                'assertions' => [
                    '$t===' => 'int',
                ],
            ],
            'callableTakingSeveralShapesForOneExpectedShapeInfersTheTemplateFromEach' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(array{k: "a", v: T, w: T}|array{k: "b", v: string, w: string}): void $cb
                     * @return T
                     */
                    function run(callable $cb) {
                        throw new RuntimeException();
                    }

                    /** @param array{k: "a", v: int, w: int}|array{k: "a", v: float, w: float}|array{k: "b", v: string, w: string} $r */
                    function takesNumbers(array $r): void {}

                    $t = run("takesNumbers");',
                'assertions' => [
                    '$t===' => 'float|int',
                ],
            ],
            'nullableUnionOfShapesIsNarrowedPerShape' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: string}|null $x */
                    function f(?array $x): int {
                        if ($x !== null && isset($x["a"])) {
                            return $x["a"];
                        }

                        return 0;
                    }',
            ],
            'countPicksTheListWithThatManyItems' => [
                'code' => '<?php
                    /** @param list{int}|list{string, string} $x */
                    function f(array $x): string {
                        if (count($x) === 2) {
                            return $x[0];
                        }

                        return "";
                    }',
            ],
            'listWithThatManyItemsIsExcludedByAnotherCount' => [
                'code' => '<?php
                    /** @param list{"a", int}|list{"c", string, bool} $row */
                    function f(array $row): int {
                        if (count($row) === 3) {
                            return 0;
                        }

                        return $row[1];
                    }',
            ],
            'shapeWithThatManyKeysIsExcludedByAnotherCount' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: int, c: int} $x */
                    function f(array $x): int {
                        if (count($x) === 2) {
                            return 0;
                        }

                        return $x["a"];
                    }',
            ],
            'listWithThatManyItemsIsExcludedBesideTheEmptyArray' => [
                'code' => '<?php
                    /** @return array{}|list{"a", int}|list{"c", string, bool} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    if (count($x) === 3) {
                        exit;
                    }',
                'assertions' => [
                    '$x===' => 'array<never, never>|list{\'a\', int}',
                ],
            ],
            'shapesThatAllHaveThatManyKeysAreKeptByAnotherCount' => [
                'code' => '<?php
                    /** @return array{a: int}|array{b: int} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();
                    if (count($x) !== 1) {
                        echo "never";
                    }',
                'assertions' => [
                    '$x===' => 'array{a: int}|array{b: int}',
                ],
            ],
            'countedShapeWithOnlyOptionalKeysHasOneOfThem' => [
                'code' => '<?php
                    /** @return array{a?: int, b?: string} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    $k = null;
                    $n = null;
                    if (count($x) > 0) {
                        $k = array_key_first($x);
                        $n = count($x);
                    }',
                'assertions' => [
                    '$k===' => "'a'|'b'|null",
                    '$n===' => 'int<1, 2>|null',
                ],
            ],
            'exactCountOfAShapeWithOnlyOptionalKeysHasOneOfThem' => [
                'code' => '<?php
                    /** @return array{a?: int, b?: string} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    $k = "none";
                    if (count($x) === 1) {
                        $k = array_key_first($x);
                    }',
                'assertions' => [
                    '$k===' => "'a'|'b'|'none'",
                ],
            ],
            'exactCountOfAShapeWithOnlyOptionalKeysHasThatManyOfThem' => [
                'code' => '<?php
                    /** @return array{a?: int, b?: int, c?: int} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 2) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{a: int, b: int}|array{a: int, c: int}|array{b: int, c: int}|null',
                ],
            ],
            'exactCountOfTheRequiredKeysRemovesTheOptionalOnes' => [
                'code' => '<?php
                    /** @return array{a: int, b?: int, c?: int} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 1) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{a: int}|null',
                ],
            ],
            'exactCountOfANonEmptyShapeWithOnlyOptionalKeysIsNotRedundant' => [
                'code' => '<?php
                    /** @return non-empty-array{a?: int, b?: int} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 1) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{a: int}|array{b: int}|null',
                ],
            ],
            'exactCountOfAListWithOptionalItemsRemovesTheItemsAfterIt' => [
                'code' => '<?php
                    /** @return list{0: int, 1?: int, 2?: int} */
                    function f(): array {
                        return [1];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 2) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'list{int, int}|null',
                ],
            ],
            'exactCountPicksTheShapesWithThatManyItems' => [
                'code' => '<?php
                    /** @return array{a: int}|array{b: int, c?: int}|array{d: int, e: int} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 2) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{b: int, c: int}|array{d: int, e: int}|null',
                ],
            ],
            'exactCountOfAllTheKeysOfAShapeDefinesThemAll' => [
                'code' => '<?php
                    /** @return array{a: int, b?: int, c?: never, d?: string} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 3) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{a: int, b: int, d: string}|null',
                ],
            ],
            'exactCountOfAShapeLeavesOutTheOptionalKeysThatCantBeSet' => [
                'code' => '<?php
                    /** @return array{a?: never, b?: int, c?: int} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 1) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{b: int}|array{c: int}|null',
                ],
            ],
            'exactCountOfAShapeWithMoreKeySetsThanShapesKeptApartIsOneNonEmptyShape' => [
                'code' => '<?php
                    /** @return array{a?: int, b?: int, c?: int, d?: int, e?: int, f?: int} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 3) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'non-empty-array{a?: int, b?: int, c?: int, d?: int, e?: int, f?: int}|null',
                ],
            ],
            'exactCountOfAnUnsealedShapeWithOnlyOptionalKeysIsNonEmpty' => [
                'code' => '<?php
                    /** @return array{a?: int, ...<string, int>} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 1) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'non-empty-array{a?: int, ...<string, int>}|null',
                ],
            ],
            'exactCountOfTheRequiredKeysOfAnUnsealedShapeSealsIt' => [
                'code' => '<?php
                    /** @return array{a: int, b?: int, ...<string, int>} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();
                    $y = null;
                    if (count($x) === 1) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{a: int}|null',
                ],
            ],
            'exactCountOfAListWithAnUnsetItemIsNonEmpty' => [
                'code' => '<?php
                    /** @param list<int> $values */
                    function f(array $values, int $k): int {
                        unset($values[$k]);
                        if (count($values) === 1) {
                            return $values[array_key_first($values)];
                        }

                        return 0;
                    }',
            ],
            'truthyShapeWithOnlyOptionalKeysHasOneOfThem' => [
                'code' => '<?php
                    /** @return array{a?: int, b?: string} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    $k = "none";
                    if ($x) {
                        $k = array_key_first($x);
                    }',
                'assertions' => [
                    '$k===' => "'a'|'b'|'none'",
                ],
            ],
            'filteredListIsNonEmptyAfterNotEmpty' => [
                'code' => '<?php
                    function maybeSomething(): ?int {
                        return rand(0, 1) ? 234 : null;
                    }

                    $a = array_filter([maybeSomething(), maybeSomething()]);
                    $m = null;
                    if (!empty($a)) {
                        $m = min($a);
                    }',
                'assertions' => [
                    '$m===' => 'int|null',
                ],
            ],
            'shapeWithOnlyOptionalKeysIsNonEmptyWhenNotEmpty' => [
                'code' => '<?php
                    /** @return array{A?: "A", B?: "B"} */
                    function build(): array {
                        $out = [];
                        if (rand(0, 1)) {
                            $out["A"] = "A";
                        }
                        if (rand(0, 1)) {
                            $out["B"] = "B";
                        }
                        return $out;
                    }

                    /** @return non-empty-array<string, string>|true */
                    function runCount(): array|bool {
                        $out = build();
                        return count($out) === 0 ? true : $out;
                    }

                    /** @return non-empty-array<string, string>|true */
                    function runEmpty(): array|bool {
                        $out = build();
                        return empty($out) ? true : $out;
                    }

                    /** @return non-empty-array<string, string>|true */
                    function runEquality(): array|bool {
                        $out = build();
                        return $out == [] ? true : $out;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAnOffsetOfAStaticConstantMakesItSet' => [
                'code' => '<?php
                    class Handler {
                        protected const MAP = ["view" => ["read"], "revert" => ["write", "update"]];

                        public function check(string $operation): string {
                            if (isset(static::MAP[$operation])) {
                                return static::MAP[$operation][0];
                            }

                            return "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClassConstType'],
            ],
            'issetOnACountedShapeWithOnlyOptionalKeysLeavesTheOtherKey' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function f(array $x): string {
                        if (!$x) {
                            return "";
                        }

                        if (isset($x["a"])) {
                            return (string) $x["a"];
                        }

                        return $x["b"];
                    }',
            ],
            'shapesDifferingInOneKeyAreOneShape' => [
                'code' => '<?php
                    $x = rand(0, 1) ? ["a" => 1] : ["a" => 1, "b" => 2];',
                'assertions' => [
                    '$x===' => 'array{a: 1, b?: 2}',
                ],
            ],
            'unsealedShapesAreOneShape' => [
                'code' => '<?php
                    /** @return array{a: int, ...<string, int>}|array{b: string, ...<string, int>} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();',
                'assertions' => [
                    '$x===' => 'non-empty-array{b?: int|string, ...<string, int>}',
                ],
            ],
            'moreShapesThanTheLimitAreOneShape' => [
                'code' => '<?php
                    /**
                     * @return array{k: 1, a: 1}|array{k: 2, b: 2}|array{k: 3, c: 3}|array{k: 4, d: 4}|array{k: 5, e: 5}
                     *     |array{k: 6, f: 6}|array{k: 7, g: 7}|array{k: 8, h: 8}|array{k: 1, i: 9}
                     */
                    function f(): array {
                        return ["k" => 1, "a" => 1];
                    }

                    $x = f();',
                'assertions' => [
                    '$x===' => 'array{a?: 1, b?: 2, c?: 3, d?: 4, e?: 5, f?: 6, g?: 7, h?: 8, i?: 9, k: 1|2|3|4|5|6|7|8}',
                ],
            ],
            'moreTaggedShapesThanTheLimitAreKeptApart' => [
                'code' => '<?php
                    /**
                     * @return array{k: 1, a: 1}|array{k: 2, a: 2}|array{k: 3, a: 3}|array{k: 4, a: 4}|array{k: 5, a: 5}
                     *     |array{k: 6, a: 6}|array{k: 7, a: 7}|array{k: 8, a: 8}|array{k: 9, a: 9}
                     */
                    function f(): array {
                        return ["k" => 1, "a" => 1];
                    }

                    $x = f();',
                'assertions' => [
                    '$x===' => 'array{a: 1, k: 1}|array{a: 2, k: 2}|array{a: 3, k: 3}|array{a: 4, k: 4}'
                        . '|array{a: 5, k: 5}|array{a: 6, k: 6}|array{a: 7, k: 7}|array{a: 8, k: 8}|array{a: 9, k: 9}',
                ],
            ],
            'writeToANewLiteralOffsetWritesItInEachShape' => [
                'code' => '<?php
                    /** @return array{a: int}|array{b: string} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();
                    $x["c"] = 1;',
                'assertions' => [
                    '$x===' => 'array{a: int, c: 1}|array{b: string, c: 1}',
                ],
            ],
            'writeToALiteralOffsetOfEachShapeKeepsThemApart' => [
                'code' => '<?php
                    /** @return array{t: "a", a: int}|array{t: "b", b: string} */
                    function f(): array {
                        return ["t" => "a", "a" => 1];
                    }

                    $x = f();
                    $x["t"] = "b";',
                'assertions' => [
                    '$x===' => 'array{a: int, t: \'b\'}|array{b: string, t: \'b\'}',
                ],
            ],
            'writeToALiteralOffsetOfOneShapeAddsItToTheOthers' => [
                'code' => '<?php
                    /** @return array{t: "a", a: int}|array{t: "b", b: string} */
                    function f(): array {
                        return ["t" => "a", "a" => 1];
                    }

                    $x = f();
                    $x["a"] = 5;',
                'assertions' => [
                    '$x===' => 'array{a: 5, b: string, t: \'b\'}|array{a: 5, t: \'a\'}',
                ],
            ],
            'writeToAnIntOffsetOfShapesThatAreNoListsKeepsThemApart' => [
                'code' => '<?php
                    /** @return array{5: "x", 7: 1, 9: int}|array{5: "y", 7: 2, 9: int} */
                    function f(): array {
                        return random_int(0, 1) ? [5 => "x", 7 => 1, 9 => 1] : [5 => "y", 7 => 2, 9 => 1];
                    }

                    $a = f();
                    $a[9] = "z";',
                'assertions' => ['$a===' => "array{5: 'x', 7: 1, 9: 'z'}|array{5: 'y', 7: 2, 9: 'z'}"],
            ],
            'writeToAnIntOffsetOfEachListKeepsTheListsApart' => [
                'code' => '<?php
                    /** @return list{"x", int, 1}|list{"y", int, 2} */
                    function f(): array {
                        return random_int(0, 1) ? ["x", 1, 1] : ["y", 1, 2];
                    }

                    $a = f();
                    $a[1] = "z";',
                'assertions' => ['$a===' => "list{'x', 'z', 1}|list{'y', 'z', 2}"],
            ],
            'nestedWriteToALiteralOffsetKeepsTheOtherKeysOfTheShapes' => [
                'code' => '<?php
                    /** @return array{a: 1, b: "x", c: array{n: int}, d?: 1}|array{a: 2, b: "y", c: array{n: int}} */
                    function f(): array {
                        return random_int(0, 1)
                            ? ["a" => 1, "b" => "x", "c" => ["n" => 1]]
                            : ["a" => 2, "b" => "y", "c" => ["n" => 1]];
                    }

                    $x = f();
                    $x["c"]["n"] = "z";
                    $b = $x["b"];
                    $d = $x["d"] ?? null;',
                'assertions' => [
                    '$x===' => "array{a: 1, b: 'x', c: array{n: 'z'}, d?: 1}|array{a: 2, b: 'y', c: array{n: 'z'}}",
                    '$b===' => "'x'|'y'",
                    '$d===' => '1|null',
                ],
            ],
            'successiveWritesToLiteralOffsetsKeepTheShapesApart' => [
                'code' => '<?php
                    /** @return array{t: "a", a: int}|array{t: "b", b: string} */
                    function f(): array {
                        return ["t" => "a", "a" => 1];
                    }

                    $x = f();
                    $x["c"] = 1;
                    $x["d"] = "d";
                    $x["c"] = 2;',
                'assertions' => [
                    '$x===' => 'array{a: int, c: 2, d: \'d\', t: \'a\'}|array{b: string, c: 2, d: \'d\', t: \'b\'}',
                ],
            ],
            'shapesMadeTheSameByAWriteAreOneShape' => [
                'code' => '<?php
                    /** @return array{t: "a", v: int}|array{t: "b", v: int} */
                    function f(): array {
                        return ["t" => "a", "v" => 1];
                    }

                    $x = f();
                    $x["t"] = "c";',
                'assertions' => [
                    '$x===' => 'array{t: \'c\', v: int}',
                ],
            ],
            'writeToALiteralOffsetKeepsAsManyShapesAsTheLimitAllows' => [
                'code' => '<?php
                    /**
                     * @return array{k: 1, a: 1}|array{k: 2, b: 2}|array{k: 3, c: 3}|array{k: 4, d: 4}|array{k: 5, e: 5}
                     *     |array{k: 6, f: 6}|array{k: 7, g: 7}|array{k: 8, h: 8}
                     */
                    function f(): array {
                        return ["k" => 1, "a" => 1];
                    }

                    $x = f();
                    $x["z"] = 0;',
                'assertions' => [
                    '$x===' => 'array{a: 1, k: 1, z: 0}|array{b: 2, k: 2, z: 0}|array{c: 3, k: 3, z: 0}'
                        . '|array{d: 4, k: 4, z: 0}|array{e: 5, k: 5, z: 0}|array{f: 6, k: 6, z: 0}'
                        . '|array{g: 7, k: 7, z: 0}|array{h: 8, k: 8, z: 0}',
                ],
            ],
            'nestedWriteToALiteralOffsetKeepsTheShapesApart' => [
                'code' => '<?php
                    /** @return array{t: "a", a: int}|array{t: "b", b: string} */
                    function f(): array {
                        return ["t" => "a", "a" => 1];
                    }

                    $x = ["k" => f()];
                    $x["k"]["t"] = "b";',
                'assertions' => [
                    '$x===' => 'array{k: array{a: int, t: \'b\'}|array{b: string, t: \'b\'}}',
                ],
            ],
            'writeToAnIntOffsetWritesItInEachList' => [
                'code' => '<?php
                    /** @return list{int}|list{string, string} */
                    function f(): array {
                        return [1];
                    }

                    $x = f();
                    $x[2] = "z";',
                'assertions' => [
                    '$x===' => 'array{0: int, 2: \'z\'}|list{string, string, \'z\'}',
                ],
            ],
            'writeToAnIntOffsetOfOneListAddsItToTheOthers' => [
                'code' => '<?php
                    /** @return list{int}|list{string, string, string} */
                    function f(): array {
                        return [1];
                    }

                    $x = f();
                    $x[1] = "z";',
                'assertions' => [
                    '$x===' => 'list{int, \'z\'}|list{string, \'z\', string}',
                ],
            ],
            'nestedWriteToALiteralOffsetOfEachShapeKeepsTheOuterShapesApart' => [
                'code' => '<?php
                    /** @return array{k: array{t: "a"}, a: int}|array{k: array{t: "b"}, b: string} */
                    function f(): array {
                        return ["k" => ["t" => "a"], "a" => 1];
                    }

                    $x = f();
                    $x["k"]["t"] = "c";',
                'assertions' => [
                    '$x===' => 'array{a: int, k: array{t: \'c\'}}|array{b: string, k: array{t: \'c\'}}',
                ],
            ],
            'writeToALiteralOffsetInALoopKeepsTheShapesApart' => [
                'code' => '<?php
                    /** @return array{t: "a", a: int}|array{t: "b", b: string} */
                    function f(): array {
                        return ["t" => "a", "a" => 1];
                    }

                    /** @var list<int> $rows */
                    $rows = [];
                    $x = f();
                    foreach ($rows as $row) {
                        $x["t"] = "b";
                    }',
                'assertions' => [
                    '$x===' => 'array{a: int, t: \'a\'|\'b\'}|array{b: string, t: \'b\'}',
                ],
            ],
            'literalWritesToAnItemWrittenUnderAnUnknownKeyInALoopKeepItKnown' => [
                'code' => '<?php
                    /** @return mixed */
                    function getRows() {
                        return [];
                    }

                    function f(): array {
                        $form = [];
                        $form["t"] = ["#tree" => true, "#header" => ["a", "b"]];
                        foreach (getRows() as $id => $row) {
                            $form["t"][$id] = ["#attributes" => ["id" => "x"], "#row" => $row];
                            if ($id !== "default") {
                                $form["t"][$id]["#attributes"]["class"][] = "draggable";
                            }
                            $form["t"][$id]["title"] = 1;
                        }
                        return $form;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayOffset'],
            ],
            'shapeOfANonEmptyShapeIsNotHeldByTheShapeOfThePossiblyEmptyOne' => [
                'code' => '<?php
                    /** @return non-empty-array{a?: int, b?: int} */
                    function n(): array {
                        return ["a" => 1];
                    }

                    /** @return array{a?: int, b?: int} */
                    function e(): array {
                        return [];
                    }

                    /** @var bool $b */
                    $b = true;
                    /** @var bool $d */
                    $d = true;
                    $x = $b ? ["t" => 1, "k" => n()] : ($d ? ["t" => 1, "k" => e()] : ["u" => "z"]);',
                'assertions' => [
                    '$x===' => 'array{k: array{a?: int, b?: int}, t: 1}|array{u: \'z\'}',
                ],
            ],
            'shapeOfAListIsNotHeldByTheShapeOfTheCallableArray' => [
                'code' => '<?php
                    /** @return callable-array{0: object, 1: non-empty-string} */
                    function c(): array {
                        return [new stdClass, "f"];
                    }

                    /** @return list{object, non-empty-string} */
                    function l(): array {
                        return [new stdClass, "f"];
                    }

                    /** @var bool $b */
                    $b = true;
                    /** @var bool $d */
                    $d = true;
                    $x = $b ? ["t" => 1, "k" => c()] : ($d ? ["t" => 1, "k" => l()] : ["u" => "z"]);',
                'assertions' => [
                    '$x===' => 'array{k: array{0: object, 1: non-empty-string}, t: 1}|array{u: \'z\'}',
                ],
            ],
            'writeToANonLiteralOffsetMakesOneShapeOfTheUnion' => [
                'code' => '<?php
                    /** @return array{a: int}|array{b: string} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    /** @var string $k */
                    $k = "c";
                    $x = f();
                    $x[$k] = 1;',
                'assertions' => [
                    '$x===' => 'non-empty-array<string, int|string>',
                ],
            ],
            'unsetOfALiteralOffsetRemovesItFromEachShape' => [
                'code' => '<?php
                    /** @return array{a: int, c: int}|array{b: string, c: string} */
                    function f(): array {
                        return ["a" => 1, "c" => 1];
                    }

                    $x = f();
                    unset($x["c"]);',
                'assertions' => [
                    '$x===' => 'array{a: int}|array{b: string}',
                ],
            ],
            'unsetOfAnOffsetOfOneShapeKeepsTheShapesApart' => [
                'code' => '<?php
                    /** @return array{t: "a", a: int}|array{t: "b", b: string} */
                    function f(): array {
                        return ["t" => "a", "a" => 1];
                    }

                    $x = f();
                    unset($x["a"]);',
                'assertions' => [
                    '$x===' => 'array{b: string, t: \'b\'}|array{t: \'a\'}',
                ],
            ],
            'unsetOfALiteralOffsetOfAnItemKeepsItsShapesApart' => [
                'code' => '<?php
                    /** @return array{a: int, c: int}|array{b: string, c: string} */
                    function f(): array {
                        return ["a" => 1, "c" => 1];
                    }

                    $x = ["k" => f()];
                    unset($x["k"]["c"]);',
                'assertions' => [
                    '$x===' => 'array{k: array{a: int}|array{b: string}}',
                ],
            ],
            'nestedUnsetOfALiteralOffsetKeepsTheShapesApart' => [
                'code' => '<?php
                    /** @return array{k: array{t: "a", u: int}, a: int}|array{k: array{t: "b", u: int}, b: string} */
                    function f(): array {
                        return ["k" => ["t" => "a", "u" => 1], "a" => 1];
                    }

                    $x = f();
                    unset($x["k"]["u"]);',
                'assertions' => [
                    '$x===' => 'array{a: int, k: array{t: \'a\'|\'b\'}}|array{b: string, k: array{t: \'a\'|\'b\'}}',
                ],
            ],
            'unsetOfANonLiteralOffsetMakesOneShapeOfTheUnion' => [
                'code' => '<?php
                    /** @return array{a: int}|array{b: string} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    /** @var string $k */
                    $k = "a";
                    $x = f();
                    unset($x[$k]);',
                'assertions' => [
                    '$x===' => 'array{a?: int, b?: string}',
                ],
            ],
            'arrayMapKeepsTheKeysOfEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b?: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $x = array_map(fn($i) => $i, f());',
                'assertions' => [
                    '$x===' => 'array{a: int|string, type: int|string}|array{b?: int|string, type: int|string}',
                ],
            ],
            'arrayMapOfANamedFunctionKeepsTheKeysOfEachShape' => [
                'code' => '<?php
                    /** @return array{a: int}|array{b: float} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = array_map("strval", f());',
                'assertions' => [
                    '$x===' => 'array{a: non-empty-string}|array{b: non-empty-string}',
                ],
            ],
            'arrayMapOfShapesAndAnotherArrayIsAList' => [
                'code' => '<?php
                    /** @return array{a: int}|array{b: string} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = array_map(fn($i, $j) => $i, f(), [1]);',
                'assertions' => [
                    '$x===' => 'non-empty-list<int|string>',
                ],
            ],
            'arrayMapOfListShapesKeepsEachList' => [
                'code' => '<?php
                    /** @return list{int}|list{int, int, int} */
                    function f(): array {
                        return [1];
                    }

                    $x = array_map(fn(int $i): string => (string) $i, f());',
                'assertions' => [
                    '$x===' => 'list{decimal-int-string, decimal-int-string, decimal-int-string}|list{decimal-int-string}',
                ],
            ],
            'arrayFilterKeepsTheKeysOfEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $x = array_filter(f());',
                'assertions' => [
                    '$x===' => 'array{a?: int, type: \'a\'}|array{b?: non-falsy-string, type: \'b\'}',
                ],
            ],
            'arrayFilterOfAShapeThatBecomesEmptyMakesTheOtherKeysOptional' => [
                'code' => '<?php
                    /** @return array{a: 0}|array{b: 1} */
                    function f(): array {
                        return ["a" => 0];
                    }

                    $x = array_filter(f());',
                'assertions' => [
                    '$x===' => 'array{b?: 1}',
                ],
            ],
            'arrayMergeMergesEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $m = array_merge(f(), ["z" => 1]);',
                'assertions' => [
                    '$m===' => 'array{a: int, type: \'a\', z: 1}|array{b: string, type: \'b\', z: 1}',
                ],
            ],
            'arrayMergeMergesEachShapeWithEachShapeOfTheOtherArray' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    /** @return array{c: int}|array{d: string} */
                    function g(): array {
                        return ["c" => 1];
                    }

                    $m = array_merge(f(), g());',
                'assertions' => [
                    '$m===' => 'array{a: int, c: int, type: \'a\'}|array{a: int, d: string, type: \'a\'}'
                        . '|array{b: string, c: int, type: \'b\'}|array{b: string, d: string, type: \'b\'}',
                ],
            ],
            'arrayMergeOverwritesTheKeyOfEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $m = array_merge(f(), ["type" => "c"]);',
                'assertions' => [
                    '$m===' => 'array{a: int, type: \'c\'}|array{b: string, type: \'c\'}',
                ],
            ],
            'arrayMergeRenumbersTheItemsAfterEachList' => [
                'code' => '<?php
                    /** @return list{"pipe", "r"}|list{"file", string, "w"} */
                    function f(): array {
                        return ["pipe", "r"];
                    }

                    $m = array_merge(f(), ["s"]);',
                'assertions' => [
                    '$m===' => 'list{\'file\', string, \'w\', \'s\'}|list{\'pipe\', \'r\', \'s\'}',
                ],
            ],
            'arrayMergeOfThreeArraysMergesEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    /** @return array{c: int}|array{d: string} */
                    function g(): array {
                        return ["c" => 1];
                    }

                    $m = array_merge(f(), ["z" => 1], g());',
                'assertions' => [
                    '$m===' => 'array{a: int, c: int, type: \'a\', z: 1}|array{a: int, d: string, type: \'a\', z: 1}'
                        . '|array{b: string, c: int, type: \'b\', z: 1}|array{b: string, d: string, type: \'b\', z: 1}',
                ],
            ],
            'arrayMergeOfShapesAndAnUnsealedArrayIsOneShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    /** @return array<string, int> */
                    function g(): array {
                        return [];
                    }

                    $m = array_merge(f(), g());',
                'assertions' => [
                    '$m===' => 'array{b?: int|string, type: \'a\'|\'b\'|int, ...<string, int>}',
                ],
            ],
            'arrayMergeOfAnUnpackedListOfKnownLengthMergesEachItem' => [
                'code' => '<?php
                    /** @return list{array{b: int}, array{c: int}} */
                    function f(): array {
                        return [["b" => 1], ["c" => 1]];
                    }

                    $m = array_merge(...f());',
                'assertions' => [
                    '$m===' => 'array{b: int, c: int}',
                ],
            ],
            'arrayMergeOfAnUnpackedUnionOfListsMergesTheItemsOfEach' => [
                'code' => '<?php
                    /** @return list{array{a: int}}|list{array{b: int}, array{c: int}} */
                    function f(): array {
                        return [["a" => 1]];
                    }

                    $m = array_merge(...f());',
                'assertions' => [
                    '$m===' => 'array{a: int}|array{b: int, c: int}',
                ],
            ],
            'arrayMergeOfAnUnpackedListMergesEachShapeOfItsItems' => [
                'code' => '<?php
                    /** @return list{array{type: "a", a: int}|array{type: "b", b: string}, array{z: 1}} */
                    function f(): array {
                        return [["type" => "a", "a" => 1], ["z" => 1]];
                    }

                    $m = array_merge(...f());',
                'assertions' => [
                    '$m===' => 'array{a: int, type: \'a\', z: 1}|array{b: string, type: \'b\', z: 1}',
                ],
            ],
            'arrayMergeOfAnUnpackedListOfMoreShapesThanTheLimitMergesEachItem' => [
                'code' => '<?php
                    /**
                     * @return list{
                     *     array{a1: int}|array{b1: int},
                     *     array{a2: int}|array{b2: int},
                     *     array{a3: int}|array{b3: int},
                     *     array{a4: int}|array{b4: int},
                     *     array{a5: int}|array{b5: int},
                     *     array{a6: int}|array{b6: int},
                     *     array{a7: int}|array{b7: int}
                     * }
                     */
                    function f(): array {
                        return [["a1" => 1], ["a2" => 1], ["a3" => 1], ["a4" => 1], ["a5" => 1], ["a6" => 1], ["a7" => 1]];
                    }

                    $m = array_merge(...f());',
                'assertions' => [
                    '$m===' => 'non-empty-array{a1?: int, a2?: int, a3?: int, a4?: int, a5?: int, a6?: int, a7?: int, b1?: int, b2?: int'
                        . ', b3?: int, b4?: int, b5?: int, b6?: int, b7?: int}',
                ],
            ],
            'arrayMergeOfAListUnpackedAfterMoreShapesThanTheLimitMergesEachItem' => [
                'code' => '<?php
                    /**
                     * @return array{a1: int}|array{a2: int}|array{a3: int}|array{a4: int}|array{a5: int}|array{a6: int}
                     *     |array{a7: int}|array{a8: int}
                     */
                    function f(): array {
                        return ["a1" => 1];
                    }

                    /** @return list{array{b: int}, array{c: int}}|list{array{d: int}, array{e: int}} */
                    function g(): array {
                        return [["b" => 1], ["c" => 1]];
                    }

                    $m = array_merge(f(), f(), ...g());',
                'assertions' => [
                    '$m===' => 'non-empty-array{a1?: int, a2?: int, a3?: int, a4?: int, a5?: int, a6?: int, a7?: int, a8?: int'
                        . ', b?: int, c?: int, d?: int, e?: int}',
                ],
            ],
            'arrayMergeRecursiveOfAnUnpackedListOfKnownLengthMergesEachItem' => [
                'code' => '<?php
                    /** @return list{array{b: int}, array{c: int}} */
                    function f(): array {
                        return [["b" => 1], ["c" => 1]];
                    }

                    $m = array_merge_recursive(...f());',
                'assertions' => [
                    '$m===' => 'array{b: int, c: int}',
                ],
            ],
            'arrayReplaceReplacesInEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $m = array_replace(f(), ["z" => 1]);',
                'assertions' => [
                    '$m===' => 'array{a: int, type: \'a\', z: 1}|array{b: string, type: \'b\', z: 1}',
                ],
            ],
            'arrayMergeRecursiveOfShapesOfOtherKeysMergesEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $m = array_merge_recursive(f(), ["z" => 1]);',
                'assertions' => [
                    '$m===' => 'array{a: int, type: \'a\', z: 1}|array{b: string, type: \'b\', z: 1}',
                ],
            ],
            'plusAddsToEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $m = f() + ["z" => 1];',
                'assertions' => [
                    '$m===' => 'array{a: int, type: \'a\', z: 1}|array{b: string, type: \'b\', z: 1}',
                ],
            ],
            'plusAddsEachShapeOfTheRightArrayToEachShapeOfTheLeftOne' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    /** @return array{c: int}|array{d: string} */
                    function g(): array {
                        return ["c" => 1];
                    }

                    $m = f() + g();',
                'assertions' => [
                    '$m===' => 'array{a: int, c: int, type: \'a\'}|array{a: int, d: string, type: \'a\'}'
                        . '|array{b: string, c: int, type: \'b\'}|array{b: string, d: string, type: \'b\'}',
                ],
            ],
            'plusKeepsTheKeyOfEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $m = f() + ["type" => "c", "q" => 2];',
                'assertions' => [
                    '$m===' => 'array{a: int, q: 2, type: \'a\'}|array{b: string, q: 2, type: \'b\'}',
                ],
            ],
            'plusAddsOnlyTheItemsPastTheEndOfEachList' => [
                'code' => '<?php
                    /** @return list{"pipe", "r"}|list{"file", string, "w"} */
                    function f(): array {
                        return ["pipe", "r"];
                    }

                    $m = f() + [5, 6, 7, 8];',
                'assertions' => [
                    '$m===' => 'array{0: \'file\', 1: string, 2: \'w\', 3: 8}|array{0: \'pipe\', 1: \'r\', 2: 7, 3: 8}',
                ],
            ],
            'plusOfShapesAndAnUnsealedArrayIsOneShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    /** @return array<string, int> */
                    function g(): array {
                        return [];
                    }

                    $m = f() + g();',
                'assertions' => [
                    '$m===' => 'array{b?: int|string, type: \'a\'|\'b\', ...<string, int>}',
                ],
            ],
            'plusOfShapesWithAnOptionalKeyKeepsItOptional' => [
                'code' => '<?php
                    /** @return array{host: "h"}|array{host?: string, path: string} */
                    function f(): array {
                        return ["host" => "h"];
                    }

                    /** @return array<string, mixed> */
                    function g(): array {
                        return [];
                    }

                    $m = f() + g();',
                'assertions' => [
                    '$m===' => 'non-empty-array{host?: mixed|string, ...<string, mixed>}',
                ],
            ],
            'spreadOfShapesKeepsThemApart' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $m = [...f(), "z" => 1];',
                'assertions' => [
                    '$m===' => 'array{a: int, type: \'a\', z: 1}|array{b: string, type: \'b\', z: 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'spreadOfShapesOverwritesTheKeyOfEachShape' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    $m = ["type" => "c", ...f()];',
                'assertions' => [
                    '$m===' => 'array{a: int, type: \'a\'}|array{b: string, type: \'b\'}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'spreadOfShapesAddsEachShapeToEachShapeSpreadBefore' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function f(): array {
                        return ["type" => "a", "a" => 1];
                    }

                    /** @return array{c: int}|array{d: string} */
                    function g(): array {
                        return ["c" => 1];
                    }

                    $m = [...f(), ...g()];',
                'assertions' => [
                    '$m===' => 'array{a: int, c: int, type: \'a\'}|array{a: int, d: string, type: \'a\'}'
                        . '|array{b: string, c: int, type: \'b\'}|array{b: string, d: string, type: \'b\'}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'itemsAfterASpreadListAreAfterTheEndOfEachList' => [
                'code' => '<?php
                    /** @return list{"pipe", "r"}|list{"file", string, "w"} */
                    function f(): array {
                        return ["pipe", "r"];
                    }

                    $m = [0, ...f(), 5];',
                'assertions' => [
                    '$m===' => 'list{0, \'file\', string, \'w\', 5}|list{0, \'pipe\', \'r\', 5}',
                ],
            ],
            'spreadOfAnUnsealedListAfterListsIsOneList' => [
                'code' => '<?php
                    /** @return list{"pipe", "r"}|list{"file", string, "w"} */
                    function f(): array {
                        return ["pipe", "r"];
                    }

                    /** @return list<int> */
                    function g(): array {
                        return [];
                    }

                    $m = [...f(), ...g(), 9];',
                'assertions' => [
                    '$m===' => 'list{0: \'file\'|\'pipe\', 1: string, 2?: \'w\'|int, ...<int>}',
                ],
            ],
            'unionOfShapesIsAcceptedWhereTheSameUnionIsExpected' => [
                'code' => '<?php
                    /**
                     * @param array{a: int}|array{b: string} $x
                     * @return array{a: int}|array{b: string}
                     */
                    function f(array $x): array {
                        return $x;
                    }

                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}

                    g(f(["a" => 1]));',
            ],
            'eachShapeOfAUnionFitsOneOfTheExpectedShapes' => [
                'code' => '<?php
                    /** @param array{c: bool}|array{b: string}|array{a: int} $x */
                    function takes(array $x): void {}

                    /** @param array{a: 1}|array{b: "x"} $y */
                    function f(array $y): void {
                        takes($y);
                    }',
            ],
            'shapeWithAnOptionalKeyFitsTheShapesThatKeyPicks' => [
                'code' => '<?php
                    /** @param array{a?: int, b: string}|array{a: int} $x */
                    function takes(array $x): void {}

                    /** @param array{a: int, b?: string} $y */
                    function f(array $y): void {
                        takes($y);
                    }',
            ],
            'shapeWithOptionalKeysOfEveryShapeFitsTheShapesItsOtherKeyPicks' => [
                'code' => '<?php
                    /** @param array{a?: int, b: string, w?: int, x?: int, y?: int, z?: int}|array{a: int, w?: int, x?: int, y?: int, z?: int} $x */
                    function takes(array $x): void {}

                    /** @param array{w?: int, x?: int, y?: int, z?: int, a: int, b?: string} $y */
                    function f(array $y): void {
                        takes($y);
                    }',
            ],
            'shapeFittingOneShapeAsItIsNeedsNoCastForAnother' => [
                'code' => '<?php
                    /** @param array{a: string, b?: int}|array{a: stringable-object, c?: int} $x */
                    function takes(array $x): void {}

                    /** @param array{a: stringable-object} $y */
                    function f(array $y): void {
                        takes($y);
                    }',
            ],
            'valuesOfAShapeFitAnArrayOfAUnionOfShapesOneByOne' => [
                'code' => '<?php
                    /** @return array<string, array{a: int, c: int}|array{b: string}> */
                    function f(): array {
                        return [
                            "k1" => ["a" => 1, "c" => 1],
                            "k2" => ["a" => 2, "c" => 2],
                            "k3" => ["a" => 3, "c" => 3],
                            "k4" => ["a" => 4, "c" => 4],
                            "k5" => ["a" => 5, "c" => 5],
                            "k6" => ["a" => 6, "c" => 6],
                            "k7" => ["a" => 7, "c" => 7],
                            "k8" => ["a" => 8, "c" => 8],
                            "k9" => ["b" => "x"],
                        ];
                    }',
            ],
            'templateOfAUnionOfShapesIsStillInferredFromTheArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{type: "a", a: T}|array{type: "b", b: string} $x
                     * @return T|null
                     */
                    function f(array $x) {
                        return $x["type"] === "a" ? $x["a"] : null;
                    }

                    $r = f(["type" => "a", "a" => 1]);',
                'assertions' => [
                    '$r===' => '1|null',
                ],
            ],
            'shapeWithNoKeyLeftAfterNotIssetIsTheEmptyArray' => [
                'code' => '<?php
                    /** @return array{a?: int}|array{b: string} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    if (isset($x["a"])) {
                        exit;
                    }',
                'assertions' => [
                    '$x===' => 'array{b?: string}',
                ],
            ],
            'shapeOfIntsIsNotHeldByAShapeOfFloats' => [
                'code' => '<?php
                    /** @return array{a: float, z?: int}|array{a: int}|array{b: string} */
                    function f(): array {
                        return ["a" => 1];
                    }

                    $x = f();
                    if (isset($x["z"])) {
                        exit;
                    }',
                'assertions' => [
                    '$x===' => 'array{a: float|int}|array{b: string}',
                ],
            ],
            'shapeOfNestedShapesIsNotHeldByTheirCombinedProperties' => [
                'code' => '<?php
                    /**
                     * @return array{a: array{foo: int}|array{bar: string}, z?: int}|array{a: array{foo?: int, bar?: string}}|array{b: string}
                     */
                    function f(): array {
                        return ["b" => ""];
                    }

                    $x = f();
                    if (isset($x["z"])) {
                        exit;
                    }',
                'assertions' => [
                    '$x===' => 'array{a: array{bar?: string, foo?: int}}|array{b: string}',
                ],
            ],
            'notIssetAsOneAlternativeKeepsTheShapeWithTheOffset' => [
                'code' => '<?php
                    /** @return array{a: int, tag: 1}|array{b: string, tag: 2} */
                    function f(): array {
                        return ["b" => "", "tag" => 2];
                    }

                    $x = f();
                    $y = null;
                    if (!isset($x["a"]) || $x["a"] === 1) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{a: 1, tag: 1}|array{b: string, tag: 2}|null',
                ],
            ],
            'negatedIssetAndComparisonKeepsTheShapeWithTheOffset' => [
                'code' => '<?php
                    /** @return array{a: int, tag: 1}|array{b: string, tag: 2} */
                    function f(): array {
                        return ["b" => "", "tag" => 2];
                    }

                    $x = f();
                    if (isset($x["a"]) && $x["a"] !== 1) {
                        exit;
                    }',
                'assertions' => [
                    '$x===' => 'array{a: 1, tag: 1}|array{b: string, tag: 2}',
                ],
            ],
            'keyDoesNotExistAsOneAlternativeKeepsTheShapeWithTheOffset' => [
                'code' => '<?php
                    /** @return array{a: int, tag: 1}|array{b: string, tag: 2} */
                    function f(): array {
                        return ["b" => "", "tag" => 2];
                    }

                    $x = f();
                    $y = null;
                    if (!array_key_exists("a", $x) || $x["a"] === 1) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'array{a: 1, tag: 1}|array{b: string, tag: 2}|null',
                ],
            ],
            'notIssetKeepsTheShapeWhoseMixedOffsetMayBeNull' => [
                'code' => '<?php
                    /** @return array{a: mixed, tag: 1}|array{b: string, tag: 2} */
                    function f(): array {
                        return ["b" => "", "tag" => 2];
                    }

                    $x = f();
                    if (isset($x["a"])) {
                        exit;
                    }',
                'assertions' => [
                    '$x===' => 'array{a: null, tag: 1}|array{b: string, tag: 2}',
                ],
            ],
            'truthyShapeWithMoreOptionalKeysThanShapesKeptApartIsOneNonEmptyShape' => [
                'code' => '<?php
                    /** @return array{k0?: int, k1?: int, k2?: int, k3?: int, k4?: int, k5?: int, k6?: int, k7?: int, k8?: int} */
                    function f(): array {
                        return [];
                    }

                    $x = f();
                    $y = null;
                    if ($x) {
                        $y = $x;
                    }',
                'assertions' => [
                    '$y===' => 'non-empty-array{k0?: int, k1?: int, k2?: int, k3?: int, k4?: int, k5?: int, k6?: int, k7?: int, k8?: int}|null',
                ],
            ],
            'unionOfShapesReturnedByAClosureIsInParentheses' => [
                'code' => '<?php
                    /** @return Closure():(array{a: int}|array{b: string}) */
                    function f(): Closure {
                        return static fn(): array => ["a" => 1];
                    }

                    $c = f();',
                'assertions' => [
                    '$c===' => 'Closure[impure]():(array{a: int}|array{b: string})',
                ],
            ],
            'itemsWrittenKeyByKeyInALoopAreOneShape' => [
                'code' => '<?php
                    /** @var list<array{k: string, c: string, t: string, u: bool}> $rows */
                    $rows = [];
                    $ary = [];
                    foreach ($rows as $row) {
                        $ary[$row["k"]]["a"] = $row["c"];
                        $ary[$row["k"]]["b"] = $row["u"];
                        $ary[$row["k"]]["c"] = $row["t"];
                    }

                    foreach ($ary as $data) {
                    }',
                'assertions' => [
                    '$ary===' => 'array<string, array{a: string, b: bool, c: string}>',
                ],
            ],
            'itemsWrittenKeyByKeyInTwoLevelsOfNonLiteralKeysAreOneShape' => [
                'code' => '<?php
                    /** @var string $k */
                    $k = "x";
                    /** @var string $m */
                    $m = "y";
                    $ary = [];
                    $ary[$k][$m]["a"] = 1;
                    $ary[$k][$m]["b"] = 2;
                    $ary[$k][$m]["c"] = 3;',
                'assertions' => [
                    '$ary===' => 'non-empty-array<string, non-empty-array<string, array{a: 1, b: 2, c: 3}>>',
                ],
            ],
            'unionOfShapesOfAnArrayIsKeptWhenAnotherKeyIsWritten' => [
                'code' => '<?php
                    /** @var array<string, array{a: int}|array{b: string}> $ary */
                    $ary = [];
                    /** @var string $k */
                    $k = "x";
                    $ary[$k] = ["a" => 1];',
                'assertions' => [
                    '$ary===' => 'non-empty-array<string, array{a: int}|array{b: string}>',
                ],
            ],
            'shapesBesideTheEmptyArrayOfAnArrayAreKeptWhenAnotherKeyIsWritten' => [
                'code' => '<?php
                    /** @var list<array{a: int, b: string}|array{}> $ary */
                    $ary = [];
                    /** @var string $k */
                    $k = "x";
                    $ary[$k] = ["c" => true];',
                'assertions' => [
                    '$ary===' => 'non-empty-array<int<0, max>|string, array<never, never>|array{a: int, b: string}|array{c: true}>',
                ],
            ],
            'shapesBesideTheEmptyArrayOfTheItemsOfAListAreKeptWhenAnIntKeyIsWritten' => [
                'code' => '<?php
                    /** @var list{array{a: int, b: string}|array{}, array{c: int, d: string}|array{}} $ary */
                    $ary = [[], []];
                    /** @var int $k */
                    $k = 5;
                    $ary[$k] = ["e" => true];',
                'assertions' => [
                    '$ary===' => 'non-empty-array<int, array<never, never>|array{a: int, b: string}|array{c: int, d: string}|array{e: true}>',
                ],
            ],
            'shapesBesideTheEmptyArrayOfANestedListAreKeptWhenAnIntKeyIsWritten' => [
                'code' => '<?php
                    /** @var array<string, list<array{a: int, b: string}|array{}>> $ary */
                    $ary = [];
                    /** @var int $k */
                    $k = 5;
                    $ary["x"][$k] = ["c" => true];
                    $x = $ary["x"];',
                'assertions' => [
                    '$x===' => 'non-empty-array<int, array<never, never>|array{a: int, b: string}|array{c: true}>',
                ],
            ],
            'countIsNotRedundantWhenOneShapeMayHaveFewerItems' => [
                'code' => '<?php
                    /** @param array{a: int, b: int}|array{c: int, d?: int, e?: int} $x */
                    function f(array $x): int {
                        if (count($x) >= 2) {
                            return 1;
                        }

                        return 0;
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
            'offsetOfTheOtherShapeIsNotThere' => [
                'code' => '<?php
                    /** @param array{valid: false}|array{valid: true, moreStuff: int} $input */
                    function f(array $input): int {
                        if ($input["valid"] === false) {
                            return $input["moreStuff"];
                        }

                        return 0;
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'nestedWriteToATemplateOfDisjointShapesIsNoLongerTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array{k: "a", n: array{m: int}}|array{k: "b", n: array{m: int}, z: 1}
                     * @param T $a
                     * @return T
                     */
                    function f(array $a): array {
                        $a["n"]["m"] = 3;

                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'keysOfDifferentShapesAreNeverBothSet' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: string} $x */
                    function f(array $x): void {
                        if (isset($x["a"]) && isset($x["b"])) {
                            echo "both";
                        }
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'offsetOfOneShapeIsStillPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: string} $x */
                    function f(array $x): int {
                        return $x["a"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'unionOfShapesWithAKeyEachIsAlwaysTruthy' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: string} $x */
                    function f(array $x): void {
                        if ($x) {
                            echo "filled";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'optionalKeyOfACountedShapeIsStillPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function f(array $x): int {
                        if (count($x) > 0) {
                            return $x["a"];
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'argumentMixingTheKeysOfTwoShapesIsNotAccepted' => [
                'code' => '<?php
                    /** @param array{type: "a", a: int}|array{type: "b", b: string} $x */
                    function takes(array $x): void {}

                    takes(["type" => "a", "a" => 1]);
                    takes(["type" => "b", "b" => ""]);
                    takes(["type" => "a", "b" => "oops"]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:27',
            ],
            'argumentOfAShapeWithAWrongValueIsNotBlamedOnItsKeys' => [
                'code' => '<?php
                    /** @param array{type: "a", a: int}|array{type: "b", b: string} $x */
                    function takes(array $x): void {}

                    takes(["type" => "a", "a" => "1"]);',
                'error_message' => 'but array{a: \'1\', type: \'a\'} provided',
            ],
            'argumentWithAKeyNoShapeHasIsBlamedOnIt' => [
                'code' => '<?php
                    /** @param array{type: "a", a: int}|array{type: "b", b: string} $x */
                    function takes(array $x): void {}

                    takes(["type" => "a", "a" => 1, "c" => true]);',
                'error_message' => 'c: true, type: \'a\'} provided' . "\n" . '  extra key \'c',
            ],
            'argumentWithAValueEveryShapeRejectsIsBlamedOnIt' => [
                'code' => '<?php
                    /** @param array{kind: "a", a: int, n: int}|array{kind: "b", n: int} $x */
                    function takes(array $x): void {}

                    /** @param array{kind: "b", a?: int, n: string, extra: int} $y */
                    function f(array $y): void {
                        takes($y);
                    }',
                'error_message' => 'provided' . "\n"
                    . '  offset \'n\' expects int, string provided' . "\n"
                    . '  extra key \'extra',
            ],
            'shapeFittingTheShapesItsOptionalKeyPicksByACastStillNeedsTheCast' => [
                'code' => '<?php
                    class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    /** @param array{a: string, b: int}|array{a: string, c?: bool} $x */
                    function takes(array $x): void {}

                    /** @param array{a: S, b?: int} $y */
                    function f(array $y): void {
                        takes($y);
                    }',
                'error_message' => 'ImplicitToStringCast',
            ],
            'argumentWithAKeyAShapeLacksIsNoParentTypeOfIt' => [
                'code' => '<?php
                    /** @param array{active: false, label: "...", url: null}|array{active: bool, label: string, page: array-key, url: ?string} $x */
                    function takes(array $x): void {}

                    /** @param list<string>|string $label */
                    function f($label, ?int $page, ?string $url): void {
                        takes(["url" => $url, "label" => $label, "page" => $page, "active" => false]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'argumentWithANestedKeyNamedLikeAKeyOfTheShapeIsACoercion' => [
                'code' => '<?php
                    /** @param array{a: array{x: int}, y: int}|array{b: int} $x */
                    function takes(array $x): void {}

                    /** @param array{a: array{x: int, y?: int}, y: int} $y */
                    function f(array $y): void {
                        takes($y);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'returnMixingTheKeysOfTwoShapesIsNotAccepted' => [
                'code' => '<?php
                    /** @return array{type: "a", a: int}|array{type: "b", b: string} */
                    function ret(): array {
                        return ["type" => "b", "a" => 1];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'propertyAssignmentMixingTheKeysOfTwoShapesIsNotAccepted' => [
                'code' => '<?php
                    class Foo {
                        /** @var array{type: "a", a: int}|array{type: "b", b: string} */
                        private array $x = ["type" => "a", "a" => 1];

                        public function set(): void {
                            $this->x = ["type" => "b", "b" => ""];
                            $this->x = ["type" => "b", "a" => 1];
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:40',
            ],
            'closureReturningTheKeysOfTwoShapesIsNotAccepted' => [
                'code' => '<?php
                    /** @param Closure(): (array{type: "a", a: int}|array{type: "b", b: string}) $c */
                    function takes(Closure $c): void {}

                    takes(fn(): array => ["type" => "a", "a" => 1]);
                    takes(fn(): array => ["type" => "b", "a" => 1]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:27',
            ],
            'closureTakingAShapeOfAnotherTypeThanTheTemplateIsNotAccepted' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @param callable(array{ok: true, value: T}|array{ok: false, error: string}): void $cb
                     */
                    function run($v, callable $cb): void {}

                    /** @param array{ok: true, value: int}|array{ok: false, error: string} $r */
                    function takesInt(array $r): void {}

                    /** @param array{ok: true, value: string}|array{ok: false, error: string} $r */
                    function takesString(array $r): void {}

                    run(5, "takesInt");
                    run(5, "takesString");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:21',
            ],
            'combinedShapeIsACoercionToTheShapesItCombines' => [
                'code' => '<?php
                    /** @param array{type: "a", a: int}|array{type: "b", b: string} $x */
                    function takes(array $x): void {}

                    /** @param array{type: "a"|"b", a?: int, b?: string} $y */
                    function f(array $y): void {
                        takes($y);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'listMixingTheItemsOfTwoListShapesIsNotAccepted' => [
                'code' => '<?php
                    /** @param list{int}|list{string, string} $x */
                    function takes(array $x): void {}

                    takes([1]);
                    takes(["a", "b"]);
                    takes([1, "b"]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:27',
            ],
            'exactCountOfMoreItemsThanAShapeHasIsImpossible' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: int} $x */
                    function f(array $x): void {
                        if (count($x) === 3) {
                            echo "three";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'partOfAShapeIsNotAcceptedBesideTheEmptyArray' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{} $x */
                    function take(array $x): void {}

                    take(["a" => 1]);',
                'error_message' => 'InvalidArgument',
            ],
            'partOfAShapeIsNotAcceptedInAnArrayOfShapesBesideTheEmptyArray' => [
                'code' => '<?php
                    /** @return array<int, array{a: string, b: string}|array{}> */
                    function f(): array {
                        return [
                            [],
                            ["a" => "1", "b" => "1"],
                            ["a" => "2", "b" => "2"],
                            ["a" => "3", "b" => "3"],
                            ["a" => "4", "b" => "4"],
                            ["a" => "5", "b" => "5"],
                            ["a" => "6", "b" => "6"],
                            ["a" => "7", "b" => "7"],
                            ["a" => "8", "b" => "8"],
                            ["a" => "9"],
                        ];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'partOfATemplatedShapeIsNotAcceptedBesideTheEmptyArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{a: T, b: string}|array{} $x
                     * @return T|null
                     */
                    function unwrap(array $x) {
                        return $x["a"] ?? null;
                    }

                    unwrap(["b" => "x"]);',
                'error_message' => 'InvalidArgument',
            ],
            'shapeOfOptionalKeysIsNotAcceptedBesideTheEmptyArray' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{} $x */
                    function take(array $x): void {}

                    /** @param array{a?: int, b?: string} $y */
                    function f(array $y): void {
                        take($y);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'listOfOneItemIsNotAcceptedBesideTheEmptyArray' => [
                'code' => '<?php
                    /** @param list{int, int}|list{int, int, int}|array{} $x */
                    function take(array $x): void {}

                    /** @param list{0?: int, 1?: int, 2?: int} $y */
                    function f(array $y): void {
                        take($y);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'listOfOptionalItemsIsNotSplitIntoAMissingLength' => [
                'code' => '<?php
                    /** @param list{int}|list{int, string, bool} $x */
                    function take(array $x): void {}

                    /** @param list{0: int, 1?: string, 2?: bool} $y */
                    function f(array $y): void {
                        take($y);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'emptyArrayIsNotAcceptedByShapesThatCannotBeEmpty' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{c: int} $x */
                    function take(array $x): void {}

                    /** @param array{a: int, b: string}|array{} $y */
                    function f(array $y): void {
                        take($y);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'offsetOfAShapeBesideTheEmptyArrayMayBeUndefined' => [
                'code' => '<?php
                    /** @param array{a: int, b: string}|array{} $x */
                    function f(array $x): int {
                        return $x["a"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'emptyArrayIsNotAssignableToAUnionOfShapes' => [
                'code' => '<?php
                    class Foo {
                        /** @var array{foo: string}|array{bar: string} */
                        private array $fooOrBar = ["foo" => "a"];

                        public function set(): void {
                            $this->fooOrBar = ["foo" => "hello"];
                            $this->fooOrBar = ["bar" => "hello"];
                            $this->fooOrBar = [];
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:47',
            ],
            'offsetOfAnotherOfMoreTaggedShapesThanMaxDisjointShapesIsNotThere' => [
                'code' => '<?php
                    /**
                     * @param array{type: "t0", f0: string}|array{type: "t1", f1: string}|array{type: "t2", f2: string}
                     *     |array{type: "t3", f3: string}|array{type: "t4", f4: string}|array{type: "t5", f5: string}
                     *     |array{type: "t6", f6: string}|array{type: "t7", f7: string}|array{type: "t8", f8: string} $x
                     */
                    function f(array $x): string {
                        if ($x["type"] === "t0") {
                            return $x["f1"];
                        }
                        return "";
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'moreShapesThanMaxDisjointShapesThatShareATagCombine' => [
                'code' => '<?php
                    /**
                     * @param array{type: "t0", f0: string}|array{type: "t0", f1: string}|array{type: "t2", f2: string}
                     *     |array{type: "t3", f3: string}|array{type: "t4", f4: string}|array{type: "t5", f5: string}
                     *     |array{type: "t6", f6: string}|array{type: "t7", f7: string}|array{type: "t8", f8: string} $x
                     */
                    function f(array $x): string {
                        if ($x["type"] === "t8") {
                            return $x["f8"];
                        }
                        return "";
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
        ];
    }
}
