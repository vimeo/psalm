<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Perf\Collector;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Union;

use function array_column;
use function array_keys;
use function array_map;
use function function_exists;
use function implode;
use function range;
use function sort;

use const DIRECTORY_SEPARATOR;
use const PHP_VERSION_ID;

final class ArrayFunctionCallTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testArrayReduceReportsTheItemParamOnceAndKeepsTheReturnType(): void
    {
        Config::getInstance()->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<int> $l */
                function f(array $l): int {
                    return array_reduce($l, fn(int $carry, stdClass $_item): int => $carry, 0);
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $this->assertSame(
            ['InvalidArgument'],
            array_column(IssueBuffer::getIssuesDataForFile('somefile.php'), 'type'),
        );
    }

    public function testArrayFirstNullableReturnWithoutIgnoreInternalFunctionNullReturn(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');

        $this->project_analyzer->getConfig()->ignore_internal_nullable_issues = false;
        $this->project_analyzer->setPhpVersion('8.5', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<int> $list */
                function first(array $list): int {
                    return array_first($list);
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testArrayFirstLastUserDefinedBeforePhp85(): void
    {
        if (PHP_VERSION_ID < 8_05_00 && function_exists('array_first')) {
            // symfony/polyfill-php85, required by symfony/console 8 on PHP 8.4, defines it in this process
            $this->markTestSkipped('array_first() is defined by a polyfill');
        }

        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                    /** @param list<int> $input */
                    function array_first(array $input): string {
                        return implode(",", $input);
                    }

                    /** @param list<int> $input */
                    function array_last(array $input): string {
                        return implode(",", $input);
                    }

                    $first = array_first([1, 2]);
                    $last = array_last([3, 4]);',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('string', $context->vars_in_scope['$first']->getId());
        $this->assertSame('string', $context->vars_in_scope['$last']->getId());
    }

    public function testArrayFindNullableResultIsReportedWithoutIgnoringInternalNullableIssues(): void
    {
        Config::getInstance()->ignore_internal_nullable_issues = false;
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyNullArgument');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @var list<string> $list */
                $list = [];
                echo strlen(array_find($list, fn (string $v): bool => $v === "x"));',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testArrayColumnIndexColumnOfAStringableObjectReportsEveryIssueSincePhp8(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class S {
                    public function __toString(): string {
                        return "k";
                    }
                }

                $result = array_column([[new S, 1]], 1, 0);',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        );
        sort($issues);

        self::assertSame(['InvalidArgument 8:27', 'NoValue 8:17'], $issues);
    }

    public function testArrayMultisortInvalidSortArgumentIsOnlyReportedByTheProvider(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<int> $a */
                function f(array $a): void {
                    array_multisort($a, 8);
                    array_multisort($a, SORT_DESC, SORT_ASC);
                    array_multisort($a, SORT_STRING, SORT_NUMERIC);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        );

        self::assertSame(['InvalidArgument 4:21', 'InvalidArgument 5:21', 'InvalidArgument 6:21'], $issues);
    }

    public function testArrayFilterAndArrayMapCallTheCallbackWithTheItemsOfArraysOnly(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return ?list<string> */
                function names(): ?array { return null; }

                /**
                 * @param array<string, mixed> $p
                 * @param ?list<string> $names
                 */
                function f(array $p, ?array $names, int $never): void {
                    $none = null;
                    array_filter($p["x"] ?? [], is_array(...));
                    array_map("is_array", $p["x"] ?? []);
                    array_filter($p["x"], "strlen");
                    array_map("strlen", $p["x"]);
                    array_filter($none, "strlen");
                    array_map("strlen", $none);
                    array_filter($never, "strlen");
                    array_map("strlen", $never);
                    array_filter($names, "strlen");
                    array_map("strlen", $names);
                    array_filter(names(), "strlen");
                    array_filter($names, "is_int");
                    array_map("is_string", $names);
                }

                $items = rand(0, 1) ? ["a", 1] : null;
                $ints = array_filter($items, "is_int");
                $flags = array_map("is_int", $items);

                $nothing = rand(0, 1) ? [] : null;
                $kept = array_filter($nothing, "strlen");
                $lengths = array_map("strlen", $nothing);
                array_map("strcmp", $nothing, []);
                array_map("strcmp", $nothing, ["a"]);',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->line_from . ':' . $issue->column_from . ' ' . $issue->type
                . ': ' . $issue->message,
            IssueBuffer::getIssuesDataForFile($file_path),
        );
        sort($issues);

        self::assertSame([
            '11:34 MixedArgument: Argument 1 of array_filter cannot be array<never, never>|mixed, expecting array<array-key, mixed>',
            '12:43 MixedArgument: Argument 2 of array_map cannot be array<never, never>|mixed, expecting array<array-key, mixed>',
            '13:34 MixedArgument: Argument 1 of array_filter cannot be mixed, expecting array<array-key, mixed>',
            '13:34 MixedArgument: Argument 1 of strlen cannot be mixed, expecting string',
            '14:41 MixedArgument: Argument 1 of strlen cannot be mixed, expecting string',
            '14:41 MixedArgument: Argument 2 of array_map cannot be mixed, expecting array<array-key, mixed>',
            '15:34 NullArgument: Argument 1 of array_filter cannot be null, null value provided to parameter with type array<array-key, mixed>',
            '16:41 NullArgument: Argument 2 of array_map cannot be null, null value provided to parameter with type array<array-key, mixed>',
            '17:34 InvalidArgument: Argument 1 of array_filter expects array<array-key, mixed>, but int provided',
            '18:41 InvalidArgument: Argument 2 of array_map expects array<array-key, mixed>, but int provided',
            '19:34 PossiblyNullArgument: Argument 1 of array_filter cannot be null, possibly null value provided',
            '20:41 PossiblyNullArgument: Argument 2 of array_map cannot be null, possibly null value provided',
            '21:34 PossiblyNullArgument: Argument 1 of array_filter cannot be null, possibly null value provided',
            '22:34 PossiblyNullArgument: Argument 1 of array_filter cannot be null, possibly null value provided',
            '22:42 DocblockTypeContradiction: Docblock-defined type string for an item of $names is never int',
            '23:31 RedundantConditionGivenDocblockType: Docblock-defined type string for an item of $names is always string',
            '23:44 PossiblyNullArgument: Argument 2 of array_map cannot be null, possibly null value provided',
            '27:38 PossiblyNullArgument: Argument 1 of array_filter cannot be null, possibly null value provided',
            '28:46 PossiblyNullArgument: Argument 2 of array_map cannot be null, possibly null value provided',
            '31:38 PossiblyNullArgument: Argument 1 of array_filter cannot be null, possibly null value provided',
            '32:48 PossiblyNullArgument: Argument 2 of array_map cannot be null, possibly null value provided',
            '33:37 PossiblyNullArgument: Argument 2 of array_map cannot be null, possibly null value provided',
            '34:37 NullArgument: Argument 1 of strcmp cannot be null, null value provided to parameter with type string',
            '34:37 PossiblyNullArgument: Argument 2 of array_map cannot be null, possibly null value provided',
        ], $issues);
        self::assertSame('array<int<0, 1>, 1>', $context->vars_in_scope['$ints']->getId());
        self::assertSame('array<never, never>', $context->vars_in_scope['$kept']->getId());
        self::assertSame('array<never, never>', $context->vars_in_scope['$lengths']->getId());
        self::assertStringNotContainsString('__fake_', implode(' ', array_keys($context->vars_in_scope)));
    }

    public function testSortFlagsAreCheckedWithoutReadingTheDeprecatedLocaleStringConstant(): void
    {
        // PHP 8.6+ reports SORT_LOCALE_STRING as deprecated when its value is read
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @var list<string> $strings */
                $strings = [];
                sort($strings);

                /** @var list<stdClass> $objects */
                $objects = [];
                array_unique($objects, SORT_LOCALE_STRING);',
        );

        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, new Context()));

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        );

        self::assertSame(['DeprecatedConstant 8:40', 'InvalidArgument 8:30'], $issues);
    }

    public function testArrayFunctionsKeepUpToTheLiteralLimit(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @var array{a?: ' . implode('|', range(0, 299)) . '} */
                $optional = $GLOBALS["optional"];
                /** @var array{a: ' . implode('|', range(300, 509)) . '} */
                $shape = $GLOBALS["shape"];
                /** @var array{a: ' . implode('|', range(0, 299)) . ', ...<string, ' . implode('|', range(300, 509)) . '>} */
                $unsealed = $GLOBALS["unsealed"];
                /** @var ' . implode('|', range(300, 509)) . ' */
                $a = $GLOBALS["a"];

                $merged = array_merge(...[$shape, $optional]);
                $values = array_values($unsealed);
                extract($optional);',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $merged = $context->vars_in_scope['$merged']->getSingleAtomic();
        $this->assertInstanceOf(TKeyedArray::class, $merged);
        $values = $context->vars_in_scope['$values']->getSingleAtomic();
        $this->assertInstanceOf(TKeyedArray::class, $values);

        $expected = implode('|', range(0, 509));
        $this->assertSame($expected, self::sortedIntLiterals($merged->properties['a']));
        $this->assertSame($expected, self::sortedIntLiterals($values->fallback_params[1] ?? Type::getNever()));
        $this->assertSame($expected, self::sortedIntLiterals($context->vars_in_scope['$a']));
    }

    public function testArrayMergeOfShapesPastMaxShapedArraySizeFoldsThem(): void
    {
        $this->testConfig->max_shaped_array_size = 15;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @var array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int} */
                $x = $GLOBALS["x"];
                /** @var array{i: int, j: int, k: int, l: int, m: int, n: int, o: int, p: int} */
                $y = $GLOBALS["y"];
                $merged = array_merge($x, $y);
                $possibly_empty = array_merge(["z" => true], rand(0, 1) ? $x : [], rand(0, 1) ? $y : []);',
        );

        $context = new Context();
        Collector::start(null, []);

        try {
            $this->analyzeFile('somefile.php', $context);

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertSame(
            "non-empty-array<'a'|'b'|'c'|'d'|'e'|'f'|'g'|'h'|'i'|'j'|'k'|'l'|'m'|'n'|'o'|'p', int>",
            $context->vars_in_scope['$merged']->getId(),
        );
        // only the merge of all three shapes folds; combined with the other merges, every key stays optional
        $this->assertSame(
            'non-empty-array{a?: int|true, b?: int|true, c?: int|true, d?: int|true, e?: int|true, f?: int|true, g?: int|true, h?: int|true, i?: int|true, j?: int|true, k?: int|true, l?: int|true, m?: int|true, n?: int|true, o?: int|true, p?: int|true, z?: int|true}',
            $context->vars_in_scope['$possibly_empty']->getId(),
        );
        $this->assertNotNull($result);
        $this->assertSame(['shaped_array.size' => 2], array_column($result['caps'], 'count', 'name'));
    }

    /**
     * @psalm-pure
     */
    private static function sortedIntLiterals(Union $type): string
    {
        $values = [];
        foreach ($type->getAtomicTypes() as $atomic) {
            $values[] = $atomic instanceof TLiteralInt ? $atomic->value : $atomic->getId();
        }
        sort($values);

        return implode('|', $values);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'arrayUnshiftOfUnpackedValuesAddsIntKeys' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class C {
                        /** @var array<TKey|int, TValue> */
                        protected $items = [];

                        /** @param TValue ...$values */
                        public function unshift(...$values): void {
                            array_unshift($this->items, ...$values);
                        }
                    }

                    /**
                     * @param array<string, int> $a
                     * @param array<string, int> $values
                     */
                    function f(array $a, array $values): array {
                        array_unshift($a, ...$values);
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'keyOfAListTakenInABranchStaysAKeyOfTheList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @return list<int>
                     */
                    function write(array $a): array {
                        if (rand(0, 1)) {
                            $k = array_key_last($a);
                        } else {
                            return [];
                        }

                        $a[$k] = 5;

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'keyOfAListStaysAKeyOfTheListAssignedToItself' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @return list<int>
                     */
                    function write(array $a): array {
                        $k = array_key_last($a);
                        $a = $a;
                        $a[$k] = 5;
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'keyOfAListTakenInABranchStaysAKeyOfTheListAssignedToItself' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @return list<int>
                     */
                    function write(array $a): array {
                        if (rand(0, 1)) {
                            $k = array_key_last($a);
                        } else {
                            return [];
                        }
                        $a = $a;
                        $a[$k] = 5;
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'writeUnderTheFirstOrLastKeyOfAListGivenInlineKeepsAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $list
                     * @return non-empty-list<int>
                     */
                    function last(array $list): array {
                        $list[array_key_last($list)] = 4;
                        return $list;
                    }

                    /**
                     * @param non-empty-list<int> $list
                     * @return non-empty-list<int>
                     */
                    function first(array $list): array {
                        $list[array_key_first($list)] = 4;
                        return $list;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'arrayDiffKeyWithASealedShapeRemovesItsKeysFromTheShape' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: string, c: bool} $x
                     * @return array{a: int, b: string}
                     */
                    function strip(array $x): array {
                        return array_diff_key($x, ["c" => true]);
                    }

                    /**
                     * @param array{a: int, b?: string} $x
                     * @param array{a?: true} $o
                     */
                    function optional(array $x, array $o): void {
                        $y = array_diff_key($x, $o, ["b" => 1]);
                        /** @psalm-check-type-exact $y = array{a?: int} */;
                    }

                    /** @param list{int, string} $l */
                    function fromAList(array $l): void {
                        $y = array_diff_key($l, [0 => 1]);
                        /** @psalm-check-type-exact $y = array{1: string} */;
                    }

                    /** @param array{a: int, ...<string, int>} $x */
                    function unsealed(array $x): void {
                        $y = array_diff_key($x, ["a" => 1]);
                        /** @psalm-check-type-exact $y = array<string, int> */;
                    }',
            ],
            'arrayDiffKeyLeavingOutTheLastKeysOfAListKeepsAList' => [
                'code' => '<?php
                    /** @param list{int, string, bool} $l */
                    function lastKey(array $l): void {
                        $y = array_diff_key($l, [2 => 1]);
                        /** @psalm-check-type-exact $y = list{int, string} */;
                    }

                    /**
                     * @param list{int, string, bool} $l
                     * @param array{2?: true} $o
                     */
                    function possiblyTheLastKey(array $l, array $o): void {
                        $y = array_diff_key($l, $o);
                        /** @psalm-check-type-exact $y = list{0: int, 1: string, 2?: bool} */;
                    }

                    /** @param list{int, string, ...<bool>} $l */
                    function beforeTheRest(array $l): void {
                        $y = array_diff_key($l, [1 => 1]);
                        /** @psalm-check-type-exact $y = array{0: int, ...<int<0, max>, bool>} */;
                    }',
            ],
            'arrayDiffKeyPossiblyLeavingOutAKeyBeforeOthersOfAListMakesAGap' => [
                'code' => '<?php
                    /** @return list{0: int, 1?: string, 2?: bool} */
                    function optionalKeys(): array {
                        return [0];
                    }

                    /** @return list{0: int, 1?: string, ...<string>} */
                    function optionalKeyAndRest(): array {
                        return [0];
                    }

                    /** @return list{int, string, bool} */
                    function threeKeys(): array {
                        return [0, "a", true];
                    }

                    /** @return array{1?: true} */
                    function maybeOne(): array {
                        return [];
                    }

                    /** @return array{1?: true, 2?: true} */
                    function maybeOneMaybeTwo(): array {
                        return [];
                    }

                    /** @return array{1?: true, 2: true} */
                    function maybeOneSurelyTwo(): array {
                        return [2 => true];
                    }

                    $a = array_diff_key(optionalKeys(), maybeOne());
                    $b = array_diff_key(optionalKeyAndRest(), maybeOne());
                    $c = array_diff_key(threeKeys(), maybeOneMaybeTwo());
                    $d = array_diff_key(threeKeys(), maybeOneSurelyTwo());
                    $e = array_diff_key(optionalKeys(), [2 => true]);',
                'assertions' => [
                    '$a===' => 'array{0: int, 1?: string, 2?: bool}',
                    '$b===' => 'array{0: int, 1?: string, ...<int<0, max>, string>}',
                    '$c===' => 'array{0: int, 1?: string, 2?: bool}',
                    '$d===' => 'list{0: int, 1?: string}',
                    '$e===' => 'list{0: int, 1?: string}',
                ],
            ],
            'arrayDiffKeyLeavingOutAKeyOfTheRestOfAListMakesAGap' => [
                'code' => '<?php
                    /** @return list<string> */
                    function cells(): array {
                        return ["a", "b", "c"];
                    }

                    /** @return non-empty-list<int> */
                    function numbers(): array {
                        return [1, 2, 3, 4];
                    }

                    /** @return array{3?: true} */
                    function maybeThree(): array {
                        return [];
                    }

                    $a = array_diff_key(cells(), [1 => true]);
                    $b = array_diff_key(numbers(), [2 => true]);
                    $c = array_diff_key(cells(), maybeThree());
                    $d = array_diff_key(cells(), [-1 => true, "x" => true]);',
                'assertions' => [
                    '$a===' => 'array{0?: string, ...<int<0, max>, string>}',
                    '$b===' => 'array{0: int, ...<int<0, max>, int>}',
                    '$c===' => 'array{0?: string, ...<int<0, max>, string>}',
                    '$d===' => 'list<string>',
                ],
            ],
            'arrayDiffKeyKeepsTheClassStringKeysOfTheShape' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @return array<class-string, int> */
                    function f(): array {
                        return array_diff_key([Foo::class => 1, Bar::class => 2], ["x" => 1]);
                    }',
            ],
            'arrayDiffKeyWithAGenericArrayKeepsTheGenericType' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: string} $x
                     * @param array<string, int> $o
                     */
                    function f(array $x, array $o): void {
                        $y = array_diff_key($x, $o);
                        /** @psalm-check-type-exact $y = array<\'a\'|\'b\', int|string> */;
                    }',
            ],
            'arrayMapWithAnInvokableObjectOrACallableTakingTheElements' => [
                'code' => '<?php
                    final class Upper
                    {
                        public function __invoke(string $value): string
                        {
                            return strtoupper($value);
                        }
                    }

                    final class Sum
                    {
                        public function __invoke(int ...$values): int
                        {
                            return array_sum($values);
                        }
                    }

                    /**
                     * @param callable(string): string $typed
                     * @return array{list<string>, list<string>, list<int>, list<mixed>}
                     */
                    function f(Upper $upper, callable $typed, callable $untyped): array {
                        return [
                            array_map($upper, ["a", "b"]),
                            array_map($typed, ["a", "b"]),
                            array_map(new Sum(), [1, 2], [3, 4]),
                            array_map($untyped, [1, 2]),
                        ];
                    }',
            ],
            'arrayMapOfAMixedOrAnArrayGivesAnyKeys' => [
                'code' => '<?php
                    /** @var array<string, mixed> $config */
                    $config = [];

                    /** @psalm-suppress MixedArgument */
                    $types = array_map(fn(mixed $item): string => gettype($item), $config["items"] ?? ["a" => 1]);

                    /** @var iterable<string, int>|null $iterable */
                    $iterable = null;
                    /** @psalm-suppress PossiblyInvalidArgument */
                    $ofIterable = array_map(fn(int $i): string => gettype($i), $iterable ?? ["a" => 1]);

                    /** @var callable|null $callable */
                    $callable = null;
                    /** @psalm-suppress PossiblyInvalidArgument */
                    $ofCallable = array_map(fn(mixed $item): string => gettype($item), $callable ?? ["a" => 1]);',
                'assertions' => [
                    '$types===' => 'array<array-key, string>',
                    '$ofIterable===' => 'array<array-key, string>',
                    '$ofCallable===' => 'array<array-key, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedAndUnpackedArguments' => [
                'code' => '<?php
                    /** @param list<int> $ints */
                    function f(string $s, array $ints): void {
                        $combined = array_combine(...[["k"], [$s]]);
                        $combinedNamed = array_combine(values: ["x"], keys: [$s]);
                        $padded = array_pad(array: ["a"], value: $s, length: 3);
                        $args = [["a", $s]];
                        $reversed = array_reverse(...$args);
                        $named = ["separator" => ",", "array" => [$s]];
                        $imploded = implode(...$named);
                        $mapped = array_map(array: $ints, callback: fn($int) => $int . "a");
                        /** @psalm-check-type-exact $combined = array{k: string} */;
                        /** @psalm-check-type-exact $combinedNamed = non-empty-array<string, "x"> */;
                        /** @psalm-check-type-exact $padded = list{"a", string, string} */;
                        /** @psalm-check-type-exact $reversed = list{string, "a"} */;
                        /** @psalm-check-type-exact $imploded = string */;
                        /** @psalm-check-type-exact $mapped = list<lowercase-string&non-falsy-string> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentsGivenInTheOrderTheyAreAnalysed' => [
                'code' => '<?php
                    final class C {
                        private string $all = "";

                        /** @return list<string> */
                        private function names(): array {
                            $this->all .= "a";
                            return ["a"];
                        }

                        /** @return callable(string):int */
                        private function getCallback(): callable {
                            $this->all .= "b";
                            return "strlen";
                        }

                        public function f(string $s): void {
                            $mapped = array_map(array: $this->names(), callback: fn($name) => $name . $s . "a");
                            /** @psalm-check-type-exact $mapped = list<non-falsy-string> */;
                            $lengths = array_map(array: $this->names(), callback: $this->getCallback());
                            /** @psalm-check-type-exact $lengths = list<int> */;
                            $reduced = array_reduce(
                                array: $this->names(),
                                initial: "",
                                callback: fn(string $all, string $name): string => $all . $name . $s,
                            );
                            /** @psalm-check-type-exact $reduced = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentsOfABuiltinWithSeveralSignatures' => [
                'code' => '<?php
                    /**
                     * @param 0|3 $mode
                     * @param list<string> $list
                     */
                    function f(int $mode, array $list): void {
                        $chars = count_chars(string: "foo", mode: $mode);
                        $imploded = implode(separator: ",", array: ["a", "b"]);
                        $reordered = implode(array: ["a", "b"], separator: ",");
                        $replaced = str_replace(search: "a", replace: "b", subject: "aa");
                        array_walk(array: $list, callback: static function (string $value, $key): void {
                            /** @psalm-check-type-exact $key = int<0, max> */
                            echo $key . $value;
                        });
                        /** @psalm-check-type-exact $chars = array<int, int>|string */;
                        /** @psalm-check-type-exact $imploded = "a,b" */;
                        /** @psalm-check-type-exact $reordered = "a,b" */;
                        /** @psalm-check-type-exact $replaced = "bb" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMultisortMovesTheValuesOfAllItsArrays' => [
                'code' => '<?php
                    $a = ["b", rand()];
                    $b = ["x", rand()];
                    $c = ["k" => "x", "l" => rand()];
                    $d = ["k" => "x", 3 => rand()];
                    array_multisort($a, SORT_DESC, $b);
                    array_multisort($c, $d);',
                'assertions' => [
                    '$a===' => "non-empty-list<'b'|int<0, max>>",
                    '$b===' => "non-empty-list<'x'|int<0, max>>",
                    '$c===' => "array{k: 'x', l: int<0, max>}",
                    '$d===' => "non-empty-array<'k'|int<0, max>, 'x'|int<0, max>>",
                ],
            ],
            'arrayMapOfAFirstClassCallableOfAFunctionWithATypeComputedFromItsTemplates' => [
                'code' => '<?php
                    /** @var list<array<string, int>> $lists */
                    $lists = $_GET["x"];

                    $values = array_map(array_values(...), $lists);
                    $keys = array_map(array_keys(...), $lists);
                    $first = array_map(array_key_first(...), $lists);

                    $callable = array_values(...);
                    $viaVariable = array_map($callable, $lists);',
                'assertions' => [
                    '$values===' => 'list<list<int>>',
                    '$keys===' => 'list<list<string>>',
                    '$first===' => 'list<null|string>',
                    '$viaVariable===' => 'list<list<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMapOfAFirstClassCallableOfAUserFunctionWithAConditionalReturnType' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return (T is non-empty-array ? non-empty-list<value-of<T>> : list<value-of<T>>)
                     */
                    function values(array $a): array {
                        return array_values($a);
                    }

                    /** @var non-empty-list<int> $ne */
                    $ne = $_GET["x"];
                    /** @var list<int> $maybeEmpty */
                    $maybeEmpty = $_GET["y"];

                    $nonEmpty = array_map(values(...), [$ne]);
                    $any = array_map(values(...), [$maybeEmpty]);',
                'assertions' => [
                    '$nonEmpty===' => 'list{non-empty-list<int>}',
                    '$any===' => 'list{list<int>}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMapOfAClosureLiteralReturningATypeComputedFromATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $arr
                     * @param list<int> $ints
                     * @return list<key-of<T>|null>
                     */
                    function f(array $arr, array $ints): array {
                        return array_map(fn(int $_i) => array_key_first($arr), $ints);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMapOfAFirstClassCallableOfACamelCaseFunctionWithATypeComputedFromItsTemplates' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $arr
                     * @return list<key-of<T>>
                     */
                    function keysWithSeparator(array $arr, string $separator = ""): array {
                        return array_keys($arr);
                    }

                    /** @var list<array<string, int>> $lists */
                    $lists = $_GET["x"];
                    /** @var list<string> $separators */
                    $separators = $_GET["y"];

                    $one = array_map(keysWithSeparator(...), $lists);
                    $two = array_map(keysWithSeparator(...), $lists, $separators);',
                'assertions' => [
                    '$one===' => 'list<list<string>>',
                    '$two===' => 'list<list<string>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMapClosureParamsOfSeveralArrays' => [
                'code' => '<?php
                    /**
                     * @param list<string> $strings
                     * @param list<int> $ints
                     * @param non-empty-list<list<int>> $lists
                     */
                    function f(array $strings, array $ints, array $lists): void {
                        $ofTwo = array_map(fn(...$values) => $values[0], $strings, $ints);
                        $ofOne = array_map(fn(...$values) => $values[0], $strings);
                        $ofUnpacked = array_map(fn($value) => $value, ...$lists);
                        $ofTyped = array_map(fn(int $a, int $b): int => $a + $b, ...$lists);
                        /** @psalm-check-type-exact $ofTwo = list<int|string> */;
                        /** @psalm-check-type-exact $ofOne = list<string> */;
                        /** @psalm-check-type-exact $ofUnpacked = list<int> */;
                        /** @psalm-check-type-exact $ofTyped = list<int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedIntArrayOffset'],
            ],
            'arrayMapClosureParamsAfterAnArgumentThatIsNotAnArray' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $first = array_map(fn($a, $b) => $a, $m, [1]);
                    $second = array_map(fn($a, $b) => $b, $m, [1]);
                    $middle = array_map(fn($a, $b, $c) => $b, ["s"], $m, [1.5]);
                    $last = array_map(fn($a, $b, $c) => $c, ["s"], $m, [1.5]);
                    $trailing = array_map(fn($a, $b) => $a, ["s"], $m);',
                'assertions' => [
                    '$first===' => 'non-empty-list<mixed>',
                    '$second===' => 'non-empty-list<1>',
                    '$middle===' => 'non-empty-list<mixed>',
                    '$last===' => 'non-empty-list<float(1.5)>',
                    '$trailing===' => 'non-empty-list<\'s\'>',
                ],
                'ignored_issues' => ['MixedArgument', 'MissingClosureReturnType', 'MissingClosureParamType'],
            ],
            'arrayMapClosureParamAfterAnArgumentThatIsNotAnArrayTakesTheTypeOfItsArray' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $ints = array_map(fn(mixed $a, $b): int => $b, $m, [1]);',
                'assertions' => [
                    '$ints===' => 'non-empty-list<1>',
                ],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'arrayMapOfSeveralArraysMayPassNullToANullableCallbackParam' => [
                'code' => '<?php
                    final class Mode {}

                    /**
                     * @param list<string> $names
                     * @param array<int, Mode> $modes
                     * @return list<string>
                     */
                    function describeAll(array $names, array $modes): array
                    {
                        return array_map(
                            static fn(string $name, ?Mode $mode): string => $mode === null ? $name : $name . "!",
                            $names,
                            $modes,
                        );
                    }',
            ],
            'arrayMapOfSeveralArraysKeepsTheNullOfANullableCallbackParam' => [ // #14263
                'code' => '<?php
                    final class Mode {}

                    /**
                     * @param list<string> $names
                     * @param array<int, Mode> $modes
                     * @return list<string>
                     */
                    function describeAll(array $names, array $modes): array
                    {
                        return array_map(
                            static fn(string $name, ?Mode $mode = null): string => $mode === null ? $name : $name . "!",
                            $names,
                            $modes,
                        );
                    }

                    /**
                     * @param list<string> $names
                     * @param array<int, Mode> $modes
                     * @param list<list<Mode>> $lists
                     */
                    function traced(array $names, array $modes, array $lists): void
                    {
                        // a variadic param takes the elements of the arrays from its position on
                        array_map(
                            static function (string $name, ?Mode ...$rest) {
                                /** @psalm-check-type-exact $rest = array<array-key, Mode|null> */;
                            },
                            $names,
                            $modes,
                            $modes,
                        );

                        // the arrays of an unpacked argument may be longer than the first one
                        array_map(
                            static function (?Mode $first) {
                                /** @psalm-check-type-exact $first = Mode|null */;
                            },
                            $modes,
                            ...$lists,
                        );

                        // an untyped param gets the element alone: the arrays may have the same length,
                        // and Psalm does not know their lengths
                        array_map(
                            static function ($name, $mode) {
                                /** @psalm-check-type-exact $name = string */;
                                /** @psalm-check-type-exact $mode = Mode */;
                            },
                            $names,
                            $modes,
                        );

                        // a single array is never padded
                        array_map(
                            static function (?string $name) {
                                /** @psalm-check-type-exact $name = string */;
                            },
                            $names,
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType', 'MissingClosureReturnType', 'UnusedFunctionCall'],
            ],
            'arrayMapOfUnpackedArrays' => [
                'code' => '<?php
                    /** @return non-empty-list<list<string>> */
                    function lists(): array { return [["a"]]; }

                    /** @return non-empty-list<array<string, string>> */
                    function maps(): array { return [["a" => "b"]]; }

                    $join = fn(mixed ...$values): string => json_encode($values, JSON_THROW_ON_ERROR);
                    $ofLists = array_map($join, ...lists());
                    $ofMaps = array_map($join, ...maps());
                    $ofAListAndLists = array_map($join, ["a"], ...lists());
                    $ofListsAndMaps = array_map($join, ...lists(), ...maps());
                    $ofTwoMapsAndLists = array_map($join, maps()[0], maps()[0], ...lists());
                    $ofAMapAndLists = array_map($join, maps()[0], ...lists());',
                'assertions' => [
                    '$ofLists===' => 'list<non-empty-string>',
                    '$ofMaps===' => 'array<int|string, non-empty-string>',
                    '$ofAListAndLists===' => 'non-empty-list<non-empty-string>',
                    '$ofListsAndMaps===' => 'array<array-key, non-empty-string>',
                    '$ofTwoMapsAndLists===' => 'list<non-empty-string>',
                    '$ofAMapAndLists===' => 'array<int|string, non-empty-string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayMapOfUnpackedArraysWithANamedCallback' => [
                'code' => '<?php
                    /** @param array<string> $words */
                    function repeat(int $times, string $word, array $words = []): string {
                        return str_repeat($word, $times) . implode("", $words);
                    }

                    class Repeater {
                        public function repeat(int $times, string $word): string { return repeat($times, $word); }
                        public static function twice(string $word): string { return repeat(2, $word); }
                    }

                    /** @return array{list<int>, list<string>} */
                    function pair(): array { return [[2], ["a"]]; }

                    /** @return list<array<string>> */
                    function lists(): array { return [["a"], ["b"]]; }

                    $ofPair = array_map("repeat", ...pair());
                    $ofMethod = array_map([new Repeater(), "repeat"], ...pair());
                    /** @return Generator<int, list<string>> */
                    function generate(): Generator { yield ["a"]; yield ["b"]; }

                    /** @return iterable<int, list<string>> */
                    function iterate(): iterable { return [["a"], ["b"]]; }

                    $ofStaticMethod = array_map("Repeater::twice", ...[["a", "b"]]);
                    $ofLists = array_map("strcmp", ...lists());
                    $ofAListAndLists = array_map("strcmp", ["a"], ...lists());
                    $ofGenerator = array_map("strcmp", ...generate());
                    $ofIterable = array_map("strcmp", ...iterate());',
                'assertions' => [
                    '$ofPair===' => 'list<string>',
                    '$ofMethod===' => 'list<string>',
                    '$ofStaticMethod===' => 'list{string, string}',
                    '$ofLists===' => 'array<array-key, int>',
                    '$ofAListAndLists===' => 'non-empty-list<int>',
                    '$ofGenerator===' => 'array<array-key, int>',
                    '$ofIterable===' => 'array<array-key, int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayMapAndArrayFilterEvaluateTheirArrayOnce' => [
                'code' => '<?php
                    $a = $b = $c = $d = 1;
                    $e = $f = 0;
                    $rows = [[1], [2]];
                    /** @var array<string, list<int>> */
                    $namedRows = [];
                    array_map("strval", [$a++]);
                    array_map("strval", array_map("intval", [$b++]));
                    array_filter([$c++], "is_int");
                    array_map("max", [$d++], [$d++]);
                    array_map("strval", $rows[$e++]);
                    array_map("strval", $namedRows["k{$rows[$f++][0]}"]);',
                'assertions' => [
                    '$a===' => '2',
                    '$b===' => '2',
                    '$c===' => '2',
                    '$d===' => '3',
                    '$e===' => '1',
                    '$f===' => '1',
                ],
                'ignored_issues' => ['UnusedFunctionCall', 'RedundantCondition'],
            ],
            'arrayFilterReadsAgainAnArrayTheCallNarrowed' => [
                'code' => '<?php
                    declare(strict_types=1);

                    class Rows {
                        /** @var mixed */
                        public static $static;

                        /** @var mixed */
                        public $property;

                        public static function isFilled(array $row): bool { return $row !== []; }

                        public function filter(mixed $variable): void {
                            array_filter(self::$static, [Rows::class, "isFilled"]);
                            array_filter($this->property, [Rows::class, "isFilled"]);
                            array_filter($variable, [Rows::class, "isFilled"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArgumentTypeCoercion', 'UnusedFunctionCall'],
                'php_version' => '8.0',
            ],
            'arrayMapWithAVoidFunctionHoldsNull' => [
                'code' => '<?php
                    function log_it(int $i): void { echo $i; }

                    class Logger {
                        public function log(int $i): void { echo $i; }
                    }

                    $function = array_map("log_it", ["a" => 1]);
                    $method = array_map([new Logger(), "log"], [1]);',
                'assertions' => [
                    '$function===' => 'array{a: null}',
                    '$method===' => 'list{null}',
                ],
            ],
            'arrayMapOfSeveralArraysIsAsLongAsTheLongestOne' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-list<int>
                     * @param list<int> $list
                     * @param non-empty-list<int> $nonEmptyList
                     * @param non-empty-array<string, int> $nonEmptyMap
                     * @param T $template
                     * @param list<int>|non-empty-array<string, int> $either
                     */
                    function f(array $list, array $nonEmptyList, array $nonEmptyMap, array $template, array $either): void {
                        $sum = fn(?int $a, ?int $b): int => (int) $a + (int) $b;
                        $first = array_map($sum, $nonEmptyList, $list);
                        /** @psalm-check-type-exact $first = non-empty-list<int> */;
                        $second = array_map($sum, $list, $nonEmptyList);
                        /** @psalm-check-type-exact $second = non-empty-list<int> */;
                        $map = array_map($sum, $nonEmptyMap, $list);
                        /** @psalm-check-type-exact $map = non-empty-list<int> */;
                        $ofTemplate = array_map($sum, $list, $template);
                        /** @psalm-check-type-exact $ofTemplate = non-empty-list<int> */;
                        $maybeEmpty = array_map($sum, $list, $either);
                        /** @psalm-check-type-exact $maybeEmpty = list<int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayMapWithAnUnknownCallbackKeepsTheKeys' => [
                'code' => '<?php
                    /**
                     * @param callable-string $name
                     * @param non-empty-list<int> $list
                     */
                    function f(string $name, array $list): void {
                        $shape = array_map($name, ["a" => 1, "b" => 2]);
                        /** @psalm-check-type-exact $shape = array{a: mixed, b: mixed} */;
                        $mapped = array_map($name, $list);
                        /** @psalm-check-type-exact $mapped = non-empty-list<mixed> */;
                    }',
            ],
            'arrayMapWithACallableHeldByAVariableMapsLikeTheCallableWrittenInTheCall' => [
                'code' => '<?php
                    namespace App;

                    const TO_INT = "intval";

                    function shout(string $s): string { return $s . "!"; }

                    class Box {
                        public static function make(int $i): Box { return new Box($i); }

                        final public function __construct(private int $i) {}

                        public function add(int $j): int { return $this->i + $j; }

                        /** @param non-empty-list<int> $list */
                        public function addAll(array $list): void {
                            $callback = [$this, "secret"];
                            $secrets = array_map($callback, $list);
                            /** @psalm-check-type-exact $secrets = non-empty-list<float> */;
                        }

                        private function secret(int $j): float { return (float) ($this->i + $j); }
                    }

                    /**
                     * @template T of Box
                     * @param T $template
                     * @param non-empty-list<int> $list
                     * @param "add"|"make" $method
                     */
                    function f(array $list, Box $box, Box $template, ?Box $nullable, string $method, bool $b): void {
                        $callback = "intval";
                        $ints = array_map($callback, ["1"]);
                        /** @psalm-check-type-exact $ints = list{1} */;

                        $callback = "\\App\\shout";
                        $strings = array_map($callback, ["a"]);
                        /** @psalm-check-type-exact $strings = list{string} */;

                        $ints = array_map(TO_INT, ["1"]);
                        /** @psalm-check-type-exact $ints = list{1} */;

                        $callback = [$box, "add"];
                        $ints = array_map($callback, $list);
                        /** @psalm-check-type-exact $ints = non-empty-list<int> */;

                        $callback = [Box::class, "make"];
                        $boxes = array_map($callback, $list);
                        /** @psalm-check-type-exact $boxes = non-empty-list<Box> */;

                        $callback = "App\\Box::make";
                        $boxes = array_map($callback, $list);
                        /** @psalm-check-type-exact $boxes = non-empty-list<Box> */;

                        $callback = [$template, "add"];
                        $ints = array_map($callback, $list);
                        /** @psalm-check-type-exact $ints = non-empty-list<int> */;

                        $callback = [$nullable, "add"];
                        $ints = array_map($callback, $list);
                        /** @psalm-check-type-exact $ints = non-empty-list<int> */;

                        $callback = [$box, $method];
                        $both = array_map($callback, $list);
                        /** @psalm-check-type-exact $both = non-empty-list<Box|int> */;

                        $both = array_map([$box, $method], $list);
                        /** @psalm-check-type-exact $both = non-empty-list<Box|int> */;

                        $callback = $b ? [$box, "add"] : "strval";
                        $both = array_map($callback, $list);
                        /** @psalm-check-type-exact $both = non-empty-list<decimal-int-string|int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayMapWithACallableHeldByAVariableThatMayBeAnotherOneIsMixed' => [
                'code' => '<?php
                    final class A {
                        public function m(int $i): int { return $i; }
                    }

                    final class B {
                        public static function n(int $i): int { return $i; }
                    }

                    /**
                     * @param callable-string $name
                     * @param non-empty-list<int> $list
                     */
                    function f(string $name, array $list, bool $b): void {
                        $callback = $b ? "intval" : $name;
                        $mapped = array_map($callback, $list);
                        /** @psalm-check-type-exact $mapped = non-empty-list<mixed> */;

                        $callback = $b ? [new A(), "m"] : $name;
                        $mapped = array_map($callback, $list);
                        /** @psalm-check-type-exact $mapped = non-empty-list<mixed> */;

                        $callback = $b ? [new A(), "m"] : [B::class, "n"];
                        $mapped = array_map($callback, $list);
                        /** @psalm-check-type-exact $mapped = non-empty-list<mixed> */;
                    }',
            ],
            'callablesHeldByAVariableAreGuardedByFunctionExists' => [
                'code' => '<?php
                    function call(callable $callback): void { $callback(); }

                    /** @param list<int> $list */
                    function f(array $list): array {
                        if (function_exists("maybe_defined")) {
                            $callback = "maybe_defined";
                            call($callback);
                            usort($list, $callback);

                            return array_map($callback, $list);
                        }

                        return [];
                    }',
            ],
            'callablesHeldByAVariableAreGuardedByIsCallableAndMethodExists' => [
                'code' => '<?php
                    class Handler {}

                    function call(callable $callback): void { $callback(); }

                    /** @param list<int> $list */
                    function f(Handler $handler, array $list): array {
                        $callback = [$handler, "handle"];

                        if (!is_callable($callback)) {
                            return [];
                        }

                        call($callback);
                        usort($list, $callback);

                        return array_map($callback, $list);
                    }

                    /** @param "on"|"off" $method */
                    function g(Handler $handler, string $method): void {
                        if (is_callable([$handler, $method])) {
                            call([$handler, $method]);
                        }

                        if (method_exists($handler, $method)) {
                            call([$handler, $method]);
                        }
                    }',
            ],
            'classOnlyAStringHeldByAVariableNamesMayExist' => [
                'code' => '<?php
                    function call(callable $callback): void { $callback(); }

                    /** @param list<int> $list */
                    function f(array $list): array {
                        $callback = "Vendor\\Helper::run";
                        call($callback);
                        usort($list, $callback);

                        return array_map($callback, array_filter($list, $callback));
                    }',
            ],
            'arrayMapWithAMethodOfAnIntersectedTemplateHeldByAVariable' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {
                        public function bar(int $i): int;
                    }

                    /**
                     * @template T of Foo
                     * @param T&Bar $x
                     */
                    function f($x): array {
                        $callback = [$x, "bar"];
                        $mapped = array_map($callback, [1]);
                        /** @psalm-check-type-exact $mapped = list{int} */;

                        return $mapped;
                    }

                    /**
                     * @template T of object
                     * @param T&Bar $x
                     */
                    function g($x): array {
                        $callback = [$x, "bar"];
                        $mapped = array_map($callback, [1]);
                        /** @psalm-check-type-exact $mapped = list{int} */;

                        return $mapped;
                    }',
            ],
            'arrayFilterWithTheArrayPassedByPositionNameOrUnpackingIsNotTooFewArguments' => [
                'code' => '<?php
                    /** @param list<mixed> $args */
                    function f(array $args): void {
                        array_filter([1], callback: fn(int $x): bool => true);
                        array_filter(array: [1], callback: fn(int $x): bool => true);
                        array_filter(callback: fn(int $x): bool => true, array: [1]);
                        array_filter(...$args);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall', 'MixedArgument'],
            ],
            'implodeOfAShapeWithAUnionOfLiterals' => [
                'code' => '<?php
                    $a = implode(",", ["x", rand(0, 1) ? "a" : "b"]);
                    $b = implode("", [rand(0, 1) ? "" : "a", rand(0, 1) ? "0" : "b"]);
                ',
                'assertions' => [
                    '$a===' => 'literal-string&non-falsy-string',
                    '$b===' => 'non-empty-literal-string',
                ],
            ],
            'implodeWithANonFalsyLiteralStringPiece' => [
                'code' => '<?php
                    /**
                     * @param literal-string&non-falsy-string $non_falsy
                     * @param literal-string $literal
                     */
                    function f(string $non_falsy, string $literal): void {
                        $a = implode("", [$literal, $non_falsy]);
                        $b = implode($non_falsy, [$literal, $literal]);
                        $c = implode("", [$literal, $literal, "0"]);
                        /** @psalm-check-type-exact $a = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $b = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $c = non-empty-literal-string */
                    }',
            ],
            'arraySpliceWithAUnionOfStringLiteralsAsReplacement' => [
                'code' => '<?php
                    $a = ["x", "y"];
                    array_splice($a, 0, 1, rand(0, 1) ? "a" : "b");
                ',
                'assertions' => [
                    '$a===' => "list<'a'|'b'|'x'|'y'>",
                ],
            ],
            'arrayKeyExistsNotFindingALiteralFallbackKeyOfAnUnsealedShape' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, ...<"b", int>} $data
                     * @param "b" $key
                     */
                    function f(string $key, array $data): void {
                        if (!array_key_exists($key, $data)) {}
                    }',
            ],
            'arrayKeyExistsNotFindingAKeyOfAGenericArray' => [
                'code' => '<?php
                    final class Settings {
                        private const COLOR = "color";
                        private const SIZE = "size";

                        /** @param array<self::COLOR|self::SIZE, string> $data */
                        public function __construct(array $data) {
                            foreach ([self::COLOR, self::SIZE] as $key) {
                                if (!array_key_exists($key, $data)) {
                                    throw new Exception("Missing " . $key);
                                }
                            }
                        }
                    }

                    /**
                     * @param array<"a"|"b", int> $data
                     * @param "a"|"b"|"c" $key
                     */
                    function find(string $key, array $data): void {
                        if (array_key_exists($key, $data)) {
                            /** @psalm-check-type-exact $key = "a"|"b" */;
                        } else {
                            /** @psalm-check-type-exact $key = "a"|"b"|"c" */;
                        }
                    }',
            ],
            'writeUnderTheLastKeyTwiceAndOfAPropertyKeepsAList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $l
                     * @return list<int>
                     */
                    function twice(array $l): array {
                        $k = array_key_last($l);
                        $l[$k] = 1;
                        $l[$k] = 2;

                        return $l;
                    }

                    final class Bag {
                        /** @var list<int> */
                        public array $items = [];

                        public function m(): void {
                            $k = array_key_last($this->items);

                            if ($k === null) {
                                return;
                            }

                            $this->items[$k] = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MoreSpecificReturnType'],
                'php_version' => '8.2',
            ],
            'arrayColumnAndGetObjectVarsResolveClassConstantsOfThePropertyType' => [
                'code' => '<?php
                    class Level {
                        private const HIGH = 3;
                        private const MID = 1;
                        private const LOW = 0;

                        /** @var self::HIGH|self::MID|self::LOW */
                        public int $value = 1;
                    }

                    class Base {
                        public const A = 1;

                        /** @var self::A|2 */
                        public int $inherited = 1;
                    }

                    final class Child extends Base {}

                    $level = new Level();
                    $column = array_column([$level], "value");
                    $vars = get_object_vars($level);
                    $inherited = get_object_vars(new Child());',
                'assertions' => [
                    '$column===' => 'list{0|1|3}',
                    '$vars===' => 'array{value: 0|1|3, ...<string, mixed>}',
                    '$inherited===' => 'array{inherited: 1|2}',
                ],
            ],
            'getObjectVarsSkipsStaticProperties' => [
                'code' => '<?php
                    final class WithStatic {
                        public static int $s = 1;
                        public int $i = 2;
                    }

                    final class OnlyStatic {
                        public static int $s = 1;
                    }

                    class OpenOnlyStatic {
                        public static int $s = 1;
                    }

                    class Base {
                        public static int $baseStatic = 1;
                        public int $base = 1;
                    }

                    final class Child extends Base {
                        public int $child = 2;
                    }

                    trait HasStatic {
                        public static int $traitStatic = 1;
                        public int $traitInstance = 1;
                    }

                    final class UsesTrait {
                        use HasStatic;
                    }

                    $withStatic = get_object_vars(new WithStatic());
                    $onlyStatic = get_object_vars(new OnlyStatic());
                    $openOnlyStatic = get_object_vars(new OpenOnlyStatic());
                    $child = get_object_vars(new Child());
                    $usesTrait = get_object_vars(new UsesTrait());',
                'assertions' => [
                    '$withStatic===' => 'array{i: int}',
                    '$onlyStatic===' => 'array<never, never>',
                    '$openOnlyStatic===' => 'array<string, mixed>',
                    '$child===' => 'array{base: int, child: int}',
                    '$usesTrait===' => 'array{traitInstance: int}',
                ],
            ],
            'arrayWalkRecursiveUsesCallbackOutType' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<int, array<int, int>> $values
                     * @return array<int, array<int, string>>
                     */
                    function stringifyValues(array $values): array {
                        array_walk_recursive(
                            $values,
                            /** @param-out string $value */
                            static function (int &$value): void {
                                $value = (string) $value;
                            }
                        );

                        /** @psalm-check-type-exact $values = array<int, array<int, string>> */
                        return $values;
                    }
                    PHP,
            ],
            'arrayWalkPreservesInputForCallbacksByValue' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, string> $values
                     * @param array<int, array<int, int>> $nested
                     */
                    function visit(array $values, array $nested): void {
                        array_walk($values, static fn(string $value): string => trim($value));
                        array_walk_recursive($nested, static fn(int $value): int => $value + 1);
                        $shape = ["key" => [1, 2]];
                        array_walk_recursive($shape, static fn(): string => "ignored");

                        /** @psalm-check-type-exact $values = array<string, string> */
                        /** @psalm-check-type-exact $nested = array<int, array<int, int>> */
                        /** @psalm-check-type-exact $shape = array{key: list{1, 2}} */
                    }
                    PHP,
            ],
            'arrayWalkWrittenInAnotherCaseKeepsTheItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $values */
                    function visit(array $values): void {
                        Array_Walk($values, static fn(string $value): string => trim($value));

                        /** @psalm-check-type-exact $values = array<string, string> */
                    }
                    PHP,
            ],
            'arrayWalkPreservesKeysListsAndOptionalShapeEntries' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param list<int> $list
                     * @param non-empty-array<string, int> $nonEmpty
                     * @param array{required: int, optional?: int, ...<string, int>} $shape
                     */
                    function stringify(array $list, array $nonEmpty, array $shape): void {
                        $callback = /** @param-out string $value */ static function (int &$value): void {
                            $value = (string) $value;
                        };
                        array_walk($list, $callback);
                        array_walk($nonEmpty, $callback);
                        array_walk($shape, $callback);

                        /** @psalm-check-type-exact $list = list<string> */
                        /** @psalm-check-type-exact $nonEmpty = non-empty-array<string, string> */
                        /** @psalm-check-type-exact $shape = array{required: string, optional?: string, ...<string, string>} */
                    }
                    PHP,
            ],
            'arrayWalkRecursivePreservesShapeAndDoesNotWalkNewArrays' => [
                'code' => <<<'PHP'
                    <?php
                    $values = ["nested" => [1, [2]], "empty" => [], "value" => 3];
                    $empty = [];
                    $callback = /** @param-out array{value: int} $value */ static function (int &$value): void {
                        $value = ["value" => $value];
                    };
                    array_walk_recursive($values, $callback);
                    array_walk_recursive($empty, $callback);

                    /** @psalm-check-type-exact $values = array{nested: list{array{value: int}, list{array{value: int}}}, empty: array<never, never>, value: array{value: int}} */
                    /** @psalm-check-type-exact $empty = array<never, never> */
                    PHP,
            ],
            'arrayWalkUsesNamedArgumentsAndNamedCallbacks' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param-out string $value */
                    function stringify(int &$value): void {
                        $value = (string) $value;
                    }
                    final class Formatter {
                        /** @param-out string $value */
                        public static function stringify(int &$value): void {
                            $value = (string) $value;
                        }
                    }
                    $values = ["key" => 1];
                    $nested = [[2]];
                    array_walk(callback: "stringify", array: $values);
                    array_walk_recursive(callback: [Formatter::class, "stringify"], array: $nested);

                    /** @psalm-check-type-exact $values = array{key: string} */
                    /** @psalm-check-type-exact $nested = list{list{string}} */
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayWalkTakesACallbackRelativeToTheCallingClass' => [
                'code' => '<?php
                    class A {
                        /** @param-out string $value */
                        public static function write(int &$value): void {
                            $value = "a";
                        }
                    }

                    final class B extends A {
                        /** @param list<int> $l */
                        public static function f(array $l): void {
                            $a = $l;
                            array_walk($a, "parent::write");
                            /** @psalm-check-type-exact $a = list<string> */;
                            $b = $l;
                            array_walk($b, ["self", "write"]);
                            /** @psalm-check-type-exact $b = list<string> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'arrayWalkCombinesCallbackAlternatives' => [
                'code' => <<<'PHP'
                    <?php
                    function visit(bool $mutate): void {
                        $stringify = /** @param-out string $value */ static function (int &$value): void {
                            $value = (string) $value;
                        };
                        $callback = $mutate ? $stringify : static fn(int $value): int => $value;
                        $values = [1];
                        array_walk($values, $callback);

                        /** @psalm-check-type-exact $values = list{1|string} */
                    }
                    PHP,
            ],
            'arrayWalkFallsBackWhenOneCallbackAlternativeIsUnknown' => [
                'code' => <<<'PHP'
                    <?php
                    function visit(bool $known, callable $unknown): void {
                        $stringify = /** @param-out string $value */ static function (int &$value): void {
                            $value = (string) $value;
                        };
                        $callback = $known ? $stringify : $unknown;
                        $values = [1];
                        array_walk($values, $callback);

                        /** @psalm-check-type-exact $values = array<array-key, mixed> */
                    }
                    PHP,
            ],
            'arrayWalkUsesDeclaredByRefParameterType' => [
                'code' => <<<'PHP'
                    <?php
                    $values = ["key" => 1];
                    array_walk($values, static function (int &$value): void {
                        ++$value;
                    });

                    /** @psalm-check-type-exact $values = array{key: int} */
                    PHP,
            ],
            'arrayWalkUpdatesAnArrayElement' => [
                'code' => <<<'PHP'
                    <?php
                    $values = ["items" => [1, 2], "untouched" => true];
                    array_walk(
                        $values["items"],
                        /** @param-out string $value */
                        static function (int &$value): void {
                            $value = (string) $value;
                        }
                    );

                    /** @psalm-check-type-exact $values = array{items: list{string, string}, untouched: true} */
                    PHP,
            ],
            'arrayWalkExpandsNamedFunctionOutTypeConstants' => [
                'code' => <<<'PHP'
                    <?php
                    final class Flags {
                        public const SOME_FIRST = 1;
                        public const SOME_SECOND = 2;
                    }
                    /** @param-out Flags::SOME_* $value */
                    function setFlag(int &$value): void {
                        $value = Flags::SOME_FIRST;
                    }
                    $values = [0];
                    array_walk($values, "setFlag");

                    /** @psalm-check-type-exact $values = list{1|2} */
                    PHP,
                'assertions' => [
                    '$values===' => 'list{1|2}',
                ],
            ],
            'arrayWalkResolvesInvokableOutTypeSelfAndStatic' => [
                'code' => <<<'PHP'
                    <?php
                    class SelfSetter {
                        /** @param-out self $value */
                        public function __invoke(?self &$value): void {
                            $value = $this;
                        }
                    }
                    final class ChildSelfSetter extends SelfSetter {}
                    class StaticSetter {
                        /** @param-out static $value */
                        public function __invoke(?self &$value): void {
                            $value = $this;
                        }
                    }
                    final class ChildStaticSetter extends StaticSetter {}
                    $self = [null];
                    $static = [[null]];
                    array_walk($self, new ChildSelfSetter());
                    array_walk_recursive($static, new ChildStaticSetter());

                    /** @psalm-check-type-exact $self = list{SelfSetter} */
                    /** @psalm-check-type-exact $static = list{list{ChildStaticSetter}} */
                    PHP,
            ],
            'arrayWalkFallsBackForUnknownCallbacksAndRecursiveValues' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param callable $callback
                     * @param array<string, mixed> $mixed
                     * @param array<string, iterable<int, int>> $iterable
                     */
                    function visit(callable $callback, Closure $closure, array $mixed, array $iterable): void {
                        $values = [1, 2];
                        array_walk($values, $callback);
                        $closureValues = [1, 2];
                        array_walk($closureValues, $closure);
                        $stringify = /** @param-out string $value */ static function (mixed &$value): void {
                            $value = "value";
                        };
                        array_walk_recursive($mixed, $stringify);
                        array_walk_recursive($iterable, $stringify);

                        /** @psalm-check-type-exact $values = array<array-key, mixed> */
                        /** @psalm-check-type-exact $closureValues = array<array-key, mixed> */
                        /** @psalm-check-type-exact $mixed = array<array-key, mixed> */
                        /** @psalm-check-type-exact $iterable = array<array-key, mixed> */
                    }
                    final class Setter {
                        public function visit(): void {
                            $values = [null];
                            array_walk(
                                $values,
                                /** @param-out static $value */
                                function (?self &$value): void {
                                    $value = $this;
                                }
                            );
                            /** @psalm-check-type-exact $values = array<array-key, mixed> */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayWalkAcceptsCallbacksMatchingTheValueKeyAndExtraArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, int> $map
                     * @param list<string> $list
                     * @param array<string, string> $strings
                     * @param array<string, array<int, int>> $nested
                     */
                    function visit(array $map, array $list, array $strings, array $nested): void {
                        array_walk($map, static function (int $value, string $key, string $prefix): void {}, "p");
                        array_walk($list, static function (string $value, int $key): void {});
                        array_walk($strings, static function (string ...$parts): void {}, "extra");
                        array_walk_recursive($nested, static function (int $value, int|string $key): void {});
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnusedClosureParam'],
                'php_version' => '8.0',
            ],
            'arrayWalkWithCallbacksRequiringNoMoreArgumentsThanTheyGet' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param list<string> $list
                     * @param list<list<string>> $nested
                     */
                    function visit(array $list, array $nested): void {
                        array_walk($list, static function (string $value, int $key, string $optional = ""): void {});
                        array_walk($list, static function (string $value, int $key, string ...$rest): void {});
                        array_walk($list, static function (string $value, int $key, ?string $extra): void {}, null);
                        array_walk(
                            callback: static function (string $value, int $key, string $extra): void {},
                            arg: "extra",
                            array: $list,
                        );
                        array_walk($list, static function (string $v, int $k, string $x): void {}, ...["x"]);
                        array_walk_recursive($nested, static function (string $v, int $k, string $x): void {}, "x");

                        // never called
                        $empty = [];
                        array_walk($empty, static function (string $value, int $key, string $extra): void {});
                        $nested_empty = [[]];
                        array_walk_recursive($nested_empty, static function (string $v, int $k, string $x): void {});
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnusedClosureParam'],
                'php_version' => '8.0',
            ],
            'callbackThatIsABuiltinFunctionWithSeveralSignatures' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $versions */
                    function compare(array $versions): void {
                        array_walk($versions, "version_compare");
                        array_walk($versions, version_compare(...));
                        $_ = array_map(version_compare(...), $versions, $versions);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayWalkRecursivePassesOnlyTheKeysOfValuesItDoesNotDescendInto' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, list<int>> $nested
                     * @param array{first: list<int>, second: list<int>} $shape
                     */
                    function visit(array $nested, array $shape): void {
                        array_walk_recursive($nested, static function (int $value, int $key): void {});
                        array_walk_recursive($shape, static function (int $value, int $key): void {});
                        $withEmpty = ["items" => [1, 2], "empty" => []];
                        array_walk_recursive($withEmpty, static function (int $value, int $key): void {});
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnusedClosureParam'],
            ],
            'arrayWalkSkipsCallbackParametersItCannotCheck' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     */
                    function visitAny($value): void {}
                    /**
                     * @param array<string, mixed> $mixed
                     * @param array<string, iterable<int, int>> $iterable
                     * @param list<string> $strings
                     * @param list<mixed> $args
                     */
                    function visit(array $mixed, array $iterable, array $strings, object $object, array $args): void {
                        array_walk($mixed, static function (int $value): void {});
                        array_walk_recursive($iterable, static function (int $value): void {});
                        array_walk($strings, static function ($value, $key): void {});
                        array_walk($strings, "visitAny");
                        array_walk($object, static function (int $value): void {});
                        array_walk(...$args);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [
                    'UnusedClosureParam',
                    'RawObjectIteration',
                    'DeprecatedFunction',
                    'MixedArgument',
                    'MissingClosureParamType',
                ],
            ],
            'arrayWalkOverObjectSuppressedInTheDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-suppress RawObjectIteration */
                    function f(stdClass $o): void {
                        array_walk($o, "var_dump");
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'arrayWalkOverAPossibleObjectSuppressedInTheDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-suppress PossibleRawObjectIteration */
                    function f(stdClass|array $o): void {
                        array_walk($o, "var_dump");
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction', 'PossiblyInvalidArgument'],
                'php_version' => '8.0',
            ],
            'arrayMergeAfterAnArrayOfAnyLengthPutsTheNextElementsInTheRest' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<int, string> $generic
                     * @param list<string> $list
                     * @param non-empty-array<int, string> $non_empty
                     */
                    function f(array $generic, array $list, array $non_empty): void {
                        $after_generic = array_merge($generic, ['x']);
                        $after_list = array_merge($list, ['x'], ['y']);
                        $after_non_empty = array_merge($non_empty, ['x']);
                        $known = array_merge(['a'], ['x']);

                        /** @psalm-check-type-exact $after_generic = non-empty-list<string> */
                        /** @psalm-check-type-exact $after_list = non-empty-list<string> */
                        /** @psalm-check-type-exact $after_non_empty = non-empty-list<string> */
                        /** @psalm-check-type-exact $known = list{'a', 'x'} */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayPopAndShiftOfAnArrayElementMakeItPossiblyEmpty' => [
                'code' => '<?php
                    /**
                     * @param array[] $data
                     * @psalm-suppress RiskyTruthyFalsyComparison
                     */
                    function test(array $data): void {
                        if (empty($data[0])) {
                            throw new InvalidArgumentException();
                        }

                        array_pop($data[0]);

                        if (empty($data[0])) {
                            throw new InvalidArgumentException();
                        }

                        array_shift($data[0]);

                        if (empty($data[0])) {
                            throw new InvalidArgumentException();
                        }
                    }',
            ],
            'arrayPopOfAnItemOfAShapeUpdatesTheArrayHoldingIt' => [
                'code' => '<?php
                    $l = ["q" => [1, 2]];
                    array_pop($l["q"]);
                    $m = $l;
                    $q = $m["q"];',
                'assertions' => [
                    '$q===' => 'list{1}',
                ],
            ],
            'arrayShiftOfAnItemOfAShapeUpdatesTheArrayHoldingIt' => [
                'code' => '<?php
                    $s = ["q" => [1, 2]];
                    array_shift($s["q"]);
                    $t = $s;
                    $u = $t["q"];',
                'assertions' => [
                    '$u===' => 'list{2}',
                ],
            ],
            'arrayPopAndShiftOfAnItemOfDisjointShapesKeepTheShapesApart' => [
                'code' => '<?php
                    /** @var array{tag: "i", q: list{int, int}}|array{tag: "s", q: list{string, string}} $p */
                    $p = ["tag" => "i", "q" => [1, 2]];
                    array_pop($p["q"]);
                    $popped = $p;

                    /** @var array{tag: "i", q: list{int, int}}|array{tag: "s", q: list{string, string}} $s */
                    $s = ["tag" => "i", "q" => [1, 2]];
                    array_shift($s["q"]);
                    $shifted = $s;',
                'assertions' => [
                    '$popped===' => 'array{q: list{int}, tag: \'i\'}|array{q: list{string}, tag: \'s\'}',
                    '$shifted===' => 'array{q: list{int}, tag: \'i\'}|array{q: list{string}, tag: \'s\'}',
                ],
            ],
            'arrayPopOfAnItemOfDisjointShapesOfDifferentLengthsGivesTheItemOfEachShape' => [
                'code' => '<?php
                    /** @var array{tag: "i", q: list{int, int, int}}|array{tag: "s", q: list{string}} $p */
                    $p = ["tag" => "s", "q" => ["a"]];
                    array_pop($p["q"]);
                    $item = $p["q"];
                    $popped = $p;',
                'assertions' => [
                    '$item===' => 'array<never, never>|list{int, int}',
                    '$popped===' => 'array{q: array<never, never>, tag: \'s\'}|array{q: list{int, int}, tag: \'i\'}',
                ],
            ],
            'arrayPopOfAnItemOfDisjointShapesThatAreAnItemOrAPropertyKeepsTheShapesApart' => [
                'code' => '<?php
                    final class C {
                        /** @var array{tag: "i", q: list<int>}|array{tag: "s", q: list<string>} */
                        public array $p = ["tag" => "i", "q" => [1, 2]];
                    }

                    /** @var array{a: array{tag: "i", q: list{int, int}}|array{tag: "s", q: list{string, string}}} $n */
                    $n = ["a" => ["tag" => "i", "q" => [1, 2]]];
                    array_pop($n["a"]["q"]);
                    $nested = $n;

                    $c = new C();
                    array_pop($c->p["q"]);
                    $property = $c->p;',
                'assertions' => [
                    '$nested===' => 'array{a: array{q: list{int}, tag: \'i\'}|array{q: list{string}, tag: \'s\'}}',
                    '$property===' => 'array{q: list<int>, tag: \'i\'}|array{q: list<string>, tag: \'s\'}',
                ],
            ],
            'arrayPopOfAnItemOfAShapeInALoopUpdatesTheArrayHoldingIt' => [
                'code' => '<?php
                    $n = ["q" => [1, 2]];
                    while (rand(0, 1)) {
                        array_pop($n["q"]);
                    }
                    $r = $n["q"];',
                'assertions' => [
                    '$r===' => 'list{0?: 1|2, 1?: 1|2, ...<1|2>}',
                ],
            ],
            'arrayPopOfANestedItemOfAShapeUpdatesTheArrayHoldingIt' => [
                'code' => '<?php
                    $a = ["x" => ["y" => [1, 2, 3]]];
                    array_pop($a["x"]["y"]);
                    $b = $a["x"]["y"];',
                'assertions' => [
                    '$b===' => 'list{1, 2}',
                ],
            ],
            'arrayPopAndShiftKeepTheIgnoredFalseOfAnInternalFunction' => [
                'code' => '<?php
                    function f(string $s): void {
                        $parts = preg_split("/,/", $s);
                        while (count($parts) > 0) {
                            array_shift($parts);
                        }

                        $parts = preg_split("/,/", $s);
                        array_pop($parts);
                        array_pop($parts);
                    }',
            ],
            'arrayPopOfAListWithAnOptionalLastItem' => [
                'code' => <<<'PHP'
                    <?php
                    function pop(bool $one, bool $two): void {
                        $always = [0, 1];
                        array_pop($always);

                        $maybe = [0];
                        if ($one) {
                            $maybe[] = 2;
                        }
                        array_pop($maybe);

                        $maybe_twice = [0];
                        if ($one) {
                            $maybe_twice[] = 2;
                        }
                        if ($two) {
                            $maybe_twice[] = 3;
                        }
                        array_pop($maybe_twice);

                        /** @psalm-check-type-exact $always = list{0: 0} */
                        /** @psalm-check-type-exact $maybe = list{0?: 0} */
                        /** @psalm-check-type-exact $maybe_twice = list{0?: 0, 1?: 2|3} */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayUdiffKeepsTheTypeOfTheFirstArray' => [
                'code' => '<?php
                    $removed = array_udiff(
                        ["foo", "bar"],
                        ["bar"],
                        fn (string $a, string $b): int => $a === $b ? 0 : 1,
                    );

                    $byKey = array_diff_ukey(["a" => 1], ["b" => 2], "strcmp");

                    $common = array_uintersect_uassoc(
                        ["a" => 1],
                        ["a" => 1],
                        fn (int $a, int $b): int => $a <=> $b,
                        "strcmp",
                    );

                    /**
                     * @param list<int>|array<string, string> $either
                     * @param array<int, string> $others
                     */
                    function either(array $either, array $others): array {
                        return array_udiff_assoc($either, $others, "strcmp");
                    }

                    /** @var array $untyped */
                    $untyped = [];
                    $fromUntyped = array_udiff($untyped, [], "strcmp");',
                'assertions' => [
                    '$removed===' => 'array<int<0, 1>, \'bar\'|\'foo\'>',
                    '$byKey===' => 'array<\'a\', 1>',
                    '$common===' => 'array<\'a\', 1>',
                    '$fromUntyped===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['MixedArgumentTypeCoercion', 'MixedArgument'],
            ],
            'arrayFunctionsWithUnpackedArgumentsAreNotTooFewArguments' => [
                'code' => '<?php
                    /** @param list<mixed> $args */
                    function f(array $args): void {
                        array_map(...$args);
                        array_filter(...$args);
                        array_find(...$args);
                        array_any(...$args);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.4',
            ],
            'arrayFindNullableResultIsIgnoredByDefaultInTests' => [
                'code' => '<?php
                    /** @var list<string> $list */
                    $list = [];
                    echo strlen(array_find($list, fn (string $v): bool => $v === "x"));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindFallsBackWhenTheArrayIsUnknown' => [
                'code' => '<?php
                    /** @var mixed $mixed */
                    $mixed = [];
                    /** @var list<array{list<string>, callable(string): bool}> $args */
                    $args = [];

                    $fromMixed = array_find($mixed, fn (mixed $v): bool => true);
                    $unpacked = array_find(...$args[0]);',
                'assertions' => [
                    '$fromMixed===' => 'mixed',
                    '$unpacked===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
                'php_version' => '8.4',
            ],
            'arrayFindWithNamedArguments' => [
                'code' => '<?php
                    /** @var list<string> $list */
                    $list = [];
                    $found = array_find(callback: fn (string $v): bool => $v === "x", array: $list);
                    $key = array_find_key(callback: fn (string $v): bool => $v === "x", array: $list);',
                'assertions' => [
                    '$found===' => '\'x\'|null',
                    '$key===' => 'int<0, max>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindKeyReturnsTheKeyTypeOrNull' => [
                'code' => '<?php
                    /** @var list<string> $list */
                    $list = [];
                    $listKey = array_find_key($list, fn (string $v): bool => $v === "x");

                    /** @var array<string, int> $map */
                    $map = [];
                    $mapKey = array_find_key($map, fn (int $v): bool => $v > 1);

                    $shapeKey = array_find_key(["a" => 1, "b" => 2], fn (int $v): bool => $v > 1);

                    /** @var list<int>|array<string, bool> $union */
                    $union = [];
                    $fromUnion = array_find_key($union, fn (int|bool $v): bool => (bool) $v);',
                'assertions' => [
                    '$listKey===' => 'int<0, max>|null',
                    '$mapKey===' => 'null|string',
                    '$shapeKey===' => '\'a\'|\'b\'|null',
                    '$fromUnion===' => 'int<0, max>|null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindReturnsTheValueTypeOrNull' => [
                'code' => '<?php
                    class Account {
                        public function __construct(public string $iban) {}
                    }

                    /** @var list<Account> $accounts */
                    $accounts = [];
                    $account = array_find($accounts, fn (Account $account): bool => $account->iban === "abc");

                    $shape = array_find(["a" => 1, "b" => "x"], fn (int|string $v): bool => $v === "x");

                    /** @var list<int>|array<string, bool> $union */
                    $union = [];
                    $fromUnion = array_find($union, fn (int|bool $v): bool => (bool) $v);',
                'assertions' => [
                    '$account===' => 'Account|null',
                    '$shape===' => '\'x\'|null',
                    '$fromUnion===' => 'int|null|true',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindNarrowsTheValueToTheTypeTheCallbackAsserts' => [
                'code' => '<?php
                    class S {}
                    class N extends S {}

                    /** @param S[] $stmts */
                    function find(array $stmts): ?N {
                        return array_find($stmts, static fn (S $s) => $s instanceof N);
                    }

                    /** @var list<S> $list */
                    $list = [];
                    $arrow = array_find($list, fn (S $s): bool => $s instanceof N);
                    $closure = array_find($list, function (S $s): bool { return $s instanceof N; });
                    $withKey = array_find($list, fn (S $s, int $k): bool => $k > 1 && $s instanceof N);
                    $named = array_find(callback: fn (S $s): bool => $s instanceof N, array: $list);
                    $either = array_find($list, fn (S $s, int $k): bool => $k > 1 || $s instanceof N);

                    /** @var array<string, int|string|null> $scalars */
                    $scalars = [];
                    $int = array_find($scalars, fn ($v): bool => is_int($v));
                    $notNull = array_find($scalars, fn ($v): bool => $v !== null);
                    $shape = array_find(["a" => 1, "b" => "x"], fn (int|string $v): bool => is_string($v));',
                'assertions' => [
                    '$arrow===' => 'N|null',
                    '$closure===' => 'N|null',
                    '$withKey===' => 'N|null',
                    '$named===' => 'N|null',
                    '$either===' => 'S|null',
                    '$int===' => 'int|null',
                    '$notNull===' => 'int|null|string',
                    '$shape===' => '\'x\'|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindNarrowsTheValueWithANamedPredicate' => [
                'code' => '<?php
                    class S {}
                    class N extends S {}

                    /** @psalm-assert-if-true N $s */
                    function isN(S $s): bool {
                        return $s instanceof N;
                    }

                    /** @psalm-assert-if-true N $s */
                    function isNAfter(S $s, int $k): bool {
                        return $k > 1 && $s instanceof N;
                    }

                    class Checker {
                        /** @psalm-assert-if-true N $s */
                        public static function isN(S $s): bool {
                            return $s instanceof N;
                        }
                    }

                    /** @var list<S> $list */
                    $list = [];
                    $string = array_find($list, "isNAfter");
                    $firstClass = array_find($list, isN(...));
                    $takesTheKey = array_find($list, isNAfter(...));
                    $method = array_find($list, Checker::isN(...));
                    $key = array_find_key($list, isN(...));',
                'assertions' => [
                    '$string===' => 'N|null',
                    '$firstClass===' => 'N|null',
                    '$takesTheKey===' => 'N|null',
                    '$method===' => 'N|null',
                    '$key===' => 'int<0, max>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindWithSeveralPossiblePredicatesKeepsTheTypesOfEach' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class C {}

                    /** @psalm-assert-if-true A $v */
                    function isA(object $v, int $k): bool { return $v instanceof A; }

                    /** @psalm-assert-if-true B $v */
                    function isB(object $v, int $k): bool { return $v instanceof B; }

                    /** @param list<A|B|C> $list */
                    function find(bool $b, array $list): void {
                        $predicate = $b ? "isA" : "isB";
                        $found = array_find($list, $predicate);
                        /** @psalm-check-type-exact $found = A|B|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindKeyNarrowsTheKeyToTheTypeTheCallbackAsserts' => [
                'code' => '<?php
                    /** @var array<int|string, int|null> $map */
                    $map = [];
                    $byKey = array_find_key($map, fn (?int $v, int|string $k): bool => is_string($k));
                    $byValue = array_find_key($map, fn (?int $v): bool => is_int($v));
                    $valueByKey = array_find($map, fn (?int $v, int|string $k): bool => is_string($k));',
                'assertions' => [
                    '$byKey===' => 'null|string',
                    '$byValue===' => 'int|null|string',
                    '$valueByKey===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindKeyFindsTheIntsAStringKeyMayBe' => [
                'code' => '<?php
                    /** @var array<string, int> $map */
                    $map = [];
                    $int = array_find_key($map, fn (int $_v, $k): bool => is_int($k));
                    $string = array_find_key($map, fn (int $_v, $k): bool => is_string($k));

                    function find(string $s): ?int {
                        return array_find_key([$s => 1], static fn ($_v, $k): bool => is_int($k));
                    }',
                'assertions' => [
                    '$int===' => 'int|null',
                    '$string===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindIsNullWhenNoValueSatisfiesTheCallback' => [
                'code' => '<?php
                    /** @psalm-assert-if-true string $value */
                    function isString(mixed $value): bool {
                        return is_string($value);
                    }

                    /** @var list<int> $list */
                    $list = [];
                    $none = array_find($list, isString(...));
                    $empty = array_find([], fn (int $v): bool => $v > 1);',
                'assertions' => [
                    '$none===' => 'null',
                    '$empty===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindKeepsTheValueTypeWhenTheCallbackChangesItsParameter' => [
                'code' => '<?php
                    /** @var list<string> $list */
                    $list = [];
                    $found = array_find($list, fn (string $v): bool => ($v = trim($v)) === "x");
                    $filtered = array_filter($list, fn (string $v): bool => ($v = trim($v)) === "x");',
                'assertions' => [
                    '$found===' => 'null|string',
                    '$filtered===' => 'array<int<0, max>, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFindKeepsTheValueTypeWhenTheCallbackAssertsNothing' => [
                'code' => '<?php
                    /**
                     * @param list<string> $list
                     * @param callable(string, int): bool $callable
                     * @param Closure(string, int): bool $closure
                     */
                    function find(array $list, callable $callable, Closure $closure): void {
                        $byCallable = array_find($list, $callable);
                        /** @psalm-check-type-exact $byCallable = string|null */
                        $byClosure = array_find($list, $closure);
                        /** @psalm-check-type-exact $byClosure = string|null */
                        $byStatements = array_find($list, function (string $v): bool {
                            $length = strlen($v);
                            return $length > 1;
                        });
                        /** @psalm-check-type-exact $byStatements = string|null */
                    }

                    /**
                     * @param list<string> $list
                     * @param array{Closure(string, int): bool} $args
                     */
                    function findUnpacked(array $list, array $args): void {
                        $unpacked = array_find($list, ...$args);
                        /** @psalm-check-type-exact $unpacked = string|null */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'usortClosureWithoutParamTypesTakesTheElementType' => [
                'code' => '<?php
                    /** @param list<array{foo: int}> $list */
                    function sortByFoo(array $list): void {
                        usort($list, static function ($a, $b): int {
                            /** @psalm-check-type-exact $a = array{foo: int} */
                            /** @psalm-check-type-exact $b = array{foo: int} */
                            return $a["foo"] <=> $b["foo"];
                        });
                    }',
                'assertions' => [],
            ],
            'usortClosureWithANativeArrayParamTakesTheElementType' => [
                'code' => '<?php
                    /** @param list<array{foo: int}> $list */
                    function sortByFoo(array $list): void {
                        usort($list, static function (array $a, array $b): int {
                            /** @psalm-check-type-exact $a = array{foo: int} */
                            return $a["foo"] <=> $b["foo"];
                        });
                    }',
                'assertions' => [],
            ],
            'uasortAndUksortClosuresTakeTheValuesAndTheKeys' => [
                'code' => '<?php
                    /** @param array<string, array{foo: int}> $map */
                    function sortMap(array $map): void {
                        uasort($map, static function ($a, $b): int {
                            /** @psalm-check-type-exact $a = array{foo: int} */
                            return $a["foo"] <=> $b["foo"];
                        });
                        uksort($map, static function ($a, $b): int {
                            /** @psalm-check-type-exact $a = string */
                            return $a <=> $b;
                        });
                    }',
                'assertions' => [],
            ],
            'closureTakesTheTemplateBoundsOfTheByRefArgWhateverTheOrderOfNamedArgs' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template TArray as array<T>
                     * @param TArray $items
                     * @param list<string> $other
                     * @param callable(T, T): int $cmp
                     * @param-out (TArray is non-empty-array ? non-empty-list<T> : list<T>) $items
                     */
                    function sortBoth(array &$items, array $other, callable $cmp): void {
                        usort($items, $cmp);
                    }

                    /**
                     * @param list<int> $ints
                     * @param list<string> $strings
                     */
                    function run(array $ints, array $strings): void {
                        sortBoth($ints, $strings, static function ($a, $b): int {
                            /** @psalm-check-type-exact $a = int */
                            return $a <=> $b;
                        });
                        sortBoth(other: $strings, items: $ints, cmp: static function ($a, $b): int {
                            /** @psalm-check-type-exact $a = int */
                            return $a <=> $b;
                        });
                        sortBoth(items: $ints, other: $strings, cmp: static function ($a, $b): int {
                            /** @psalm-check-type-exact $a = int */
                            return $a <=> $b;
                        });
                    }',
                'assertions' => [],
            ],
            'usortClosureKeepsItsDocblockParamTypes' => [
                'code' => '<?php
                    /** @param list<array{foo: int, bar: string}> $list */
                    function sortByFoo(array $list): void {
                        usort(
                            $list,
                            /**
                             * @param array<string, int|string> $a
                             * @param array<string, int|string> $b
                             */
                            static function (array $a, array $b): int {
                                /** @psalm-check-type-exact $a = array<string, int|string> */
                                return 0;
                            },
                        );
                    }',
                'assertions' => [],
            ],
            'arraySpliceWithALengthOutsideTheRangeOfAnInt' => [
                'code' => '<?php
                    $big = [1, 2, 3];
                    array_splice($big, 0, 1e30);
                    $notANumber = [1, 2, 3];
                    array_splice($notANumber, 0, NAN);',
                'assertions' => [
                    '$big===' => 'list<1|2|3>',
                    '$notANumber===' => 'list<1|2|3>',
                ],
                'ignored_issues' => ['InvalidScalarArgument'],
            ],

            'arrayFilter' => [
                'code' => '<?php
                    $d = array_filter(["a" => rand(0, 10), "b" => rand(0, 10), "c" => null]);
                    $e = array_filter(
                        ["a" => rand(0, 10), "b" => rand(0, 10), "c" => null],
                        function(?int $i): bool {
                            return true;
                        }
                    );',
                'assertions' => [
                    '$d' => 'array{a?: int<1, 10>, b?: int<1, 10>}',
                    '$e' => 'array<string, int<0, 10>|null>',
                ],
            ],
            'arrayFilterWithoutACallbackKeepsLiteralKeys' => [
                'code' => '<?php
                    /**
                     * @param array<"a"|"b", ?int> $strings
                     * @param array<1|2, ?int> $ints
                     */
                    function f(array $strings, array $ints): void {
                        $byString = array_filter($strings);
                        /** @psalm-check-type-exact $byString = array<"a"|"b", int> */;
                        $byInt = array_filter($ints);
                        /** @psalm-check-type-exact $byInt = array<1|2, int> */;
                    }',
            ],
            'arrayFilterWithoutACallbackKeepsTheKnownKeysOfAnUnsealedShape' => [
                'code' => '<?php
                    /**
                     * @param array{a: ?int, b: 5, c: null, ...<string, ?string>} $shape
                     * @param array{a: ?int, ...<string, null>} $onlyKnown
                     * @param array{a: null, ...<string, ?string>} $onlyOthers
                     * @param non-empty-list<?int> $list
                     */
                    function f(array $shape, array $onlyKnown, array $onlyOthers, array $list): void {
                        $filtered = array_filter($shape);
                        /** @psalm-check-type-exact $filtered = array{a?: int, b: 5, ...<string, non-falsy-string>} */;
                        $known = array_filter($onlyKnown);
                        /** @psalm-check-type-exact $known = array{a?: int} */;
                        $others = array_filter($onlyOthers);
                        /** @psalm-check-type-exact $others = array<string, non-falsy-string> */;
                        $ofList = array_filter($list);
                        /** @psalm-check-type-exact $ofList = array<int<0, max>, int> */;
                    }',
            ],
            'arrayFilterThatKeepsNoValueIsEmpty' => [
                'code' => '<?php
                    /** @var array<string, null> $nulls */
                    $nulls = [];
                    $filtered = array_filter($nulls);',
                'assertions' => [
                    '$filtered===' => 'array<never, never>',
                ],
            ],
            'arrayMapAndFilterOfAnArrayStillEmptyInALoop' => [
                'code' => '<?php
                    /**
                     * @param list<string> $names
                     * @param list<int> $ids
                     */
                    function f(array $names, array $ids): void {
                        $seen_names = [];
                        foreach ($names as $name) {
                            if (in_array((int) $name, array_map("intval", $seen_names), true)) {
                                continue;
                            }
                            $seen_names[] = $name;
                        }

                        $seen_ids = [];
                        foreach ($ids as $id) {
                            if (in_array($id, array_filter($seen_ids, "intval"), true)) {
                                continue;
                            }
                            $seen_ids[] = $id;
                        }
                    }',
            ],
            'arrayMapAndFilterOfEmptyArraysAreEmpty' => [
                'code' => '<?php
                    $empty = [];
                    $a = array_map("strlen", $empty);
                    $b = array_map("max", $empty, []);
                    $c = array_filter($empty, "is_string");',
                'assertions' => [
                    '$a===' => 'array<never, never>',
                    '$b===' => 'array<never, never>',
                    '$c===' => 'array<never, never>',
                ],
            ],
            'arrayMapPadsEmptyArrayForNamedFunction' => [
                'code' => '<?php
                    $empty = [];
                    $others = [1, 2];
                    $a = array_map("max", $empty, $others);',
                'assertions' => [
                    '$a===' => 'non-empty-list<1|2|null>',
                ],
            ],
            'arrayMapPadsEmptyArrayForParameterByReference' => [
                'code' => '<?php
                    function pick(?int &$first, int $second): int {
                        return $first ?? $second;
                    }

                    $empty = [];
                    $a = array_map("pick", $empty, [1, 2]);',
                'assertions' => [
                    '$a===' => 'non-empty-list<int>',
                ],
            ],
            'arrayMapPadsTheShorterArrayForANullableParameter' => [
                'code' => '<?php
                    function add(?int $first, ?int $second): int {
                        return (int) $first + (int) $second;
                    }

                    $a = array_map("add", [1], [1, 2]);
                    $b = array_map("max", [1], [1, 2]);
                    $c = array_map(fn(?int $x, int $y): int => (int) $x + $y, [1], [1, 2]);
                    $d = array_map(fn(?int $x, int $y): ?int => $x, [1, null], [2, 3, 4]);',
                'assertions' => [
                    '$a===' => 'non-empty-list<int>',
                    '$b===' => 'non-empty-list<1|2|null>',
                    '$c===' => 'non-empty-list<1|2|3>',
                    '$d===' => 'non-empty-list<1|null>',
                ],
            ],
            'arrayMapPadsTheShorterArrayForAnUntypedClosureParameter' => [
                'code' => '<?php
                    $a = array_map(fn($x, $y) => [$x, $y], [1], [1, 2]);
                    $b = array_map(fn($x, $y) => [$x, $y], [1, 2], [1]);
                    $c = array_map(fn(mixed $x, int $y) => $x, [1], [1, 2]);
                    $d = array_map(fn(...$values) => $values[0], [1], [1, 2]);',
                'assertions' => [
                    '$a===' => 'non-empty-list<list{1|null, 1|2}>',
                    '$b===' => 'non-empty-list<list{1|2, 1|null}>',
                    '$c===' => 'non-empty-list<1|null>',
                    '$d===' => 'non-empty-list<1|2|null>',
                ],
                'ignored_issues' => [
                    'MissingClosureParamType',
                    'MissingClosureReturnType',
                    'PossiblyUndefinedIntArrayOffset',
                ],
                'php_version' => '8.0',
            ],
            'arrayMapPadsNoArrayThatIsNotKnownToBeShorter' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    function addKey(int|string $key, int $value): int {
                        return (int) $key + $value;
                    }

                    /**
                     * @param list<int> $list
                     * @param non-empty-list<int> $nonEmptyList
                     * @param array{a: int, b?: int} $shape
                     * @param list{int, int, ...<int>} $open
                     * @param list{0: int, 1?: int} $optional
                     * @param list<list<int>> $lists
                     * @param array<string, int> $map
                     */
                    function f(
                        array $list,
                        array $nonEmptyList,
                        array $shape,
                        array $open,
                        array $optional,
                        array $lists,
                        array $map
                    ): void {
                        $add = fn(int $first, int $second): int => $first + $second;
                        $sameLength = array_map("add", [1, 2], [3, 4]);
                        $single = array_map("abs", [1]);
                        $ofLists = array_map("add", $list, [1, 2]);
                        $ofNonEmptyLists = array_map("add", $nonEmptyList, [1, 2]) + array_map("add", [1], $nonEmptyList);
                        $ofOpenShape = array_map("add", $open, [1, 2]);
                        $ofUnpacked = array_map("add", [1], ...$lists);
                        $ofKeys = array_map("addKey", array_keys($shape), $shape);
                        $ofValues = array_map("add", array_values($shape), $shape);
                        $closureOfLists = array_map($add, $list, [1, 2]);
                        $closureOfValues = array_map($add, array_values($shape), $shape);

                        if (count($optional) === 2) {
                            $ofCounted = array_map("add", $optional, [1, 2]);
                        }

                        if (count($map) === 2) {
                            $ofCountedMap = array_map("add", $map, [1, 2]);
                            $ofCountedKeys = array_map("addKey", array_keys($map), $map);
                        }

                        if (count($map) >= 2) {
                            $ofLongMap = array_map("add", $map, [1, 2, 3]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayMapAndFilterOfAnArrayAnIncludedFileMayFill' => [
                'code' => '<?php
                    function f(string $file): void {
                        $rows = [];
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;

                        if (isset(array_map("strlen", $rows)[0])) {
                            echo "mapped";
                        }

                        $filtered = array_filter($rows, "is_string");
                        if (isset($filtered[0])) {
                            echo $filtered[0];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'arrayMapOfANullableArrayAnIncludedFileMayFill' => [
                'code' => '<?php
                    $rows = [];
                    /** @psalm-suppress UnresolvableInclude */
                    include (string) rand();
                    $maybe_rows = rand(0, 1) ? $rows : null;
                    $lengths = array_map("strlen", $maybe_rows);',
                'assertions' => [
                    '$lengths===' => 'array<never, int<0, max>>',
                ],
                'ignored_issues' => ['MixedArgument', 'PossiblyNullArgument'],
            ],
            'appendToTheResultOfArrayMapAndFilterOfAnEmptiedArray' => [
                'code' => '<?php
                    $emptied = [1];
                    unset($emptied[0]);
                    $mapped = array_map("abs", $emptied);
                    $mapped[] = "x";
                    $mapped_together = array_map("max", $emptied, []);
                    $mapped_together[] = "x";
                    $filtered = array_filter($emptied, "is_int");
                    $filtered[] = "x";',
                'assertions' => [
                    '$mapped===' => "array{1: 'x'}",
                    '$mapped_together===' => "list{'x'}",
                    '$filtered===' => "list{'x'}",
                ],
            ],
            'arrayFilterOfATemplateKeepsWhatItsBoundHolds' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, ?int>
                     * @param T $map
                     */
                    function f(array $map): void {
                        $filtered = array_filter($map);
                        /** @psalm-check-type-exact $filtered = array<string, int> */;
                        $ints = array_filter($map, "is_int");
                        /** @psalm-check-type-exact $ints = array<string, int> */;
                    }',
            ],
            'arrayFilterWithANullCallbackKeepsTheTruthyValues' => [
                'code' => '<?php
                    /** @param array<string, ?int> $map */
                    function f(array $map): void {
                        $filtered = array_filter($map, null);
                        /** @psalm-check-type-exact $filtered = array<string, int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterTakesANullableCallbackSincePhp8' => [
                'code' => '<?php
                    /**
                     * @param array<string, ?int> $map
                     * @param (callable(?int):bool)|null $callback
                     * @param "is_int"|null $name
                     */
                    function f(array $map, ?callable $callback, ?string $name): void {
                        $filtered = array_filter($map, $callback);
                        /** @psalm-check-type-exact $filtered = array<string, int|null> */;
                        array_filter($map, $name);
                        array_filter(callback: null, array: $map);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.0',
            ],
            'arrayFilterReadsItsCallbackAndItsModeByName' => [
                'code' => '<?php
                    final class C {
                        private int $calls = 0;

                        /** @return callable(int, string):bool */
                        private function getCallback(): callable {
                            $this->calls++;
                            return fn(int $value, string $key): bool => $value > 0 && $key !== "";
                        }

                        /** @param array<string, int> $map */
                        public function f(array $map): array {
                            return array_filter(
                                mode: ARRAY_FILTER_USE_BOTH,
                                callback: $this->getCallback(),
                                array: $map,
                            );
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterOfAnArrayTheArgumentsBeforeItWrite' => [
                'code' => '<?php
                    /**
                     * @param-out list<int> $map
                     * @return callable(int):bool
                     */
                    function prepare(array &$map): callable {
                        $map = [1];
                        return fn(int $i): bool => $i > 0;
                    }

                    $map = ["a"];
                    $filtered = array_filter(callback: prepare($map), array: $map);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterWithAModeAndACallbackTheArrayArgumentWrites' => [
                'code' => '<?php
                    /**
                     * @param-out callable(string):bool $callback
                     * @return array<string, int>
                     */
                    function load(?callable &$callback): array {
                        $callback = fn(string $key): bool => $key !== "";
                        return ["a" => 1];
                    }

                    $callback = null;
                    $filtered = array_filter(load($callback), $callback, ARRAY_FILTER_USE_KEY);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterWithAModeOf0NarrowsTheValues' => [
                'code' => '<?php
                    /** @param array<string, int|string|null> $map */
                    function f(array $map, int $mode): void {
                        $named = array_filter($map, "is_int", 0);
                        /** @psalm-check-type-exact $named = array<string, int> */;
                        $arrow = array_filter($map, fn($value) => $value !== null, 0);
                        /** @psalm-check-type-exact $arrow = array<string, int|string> */;
                        $unknown = array_filter($map, "is_int", $mode);
                        /** @psalm-check-type-exact $unknown = array<string, int|string|null> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument'],
            ],
            'arrayFilterWithANamedCallbackNarrowsTheValuesOfAnUnknownArray' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedFunction, MixedArgument */
                    $strings = array_filter(unknown(), "is_string");',
                'assertions' => [
                    '$strings===' => 'array<array-key, string>',
                ],
            ],
            'arrayFilterDoesNotTakeAnotherArgumentForTheArray' => [
                'code' => '<?php
                    final class C {
                        /** @var list<int|string> */
                        public array $values = [];

                        public static function accepts(mixed $value): bool {
                            return $value !== 1;
                        }

                        /** @return "accepts" */
                        public function getMethod(): string {
                            $this->values[] = 1;
                            return "accepts";
                        }

                        public function filter(): void {
                            $named = array_filter(
                                callback: [self::class, $this->getMethod()],
                                array: $this->values,
                            );
                            /** @psalm-check-type-exact $named = array<int<0, max>, int|string> */;
                        }
                    }

                    /**
                     * @param list<mixed> $args
                     * @param array<string, ?int> $map
                     * @param list<callable(?int):bool> $callbacks
                     */
                    function f(array $args, array $map, array $callbacks): void {
                        $unpacked = array_filter(...$args);
                        /** @psalm-check-type-exact $unpacked = array<array-key, mixed> */;
                        $callback = array_filter($map, ...$callbacks);
                        /** @psalm-check-type-exact $callback = array<string, int|null> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'InvalidArgument'],
                'php_version' => '8.0',
            ],
            'arrayFilterObject' => [
                'code' => '<?php
                    $e = array_filter(
                        [(object) [], null],
                        function($i) {
                            return $i;
                        }
                    );',
                'assertions' => [
                    '$e' => 'array<int<0, 1>, stdClass>',
                ],
            ],
            'arrayFilterStringCallable' => [
                'code' => '<?php
                    $arg = "is_string";

                    /**
                     * @var array<string|int, float> $bar
                     */
                    $keys = array_keys($bar);
                    $strings = array_filter($keys, $arg);',
                'assertions' => [
                    '$strings' => 'array<int<0, max>, string>',
                ],
            ],
            'arrayFilterMixed' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedGlobalVariable, MixedArgument */
                    $x = array_filter($foo, "is_string");',
                'assertions' => [
                    '$x' => 'array<array-key, string>',
                ],
            ],
            'positiveIntArrayFilter' => [
                'code' => '<?php
                    /**
                     * @param numeric $a
                     * @param positive-int $positiveOne
                     * @param int<0,12> $d
                     * @param int<1,12> $f
                     * @psalm-return array{a: numeric, b?: int, c: positive-int, d?: int<0, 12>, f: int<1,12>}
                     */
                    function makeAList($a, int $anyInt, int $positiveOne, int $d, int $f): array {
                        return array_filter(["a" => "1", "b" => $anyInt, "c" => $positiveOne, "d" => $d, "f" => $f]);
                    }',
            ],
            'arrayFilterAdvanced' => [
                'code' => '<?php
                    $f = array_filter(["a" => 5, "b" => 12, "c" => null], function(?int $val, string $key): bool {
                        return true;
                    }, ARRAY_FILTER_USE_BOTH);
                    $g = array_filter(["a" => 5, "b" => 12, "c" => null], function(string $val): bool {
                        return true;
                    }, ARRAY_FILTER_USE_KEY);

                    $bar = "bar";

                    $foo = [
                        $bar => function (): string {
                            return "baz";
                        },
                    ];

                    $foo = array_filter(
                        $foo,
                        function (string $key): bool {
                            return $key === "bar";
                        },
                        ARRAY_FILTER_USE_KEY
                    );',
                'assertions' => [
                    '$f' => 'array<string, int|null>',
                    '$g' => 'array<string, int|null>',
                ],
            ],
            'arrayFilterOfAConstantWithTheNameOfAGlobalOne' => [
                'code' => '<?php
                    namespace {
                        const ARR = [1, 2];
                    }

                    namespace Foo {
                        const ARR = ["a" => "x"];

                        array_filter(ARR, fn(string $k): bool => $k === getenv("K"), ARRAY_FILTER_USE_KEY);
                    }',
            ],
            'arrayFilterModeFromAConstantWithTheNameOfAGlobalOne' => [
                'code' => '<?php
                    namespace {
                        const MODE = 0;
                    }

                    namespace Foo {
                        const MODE = 1;

                        array_filter(["a" => 5, "b" => 12], fn(string $k): bool => $k !== "a", MODE + 1);
                        array_filter(["a" => 5, "b" => 12], fn(string $k): bool => $k !== "a", 1 + MODE);
                    }',
            ],
            'arrayFilterIgnoreNullable' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return array<int, self|null>
                         */
                        public function getRows() : array {
                            return [new self, null];
                        }

                        public function filter() : void {
                            $arr = array_filter(
                                static::getRows(),
                                function (self $row) : bool {
                                    return is_a($row, static::class);
                                }
                            );
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument'],
            ],
            'arrayFilterAllowTrim' => [
                'code' => '<?php
                    $foo = array_filter(["hello ", " "], "trim");',
            ],
            'arrayFilterAllowNull' => [
                'code' => '<?php
                    function foo() : array {
                        return array_filter(
                            array_map(
                                /** @return null */
                                function (int $arg) {
                                    return null;
                                },
                                [1, 2, 3]
                            )
                        );
                    }',
            ],
            'arrayFilterNamedFunction' => [
                'code' => '<?php
                    /**
                     * @param array<int, DateTimeImmutable|null> $a
                     * @return array<int, DateTimeImmutable>
                     */
                    function foo(array $a) : array {
                        return array_filter($a, "is_object");
                    }',
            ],
            'arrayFilterFirstClassCallableFunction' => [
                'code' => '<?php
                    /** @var list<int|string> $values */
                    $values = [];
                    $ints = array_filter($values, is_int(...));',
                'assertions' => [
                    '$ints' => 'array<int<0, max>, int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterFirstClassCallableNamespacedFunction' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @psalm-assert-if-true string $value
                     */
                    function is_int(mixed $value): bool {
                        return \is_string($value);
                    }

                    /** @var list<int|string|float> $values */
                    $values = [];
                    $namespaced = array_filter($values, is_int(...));
                    $global = array_filter($values, \is_int(...));
                    $fallback = array_filter($values, is_float(...));',
                'assertions' => [
                    '$namespaced' => 'array<int<0, max>, string>',
                    '$global' => 'array<int<0, max>, int>',
                    '$fallback' => 'array<int<0, max>, float>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterFirstClassCallableMethod' => [
                'code' => '<?php
                    class Base {}
                    final class Sub extends Base {}

                    final class Checker {
                        /**
                         * @psalm-assert-if-true Sub $base
                         */
                        public static function isSubStatic(Base $base): bool {
                            return $base instanceof Sub;
                        }

                        /**
                         * @psalm-assert-if-true Sub $base
                         */
                        public function isSub(Base $base): bool {
                            return $base instanceof Sub;
                        }
                    }

                    /** @var list<Base> $items */
                    $items = [];
                    $checker = new Checker();
                    $static = array_filter($items, Checker::isSubStatic(...));
                    $instance = array_filter($items, $checker->isSub(...));',
                'assertions' => [
                    '$static' => 'array<int<0, max>, Sub>',
                    '$instance' => 'array<int<0, max>, Sub>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMapAndArrayFilterWithAMethodOfTheClassNamedBySelfClass' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert-if-true string $value */
                        public static function isString(mixed $value): bool {
                            return is_string($value);
                        }

                        public static function length(int|string $value): int {
                            return strlen((string) $value);
                        }

                        /** @param array<int, int|string> $l */
                        public static function f(array $l): void {
                            $lengths = array_map(self::class . "::length", $l);
                            /** @psalm-check-type-exact $lengths = array<int, int> */;
                            $strings = array_filter($l, self::class . "::isString");
                            /** @psalm-check-type-exact $strings = array<int, string> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterWithSeveralPossiblePredicatesKeepsTheTypesOfEach' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class C {}

                    /** @psalm-assert-if-true A $v */
                    function isA(object $v): bool { return $v instanceof A; }

                    /** @psalm-assert-if-true B $v */
                    function isB(object $v): bool { return $v instanceof B; }

                    function isAny(object $v): bool { return rand(0, 1) === 1; }

                    final class CheckA {
                        /** @psalm-assert-if-true A $v */
                        public function check(object $v): bool { return $v instanceof A; }
                    }

                    final class CheckB {
                        /** @psalm-assert-if-true B $v */
                        public function check(object $v): bool { return $v instanceof B; }
                    }

                    /** @param array<string, A|B|C> $items */
                    function filter(bool $b, array $items, CheckA|CheckB $checker): void {
                        $two = array_filter($items, $b ? "isA" : "isB");
                        /** @psalm-check-type-exact $two = array<string, A|B> */;

                        $predicate = $b ? "isA" : "isB";
                        $variable = array_filter($items, $predicate);
                        /** @psalm-check-type-exact $variable = array<string, A|B> */;

                        $firstAssertsNothing = $b ? "isAny" : "isB";
                        $all = array_filter($items, $firstAssertsNothing);
                        /** @psalm-check-type-exact $all = array<string, A|B|C> */;

                        $lastAssertsNothing = $b ? "isA" : "isAny";
                        $all = array_filter($items, $lastAssertsNothing);
                        /** @psalm-check-type-exact $all = array<string, A|B|C> */;

                        $method = array_filter($items, $checker->check(...));
                        /** @psalm-check-type-exact $method = array<string, A|B> */;
                    }

                    /** @param array<array-key, int> $map */
                    function filterKeys(bool $b, array $map): void {
                        $predicate = $b ? "is_int" : "is_string";
                        $keys = array_filter($map, $predicate, ARRAY_FILTER_USE_KEY);
                        /** @psalm-check-type-exact $keys = array<array-key, int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterWithAMethodHeldByAVariableNarrowsTheValues' => [
                'code' => '<?php
                    final class Check {
                        /** @psalm-assert-if-true int $v */
                        public static function isInt(mixed $v): bool { return is_int($v); }

                        /** @psalm-assert-if-true string $v */
                        public function isString(mixed $v): bool { return is_string($v); }

                        public function isAny(mixed $_v): bool { return rand(0, 1) === 1; }
                    }

                    /** @param array<string, int|string> $items */
                    function f(array $items, Check $check, bool $b): void {
                        $callback = [Check::class, "isInt"];
                        $ints = array_filter($items, $callback);
                        /** @psalm-check-type-exact $ints = array<string, int> */;

                        $callback = [$check, "isString"];
                        $strings = array_filter($items, $callback);
                        /** @psalm-check-type-exact $strings = array<string, string> */;

                        $callback = $b ? [$check, "isString"] : [$check, "isAny"];
                        $all = array_filter($items, $callback);
                        /** @psalm-check-type-exact $all = array<string, int|string> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterWithAPossiblePredicateOfATemplateKeepsTheType' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    class CheckA {
                        /** @psalm-assert-if-true A $v */
                        public function check(object $v): bool { return $v instanceof A; }
                    }

                    class CheckB {
                        /** @psalm-assert-if-true B $v */
                        public function check(object $v): bool { return $v instanceof B; }
                    }

                    /**
                     * @template T of CheckB
                     * @param array<string, A|B> $items
                     * @param CheckA|T $checker
                     */
                    function filter(array $items, object $checker): void {
                        $firstClass = array_filter($items, $checker->check(...));
                        /** @psalm-check-type-exact $firstClass = array<string, A|B> */;
                        $array = array_filter($items, [$checker, "check"]);
                        /** @psalm-check-type-exact $array = array<string, A|B> */;
                    }

                    /** @param array<string, A|B> $items */
                    function filterOne(array $items, CheckA $checker): void {
                        $array = array_filter($items, [$checker, "check"]);
                        /** @psalm-check-type-exact $array = array<string, A> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterPredicateAssertionsDoNotReachTheOtherPredicates' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @psalm-assert A $v */
                    function assertA(object $v): bool { if (!$v instanceof A) { throw new Exception(); } return true; }

                    /** @psalm-assert B $v */
                    function assertB(object $v): bool { if (!$v instanceof B) { throw new Exception(); } return true; }

                    function any(object $v): bool { return rand(0, 1) === 1; }

                    /** @param array<string, A|B> $items */
                    function filter(int $i, array $items): void {
                        $two = $i === 1 ? "assertA" : "assertB";
                        array_filter($items, $two);

                        $three = $i === 1 ? "any" : ($i === 2 ? "assertA" : "assertB");
                        array_filter($items, $three);
                    }',
            ],
            'arrayFilterWithAPossiblePredicateAlwaysTrueIsNotRedundant' => [
                'code' => '<?php
                    /** @psalm-assert-if-true scalar $v */
                    function isScalar(mixed $v): bool { return is_scalar($v); }

                    /** @param list<int|string> $values */
                    function filter(bool $b, array $values): void {
                        $predicate = $b ? "isScalar" : "is_int";
                        $filtered = array_filter($values, $predicate);
                        /** @psalm-check-type-exact $filtered = array<int<0, max>, int|string> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterIgnoresAPossiblePredicateThatAcceptsNoValue' => [
                'code' => '<?php
                    final class A {}
                    final class C {}

                    /** @psalm-assert-if-true A $v */
                    function isA(object $v): bool { return $v instanceof A; }

                    /** @psalm-assert-if-true C $v */
                    function isC(object $v): bool { return $v instanceof C; }

                    /**
                     * @param array<string, C> $items
                     * @return array<string, C>
                     */
                    function objects(bool $b, array $items): array {
                        $predicate = $b ? "isA" : "isC";
                        return array_filter($items, $predicate);
                    }

                    /**
                     * @param array<string, C> $items
                     * @return array<string, C>
                     */
                    function reversed(bool $b, array $items): array {
                        $predicate = $b ? "isC" : "isA";
                        return array_filter($items, $predicate);
                    }

                    /**
                     * @param mixed $v
                     * @psalm-assert-if-true int $v
                     */
                    function isInt($v): bool { return is_int($v); }

                    /**
                     * @param mixed $v
                     * @psalm-assert-if-true float $v
                     */
                    function isFloat($v): bool { return is_float($v); }

                    /**
                     * @param array<string, int|string> $items
                     * @return array<string, int|string>
                     */
                    function scalars(bool $b, array $items): array {
                        $predicate = $b ? "isInt" : "isFloat";
                        return array_filter($items, $predicate);
                    }',
            ],
            'arrayFilterOfACallWithThreePossiblePredicates' => [
                'code' => '<?php
                    /** @return array<string, int|string|float|null> */
                    function items(): array { return []; }

                    function filter(int $i): void {
                        $predicate = $i === 1 ? "is_int" : ($i === 2 ? "is_string" : "is_float");
                        $filtered = array_filter(items(), $predicate);
                        /** @psalm-check-type-exact $filtered = array<string, int|string|float> */;
                    }',
            ],
            'arrayFilterFirstClassCallableKeepsTheReceiverTemplate' => [
                'code' => '<?php
                    final class Item {}

                    /** @template T of object */
                    final class Checker {
                        /** @var class-string<T> */
                        private string $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class) {
                            $this->class = $class;
                        }

                        /** @psalm-assert-if-true T $value */
                        public function accepts(mixed $value): bool {
                            return $value instanceof $this->class;
                        }
                    }

                    /** @var list<Item|stdClass|int> $items */
                    $items = [];
                    $filtered = array_filter($items, (new Checker(Item::class))->accepts(...));',
                'assertions' => [
                    '$filtered===' => 'array<int<0, max>, Item>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterFirstClassCallableMethodOfTheSameClass' => [
                'code' => '<?php
                    class Base {}
                    final class Sub extends Base {}

                    class ParentChecker {
                        /**
                         * @psalm-assert-if-true Sub $base
                         */
                        public static function isSubInParent(Base $base): bool {
                            return $base instanceof Sub;
                        }
                    }

                    final class Checker extends ParentChecker {
                        /**
                         * @psalm-assert-if-true Sub $base
                         */
                        public static function isSubStatic(Base $base): bool {
                            return $base instanceof Sub;
                        }

                        /**
                         * @psalm-assert-if-true Sub $base
                         */
                        public function isSub(Base $base): bool {
                            return $base instanceof Sub;
                        }

                        /**
                         * @param list<Base> $items
                         * @return array<int, Sub>
                         */
                        public function viaSelf(array $items): array {
                            return array_filter($items, self::isSubStatic(...));
                        }

                        /**
                         * @param list<Base> $items
                         * @return array<int, Sub>
                         */
                        public function viaUppercaseSelf(array $items): array {
                            return array_filter($items, SELF::isSubStatic(...));
                        }

                        /**
                         * @param list<Base> $items
                         * @return array<int, Sub>
                         */
                        public function viaStatic(array $items): array {
                            return array_filter($items, static::isSubStatic(...));
                        }

                        /**
                         * @param list<Base> $items
                         * @return array<int, Sub>
                         */
                        public function viaParent(array $items): array {
                            return array_filter($items, parent::isSubInParent(...));
                        }

                        /**
                         * @param list<Base> $items
                         * @return array<int, Sub>
                         */
                        public function viaThis(array $items): array {
                            return array_filter($items, $this->isSub(...));
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterFirstClassCallableWithoutAssertionKeepsTheType' => [
                'code' => '<?php
                    function isLong(string $text): bool {
                        return strlen($text) > 3;
                    }

                    /** @var list<string> $texts */
                    $texts = [];
                    $long = array_filter($texts, isLong(...));',
                'assertions' => [
                    '$long' => 'array<int<0, max>, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterFirstClassCallableKeepsTheCasingOfItsName' => [
                'code' => '<?php
                    namespace Lib {
                        /** @psalm-assert-if-true string $value */
                        function isText(mixed $value): bool { return \is_string($value); }
                    }

                    namespace App {
                        use Lib as L;
                        use function Lib\isText as hasText;

                        /** @psalm-assert-if-true int $value */
                        function isNumber(mixed $value): bool { return \is_int($value); }

                        /** @var list<int|string> $values */
                        $values = [];
                        $ofTheNamespace = array_filter($values, isNumber(...));
                        $imported = array_filter($values, hasText(...));
                        $qualified = array_filter($values, L\isText(...));
                        $fullyQualified = array_filter($values, \Lib\isText(...));
                    }',
                'assertions' => [
                    '$ofTheNamespace' => 'array<int<0, max>, int>',
                    '$imported' => 'array<int<0, max>, string>',
                    '$qualified' => 'array<int<0, max>, string>',
                    '$fullyQualified' => 'array<int<0, max>, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterCallbackReturnedByACall' => [
                'code' => '<?php
                    final class Filters {
                        /**
                         * @return Closure(int|string): bool
                         */
                        public function ints(): Closure {
                            return static fn (int|string $value): bool => is_int($value);
                        }

                        /**
                         * @return Closure(int|string): bool
                         */
                        public static function strings(): Closure {
                            return static fn (int|string $value): bool => is_string($value);
                        }
                    }

                    /** @var list<int|string> $values */
                    $values = [];
                    $filters = new Filters();
                    $byMethod = array_filter($values, $filters->ints());
                    $byStaticMethod = array_filter($values, Filters::strings());',
                'assertions' => [
                    '$byMethod' => 'array<int<0, max>, int|string>',
                    '$byStaticMethod' => 'array<int<0, max>, int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterFirstClassCallableWithDynamicName' => [
                'code' => '<?php
                    final class Checker {
                        public static function isLong(string $text): bool {
                            return strlen($text) > 3;
                        }

                        public function isShort(string $text): bool {
                            return strlen($text) < 3;
                        }
                    }

                    /** @var list<string> $texts */
                    $texts = [];
                    $function = "strlen";
                    $class = Checker::class;
                    $method = "isShort";
                    $checker = new Checker();
                    $byFunctionName = array_filter($texts, $function(...));
                    $byClassName = array_filter($texts, $class::isLong(...));
                    $byStaticMethodName = array_filter($texts, Checker::{"isLong"}(...));
                    $byMethodName = array_filter($texts, $checker->$method(...));',
                'assertions' => [
                    '$byFunctionName' => 'array<int<0, max>, string>',
                    '$byClassName' => 'array<int<0, max>, string>',
                    '$byStaticMethodName' => 'array<int<0, max>, string>',
                    '$byMethodName' => 'array<int<0, max>, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterFleshOutType' => [
                'code' => '<?php
                    class Baz {
                        public const STATUS_FOO = "foo";
                        public const STATUS_BAR = "bar";
                        public const STATUS_QUX = "qux";

                        /**
                         * @psalm-param self::STATUS_* $role
                         */
                        public static function isStatus(string $role): bool
                        {
                            return !\in_array($role, [self::STATUS_BAR, self::STATUS_QUX], true);
                        }
                    }

                    /** @psalm-var array<Baz::STATUS_*> $statusList */
                    $statusList = [Baz::STATUS_FOO, Baz::STATUS_QUX];
                    $statusList = array_filter($statusList, [Baz::class, "isStatus"]);',
            ],
            'arrayFilterUseKeyCallback' => [
                'code' => '<?php
                    /**
                     * @var array<string, float> $arg
                     */
                    $a = array_filter($arg, "strlen", ARRAY_FILTER_USE_KEY);',
                'assertions' => [
                    '$a' => 'array<string, float>',
                ],
            ],
            'arrayFilterUseBothCallback' => [
                'code' => '<?php
                    /**
                     * @var list<int> $arg
                     */
                    $a = array_filter($arg, function (int $v, int $k) { return ($v > $k);}, ARRAY_FILTER_USE_BOTH);',
                'assertions' => [
                    '$a' => 'array<int<0, max>, int<1, max>>',
                ],
            ],
            'arrayFilterUseKeyWithATypeCheckingFunctionNarrowsTheKeysAndTheirValues' => [
                'code' => '<?php
                    /** @return array<int, int> */
                    function foo(): array {
                        return array_filter([1 => 2, "three" => "four"], "is_int", ARRAY_FILTER_USE_KEY);
                    }

                    /** @var array<array-key, int> $arg */
                    $check = "is_string";
                    $a = array_filter([1 => 2, "three" => "four"], "is_int", ARRAY_FILTER_USE_KEY);
                    $b = array_filter($arg, $check, ARRAY_FILTER_USE_KEY);
                    $c = array_filter($arg, fn($k) => is_int($k), ARRAY_FILTER_USE_KEY);',
                'assertions' => [
                    '$a===' => 'array<1, 2>',
                    '$b===' => 'array<string, int>',
                    '$c===' => 'array<int, int>',
                ],
            ],
            'arrayFilterKeepsTheIntsAStringKeyMayBe' => [
                'code' => '<?php
                    /** @var array<string, bool> $map */
                    $map = [];
                    $named = array_filter($map, "is_int", ARRAY_FILTER_USE_KEY);
                    $arrow = array_filter($map, fn($k) => is_int($k), ARRAY_FILTER_USE_KEY);
                    $notString = array_filter($map, fn($k) => !is_string($k), ARRAY_FILTER_USE_KEY);
                    $both = array_filter($map, fn($v, $k) => $v && is_int($k), ARRAY_FILTER_USE_BOTH);
                    $string = array_filter($map, "is_string", ARRAY_FILTER_USE_KEY);
                    $literal = array_filter($map, fn($k) => $k === "a", ARRAY_FILTER_USE_KEY);
                    $shape = array_filter(["a" => true], "is_int", ARRAY_FILTER_USE_KEY);',
                'assertions' => [
                    '$named===' => 'array<string, bool>',
                    '$arrow===' => 'array<string, bool>',
                    '$notString===' => 'array<string, bool>',
                    '$both===' => 'array<string, true>',
                    '$string===' => 'array<string, bool>',
                    '$literal===' => 'array<\'a\', bool>',
                    '$shape===' => 'array<never, never>',
                ],
            ],
            'arrayFilterOfStringKeysReturnsStringKeys' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $map
                     * @return array<string, int>
                     */
                    function either(array $map): array {
                        return array_filter($map, fn($k) => is_int($k) || str_starts_with($k, "x"), ARRAY_FILTER_USE_KEY);
                    }

                    /**
                     * @param array<string, int> $map
                     * @return array<string, int>
                     */
                    function literals(array $map): array {
                        return array_filter($map, fn($k) => $k === 5 || $k === "a", ARRAY_FILTER_USE_KEY);
                    }

                    /**
                     * @param array<string, int> $map
                     * @return array<string, int>
                     */
                    function several(bool $b, array $map): array {
                        $predicate = $b ? "is_int" : "is_string";
                        return array_filter($map, $predicate, ARRAY_FILTER_USE_KEY);
                    }

                    /** @param array<string, int> $map */
                    function sum(array $map): int {
                        $sum = 0;
                        foreach (array_filter($map, "is_int", ARRAY_FILTER_USE_KEY) as $k => $_) {
                            $sum += is_int($k) ? $k : 0;
                        }
                        return $sum;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterUseKeyWithANamedCallbackReportsNothingOfItsOwn' => [
                'code' => '<?php
                    declare(strict_types=1);

                    function isShort(string $s): bool {
                        return strlen($s) < 3;
                    }

                    /** @param array<array-key, int> $a */
                    function widerKeys(array $a): void {
                        array_filter($a, "strlen", ARRAY_FILTER_USE_KEY);
                    }

                    /** @param array<string, int> $a */
                    function stringKeys(array $a): void {
                        array_filter($a, "is_int", ARRAY_FILTER_USE_KEY);
                        array_filter($a, "isShort", ARRAY_FILTER_USE_KEY);
                    }',
                'assertions' => [],
            ],
            'arrayFilterUseKeyWithAFirstClassCallableNarrowsTheKeys' => [
                'code' => '<?php
                    /** @var array<array-key, int> $arg */
                    $a = array_filter($arg, is_string(...), ARRAY_FILTER_USE_KEY);',
                'assertions' => [
                    '$a===' => 'array<string, int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterUseBothNarrowsTheKeysAndTheValues' => [
                'code' => '<?php
                    /** @var array<array-key, int|string> $arg */
                    $a = array_filter($arg, fn($v, $k) => is_string($v) && is_int($k), ARRAY_FILTER_USE_BOTH);',
                'assertions' => [
                    '$a===' => 'array<int, string>',
                ],
            ],
            'arrayFilterUseKeyKeepsTheValuesOfTheShapeKeysItCanKeep' => [
                'code' => '<?php
                    /** @var array{a: int, 5: string} $arg */
                    $a = array_filter($arg, fn($k): bool => rand(0, 1) === 1, ARRAY_FILTER_USE_KEY);
                    $b = array_filter($arg, fn($k): bool => $k !== "a", ARRAY_FILTER_USE_KEY);',
                'assertions' => [
                    '$a===' => 'array<\'a\'|5, int|string>',
                    '$b===' => 'array<5, string>',
                ],
            ],
            'arrayFilterUseKeyKeepsTheClassNamesOfAShape' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    $map = [Foo::class => 1, Bar::class => "x"];
                    $a = array_filter($map, fn(string $k): bool => $k !== Bar::class, ARRAY_FILTER_USE_KEY);
                    $b = array_filter($map, fn(string $k): bool => rand(0, 1) === 1, ARRAY_FILTER_USE_KEY);
                    $c = array_filter($map);',
                'assertions' => [
                    '$a===' => 'array<Foo::class, 1>',
                    '$b===' => 'array<Bar::class|Foo::class, \'x\'|1>',
                    '$c===' => 'array{Bar::class: \'x\', Foo::class: 1}',
                ],
            ],
            'arrayFilterKeepsTheTypeOfAParameterTheCallbackWritesAnItemOf' => [
                'code' => '<?php
                    /** @param list<array{a: int}|null> $list */
                    function f(array $list): void {
                        /** @psalm-suppress RedundantConditionGivenDocblockType */
                        $filtered = array_filter($list, fn(?array $x): bool => ($x["a"] = 5) && $x !== null);
                        /** @psalm-check-type-exact $filtered = array<int<0, max>, array{a: int}|null> */;
                    }',
            ],
            'arrayFilterKeepsTheShapesBesideAnEmptyArrayApart' => [
                'code' => '<?php
                    /** @param array{a: 5, b: 1}|array{c: 5, d: 1}|array{} $shape */
                    function f(array $shape): void {
                        $filtered = array_filter($shape);
                        if (isset($filtered["a"])) {
                            /** @psalm-check-type-exact $filtered = array{a: 5, b: 1} */;
                        }
                    }',
            ],
            'arrayKeysNonEmpty' => [
                'code' => '<?php
                    $a = array_keys(["a" => 1, "b" => 2]);',
                'assertions' => [
                    '$a' => 'non-empty-list<string>',
                ],
            ],
            'arrayKeysMixed' => [
                'code' => '<?php
                    /** @var array */
                    $b = ["a" => 5];
                    $a = array_keys($b);',
                'assertions' => [
                    '$a' => 'list<array-key>',
                ],
                'ignored_issues' => ['MixedArgument'],
            ],
            'arrayKeysWithAFilterValueMayBeEmpty' => [
                'code' => '<?php
                    /** @var non-empty-array<string, int> $stock */
                    $stock = ["apple" => 3];
                    $all = array_keys($stock);
                    $empty = array_keys($stock, 0, true);
                    $named = array_keys($stock, filter_value: 0, strict: false);
                    $literal = array_keys(["a" => 1, "b" => 2], 1, false);
                    $none = $empty === [];
                    $decoded = json_decode("{}", true);
                    $fromMixed = array_keys($decoded["extensions"], 1, false);',
                'assertions' => [
                    '$all===' => 'non-empty-list<string>',
                    '$empty===' => 'list<string>',
                    '$named===' => 'list<string>',
                    '$literal===' => "list<'a'|'b'>",
                    '$none===' => 'bool',
                    '$fromMixed===' => 'list<array-key>',
                ],
                'ignored_issues' => ['MixedArgument', 'MixedArrayAccess', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'arrayValues' => [
                'code' => '<?php
                    $b = array_values(["a" => 1, "b" => 2]);
                    $c = array_values(["a" => "hello", "b" => "jello"]);',
                'assertions' => [
                    '$b' => 'non-empty-list<int>',
                    '$c' => 'non-empty-list<string>',
                ],
            ],
            'arrayValuesAndArrayKeysKeepTheCountedSize' => [
                'code' => '<?php
                    /** @var array<string, float> */
                    $a = $_GET["a"];
                    /** @var array<string, float> */
                    $atLeast = $_GET["b"];
                    /** @var array<string, float> */
                    $big = $_GET["c"];

                    assert(count($a) === 2);
                    assert(count($atLeast) >= 2);
                    assert(count($big) === 101);

                    $values = array_values($a);
                    $keys = array_keys($a);
                    $reversed = array_values(array_reverse($a));
                    $filtered_keys = array_keys($a, 1.5, true);
                    $unpacked_keys = array_keys(...[$a, 1.5, false]);
                    $values_at_least = array_values($atLeast);
                    $big_values = array_values($big);
                    $big_keys = array_keys($big);

                    $a["k"] = 1.5;
                    $values_after_write = array_values($a);
                    array_pop($a);
                    $values_after_pop = array_values($a);',
                'assertions' => [
                    '$values===' => 'list{float, float}',
                    '$keys===' => 'list{string, string}',
                    '$reversed===' => 'list{float, float}',
                    '$filtered_keys===' => 'list<string>',
                    '$unpacked_keys===' => 'list<string>',
                    '$values_at_least===' => 'non-empty-list<float>',
                    '$big_values===' => 'non-empty-list<float>',
                    '$big_keys===' => 'non-empty-list<string>',
                    '$values_after_write===' => 'non-empty-list<float>',
                    '$values_after_pop===' => 'list<float>',
                ],
            ],
            'arrayValuesOfACountedArrayIsATuple' => [
                'code' => '<?php
                    /** @param list{string, string} $pair */
                    function takesPair(array $pair): void { echo $pair[0] . $pair[1]; }

                    /** @param array<string, string> $v */
                    function f(array $v): void {
                        if (count($v) === 2) {
                            takesPair(array_values($v));
                        }
                    }',
            ],
            'arraySpliceWithAnUnknownReplacementForgetsTheCount' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = $_GET["a"];
                    assert(count($a) === 2);

                    array_splice($a, 0, 0, json_decode("1"));

                    $count = count($a);
                    $values = array_values($a);',
                'assertions' => [
                    '$count===' => 'int<1, max>',
                    '$values===' => 'non-empty-list<int>',
                ],
                'ignored_issues' => ['MixedArgument'],
            ],
            'arrayCombine' => [
                'code' => '<?php
                    $c = array_combine(["a", "b", "c"], [1, 2, 3]);',
                'assertions' => [
                    '$c===' => 'array{a: 1, b: 2, c: 3}',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayCombineDynamicParams' => [
                'code' => '<?php
                    /** @return array<string> */
                    function getStrings(): array { return []; }
                    /** @return array<int> */
                    function getInts(): array { return []; }
                    $c = array_combine(getStrings(), getInts());',
                'assertions' => [
                    '$c' => 'array<string, int>|false',
                ],
            ],
            'arrayCombineDynamicParamsNonEmpty' => [
                'code' => '<?php
                    /** @return non-empty-array<string> */
                    function getStrings(): array { return ["test"]; }
                    /** @return non-empty-array<int> */
                    function getInts(): array { return [123, 321]; }
                    $c = array_combine(getStrings(), getInts());',
                'assertions' => [
                    '$c' => 'false|non-empty-array<string, int>',
                ],
            ],
            'arrayCombineDynamicParamsPHP8' => [
                'code' => '<?php
                    /** @return non-empty-array<string> */
                    function getStrings(): array { return ["test"]; }
                    /** @return non-empty-array<int> */
                    function getInts(): array { return [123]; }
                    $c = array_combine(getStrings(), getInts());',
                'assertions' => [
                    '$c' => 'non-empty-array<string, int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayCombineAndArrayFillKeysOfUnpackedCallResults' => [
                'code' => '<?php
                    /** @return array{list<string>, list<string>} */
                    function headerAndValues(): array {
                        return [["id", "name"], ["7", "Ada"]];
                    }

                    /** @return array{list<string>, bool} */
                    function keysAndDefault(): array {
                        return [["debug", "cache"], false];
                    }

                    /** @return list{list<string>} */
                    function values(): array {
                        return [["7", "Ada"]];
                    }

                    /** @return list{bool} */
                    function aDefault(): array {
                        return [false];
                    }

                    $record = array_combine(...headerAndValues());
                    $flags = array_fill_keys(...keysAndDefault());
                    $after_the_keys = array_combine(["id", "name"], ...values());
                    $default_after_the_keys = array_fill_keys(["debug"], ...aDefault());',
                'assertions' => [
                    '$record===' => 'array<string, string>',
                    '$flags===' => 'array<string, bool>',
                    '$after_the_keys===' => "non-empty-array<'id'|'name', string>",
                    '$default_after_the_keys===' => "non-empty-array<'debug', bool>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFillPadAndChunkOfUnpackedCallResults' => [
                'code' => '<?php
                    /** @return list{int} */
                    function anInt(): array {
                        return [1];
                    }

                    /** @return list{false} */
                    function aFalse(): array {
                        return [false];
                    }

                    /**
                     * @param list<string> $names
                     * @param array<string, int> $by_name
                     */
                    function f(array $names, array $by_name): void {
                        $filled = array_fill(0, 2, ...anInt());
                        $padded = array_pad($names, 3, ...anInt());
                        $chunks = array_chunk($by_name, 2, ...aFalse());
                        /** @psalm-check-type-exact $filled = array<int, mixed> */
                        /** @psalm-check-type-exact $padded = array<array-key, mixed> */
                        /** @psalm-check-type-exact $chunks = list<array<array-key, array<array-key, mixed>>> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayMergeOverWrite' => [
                'code' => '<?php
                    $a1 = ["a" => "a1"];
                    $a2 = ["a" => "a2"];

                    $result = array_merge($a1, $a2);
                ',
                'assertions' => [
                    '$result===' => "array{a: 'a2'}",
                ],
            ],
            'arrayMergeListOfShapes' => [
                'code' => '<?php

                    /** @var list<array{a: int}> */
                    $a = [];

                    $b = array_merge(...$a);

                    /** @var non-empty-list<array{a: int}> */
                    $c = [];

                    $d = array_merge(...$c);
                ',
                'assertions' => [
                    '$b' => 'array{a?: int}',
                    '$d' => 'array{a: int}',
                ],
            ],
            'arrayMergeIntArrays' => [
                'code' => '<?php
                    $d = array_merge(["a", "b", "c", "d"], [1, 2, 3]);',
                'assertions' => [
                    '$d===' => "list{'a', 'b', 'c', 'd', 1, 2, 3}",
                ],
            ],
            'arrayMergePossiblyUndefined' => [
                'code' => '<?php
                    /**
                     * @param array{host?:string} $opts
                     * @return array{host:string|int}
                     */
                    function b(array $opts): array {
                        return array_merge(["host" => 5], $opts);
                    }',
            ],
            'arrayMergeListResultWithArray' => [
                'code' => '<?php
                    /**
                     * @param array<int, string> $list
                     * @return list<string>
                     */
                    function bar(array $list) : array {
                        return array_merge($list, ["test"]);
                    }',
            ],
            'arrayMergeListResultWithList' => [
                'code' => '<?php
                    /**
                     * @param list<string> $list
                     * @return list<string>
                     */
                    function foo(array $list) : array {
                        return array_merge($list, ["test"]);
                    }',
            ],
            'arrayMergeTypes' => [
                'code' => '<?php
                    /**
                     * @psalm-type A=array{name: string}
                     * @psalm-type B=array{age: int}
                     */
                    class Demo
                    {
                        /**
                         * @param A $a
                         * @param B $b
                         * @return A&B
                         */
                        public function merge($a, $b): array
                        {
                            return array_merge($a, $b);
                        }
                    }',
            ],
            'arrayMergeLists' => [
                'code' => '<?php
                    /** @var list<int> */
                    $a = [];
                    /** @var non-empty-list<string> */
                    $b = [];

                    $c = array_merge($a, $b);
                    $d = array_merge($b, $a);',
                'assertions' => [
                    '$c===' => "non-empty-list<int|string>",
                    '$d===' => "list{string, ...<int|string>}",
                ],
            ],
            'arrayMergeOfTemplatedArrays' => [
                'code' => '<?php
                    /**
                     * @template T of list<list<int>>
                     * @param T $lists
                     * @return list<int>
                     */
                    function unpacked(array $lists): array {
                        return array_merge(...$lists);
                    }

                    /**
                     * @template T of list<int>
                     * @param T $a
                     * @param T $b
                     * @return list<int>
                     */
                    function merged(array $a, array $b): array {
                        return array_merge($a, $b);
                    }',
            ],
            'arrayMergeEmpty' => [
                'code' => '<?php

                    $test = [[]];
                    $a = array_merge(...$test);

                    $test = [[], ["test" => 0]];
                    $b = array_merge(...$test);
                ',
                'assertions' => [
                    '$a===' => 'array<never, never>',
                    '$b===' => 'array{test: 0}',
                ],
            ],
            'arrayMergeOfShapesTooBigToKeepKeepsTheirValues' => [
                'code' => '<?php
                    /** @param list<float> $floats */
                    function f(array $floats): void {
                        $with_generic = array_merge(
                            [1, 2, 3, 4, 5, 6, 7, 8],
                            ["a", "b", "c", "d", "e", "f", "g", "h"],
                            $floats,
                        );
                        $shapes_only = array_merge(
                            [1, 2, 3, 4, 5, 6, 7, 8],
                            ["a", "b", "c", "d", "e", "f", "g", "h"],
                        );
                        $list = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
                        $doubled = array_merge($list, $list);
                        /** @psalm-check-type-exact $with_generic = non-empty-list<"a"|"b"|"c"|"d"|"e"|"f"|"g"|"h"|1|2|3|4|5|6|7|8|float> */
                        /** @psalm-check-type-exact $shapes_only = non-empty-list<"a"|"b"|"c"|"d"|"e"|"f"|"g"|"h"|1|2|3|4|5|6|7|8> */
                        /** @psalm-check-type-exact $doubled = non-empty-list<1|2|3|4|5|6|7|8|9|10|11|12> */
                    }',
            ],
            'arrayMergeAddingNoKeyToABigShapeKeepsTheShape' => [
                'code' => '<?php
                    $s = array_merge(["SERVER_SOFTWARE" => ""], $_SERVER);
                    if (isset($s["SCRIPT_NAME"])) {
                        echo str_contains($s["SCRIPT_NAME"], "php.cgi") ? "y" : "n";
                    }
                    $script = $s["SCRIPT_NAME"] ?? "";
                    $software = $s["SERVER_SOFTWARE"];',
                'assertions' => [
                    '$script===' => 'string',
                    '$software===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayMergeKeepsTheEmptyArraysItMerges' => [
                'code' => '<?php
                    /** @param list<array{name: string}> $rows */
                    function f(array $rows): void {
                        $all = array_merge($rows, [[]]);
                        /** @psalm-check-type-exact $all = non-empty-list<array{name?: string}> */;
                    }

                    $merged = array_merge(["c" => 0, 0 => ["c" => null], 1 => []], [1 => 1.5]);',
                'assertions' => [
                    '$merged===' => 'array{c: 0, ...<int, array{c?: null}|float(1.5)>}',
                ],
            ],
            'arrayMergeOfShapesPastTheSizeLimitKeepsThemWhenItAppendsNoItem' => [
                'code' => '<?php
                    /** @var array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int} */
                    $x = $GLOBALS["x"];
                    /** @var array{i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string} */
                    $y = $GLOBALS["y"];
                    $merged = array_merge($x, $y);
                    $replaced = array_replace($x, $y);
                    $recursive = array_merge_recursive($x, $y);
                    $ints = array_replace(
                        [1, 2, 3, 4, 5, 6, 7, 8],
                        [10 => "a", 11 => "b", 12 => "c", 13 => "d", 14 => "e", 15 => "f", 16 => "g", 17 => "h"],
                    );',
                'assertions' => [
                    '$merged===' => 'array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string}',
                    '$replaced===' => 'array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string}',
                    '$recursive===' => 'array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string}',
                    '$ints===' => 'array{0: 1, 10: \'a\', 11: \'b\', 12: \'c\', 13: \'d\', 14: \'e\', 15: \'f\', 16: \'g\', 17: \'h\', 1: 2, 2: 3, 3: 4, 4: 5, 5: 6, 6: 7, 7: 8}',
                ],
            ],
            'arrayMergeOfUnpackedShapesPastTheSizeLimitKeepsThem' => [
                'code' => '<?php
                    /** @var array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int} */
                    $x = $GLOBALS["x"];
                    /** @var array{i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string} */
                    $y = $GLOBALS["y"];
                    /** @var list<array{i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string}> */
                    $ys = $GLOBALS["ys"];
                    $known = array_merge(...[$x, $y]);
                    $unknown = array_merge($x, ...$ys);',
                'assertions' => [
                    '$known===' => 'array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string}',
                    '$unknown===' => 'array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i?: string, j?: string, k?: string, l?: string, m?: string, n?: string, o?: string, p?: string}',
                ],
            ],
            'arrayMergeOfShapesPastTheSizeLimitAndAGenericArrayKeepsTheShapes' => [
                'code' => '<?php
                    /** @var array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int} */
                    $x = $GLOBALS["x"];
                    /** @var array{i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string} */
                    $y = $GLOBALS["y"];
                    /** @var array<string, float> */
                    $map = $GLOBALS["map"];
                    /** @var list<float> */
                    $list = $GLOBALS["list"];
                    $map_first = array_merge($map, $x, $y);
                    $list_last = array_merge($x, $y, $list);',
                'assertions' => [
                    '$map_first===' => 'array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string, ...<string, float>}',
                    '$list_last===' => 'array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i: string, j: string, k: string, l: string, m: string, n: string, o: string, p: string, ...<int, float>}',
                ],
            ],
            'arrayMergeOfPossiblyEmptyShapesPastTheSizeLimitKeepsTheirKeysOptional' => [
                'code' => '<?php
                    /** @return array{a1: int, a2: int, a3: int, a4: int, a5: int, a6: int, a7: int, a8: int} */
                    function a(): array {
                        return ["a1" => 1, "a2" => 1, "a3" => 1, "a4" => 1, "a5" => 1, "a6" => 1, "a7" => 1, "a8" => 1];
                    }
                    /** @return array{b1: string, b2: string, b3: string, b4: string, b5: string, b6: string, b7: string, b8: string} */
                    function b(): array {
                        return ["b1" => "", "b2" => "", "b3" => "", "b4" => "", "b5" => "", "b6" => "", "b7" => "", "b8" => ""];
                    }
                    /** @param array{c: bool, a1?: int, a2?: int, a3?: int, a4?: int, a5?: int, a6?: int, a7?: int, a8?: int, b1?: string, b2?: string, b3?: string, b4?: string, b5?: string, b6?: string, b7?: string, b8?: string} $p */
                    function takes(array $p): void {}
                    $merged = array_merge(["c" => true], rand(0, 1) ? a() : [], rand(0, 1) ? b() : []);
                    takes($merged);',
                'assertions' => [
                    '$merged===' => 'array{a1: int, a2: int, a3: int, a4: int, a5: int, a6: int, a7: int, a8: int, b1: string, b2: string, b3: string, b4: string, b5: string, b6: string, b7: string, b8: string, c: true}|array{a1: int, a2: int, a3: int, a4: int, a5: int, a6: int, a7: int, a8: int, c: true}|array{b1: string, b2: string, b3: string, b4: string, b5: string, b6: string, b7: string, b8: string, c: true}|array{c: true}',
                ],
            ],
            'arrayMergeAppendingItemsToShapesPastTheSizeLimitFoldsThem' => [
                'code' => '<?php
                    /** @var array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int} */
                    $x = $GLOBALS["x"];
                    /** @var array{i: int, j: int, k: int, l: int, m: int, n: int, o: int, p: int, 0: string} */
                    $y = $GLOBALS["y"];
                    $list_first = array_merge([1, 2, 3, 4, 5, 6, 7, 8], $x);
                    $mixed = array_merge($x, ["z"], $y);',
                'assertions' => [
                    '$list_first===' => 'non-empty-array<\'a\'|\'b\'|\'c\'|\'d\'|\'e\'|\'f\'|\'g\'|\'h\'|0|1|2|3|4|5|6|7, int>',
                    '$mixed===' => 'non-empty-array<\'a\'|\'b\'|\'c\'|\'d\'|\'e\'|\'f\'|\'g\'|\'h\'|\'i\'|\'j\'|\'k\'|\'l\'|\'m\'|\'n\'|\'o\'|\'p\'|0|1, int|string>',
                ],
            ],
            'arrayIntersectOfAVariableNullOnTheFirstIterationHasAStringReturnType' => [
                'code' => '<?php
                    /** @return list<string> */
                    function ext(string $s): array {
                        return [$s];
                    }

                    /**
                     * @param array<string> $xs
                     * @return array<string>
                     */
                    function intersection(array $xs): array {
                        $r = null;
                        foreach ($xs as $x) {
                            $r = $r === null ? ext($x) : array_intersect($r, ext($x));
                        }
                        return $r ?? [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateOfAnArrayParamGivenALoopVariableNullOnTheFirstIterationIsBoundByTheOtherArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<T> $a
                     * @param array<T> $b
                     * @return array<T>
                     */
                    function both(array $a, array $b): array {
                        return $a + $b;
                    }

                    /** @param list<string> $xs */
                    function run(array $xs): void {
                        $r = null;
                        foreach ($xs as $x) {
                            $r = $r === null ? [$x] : both($r, [$x]);
                        }
                        if ($r !== null) {
                            /** @psalm-check-type-exact $r = array<array-key, string> */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMergeAppendingItemsToAShapeInALoopDoesNotBoundItsSize' => [
                'code' => '<?php
                    /** @var list<int> */
                    $iterations = $GLOBALS["iterations"];
                    $r = ["a" => 1, "b" => 1, "c" => 1, "d" => 1, "e" => 1, "f" => 1, "g" => 1, "h" => 1];
                    foreach ($iterations as $_) {
                        $r = array_merge($r, [1, 2, 3, 4, 5, 6, 7, 8]);
                    }
                    $count = count($r);',
                'assertions' => [
                    '$count===' => 'int<1, max>',
                ],
            ],
            'arrayMergeAppendingItemsToABigShapeInALoopDoesNotSealIt' => [
                'code' => '<?php
                    /** @var list<float> */
                    $floats = $GLOBALS["floats"];
                    $acc = ["s' . implode('" => 1, "s', range(0, 59)) . '" => 1];
                    foreach ($floats as $float) {
                        $acc = array_merge($acc, [$float, $float]);
                    }
                    $sixth = $acc[6] ?? null;',
                'assertions' => [
                    '$sixth===' => 'float|null',
                ],
            ],
            'arrayMergeOfAShapeWithStringAndIntKeysWithItselfKeepsIt' => [
                'code' => '<?php
                    /** @var array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, 0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: string} */
                    $x = $GLOBALS["x"];
                    $doubled = array_merge($x, $x);',
                'assertions' => [
                    '$doubled===' => 'array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, ...<int, string>}',
                ],
            ],
            'arrayReplaceRecursiveGenericArrays' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $a
                     * @param array<string, string> $b
                     */
                    function f(array $a, array $b): void {
                        $r = array_replace_recursive($a, $b);
                        /** @psalm-check-type-exact $r = array<string, int|string> */
                    }
                    $r = array_replace_recursive(["a" => 1], ["b" => "x"]);',
                'assertions' => [
                    '$r===' => "array{a: 1, b: 'x'}",
                ],
            ],
            'arrayReplaceKeepsIntKeysOfGenericArrays' => [
                'code' => '<?php
                    /**
                     * @param array<int, string> $a
                     * @param array<int, string> $b
                     */
                    function f(array $a, array $b): void {
                        $r = array_replace($a, $b);
                        /** @psalm-check-type-exact $r = array<int, string> */
                    }

                    /**
                     * @param list<string> $a
                     * @param list<string> $b
                     */
                    function g(array $a, array $b): void {
                        $r = array_replace($a, $b);
                        /** @psalm-check-type-exact $r = list<string> */
                    }',
            ],
            'arrayReplaceKeepsKeysOfNonListShapes' => [
                'code' => '<?php
                    $a = array_replace([1 => "a"], [0 => "b"]);
                    /** @psalm-check-type-exact $a = array{0: \'b\', 1: \'a\'} */

                    /**
                     * @param array{0: string, ...<int, string>} $s
                     */
                    function f(array $s): void {
                        $r = array_replace($s, ["y"]);
                        /** @psalm-check-type-exact $r = array{0: \'y\', ...<int, string>} */
                    }',
            ],
            'arrayReplaceRecursiveMergesNestedArrays' => [
                'code' => '<?php
                    $r = array_replace_recursive(["x" => ["a" => 1]], ["x" => ["b" => "y"]]);',
                'assertions' => [
                    '$r===' => "array{x: array{a: 1, b: 'y'}}",
                ],
            ],
            'arrayReplaceRecursiveReplacesNonArrayValues' => [
                'code' => '<?php
                    $r = array_replace_recursive(["x" => ["a" => 1], "y" => 1], ["x" => 2], ["y" => ["b" => 1]]);',
                'assertions' => [
                    '$r===' => 'array{x: 2, y: array{b: 1}}',
                ],
            ],
            'arrayReplaceRecursiveOfAPossiblyUndefinedKey' => [
                'code' => '<?php
                    /** @param array{x?: array{a: int}} $a */
                    function f(array $a): void {
                        $r = array_replace_recursive($a, ["x" => ["b" => "y"]]);
                        /** @psalm-check-type-exact $r = array{x: array{a?: int, b: \'y\'}} */
                    }',
            ],
            'arrayReplaceRecursiveOfValuesThatCanBeAnyArray' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param array{x: mixed} $a
                     * @param array{x: T} $b
                     * @param array{x: iterable<string, int>} $c
                     */
                    function f(array $a, array $b, array $c): void {
                        $r1 = array_replace_recursive($a, ["x" => ["b" => "y"]]);
                        /** @psalm-check-type-exact $r1 = array{x: array{b: \'y\', ...<array-key, mixed>}} */
                        $r2 = array_replace_recursive($b, ["x" => ["b" => "y"]]);
                        /** @psalm-check-type-exact $r2 = array{x: array{b: \'y\', ...<array-key, mixed>}} */
                        $r3 = array_replace_recursive($c, ["x" => ["b" => "y"]]);
                        /** @psalm-check-type-exact $r3 = array{x: array{b: \'y\', ...<array-key, mixed>}} */
                    }',
            ],
            'arrayReplaceRecursiveLists' => [
                'code' => '<?php
                    $r = array_replace_recursive([1, 2], [3]);',
                'assertions' => [
                    '$r===' => 'list{3, 2}',
                ],
            ],
            'arrayReplaceRecursiveKeepsTheTypesOfAGenericMerge' => [
                'code' => '<?php
                    /**
                     * @param array<string, int|array<string, int>> $a
                     * @param array<string, string|array<string, string>> $b
                     * @return array<string, int|string|array<string, int|string>>
                     */
                    function f(array $a, array $b): array {
                        return array_replace_recursive($a, $b);
                    }',
            ],
            'arrayReplaceRecursiveOfAShapeWithAGenericArray' => [
                'code' => '<?php
                    /** @param array<string, array<string, int>> $b */
                    function f(array $b): void {
                        $r = array_replace_recursive(["x" => ["a" => "s"]], $b);
                        /** @psalm-check-type-exact $r = array{x: array{a: \'s\'|int, ...<string, int>}, ...<string, array<string, int>>} */
                    }',
            ],
            'arrayReplaceRecursiveKeepsListsMergedByTheirIndexes' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $a
                     * @param array<string, list<int>> $b
                     * @return array<string, list<int>>
                     */
                    function f(array $a, array $b): array {
                        return array_replace_recursive($a, $b);
                    }',
            ],
            'arrayReplaceRecursiveOfTemplatedArrays' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @template TKey2 as array-key
                     * @template TValue2
                     * @param array<TKey, TValue> $a
                     * @param array<TKey2, TValue2> $b
                     */
                    function f(array $a, array $b): void {
                        $r = array_replace_recursive($a, $b);
                        /** @psalm-check-type-exact $r = array<TKey|TKey2, TValue|TValue2|array<array-key, mixed>> */
                    }',
            ],
            'arrayReplaceRecursiveOfUnpackedArrays' => [
                'code' => '<?php
                    /**
                     * @param list<array{x: array{b: string}}> $l
                     * @param non-empty-list<array{x: array{b: string}}> $n
                     */
                    function f(array $l, array $n): void {
                        $r1 = array_replace_recursive(["x" => ["a" => 1]], ...$l);
                        /** @psalm-check-type-exact $r1 = array{x: array{a: 1, b?: string}} */
                        $r2 = array_replace_recursive(["x" => ["a" => 1]], ...$n);
                        /** @psalm-check-type-exact $r2 = array{x: array{a: 1, b: string}} */
                        $r3 = array_replace_recursive(...$n);
                        /** @psalm-check-type-exact $r3 = array{x: array{b: string}} */
                    }
                    $arrays = [["x" => ["a" => 1]], ["x" => ["b" => 2]]];
                    $r = array_replace_recursive(["y" => 1], ...$arrays);',
                'assertions' => [
                    '$r===' => 'array{x: array{a: 1, b: 2}, y: 1}',
                ],
            ],
            'arrayReplaceIntArrays' => [
                'code' => '<?php
                    $d = array_replace(["a", "b", "c", "d"], [1, 2, 3]);',
                'assertions' => [
                    '$d===' => "list{1, 2, 3, 'd'}",
                ],
            ],
            'arrayReplacePossiblyUndefined' => [
                'code' => '<?php
                    /**
                     * @param array{host?:string} $opts
                     * @return array{host:string|int}
                     */
                    function b(array $opts): array {
                        return array_replace(["host" => 5], $opts);
                    }',
            ],
            'arrayReplaceListResultWithList' => [
                'code' => '<?php
                    /**
                     * @param list<string> $list
                     * @return list<string>
                     */
                    function foo(array $list) : array {
                        return array_replace($list, ["test"]);
                    }',
            ],
            'arrayReplaceTypes' => [
                'code' => '<?php
                    /**
                     * @psalm-type A=array{name: string}
                     * @psalm-type B=array{age: int}
                     */
                    class Demo
                    {
                        /**
                         * @param A $a
                         * @param B $b
                         * @return A&B
                         */
                        public function replace($a, $b): array
                        {
                            return array_replace($a, $b);
                        }
                    }',
            ],
            'arrayReverseDontPreserveKey' => [
                'code' => '<?php
                    $d = array_reverse(["a", "b", 1, "d" => 4]);',
                'assertions' => [
                    '$d' => 'non-empty-array<int<0, max>|string, int|string>',
                ],
            ],
            'arrayReverseListDontPreserveKey' => [
                'code' => '<?php
                    /** @return list{0: 1, 1: 1.1, 2: 2, 3: false, 4?: string|true, 5?: true} */
                    function f(): array {
                        return [1, 1.1, 2, false, "", true];
                    }
                    /** @return list{0: 0, 1: 1, 2: 2, 3?: 3, 4?: 4} */
                    function g(): array { return [0, 1, 2]; }

                    $r = array_reverse(f());
                    $s = array_reverse(g());',
                'assertions' => [
                    '$r===' => 'list{0: bool|string, 1: 2|bool|string, 2: 2|false|float(1.1), 3: 1|2|float(1.1), 4?: 1|float(1.1), 5?: 1}',
                    '$s===' => 'list{0: 2|3|4, 1: 1|2|3, 2: 0|1|2, 3?: 0|1, 4?: 0}',
                ],
            ],
            'arrayReverseListInt' => [
                'code' => '<?php
                    /** @return list<int> */
                    function f(): array { return []; }
                    $a = array_reverse(f());',
                'assertions' => [
                    '$a' => 'list<int>',
                ],
            ],
            'arrayReverseOfAnArrayThatMayBeFalseOrNull' => [
                'code' => '<?php
                    /** @var list<string>|false $lines */
                    $a = array_reverse($lines);
                    /** @var array<string, int>|null $map */
                    $b = array_reverse($map, true);
                    /** @var list{int, string}|false $pair */
                    $c = array_reverse($pair);',
                'assertions' => [
                    '$a===' => 'list<string>',
                    '$b===' => 'array<string, int>',
                    '$c===' => 'list{string, int}',
                ],
                'ignored_issues' => ['PossiblyFalseArgument', 'PossiblyNullArgument'],
            ],
            'arrayReverseDontPreserveKeyExplicitArg' => [
                'code' => '<?php
                    $d = array_reverse(["a", "b", 1, "d" => 4], false);',
                'assertions' => [
                    '$d' => 'non-empty-array<int<0, max>|string, int|string>',
                ],
            ],
            'arrayReversePreserveKey' => [
                'code' => '<?php
                    $d = array_reverse(["a", "b", 1], true);',
                'assertions' => [
                    '$d' => 'array{0: string, 1: string, 2: int}',
                ],
            ],
            'arrayReverseNonListIntKeysDontPreserveKey' => [
                'code' => '<?php
                    $a = ["a", "b", "c"];
                    unset($a[0]);
                    $r = array_reverse($a);
                    $first = $r[0];',
                'assertions' => [
                    '$r===' => "list{'b'|'c', 'b'|'c'}",
                    '$first===' => "'b'|'c'",
                ],
            ],
            'arrayReverseNonListShapeDoesntFixItsOrder' => [
                'code' => '<?php
                    /** @param array{1: string, 2: int} $a */
                    function f(array $a): string {
                        $r = array_reverse($a);
                        return is_string($r[0]) ? $r[0] : "int";
                    }
                    f([2 => 1, 1 => "a"]);',
            ],
            'arrayReverseKeepsAShapeWithoutIntKeys' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: string} $sealed
                     * @param array{a: int, b?: string} $optional
                     * @param array{a: int, ...<string, bool>} $unsealed
                     * @param array{a: int, ...} $any_rest
                     */
                    function f(array $sealed, array $optional, array $unsealed, array $any_rest, bool $keep): void {
                        $r1 = array_reverse($sealed);
                        /** @psalm-check-type-exact $r1 = array{a: int, b: string} */
                        $r2 = array_reverse($optional);
                        /** @psalm-check-type-exact $r2 = array{a: int, b?: string} */
                        $r3 = array_reverse($unsealed);
                        /** @psalm-check-type-exact $r3 = array{a: int, ...<string, bool>} */
                        $r4 = array_reverse($any_rest);
                        /** @psalm-check-type-exact $r4 = array{a: int, ...<array-key, mixed>} */
                        $r5 = array_reverse($sealed, $keep);
                        /** @psalm-check-type-exact $r5 = array{a: int, b: string} */
                    }',
            ],
            'arrayReversePreserveKeysKeepsAShapeWithIntKeys' => [
                'code' => '<?php
                    /**
                     * @param array{1: int, a?: string} $a
                     * @param array{5: int, ...<int, string>} $b
                     */
                    function f(array $a, array $b): void {
                        $r1 = array_reverse($a, true);
                        /** @psalm-check-type-exact $r1 = array{1: int, a?: string} */
                        $r2 = array_reverse($b, true);
                        /** @psalm-check-type-exact $r2 = array{5: int, ...<int, string>} */
                    }',
            ],
            'arrayReverseRenumbersTheIntKeysOfAShape' => [
                'code' => '<?php
                    /**
                     * @param array{5: int, a: string} $a
                     * @param array{5: int, ...} $b
                     * @param array{a: int, ...<int, string>} $c
                     */
                    function f(array $a, array $b, array $c): void {
                        $r1 = array_reverse($a);
                        /** @psalm-check-type-exact $r1 = non-empty-array<\'a\'|int<0, max>, int|string> */
                        $r2 = array_reverse($b);
                        /** @psalm-check-type-exact $r2 = non-empty-array<array-key, mixed> */
                        $r3 = array_reverse($c);
                        /** @psalm-check-type-exact $r3 = non-empty-array<\'a\'|int<0, max>, int|string> */
                    }',
            ],
            'arrayReversePreserveKeysOfAListOrAShapeIsNotAList' => [
                'code' => '<?php
                    /** @var list{int, int}|array{a: string} $a */
                    $r = array_reverse($a, true);',
                'assertions' => [
                    '$a===' => 'array{a: string}|list{int, int}',
                    '$r===' => 'non-empty-array<\'a\'|0|1, int|string>',
                ],
            ],
            'arrayReverseOfAShapeDoesNotFixTheOrderOfItsItems' => [
                'code' => '<?php
                    function f(bool $desc): void {
                        $x = ["a" => "x", "b" => "y"];
                        $reversed = array_combine(array_reverse($x), [1, 2]);
                        if ($reversed["x"] === 2) {}

                        if ($desc) {
                            $x = array_reverse($x);
                        }
                        $keys = array_combine($x, [1, 2]);
                        if ($keys["x"] === 2) {}
                        $values = array_combine([1, 2], $x);
                        if ($values[1] === "y") {}
                        $zipped = array_map(null, $x, [1, 2]);
                        if ($zipped[0][0] === "y") {}
                    }

                    function g(bool $desc): void {
                        $l = [5, "a", true];
                        $sorted = array_reverse($l, true);
                        ksort($sorted);
                        if (array_is_list($sorted)) {}
                        $either = $desc ? array_reverse($l, true) : $l;
                        if (array_is_list($either)) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayCombineAndZipOfAShapeWhoseOrderIsNotKnown' => [
                'code' => '<?php
                    function combine(bool $last_name_first): void {
                        $name = $last_name_first ? ["last" => "Doe", "first" => "John"] : ["first" => "John", "last" => "Doe"];
                        $positions = array_combine($name, [1, 2]);
                        if ($positions["John"] === 1) {}
                    }

                    function zip(bool $last_name_first): void {
                        $name = $last_name_first ? ["last" => "Doe", "first" => "John"] : ["first" => "John", "last" => "Doe"];
                        $rows = array_map(null, $name, [1, 2]);
                        if ($rows[0][0] === "John") {}
                    }',
            ],
            'arrayCombineOfAShapeWhoseOrderIsNotKnownKeepsTheKeys' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: int} $p
                     * @return array{x: int, y: int}
                     */
                    function renameKeys(array $p): array {
                        return array_combine(["x", "y"], $p);
                    }
                    $keys = array_combine(["a" => "x", "b" => "y"], [1, 2]);
                    $list = array_combine([0, 1], ["a" => 1, "b" => "c"]);
                    $not_a_list = array_combine(["a" => 0, "b" => 1], [1, "c"]);
                    echo $keys["x"];',
                'assertions' => [
                    '$keys===' => 'array{x: 1|2, y: 1|2}',
                    '$list===' => "list{'c'|1, 'c'|1}",
                    '$not_a_list===' => "array{0: 'c'|1, 1: 'c'|1}",
                ],
            ],
            'arrayMapZipOfShapesWhoseOrderIsNotKnownKeepsTheNumberOfRows' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: int} $p
                     * @param array{a: int, b: int} $q
                     */
                    function dot(array $p, array $q): int {
                        $sum = 0;
                        foreach (array_map(null, $p, $q) as [$i, $j]) {
                            $sum += $i * $j;
                        }
                        return $sum;
                    }',
            ],
            'arrayCombineOfShapesOfOneKeyKeepsTheShape' => [
                'code' => '<?php
                    $combined = array_combine(["a" => "x"], ["b" => 1]);',
                'assertions' => [
                    '$combined===' => 'array{x: 1}',
                ],
            ],
            'arrayReverseKeepsTheShapesOfAUnionApart' => [
                'code' => '<?php
                    /** @param array{t: 1, x: int}|array{t: 2, y: string} $a */
                    function f(array $a): void {
                        $r = array_reverse($a);
                        /** @psalm-check-type-exact $r = array{t: 1, x: int}|array{t: 2, y: string} */
                        if ($r["t"] === 1) {
                            echo $r["x"];
                        }
                    }',
            ],
            'arrayReversePreserveKeysOfAGenericListHasNoKnownKey' => [
                'code' => '<?php
                    /**
                     * @param list<string> $l
                     * @param non-empty-list<string> $non_empty
                     */
                    function f(array $l, array $non_empty): void {
                        $r1 = array_reverse($l, true);
                        /** @psalm-check-type-exact $r1 = array<int<0, max>, string> */
                        echo $r1[0];
                        $r2 = array_reverse($non_empty, true);
                        /** @psalm-check-type-exact $r2 = non-empty-array<int<0, max>, string> */
                    }',
            ],
            'arrayReverseOfAShapeInALoop' => [
                'code' => '<?php
                    /** @param array{a: int, b: string} $a */
                    function f(array $a): void {
                        for ($i = 0; $i < 3; $i++) {
                            $a = array_reverse($a);
                        }
                        /** @psalm-check-type-exact $a = array{a: int, b: string} */
                    }',
            ],
            'arrayReverseThenImplodeDoesNotGuessTheOrder' => [
                'code' => '<?php
                    $parts = ["a" => "x", "b" => "y"];
                    $s1 = implode(",", array_reverse($parts));
                    $s2 = implode(",", array_reverse(["x", "y"], true));
                    $first = array_key_first(array_reverse($parts));
                    $r = array_reverse($parts);
                    $value = reset($r);
                    $s3 = implode(",", array_reverse(["x", "y"]));',
                'assertions' => [
                    '$s1===' => 'literal-string&non-falsy-string',
                    '$s2===' => 'literal-string&non-falsy-string',
                    '$first===' => "'a'|'b'",
                    '$value===' => "'x'|'y'",
                    '$s3===' => "'y,x'",
                ],
            ],
            'arrayReverseGenericIntKeysDontPreserveKey' => [
                'code' => '<?php
                    /** @var array<1|2, string> $a */
                    $r1 = array_reverse($a);
                    /** @var non-empty-array<1|2, string> $b */
                    $r2 = array_reverse($b);
                    $r3 = array_reverse($a, true);',
                'assertions' => [
                    '$r1===' => 'list<string>',
                    '$r2===' => 'non-empty-list<string>',
                    '$r3===' => 'array<1|2, string>',
                ],
            ],
            'arrayReverseMixedIntAndStringKeysDontPreserveKey' => [
                'code' => '<?php
                    /** @var non-empty-array<int|"a", string> $a */
                    $r = array_reverse($a);',
                'assertions' => [
                    '$r===' => "non-empty-array<'a'|int<0, max>, string>",
                ],
            ],
            'arrayReverseArrayKeyDontPreserveKey' => [
                'code' => '<?php
                    /** @var array<array-key, string> $a */
                    $r = array_reverse($a);
                    /**
                     * @template K of positive-int
                     * @param non-empty-array<K, string> $b
                     */
                    function g(array $b): string {
                        return array_reverse($b)[0];
                    }',
                'assertions' => [
                    '$r===' => 'array<array-key, string>',
                ],
            ],
            'arrayReverseTemplateKeyThatMayBeIntDontPreserveKey' => [
                'code' => '<?php
                    /**
                     * @template TArrayKey of array-key
                     * @template TIntOrString of int|string
                     * @template TString of string
                     * @param array<TArrayKey, string> $a
                     * @param array<TIntOrString, string> $b
                     * @param array<TString, string> $c
                     */
                    function f(array $a, array $b, array $c): void {
                        $ra = array_reverse($a);
                        /** @psalm-check-type-exact $ra = array<int<0, max>|TArrayKey, string> */
                        $rb = array_reverse($b);
                        /** @psalm-check-type-exact $rb = array<int<0, max>|TIntOrString, string> */
                        $rc = array_reverse($c);
                        /** @psalm-check-type-exact $rc = array<TString, string> */
                    }',
            ],
            'arrayReverseKeepsCountWithUnknownPreserveKey' => [
                'code' => '<?php
                    /** @param array<int|"tag", string> $a */
                    function f(array $a, bool $keep): int {
                        if (count($a) >= 2) {
                            return count(array_reverse($a, $keep)) >= 3 ? 1 : 0;
                        }
                        return 0;
                    }
                    /** @param array<int|"tag", string> $a */
                    function g(array $a, bool $keep): void {
                        if (count($a) === 2) {
                            $count = count(array_reverse($a, $keep));
                            /** @psalm-check-type-exact $count = 2 */
                        }
                    }',
            ],
            'arrayReverseKeepsCountOfIntKeyedArray' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a): void {
                        if (count($a) === 2) {
                            $r = array_reverse($a);
                            /** @psalm-check-type-exact $r = list{string, string} */
                        }
                    }',
            ],
            'arrayReverseAlwaysTruthyPreserveKey' => [
                'code' => '<?php
                    /**
                     * @template TKeep of true
                     * @param array<1|2, string> $a
                     * @param TKeep $keep
                     * @return array<1|2, string>
                     */
                    function f(array $a, bool $keep): array {
                        return array_reverse($a, $keep);
                    }',
            ],
            'arrayReverseUnknownPreserveKey' => [
                'code' => '<?php
                    /** @var bool $p */
                    $r = array_reverse([1, "a"], $p);',
                'assertions' => [
                    '$r===' => "array{0: 1, 1: 'a'}|list{'a', 1}",
                ],
            ],
            'arrayDiff' => [
                'code' => '<?php
                    $d = array_diff(["a" => 5, "b" => 12], [5]);',
                'assertions' => [
                    '$d' => 'array<string, int>',
                ],
            ],
            'arrayDiffIsVariadic' => [
                'code' => '<?php
                    array_diff([], [], [], [], []);',
                'assertions' => [],
            ],
            'arrayDiffKeyIsVariadic' => [
                'code' => '<?php
                    array_diff_key([], [], [], [], []);',
                'assertions' => [],
            ],
            'arrayDiffAssoc' => [
                'code' => '<?php
                    /**
                     * @var array<string, int> $a
                     * @var array $b
                     * @var array $c
                     */
                    $r = array_diff_assoc($a, $b, $c);',
                'assertions' => [
                    '$r' => 'array<string, int>',
                ],
            ],
            'variousUArrays' => [
                'code' => '<?php
                    $array1 = array("a" => "green", "b" => "brown", "c" => "blue", "red");
                    $array2 = array("a" => "GREEN", "B" => "brown", "yellow", "red");
                    $array3 = array("a" => "GREEN");

                    function compareKey(string $a, string $b): int { return $a <=> $b; }
                    function compareValue(mixed $a, mixed $b): int { return -1; }

                    // Key comparison
                    array_diff_ukey($array1, $array2, $array3, "compareKey");
                    array_diff_uassoc($array1, $array2, $array3, "compareKey");
                    array_intersect_ukey($array1, $array2, $array3, "compareKey");
                    array_intersect_uassoc($array1, $array2, $array3, "compareKey");

                    // Key+value comparison
                    array_udiff_uassoc($array1, $array2, $array3, "compareKey", "compareValue");
                    array_uintersect_uassoc($array1, $array2, $array3, "compareKey", "compareValue");

                    // Value comparison
                    array_udiff($array1, $array2, $array3, "compareValue");
                    array_udiff_assoc($array1, $array2, $array3,  "compareValue");
                    array_uintersect($array1, $array2, $array3, "compareValue");
                    array_uintersect_assoc($array1, $array2, $array3,  "compareValue");
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'uArrayKeyCallbackTakingTheKeyTypeOfTheArrays' => [
                'code' => '<?php
                    /**
                     * @template TKey of int
                     * @param array<TKey, mixed> $a
                     * @param callable(TKey, TKey): int $kcmp
                     */
                    function templated(array $a, callable $kcmp): void {
                        array_diff_ukey($a, $a, $kcmp);
                        array_intersect_uassoc($a, $a, $kcmp);
                    }

                    /**
                     * @param array<positive-int, mixed> $a
                     * @param callable(positive-int, positive-int): int $kcmp
                     */
                    function positive(array $a, callable $kcmp): void {
                        array_diff_ukey($a, $a, $kcmp);
                        array_udiff_uassoc($a, $a, fn(mixed $_x, mixed $_y): int => 0, $kcmp);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'uArrayCallbackGetsTheValuesOfTheArrays' => [
                'code' => '<?php
                    final class Tag {
                        public function __construct(public string $name) {}
                    }

                    /** @return list<Tag> */
                    function tags(): array { return []; }

                    /**
                     * @param list<Tag> $old
                     * @param list<Tag> $new
                     */
                    function f(array $old, array $new): void {
                        array_udiff($old, $new, fn($a, $b) => $a->name <=> $b->name);
                        array_udiff_assoc($old, $new, fn($a, $b) => $a->name <=> $b->name);
                        array_uintersect($old, $new, fn($a, $b) => $a->name <=> $b->name);
                        array_uintersect_assoc($old, $new, fn($a, $b) => $a->name <=> $b->name);
                        array_udiff(tags(), tags(), $new, fn($a, $b) => $a->name <=> $b->name);
                        array_udiff($old, [], static function ($a, $b): int { return $a->name <=> $b->name; });
                        array_udiff($old, $new, fn(...$tags) => $tags[0]->name <=> $tags[1]->name);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'uArrayCallbackGetsTheValuesOfEveryArray' => [
                'code' => '<?php
                    /**
                     * @param list<int> $ints
                     * @param list<string> $strings
                     */
                    function f(array $ints, array $strings): void {
                        array_udiff($ints, $strings, function ($a, $b): int {
                            /** @psalm-check-type-exact $a = int|string */
                            /** @psalm-check-type-exact $b = int|string */
                            return strcmp((string) $a, (string) $b);
                        });
                    }',
            ],
            'uArrayCallbacksGetTheValuesThenTheKeys' => [
                'code' => '<?php
                    /** @return array<positive-int, float> */
                    function floats(): array { return []; }

                    $_diff = array_udiff_uassoc(
                        floats(),
                        floats(),
                        function ($a, $b): int {
                            /** @psalm-check-type-exact $a = float */
                            /** @psalm-check-type-exact $b = float */
                            return $a <=> $b;
                        },
                        function ($a, $b): int {
                            /** @psalm-check-type-exact $a = positive-int */
                            /** @psalm-check-type-exact $b = positive-int */
                            return $a <=> $b;
                        },
                    );
                    $_intersect = array_uintersect_uassoc(
                        floats(),
                        floats(),
                        fn($a, $b) => (int) ($a - $b),
                        fn($a, $b) => $a - $b,
                    );',
            ],
            'uArrayAssocCallbackGetsAValueOfTheFirstArrayThenOneOfTheOthers' => [
                'code' => '<?php
                    final class Tag {
                        public function __construct(public string $name) {}
                    }

                    /**
                     * @param array<string, Tag> $tags
                     * @param array<string, string> $names
                     * @param array<string, int> $ids
                     */
                    function f(array $tags, array $names, array $ids): void {
                        array_udiff_assoc($tags, $names, $ids, function ($a, $b): int {
                            /** @psalm-check-type-exact $a = Tag */
                            /** @psalm-check-type-exact $b = int|string */
                            return $a->name <=> (string) $b;
                        });
                        array_uintersect_assoc($tags, $names, fn($a, $b) => $a->name <=> $b);
                        array_udiff_assoc($tags, $names, function (...$items): int {
                            /** @psalm-check-type-exact $items = array<array-key, Tag|string> */
                            return count($items);
                        });
                        array_udiff_assoc($tags, [], fn($a, $b) => $a->name <=> $b->name);
                        array_udiff_assoc([], $tags, fn($a, $b) => $a->name <=> $b->name);
                        array_udiff_uassoc($tags, $names, fn($a, $b) => $a->name <=> $b, "strcmp");
                        array_uintersect_uassoc($tags, $names, fn($a, $b) => $a->name <=> $b, "strcmp");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'uArrayKeyCallbackGetsTheKeysOfTheArrays' => [
                'code' => '<?php
                    /** @return array<non-empty-string, float> */
                    function floats(): array { return []; }

                    $_diff = array_diff_ukey(floats(), floats(), function ($a, $b): int {
                        /** @psalm-check-type-exact $a = non-empty-string */
                        /** @psalm-check-type-exact $b = non-empty-string */
                        return strcmp($a, $b);
                    });
                    $_assoc = array_diff_uassoc(floats(), floats(), fn($a, $b) => strcmp($a, $b));
                    $_intersect = array_intersect_ukey(floats(), floats(), fn($a, $b) => strcmp($a, $b));
                    $_both = array_intersect_uassoc(floats(), floats(), fn($a, $b) => strcmp($a, $b));',
            ],
            'uArrayCallablesTakingWhatTheArraysHold' => [
                'code' => '<?php
                    /** @return array<positive-int, non-empty-string> */
                    function names(): array { return []; }

                    /**
                     * @param callable(non-empty-string, non-empty-string): int $values
                     * @param callable(positive-int, positive-int): int $keys
                     */
                    function f(callable $values, callable $keys): void {
                        array_udiff(names(), names(), $values);
                        array_diff_ukey(names(), names(), $keys);
                        array_diff_ukey(names(), $keys);
                        Array_Diff_Ukey(names(), names(), $keys);
                        Array_Diff_Ukey(names(), names(), fn($a, $b) => $a - $b);
                        array_udiff_uassoc(names(), names(), $values, $keys);
                    }',
            ],
            'uArrayCallbackOfArraysOfUnknownValues' => [
                'code' => '<?php
                    /** @param list<int> $ints */
                    function f(array $ints, array $unknown): void {
                        array_udiff($ints, $unknown, fn($a, $b) => $a === $b ? 0 : 1);
                        array_udiff([], [], fn($a, $b) => $a === $b ? 0 : 1);
                    }',
            ],
            'arrayPopMixed' => [
                'code' => '<?php
                    /** @var mixed */
                    $b = ["a" => 5, "c" => 6];
                    $a = array_pop($b);',
                'assertions' => [
                    '$a' => 'mixed',
                    '$b' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'arrayPopNonEmpty' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if ($a) {
                        $b = array_pop($a);
                    }
                    $c = array_pop($a);',
                'assertions' => [
                    '$b' => 'int',
                    '$c' => 'int|null',
                ],
            ],
            'arrayPopNonEmptyAfterIsset' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (isset($a["a"])) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayPopNonEmptyAfterCount' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (count($a)) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayShiftNonEmptyList' => [
                'code' => '<?php
                    /** @param non-empty-list $arr */
                    function type_of_array_shift(array $arr) : int {
                        if (\is_int($arr[0])) {
                            return \array_shift($arr);
                        }

                        return 0;
                    }',
            ],
            'upperCaseArrayShiftReturnsTheFirstElement' => [
                'code' => '<?php
                    $arr = [1, "a"];
                    $a = ARRAY_SHIFT($arr);',
                'assertions' => [
                    '$a===' => '1',
                ],
            ],
            'upperCaseArrayFilterTakesAMode' => [
                'code' => '<?php
                    /** @param array<string, int> $arr */
                    function f(array $arr): array {
                        return ARRAY_FILTER($arr, fn(int $v, string $k): bool => $v > 0 && $k !== "", ARRAY_FILTER_USE_BOTH);
                    }',
                'assertions' => [],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'arrayShiftFunkyTKeyedArrayList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<string>|array{null} $arr
                     * @return array<int, string>
                     */
                    function foo(array $arr) {
                        array_shift($arr);
                        return $arr;
                    }',
            ],
            'arrayPopNonEmptyAfterCountEqualsOne' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (count($a) === 1) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayPopNonEmptyAfterCountSoftEqualsOne' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (count($a) == 1) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayPopNonEmptyAfterCountGreaterThanOne' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (count($a) > 0) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayPopNonEmptyAfterCountGreaterOrEqualsOne' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (count($a) >= 1) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayPopNonEmptyAfterCountEqualsOneReversed' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (1 === count($a)) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayPopNonEmptyAfterCountSoftEqualsOneReversed' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (1 == count($a)) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayPopNonEmptyAfterCountGreaterThanOneReversed' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (0 < count($a)) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayPopNonEmptyAfterCountGreaterOrEqualToOneReversed' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $b = 5;
                    if (1 <= count($a)) {
                        $b = array_pop($a);
                    }',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayNotEmptyArrayAfterCountBiggerThanEqualToOne' => [
                'code' => '<?php
                    /** @var list<int> */
                    $leftCount = [1, 2, 3];
                    if (count($leftCount) >= 1) {
                        echo $leftCount[0];
                    }
                    /** @var list<int> */
                    $rightCount = [1, 2, 3];
                    if (1 <= count($rightCount)) {
                        echo $rightCount[0];
                    }',
            ],
            'arrayNotEmptyArrayAfterCountBiggerThanTwo' => [
                'code' => '<?php
                    /** @var list<int> */
                    $leftCount = [1, 2, 3];
                    if (count($leftCount) > 2) {
                        echo $leftCount[0];
                    }
                    /** @var list<int> */
                    $rightCount = [1, 2, 3];
                    if (2 < count($rightCount)) {
                        echo $rightCount[0];
                    }',
            ],
            'arraysOfAtLeastTwoItemsCombinedHaveNoExactCount' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = $_GET["a"];
                    assert(count($a) >= 2);

                    if (rand(0, 1)) {
                        $a = ["x" => 1, "y" => 2, "z" => 3];
                    }

                    $count = count($a);
                    $values = array_values($a);',
                'assertions' => [
                    '$count===' => 'int<1, max>',
                    '$values===' => 'non-empty-list<int>',
                ],
            ],
            'arrayEmptyArrayAfterCountLessThanOne' => [
                'code' => '<?php
                    /** @var list<int> */
                    $leftCount = [1, 2, 3];
                    assert (count($leftCount) < 1);
                    /** @var list<int> */
                    $rightCount = [1, 2, 3];
                    assert (1 > count($rightCount));',
                'assertions' => [
                    '$leftCount' => 'array<never, never>',
                    '$rightCount' => 'array<never, never>',
                ],
            ],
            'arrayEmptyArrayAfterCountLessThanEqualToZero' => [
                'code' => '<?php
                    /** @var list<int> */
                    $leftCount = [1, 2, 3];
                    assert (count($leftCount) <= 0);
                    /** @var list<int> */
                    $rightCount = [1, 2, 3];
                    assert (0 >= count($rightCount));',
                'assertions' => [
                    '$leftCount' => 'array<never, never>',
                    '$rightCount' => 'array<never, never>',
                ],
            ],
            'arrayNotNonEmptyArrayAfterCountGreaterThanEqualToZero' => [
                'code' => '<?php
                    /** @var list<int> */
                    $leftCount = [1, 2, 3];
                    assert(count($leftCount) >= 0);
                    /** @var list<int> */
                    $rightCount = [1, 2, 3];
                    assert(0 <= count($rightCount));',
                'assertions' => [
                    '$leftCount' => 'list<int>',
                    '$rightCount' => 'list<int>',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'arrayNotNonEmptyArrayAfterCountGreaterThanMinusOne' => [
                'code' => '<?php
                    /** @var list<int> */
                    $leftCount = [1, 2, 3];
                    assert (count($leftCount) > -1);
                    /** @var list<int> */
                    $rightCount = [1, 2, 3];
                    assert (-1 < count($rightCount));',
                'assertions' => [
                    '$leftCount' => 'list<int>',
                    '$rightCount' => 'list<int>',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'arrayNonEmptyArrayAfterCountGreaterThanEqualToOne' => [
                'code' => '<?php
                    /** @var list<int> */
                    $leftCount = [1, 2, 3];
                    assert(count($leftCount) >= 1);
                    /** @var list<int> */
                    $rightCount = [1, 2, 3];
                    assert(1 <= count($rightCount));',
                'assertions' => [
                    '$leftCount' => 'non-empty-list<int>',
                    '$rightCount' => 'non-empty-list<int>',
                ],
            ],
            'arrayNonEmptyArrayAfterCountGreaterThanZero' => [
                'code' => '<?php
                    /** @var list<int> */
                    $leftCount = [1, 2, 3];
                    assert (count($leftCount) > 0);
                    /** @var list<int> */
                    $rightCount = [1, 2, 3];
                    assert (0 < count($rightCount));',
                'assertions' => [
                    '$leftCount' => 'non-empty-list<int>',
                    '$rightCount' => 'non-empty-list<int>',
                ],
            ],
            'arrayPopNonEmptyAfterArrayAddition' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = ["a" => 5, "b" => 6, "c" => 7];
                    $a["foo"] = 10;
                    $b = array_pop($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'uasort' => [
                'code' => '<?php
                    function foo (int $a, int $b): int {
                        return $a > $b ? 1 : -1;
                    }
                    $manifest = ["a" => 1, "b" => 2];
                    uasort(
                        $manifest,
                        "foo"
                    );
                    $emptyManifest = [];
                    uasort(
                        $emptyManifest,
                        "foo"
                    );
                    ',
                'assertions' => [
                    '$manifest' => 'non-empty-array<string, int>',
                    '$emptyManifest' => 'array<never, never>',
                ],
            ],
            'uksort' => [
                'code' => '<?php
                    function foo (string $a, string $b): int {
                        return $a <=> $b;
                    }

                    $array = ["b" => 1, "a" => 2];
                    uksort(
                        $array,
                        "foo"
                    );
                    $emptyArray = [];
                    uksort(
                        $emptyArray,
                        "foo"
                    );',
                'assertions' => [
                    '$array' => 'non-empty-array<string, int>',
                    '$emptyArray' => 'array<never, never>',
                ],
            ],
            'arrayMergeTKeyedArray' => [
                'code' => '<?php
                  /**
                   * @param array<string, int> $a
                   * @return array<string, int>
                   */
                  function foo($a)
                  {
                    return $a;
                  }

                  $a1 = ["hi" => 3];
                  $a2 = ["bye" => 5];
                  $a3 = array_merge($a1, $a2);

                  foo($a3);',
                'assertions' => [
                    '$a3' => 'array{bye: int, hi: int}',
                ],
            ],
            'arrayReplaceTKeyedArray' => [
                'code' => '<?php
                  /**
                   * @param array<string, int> $a
                   * @return array<string, int>
                   */
                  function foo($a)
                  {
                    return $a;
                  }

                  $a1 = ["hi" => 3];
                  $a2 = ["bye" => 5];
                  $a3 = array_replace($a1, $a2);

                  foo($a3);',
                'assertions' => [
                    '$a3' => 'array{bye: int, hi: int}',
                ],
            ],
            'arrayRand' => [
                'code' => '<?php
                    $vars = ["x" => "a", "y" => "b"];
                    $c = array_rand($vars);
                    $d = $vars[$c];
                    $more_vars = ["a", "b"];
                    $e = array_rand($more_vars);',

                'assertions' => [
                    '$vars' => 'array{x: string, y: string}',
                    '$c' => 'string',
                    '$d' => 'string',
                    '$more_vars' => 'list{string, string}',
                    '$e' => 'int<0, 1>',
                ],
            ],
            'arrayFunctionsKeepTheTemplateInAUnionWithAnArray' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, string>
                     * @param list<int>|T $a
                     */
                    function f(string $needle, array $a): void {
                        $found = in_array($needle, $a, true);
                        /** @psalm-check-type-exact $found = bool */;
                        $filtered = array_filter($a);
                        /** @psalm-check-type-exact $filtered = array<int<0, max>|string, int|non-falsy-string> */;
                        /** @psalm-suppress MixedAssignment */
                        $key = array_rand($a);
                        /** @psalm-check-type-exact $key = mixed */;
                        $replaced = $a;
                        $removed = array_splice($a, 0, 1);
                        /** @psalm-check-type-exact $removed = array<array-key, mixed> */;
                        /** @psalm-check-type-exact $a = array<int<0, max>|string, int|string> */;
                        array_splice($replaced, 0, 1, [$needle]);
                        /** @psalm-check-type-exact $replaced = non-empty-array<int<0, max>|string, int|string> */;
                    }',
            ],
            'arrayFilterCallbackTakesTheKeysOfTheTemplateInAUnionWithAnArray' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, string>
                     * @param list<int>|T $a
                     */
                    function f(array $a): void {
                        array_filter($a, fn($k) => is_string($k), ARRAY_FILTER_USE_KEY);
                        array_filter($a, fn(string $v, int|string $k) => $v . $k !== "ab", ARRAY_FILTER_USE_BOTH);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'UnusedFunctionCall'],
                'php_version' => '8.0',
            ],
            'arrayFunctionsIgnoreWhatIsNoArrayInAUnionWithAnArray' => [
                'code' => '<?php
                    /** @param list<int>|null $a */
                    function f(string $needle, ?array $a): void {
                        /** @psalm-suppress PossiblyNullArgument */
                        $found = in_array($needle, $a, true);
                        /** @psalm-check-type-exact $found = false */;
                        /** @psalm-suppress PossiblyNullArgument */
                        $filtered = array_filter($a);
                        /** @psalm-check-type-exact $filtered = array<int<0, max>, int> */;
                        /** @psalm-suppress PossiblyNullArgument */
                        $key = array_rand($a);
                        /** @psalm-check-type-exact $key = int<0, max> */;
                    }',
            ],
            'arrayRandMultiple' => [
                'code' => '<?php
                    $vars = ["x" => "a", "y" => "b"];
                    $b = 3;
                    $c = array_rand($vars, 1);
                    $d = array_rand($vars, 2);
                    $e = array_rand($vars, 3);
                    $f = array_rand($vars, $b);',

                'assertions' => [
                    '$vars' => 'array{x: string, y: string}',
                    '$c' => 'string',
                    '$e' => 'list<string>',
                    '$f' => 'list<string>',
                ],
            ],
            'arrayKeysNoEmpty' => [
                'code' => '<?php
                    function expect_string(string $x): void {
                        echo $x;
                    }

                    function test(): void {
                        foreach (array_keys([]) as $key) {
                            expect_string($key);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedArgumentTypeCoercion', 'NoValue'],
            ],
            'arrayPopNotNullable' => [
                'code' => '<?php
                    function expectsInt(int $a) : void {}

                    /**
                     * @param array<array-key, array{item:int}> $list
                     */
                    function test(array $list) : void
                    {
                        while (!empty($list)) {
                            $tmp = array_pop($list);
                            expectsInt($tmp["item"]);
                        }
                    }',
            ],
            'arrayFilterWithAssert' => [
                'code' => '<?php
                    $a = array_filter(
                        [1, "hello", 6, "goodbye"],
                        function ($s): bool {
                            return is_string($s);
                        }
                    );',
                'assertions' => [
                    '$a' => 'array<int<0, 3>, string>',
                ],
                'ignored_issues' => [
                    'MissingClosureParamType',
                ],
            ],
            'arrayFilterUseKey' => [
                'code' => '<?php
                    $bar = "bar";

                    $foo = [
                        $bar => function (): string {
                            return "baz";
                        },
                    ];

                    $foo = array_filter(
                        $foo,
                        function (string $key): bool {
                            return $key === "bar";
                        },
                        ARRAY_FILTER_USE_KEY
                    );',
                'assertions' => [
                    '$foo' => 'array<string, Closure[pure]():string>',
                ],
            ],
            'ignoreFalsableCurrent' => [
                'code' => '<?php
                    /** @param string[] $arr */
                    function foo(array $arr): string {
                        return current($arr);
                    }
                    /** @param string[] $arr */
                    function bar(array $arr): string {
                        $a = current($arr);
                        if ($a === false) {
                            return "hello";
                        }
                        return $a;
                    }
                    /**
                     * @param string[] $arr
                     * @return false|string
                     */
                    function bat(array $arr) {
                        return current($arr);
                    }',
            ],
            'arraySumEmpty' => [
                'code' => '<?php
                    $foo = array_sum([]) + 1;',
                'assertions' => [
                    '$foo' => 'int',
                ],
            ],
            'arraySumOnlyInt' => [
                'code' => '<?php
                    $foo = array_sum([5,18]);',
                'assertions' => [
                    '$foo' => 'int',
                ],
            ],
            'arraySumOnlyFloat' => [
                'code' => '<?php
                    $foo = array_sum([5.1,18.2]);',
                'assertions' => [
                    '$foo' => 'float',
                ],
            ],
            'arraySumNumeric' => [
                'code' => '<?php
                    $foo = array_sum(["5","18"]);',
                'assertions' => [
                    '$foo' => 'float|int',
                ],
            ],
            'arraySumMix' => [
                'code' => '<?php
                    $foo = array_sum([5,18.5]);',
                'assertions' => [
                    '$foo' => 'float',
                ],
            ],
            'arraySumAndProductOfIntsOrFloatsMayBeInt' => [
                'code' => '<?php
                    /** @param list<int|float> $prices */
                    function total(array $prices): string {
                        $total = array_sum($prices);
                        return is_int($total) ? "integer" : "decimal";
                    }
                    /** @param list<int|float> $factors */
                    function product(array $factors): string {
                        $product = array_product($factors);
                        return is_int($product) ? "integer" : "decimal";
                    }
                    /** @var array{price: int|float, tax?: float} $shape */
                    $shape = ["price" => 1];
                    $shape_sum = array_sum($shape);
                    $shape_product = array_product($shape);',
                'assertions' => [
                    '$shape_sum===' => 'float|int',
                    '$shape_product===' => 'float|int',
                ],
            ],
            'arraySumAndProductOfFloatsIsIntWhenEmpty' => [
                'code' => '<?php
                    /** @var array<float> $floats */
                    $floats = [];
                    $sum = array_sum($floats);
                    $product = array_product($floats);
                    /** @var list<float> $list */
                    $list = [];
                    $list_sum = array_sum($list);
                    $list_product = array_product($list);',
                'assertions' => [
                    '$sum===' => 'float|int',
                    '$product===' => 'float|int',
                    '$list_sum===' => 'float|int',
                    '$list_product===' => 'float|int',
                ],
            ],
            'arraySumAndProductWithAFloatIsFloat' => [
                'code' => '<?php
                    /** @var non-empty-array<float> $array */
                    $array = [1.5];
                    $array_sum = array_sum($array);
                    /** @var non-empty-list<float> $list */
                    $list = [1.5];
                    $list_product = array_product($list);
                    /** @var array{price: int, tax: float, shipping?: int} $shape */
                    $shape = ["price" => 1, "tax" => 1.5];
                    $shape_sum = array_sum($shape);
                    $shape_product = array_product($shape);',
                'assertions' => [
                    '$array_sum===' => 'float',
                    '$list_product===' => 'float',
                    '$shape_sum===' => 'float',
                    '$shape_product===' => 'float',
                ],
            ],
            'arraySumAndProductOfInferredTemplateOfCollection' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param non-empty-list<T> $values */
                        public function __construct(private array $values) {}
                        /** @return non-empty-list<T> */
                        public function toArray(): array { return $this->values; }
                        /** @return array{first: T, count: int} */
                        public function summary(): array {
                            return ["first" => $this->values[0], "count" => count($this->values)];
                        }
                        /** @param T $value */
                        public function add(mixed $value): void { $this->values[] = $value; }
                    }
                    function sum(): int {
                        return array_sum((new Collection([1]))->toArray());
                    }
                    function sumOfVariable(): int {
                        $collection = new Collection([1]);
                        return array_sum($collection->toArray());
                    }
                    function product(): int {
                        $collection = new Collection([1, 2]);
                        return array_product($collection->toArray());
                    }
                    function sumOfShape(): int {
                        $collection = new Collection([1]);
                        return array_sum($collection->summary());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arraySumAndProductOfAnArrayReadFromACollectionOfFloatsAreFloats' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param non-empty-list<T> $values */
                        public function __construct(private array $values) {}

                        /** @return non-empty-list<T> */
                        public function toArray(): array {
                            return $this->values;
                        }

                        /** @param T $value */
                        public function add(mixed $value): void {
                            $this->values[] = $value;
                        }
                    }

                    $floats = new Collection([1.5]);
                    $sum = array_sum($floats->toArray());
                    $product = array_product($floats->toArray());',
                'assertions' => [
                    '$sum===' => 'float',
                    '$product===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arraySumOfAnArrayReadFromACollectionOfIntsIsAnInt' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param non-empty-list<T> $values */
                        public function __construct(private array $values) {}

                        /** @return non-empty-list<T> */
                        public function toArray(): array {
                            return $this->values;
                        }

                        /** @param T $value */
                        public function add(mixed $value): void {
                            $this->values[] = $value;
                        }
                    }

                    $ints = new Collection([1, 2]);
                    $sum = array_sum($ints->toArray());',
                'assertions' => [
                    '$sum===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arraySumOfAnArrayReadFromACollectionThatGotAFloatLaterIsNotAnInt' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param non-empty-list<T> $values */
                        public function __construct(private array $values) {}

                        /** @return non-empty-list<T> */
                        public function toArray(): array {
                            return $this->values;
                        }

                        /** @param T $value */
                        public function add(mixed $value): void {
                            $this->values[] = $value;
                        }
                    }

                    $mixed = new Collection([1]);
                    $mixed->add(1.5);
                    $sum = array_sum($mixed->toArray());',
                'assertions' => [
                    '$sum===' => 'float|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalReturnTypeOnAnArrayReadFromACollectionOfFloatsTakesTheElseBranch' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param non-empty-list<T> $values */
                        public function __construct(private array $values) {}

                        /** @return non-empty-list<T> */
                        public function toArray(): array {
                            return $this->values;
                        }

                        /** @param T $value */
                        public function add(mixed $value): void {
                            $this->values[] = $value;
                        }
                    }

                    /**
                     * @param array<mixed> $array
                     * @return ($array is array<int|bool|null> ? int : int|float)
                     */
                    function mysum(array $array): int|float {
                        return 0;
                    }

                    $floats = new Collection([1.5]);
                    $sum = mysum($floats->toArray());',
                'assertions' => [
                    '$sum===' => 'float|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalReturnTypeOnAnArrayReadFromACollectionIsDecidedOnEachCall' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param non-empty-list<T> $values */
                        public function __construct(private array $values) {}

                        /** @return non-empty-list<T> */
                        public function toArray(): array {
                            return $this->values;
                        }

                        /** @param T $value */
                        public function add(mixed $value): void {
                            $this->values[] = $value;
                        }
                    }

                    /**
                     * @param array<mixed> $array
                     * @return ($array is array<int|bool|null> ? int : int|float)
                     */
                    function mysum(array $array): int|float {
                        return 0;
                    }

                    $c = new Collection([1, 2]);
                    $first = mysum($c->toArray());
                    $c->add(1.5);
                    $second = mysum($c->toArray());',
                'assertions' => [
                    '$first===' => 'int',
                    '$second===' => 'float|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arraySumAndProductWithAnObjectAndAFloat' => [
                'code' => '<?php
                    $sum = array_sum([gmp_init(42), 2.5]);
                    $product = array_product([gmp_init(42), 2.5]);',
                'assertions' => [
                    '$sum===' => 'float|int',
                    '$product===' => 'float|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'arrayProductOfBools' => [
                'code' => '<?php
                    /** @param array<bool> $a */
                    function allTrue(array $a): int {
                        return array_product($a);
                    }
                    /** @param list<true> $a */
                    function product(array $a): int {
                        return array_product($a);
                    }
                    /** @var array<bool> $bools */
                    $all = array_product($bools);
                    /** @var list<true> $trues */
                    $one = array_product($trues);
                    $empty = array_product([]);',
                'assertions' => [
                    '$all===' => '0|1',
                    '$one===' => '1',
                    '$empty===' => '1',
                ],
            ],
            'arraySumAndProductOfValuesPhpCanAddAndMultiply' => [
                'code' => '<?php
                    /** @param list<int|float|bool|null|numeric-string> $a */
                    function sum(array $a): float|int {
                        return array_sum($a) + array_product($a);
                    }
                    $sum = array_sum([null, false, true, "42.5", 1, 2.5]);
                    $product = array_product([null, false, true, "42.5", 1, 2.5]);
                    array_sum([gmp_init(42)]);
                    array_product([gmp_init(42)]);
                    array_sum([new SimpleXMLElement("<n>42</n>"), 2]);
                    /** @var list<int|bool|null> $ints */
                    $int_sum = array_sum($ints);
                    $int_product = array_product($ints);',
                'assertions' => [
                    '$sum===' => 'float|int',
                    '$product===' => 'float|int',
                    '$int_sum===' => 'int',
                    '$int_product===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayMapWithArrayAndCallable' => [
                'code' => '<?php
                    /**
                     * @psalm-return array<array-key, int>
                     */
                    function foo(array $v): array {
                        $r = array_map("intval", $v);
                        return $r;
                    }',
            ],
            'arrayMapTKeyedArrayAndCallable' => [
                'code' => '<?php
                    /**
                     * @psalm-return array{key1:int,key2:int}
                     */
                    function foo(): array {
                        $v = ["key1"=> 1, "key2"=> "2"];
                        $r = array_map("intval", $v);
                        return $r;
                    }',
            ],
            'arrayMapOfANonEmptyShapeIsNonEmpty' => [
                'code' => '<?php
                    /** @param non-empty-array{a?: int, b?: int} $a */
                    function f(array $a): void {
                        $r = array_map(static fn(int $i): bool => $i > 0, $a);
                        /** @psalm-check-type-exact $r = non-empty-array{a?: bool, b?: bool} */;
                    }',
            ],
            'arrayMapTKeyedArrayListAndCallable' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function takesList(array $list): void {}

                    takesList(
                        array_map(
                            "intval",
                            ["1", "2", "3"]
                        )
                    );',
            ],
            'arrayMapTKeyedArrayAndClosure' => [
                'code' => '<?php
                    /**
                     * @psalm-return array{key1:int,key2:int}
                     */
                    function foo(): array {
                      $v = ["key1"=> 1, "key2"=> "2"];
                      $r = array_map(function($i) : int { return intval($i);}, $v);
                      return $r;
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MissingClosureParamType',
                ],
            ],
            'arrayMapTKeyedArrayListAndClosure' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function takesList(array $list): void {}

                    takesList(
                        array_map(
                            function (string $str): string { return $str . "x"; },
                            ["foo", "bar", "baz"]
                        )
                    );',
            ],
            'arrayMapWithAUnionOfClosuresHasTheReturnTypesOfEach' => [
                'code' => '<?php
                    function map(bool $flag): void {
                        $cb = $flag ? (static fn(int $x): string => "a" . $x) : (static fn(int $x): int => $x);
                        $r = array_map($cb, [1]);
                        /** @psalm-check-type-exact $r = list{int|(lowercase-string&non-falsy-string)} */;

                        $v = $flag ? (static function (int $_x): void {}) : (static fn(int $x): int => $x);
                        $s = array_map($v, ["k" => 1]);
                        /** @psalm-check-type-exact $s = array{k: int|null} */;
                    }',
            ],
            'arrayMapWithAUnionOfAClosureAndAnotherCallbackHasTheReturnTypesOfBoth' => [
                'code' => '<?php
                    final class Halve {
                        public function __invoke(int $x): float {
                            return $x / 2;
                        }

                        public function isOdd(int $x): bool {
                            return $x % 2 === 1;
                        }
                    }

                    /**
                     * @template T
                     * @param T $x
                     * @return array{T}
                     */
                    function wrap($x): array {
                        return [$x];
                    }

                    function ignore(int $_x): void {}

                    /** @param list<int> $ints */
                    function map(bool $flag, array $ints): void {
                        $void = $flag ? (static fn(int $x): int => $x) : "ignore";
                        $nulls = array_map($void, $ints);
                        /** @psalm-check-type-exact $nulls = list<int|null> */;

                        $string = $flag ? (static fn(int $x): int => $x) : "strval";
                        $strings = array_map($string, $ints);
                        /** @psalm-check-type-exact $strings = list<decimal-int-string|int> */;

                        $invokable = $flag ? (static fn(int $x): int => $x) : new Halve();
                        $floats = array_map($invokable, $ints);
                        /** @psalm-check-type-exact $floats = list<float|int> */;

                        $pair = $flag ? (static fn(int $x): int => $x) : [new Halve(), "isOdd"];
                        $bools = array_map($pair, $ints);
                        /** @psalm-check-type-exact $bools = list<bool|int> */;

                        $generic = $flag ? (static fn(int $x): int => $x) : "wrap";
                        $wrapped = array_map($generic, $ints);
                        /** @psalm-check-type-exact $wrapped = list<array{int}|int> */;
                    }',
            ],
            'arrayMapWithAUnionOfAClosureAndAnUnknownCallbackReturnsMixed' => [
                'code' => '<?php
                    /**
                     * @param Closure(int): int|callable-string $callback
                     * @param list<int> $ints
                     */
                    function map($callback, array $ints): void {
                        $mapped = array_map($callback, $ints);
                        /** @psalm-check-type-exact $mapped = list<mixed> */;
                    }',
            ],
            'arrayMapWithAUnionOfAClosureAndACallableHasTheReturnTypesOfBoth' => [
                'code' => '<?php
                    /**
                     * @param Closure(int): int|callable(int): string $callback
                     * @param list<int> $ints
                     * @return list<int|string>
                     */
                    function map($callback, array $ints): array {
                        $mapped = array_map($callback, $ints);
                        /** @psalm-check-type-exact $mapped = list<int|string> */;
                        return $mapped;
                    }',
            ],
            'arrayMapUntypedCallable' => [
                'code' => '<?php
                    /**
                     * @var callable $callable
                     * @var array<string, int> $array
                     */
                    $a = array_map($callable, $array);

                    /**
                     * @var callable $callable
                     * @var array<string, int> $array
                     */
                    $b = array_map($callable, $array, $array);

                    /**
                     * @var callable $callable
                     * @var list<string> $list
                     */
                    $c = array_map($callable, $list);

                    /**
                     * @var callable $callable
                     * @var list<string> $list
                     */
                    $d = array_map($callable, $list, $list);',
                'assertions' => [
                    '$a' => 'array<string, mixed>',
                    '$b' => 'list<mixed>',
                    '$c' => 'list<mixed>',
                    '$d' => 'list<mixed>',
                ],
            ],
            'arrayFilterGoodArgs' => [
                'code' => '<?php
                    function fooFoo(int $i) : bool {
                      return true;
                    }

                    class A {
                        public static function barBar(int $i) : bool {
                            return true;
                        }
                    }

                    array_filter([1, 2, 3], "fooFoo");
                    array_filter([1, 2, 3], "foofoo");
                    array_filter([1, 2, 3], "FOOFOO");
                    array_filter([1, 2, 3], "A::barBar");
                    array_filter([1, 2, 3], "A::BARBAR");
                    array_filter([1, 2, 3], "A::barbar");',
                'assertions' => [],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'arrayFilterIgnoreMissingClass' => [
                'code' => '<?php
                    array_filter([1, 2, 3], "A::bar");',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
            ],
            'arrayFilterIgnoreMissingMethod' => [
                'code' => '<?php
                    class A {
                        public static function bar(int $i) : bool {
                            return true;
                        }
                    }

                    array_filter([1, 2, 3], "A::foo");',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMethod'],
            ],
            'arrayMapParamDefault' => [
                'code' => '<?php
                    $arr = ["a", "b"];
                    array_map("mapdef", $arr, array_fill(0, count($arr), 1));
                    function mapdef(string $_a, int $_b = 0): string {
                        return "a";
                    }',
            ],
            'arrayFillZeroLength' => [
                'code' => '<?php
                    count(array_fill(0, 0, 0)) === 0;',
            ],
            'arrayFillLiteral' => [
                'code' => '<?php
                    $a = array_fill(0, 3, 0);
                    $b = array_fill(-1, 3, 0);
                    $c = array_fill(-2, 3, 0);
                ',
                'assertions' => [
                    '$a===' => 'list{0, 0, 0}',
                    // Technically this doesn't cover the case of running on 8.0 but nvm
                    '$b===' => 'array{-1: 0, 0: 0, 1: 0}',
                    '$c===' => 'array{-2: 0, 0: 0, 1: 0}',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayFillLiteral80' => [
                'code' => '<?php
                    $a = array_fill(0, 3, 0);
                    $b = array_fill(-1, 3, 0);
                    $c = array_fill(-2, 3, 0);
                ',
                'assertions' => [
                    '$a===' => 'list{0, 0, 0}',
                    '$b===' => 'array{-1: 0, 0: 0, 1: 0}',
                    '$c===' => 'array{-1: 0, -2: 0, 0: 0}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFillAboveMaxShapedArraySize' => [
                'code' => '<?php
                    $a = array_fill(0, 101, 0);
                    $b = array_fill(5, 101, 0);
                ',
                'assertions' => [
                    '$a===' => 'non-empty-list<0>',
                    '$b===' => 'non-empty-array<int<5, 105>, 0>',
                ],
            ],
            'arrayFillAboveMaxShapedArraySizeBoundary' => [
                'code' => '<?php
                    $a = array_fill(1, 100, 0);
                    $b = array_fill(1, 101, 0);
                    $c = array_fill(PHP_INT_MAX, 101, 0);
                    $d = array_fill(9223372036854775707, 101, 0);
                ',
                'assertions' => [
                    '$d===' => 'non-empty-array<int<9223372036854775707, 9223372036854775807>, 0>',
                    '$b===' => 'non-empty-array<int<1, 101>, 0>',
                    '$c===' => 'non-empty-array<int, 0>',
                ],
            ],
            'arrayFillAboveMaxShapedArraySizeNegativeStartPhp7' => [
                'code' => '<?php
                    $a = array_fill(-5, 101, 0);
                ',
                'assertions' => [
                    '$a===' => 'non-empty-array<int, 0>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayReduceOverElementsThatAreMixedOrString' => [
                'code' => '<?php
                    function join_all(mixed $other): string {
                        $items = ["a", $other];

                        return array_reduce(
                            $items,
                            static fn (string $carry, string $part): string => $carry . $part,
                            "",
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayReduceOverTheMixedOrStringResultOfAnotherArrayReduce' => [
                'code' => '<?php
                    function join_path(string $path): string {
                        $parts = array_reduce(
                            explode("/", $path),
                            static fn (array $carry, string $part): array => [...$carry, $part, $carry[0] ?? $part],
                            [],
                        );

                        return array_reduce(
                            $parts,
                            static fn (string $carry, string $part): string => $carry . "/" . $part,
                            "",
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedOperand', 'MixedArgument'],
                'php_version' => '8.1',
            ],
            'arrayReduceUntypedArrayWithTypedCallbackIsNotReported' => [
                'code' => '<?php
                    function multiply(array $arr): int {
                        return array_reduce($arr, fn(int $carry, int $item): int => $carry * $item, 1);
                    }',
            ],
            'arrayReduceOverTheMixedResultOfAnotherArrayReduce' => [
                'code' => '<?php
                    function join_path(string $path): string {
                        $normalized = array_reduce(
                            explode("/", $path),
                            static function (array $carry, string $part): array {
                                $carry[] = $part;
                                return $carry;
                            },
                            [],
                        );

                        return array_reduce(
                            $normalized,
                            static fn (string $carry, string $part): string => $carry . "/" . $part,
                            "",
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'arrayReduceOverAnArrayOfMixed' => [
                'code' => '<?php
                    /** @param array<mixed> $values */
                    function join_all(array $values): string {
                        return array_reduce(
                            $values,
                            static fn (string $carry, string $part): string => $carry . $part,
                            "",
                        );
                    }',
            ],
            'arrayReduceCallbackParamsTakeTheTypeOfTheElements' => [
                'code' => '<?php
                    /** @param array<array{tags: string}> $a */
                    function typed(array $a): string {
                        return array_reduce($a, function (string $carry, array $value) {
                            return $carry . $value["tags"];
                        }, "");
                    }

                    /** @param array<array{tags: string}> $a */
                    function untyped(array $a): string {
                        return array_reduce($a, function ($carry, $value) {
                            return $value["tags"];
                        }, "");
                    }

                    /** @param list<array{tags: string}> $a */
                    function arrow(array $a): string {
                        return array_reduce($a, fn(string $carry, array $value) => $carry . $value["tags"], "");
                    }

                    /** @param array{a: array{tags: string}, b: array{tags: string}} $a */
                    function shape(array $a): string {
                        return array_reduce($a, function (string $carry, array $value) {
                            return $carry . $value["tags"];
                        }, "");
                    }',
            ],
            'arrayReducePossiblyInvalidItemTypeKeepsTheResultType' => [
                'code' => '<?php
                    class Base {}
                    final class Child extends Base {}

                    /** @param list<Base|int> $l */
                    function f(array $l): int {
                        $r = array_reduce($l, fn(int $c, Child $x): int => $c, 0);
                        return $r;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument', 'UnusedClosureParam'],
            ],
            'arrayReduceTakesEveryCallbackOfAUnion' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @param (Closure(int|string, int): int)|(Closure(int|string, int): string) $either
                     * @param (Closure(int, int): int)|null $maybe
                     */
                    function f(array $l, Closure $either, ?Closure $maybe): void {
                        $a = array_reduce($l, $either, 0);
                        /** @psalm-check-type-exact $a = int|string */;

                        /** @psalm-suppress PossiblyNullArgument */
                        $b = array_reduce($l, $maybe, 0);
                        /** @psalm-check-type-exact $b = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayReduceBindsTheTypesOfAMethod' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function get(mixed $carry, mixed $item): mixed {
                            return $this->value;
                        }

                        /** @return static */
                        public static function make(mixed $carry, mixed $item): static {
                            throw new Exception();
                        }
                    }

                    /** @extends Box<int> */
                    final class IntBox extends Box {}

                    /**
                     * @param list<int> $l
                     * @param Box<string> $box
                     */
                    function f(array $l, Box $box, IntBox $int_box): void {
                        $a = array_reduce($l, [$box, "get"], "x");
                        /** @psalm-check-type-exact $a = string */;
                        $b = array_reduce($l, [IntBox::class, "make"], null);
                        /** @psalm-check-type-exact $b = IntBox|null */;
                        $c = array_reduce($l, [rand(0, 1) ? $box : $int_box, "get"], 0);
                        /** @psalm-check-type-exact $c = int|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayReduceTakesACallbackRelativeToTheCallingClass' => [
                'code' => '<?php
                    class A {
                        public static function add(int $carry, int $item): int {
                            return $carry + $item;
                        }
                    }

                    final class B extends A {
                        /** @param list<int> $l */
                        public function f(array $l): void {
                            $a = array_reduce($l, ["parent", "add"], 0);
                            /** @psalm-check-type-exact $a = int */;
                            $b = array_reduce($l, "parent::add", 0);
                            /** @psalm-check-type-exact $b = int */;
                            $c = array_reduce($l, ["self", "add"], 0);
                            /** @psalm-check-type-exact $c = int */;
                            $d = array_reduce($l, "self::add", 0);
                            /** @psalm-check-type-exact $d = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'arrayReduceTakesACallbackRelativeToTheClassUsingTheTrait' => [
                'code' => '<?php
                    trait T {
                        /** @param list<int> $l */
                        public function f(array $l): void {
                            $a = array_reduce($l, "self::add", 0);
                            /** @psalm-check-type-exact $a = int */;
                            $b = array_reduce($l, ["self", "add"], 0);
                            /** @psalm-check-type-exact $b = int */;
                        }
                    }

                    final class A {
                        use T;

                        public static function add(int $carry, int $item): int {
                            return $carry + $item;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'arrayReduceKeepsTheStaticTypeOfARelativeCallback' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box {
                        /** @var T */
                        public mixed $value;

                        /** @return static */
                        public static function make(mixed $carry, mixed $item): static {
                            throw new Exception();
                        }

                        /** @return T */
                        public function get(mixed $carry, mixed $item): mixed {
                            return $this->value;
                        }
                    }

                    /** @extends Box<int> */
                    abstract class IntBox extends Box {
                        /**
                         * @param non-empty-list<int> $l
                         * @return list<static>
                         */
                        public static function makeAll(array $l): array {
                            return [
                                array_reduce($l, "static::make"),
                                array_reduce($l, "self::make"),
                                array_reduce($l, ["static", "make"]),
                                array_reduce($l, ["self", "make"]),
                            ];
                        }

                        /** @param non-empty-list<int> $l */
                        public function getInt(array $l): int {
                            return array_reduce($l, ["parent", "get"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
                'php_version' => '8.1',
            ],
            'arrayReduceTakesEachReceiverAndMethodOfAPair' => [
                'code' => '<?php
                    class A {
                        public static function int(mixed $carry, int $item): int {
                            return $item;
                        }

                        public static function string(mixed $carry, int $item): string {
                            return "a" . $item;
                        }
                    }

                    /** @param non-empty-list<int> $l */
                    function f(array $l, ?A $maybe): void {
                        $a = array_reduce($l, [A::class, rand(0, 1) ? "int" : "string"]);
                        /** @psalm-check-type-exact $a = int|string */;

                        $b = array_reduce($l, [$maybe, "int"]);
                        /** @psalm-check-type-exact $b = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayReduceTakesACallbackNamedByAVariableOrATemplate' => [
                'code' => '<?php
                    function add(int $carry, int $item): int {
                        return $carry + $item;
                    }

                    function sub(int $carry, int $item): int {
                        return $carry - $item;
                    }

                    /**
                     * @template T of callable(int, int): int
                     * @param list<int> $l
                     * @param T $callback
                     */
                    function f(array $l, callable $callback): void {
                        $a = array_reduce($l, rand(0, 1) ? "add" : "sub", 0);
                        /** @psalm-check-type-exact $a = int */;
                        $b = array_reduce($l, $callback, 0);
                        /** @psalm-check-type-exact $b = int */;
                    }',
            ],
            'arrayReduceOfANonEmptyArrayReturnsWhatTheCallbackReturns' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $l
                     * @param list<int> $maybe_empty
                     */
                    function f(array $l, array $maybe_empty, mixed $initial): void {
                        $a = array_reduce($l, fn(?int $carry, int $item): int => max($carry ?? $item, $item));
                        /** @psalm-check-type-exact $a = int */;
                        $b = array_reduce($l, fn(mixed $carry, int $item): int => $item, $initial);
                        /** @psalm-check-type-exact $b = int */;
                        $c = array_reduce($maybe_empty, fn(?int $carry, int $item): int => $item);
                        /** @psalm-check-type-exact $c = int|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedClosureParam'],
                'php_version' => '8.1',
            ],
            'arrayReduceDoesNotTakeAnUnpackedArrayForTheInitialValue' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @param list<int> $rest
                     */
                    function f(array $l, array $rest): void {
                        /** @psalm-suppress MixedAssignment */
                        $a = array_reduce($l, fn(?int $carry, int $item): int => (int) $carry + $item, ...$rest);
                        /** @psalm-check-type-exact $a = mixed */;
                    }',
            ],
            'implodeMultiDimensionalArray' => [
                'code' => '<?php
                    $urls = array_map("implode", [["a", "b"]]);',
            ],
            'implodeNonEmptyArrayAndString' => [
                'code' => '<?php
                    $l = ["a", "b"];
                    $k = [1, 2, 3];
                    $a = implode(":", $l);
                    $b = implode(":", $k);',
                'assertions' => [
                    '$a===' => '\'a:b\'',
                    '$b===' => '\'1:2:3\'',
                ],
            ],
            'implodeOfASingleArrayArgument' => [
                'code' => '<?php
                    /**
                     * @param non-empty-string $ne
                     * @param string $s
                     */
                    function f(string $ne, string $s): void {
                        $a = implode([$ne, $s]);
                        /** @psalm-check-type-exact $a = non-empty-string */;
                        $b = join([$ne]);
                        /** @psalm-check-type-exact $b = non-empty-string */;
                        $c = implode([$s]);
                        /** @psalm-check-type-exact $c = string */;
                        $d = implode(["a", "b"]);
                        /** @psalm-check-type-exact $d = \'ab\' */;
                    }',
            ],
            'implodeOfAShapeWithAClassString' => [
                'code' => '<?php
                    /** @param class-string $class */
                    function f(string $class, string $suffix): void {
                        $name = implode("", [$class, $suffix]);
                        /** @psalm-check-type-exact $name = non-empty-string */
                    }',
            ],
            'implodeArrayOfNonEmptyStringAndEmptyString' => [
                'code' => '<?php
                    class Foo {
                        const DIR = __DIR__;
                    }
                    $l = ["a", "b"];
                    $k = [Foo::DIR];
                    $a = implode("", $l);
                    $b = implode("", $k);',
                'assertions' => [
                    '$a===' => '\'ab\'',
                    '$b===' => 'non-empty-string',
                ],
            ],
            'implodeEmptyArrayAndString' => [
                'code' => '<?php
                    $l = [""];
                    $k = [];
                    $a = implode("", $l);
                    $b = implode("", $k);',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                ],
            ],
            'implodeNonEmptySeparatorAndPossiblyEmptyElements' => [
                'code' => '<?php
                    /** @return non-empty-list<string> */
                    function getStrings(): array {
                        return [""];
                    }
                    /** @return non-empty-list<non-empty-string> */
                    function getNonEmptyStrings(): array {
                        return ["a"];
                    }
                    /** @return non-empty-list<int> */
                    function getInts(): array {
                        return [0];
                    }
                    /** @return non-empty-list<?string> */
                    function getNullableStrings(): array {
                        return [null];
                    }
                    /** @return non-empty-string */
                    function getSeparator(): string {
                        return ",";
                    }
                    $a = implode(":", [""]);
                    $b = implode(":", ["a", ""]);
                    $c = implode(":", getStrings());
                    $d = implode(getSeparator(), getStrings());
                    $e = implode(":", getNonEmptyStrings());
                    $f = implode(":", getInts());
                    $g = implode(":", getNullableStrings());
                    $h = join(":", getStrings());',
                'assertions' => [
                    '$a===' => 'literal-string',
                    '$b===' => '\'a:\'',
                    '$c===' => 'string',
                    '$d===' => 'string',
                    '$e===' => 'non-empty-string',
                    '$f===' => 'non-empty-string',
                    '$g===' => 'string',
                    '$h===' => 'string',
                ],
            ],
            'implodeArrayShapeWithANonEmptyPiece' => [
                'code' => '<?php
                    /** @return list<string> */
                    function getStrings(): array {
                        return [];
                    }
                    function getString(): string {
                        return "";
                    }
                    $s = getString();
                    $a = implode("\n", ["Hello", ...getStrings()]);
                    $b = implode($s, ["x", $s]);
                    $c = implode(",", [$s, $s]);
                    $d = implode("", [$s, $s]);
                    $e = implode(",", ["", ""]);
                    $f = implode(",", [$s]);
                    $g = join(",", [$s, $s]);',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-falsy-string',
                    '$c===' => 'non-falsy-string',
                    '$d===' => 'string',
                    '$e===' => '\',\'',
                    '$f===' => 'string',
                    '$g===' => 'non-falsy-string',
                ],
            ],
            'implodeOfKnownLiteralsIsTheLiteral' => [
                'code' => '<?php
                    class Foo {
                        const DIR = __DIR__;
                    }
                    $a = implode(" ", ["", ""]);
                    $b = implode("", ["0", "0"]);
                    $c = implode(",", ["a", 1]);
                    $d = implode("", ["", "0"]);
                    $e = implode(" ", ["", Foo::DIR]);',
                'assertions' => [
                    '$a===' => '\' \'',
                    '$b===' => 'non-empty-literal-string',
                    '$c===' => '\'a,1\'',
                    '$d===' => 'non-empty-literal-string',
                    '$e===' => 'non-falsy-string',
                ],
            ],
            'implodeOfAShapeThatIsNotAListIsNotOneLiteral' => [
                'code' => '<?php
                    $name = rand(0, 1)
                        ? ["last" => "Doe", "first" => "John"]
                        : ["first" => "John", "last" => "Doe"];
                    $full_name = implode(" ", $name);

                    $params = ["page" => "2", "filter" => "new"];
                    ksort($params);
                    $key = implode("-", $params);',
                'assertions' => [
                    '$full_name===' => 'literal-string&non-falsy-string',
                    '$key===' => 'literal-string&non-falsy-string',
                ],
            ],
            'implodeOfAShapeWrittenInTheCallIsOneLiteral' => [
                'code' => '<?php
                    $shape = implode(",", ["a" => "x", "b" => "y"]);
                    $unordered_keys = implode(",", [1 => "a", 0 => "b"]);
                    $mixed_keys = implode(",", ["x", "a" => "y", 5 => "z", "w"]);
                    $unpacked = implode(",", ["k" => "x", ...["p" => "q", "r" => "s"]]);

                    $variable = ["a" => "x", "b" => "y"];
                    $of_variable = implode(",", $variable);',
                'assertions' => [
                    '$shape===' => "'x,y'",
                    '$unordered_keys===' => "'a,b'",
                    '$mixed_keys===' => "'x,y,z,w'",
                    '$unpacked===' => 'literal-string&non-falsy-string',
                    '$of_variable===' => 'literal-string&non-falsy-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'implodeNonFalsyPieceOrSeparator' => [
                'code' => '<?php
                    /** @return non-falsy-string */
                    function getNonFalsy(): string {
                        return "ab";
                    }
                    /** @return non-empty-string */
                    function getNonEmpty(): string {
                        return "0";
                    }
                    function getString(): string {
                        return "";
                    }
                    /** @return 1|2 */
                    function getNonZeroInt(): int {
                        return 1;
                    }
                    /** @return 0|1 */
                    function getInt(): int {
                        return 1;
                    }
                    /** @return list{string, non-falsy-string}|list{non-empty-string, non-empty-string} */
                    function getShapes(): array {
                        return ["", "ab"];
                    }
                    $s = getString();
                    $a = implode("", [$s, getNonFalsy()]);
                    $b = implode(getNonFalsy(), [$s, $s]);
                    $c = implode("0", [$s, $s]);
                    $d = implode("", [$s, getNonEmpty()]);
                    $e = implode(getNonEmpty(), [$s, $s]);
                    $f = implode("", [$s, getNonZeroInt()]);
                    $g = implode("", [$s, getInt()]);
                    $h = implode("", [$s, true]);
                    $i = implode(rand(0, 1) ? "," : ";", [$s, $s]);
                    $j = implode(rand(0, 1) ? "," : "0", [$s, $s]);
                    $k = implode("", getShapes());
                    $l = implode(",", getShapes());
                    $m = implode("", [$s, 0]);
                    $n = implode("", [$s, "0"]);',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-falsy-string',
                    '$c===' => 'non-empty-string',
                    '$d===' => 'non-empty-string',
                    '$e===' => 'non-empty-string',
                    '$f===' => 'non-falsy-string',
                    '$g===' => 'non-empty-string',
                    '$h===' => 'non-falsy-string',
                    '$i===' => 'non-falsy-string',
                    '$j===' => 'non-empty-string',
                    '$k===' => 'non-empty-string',
                    '$l===' => 'non-falsy-string',
                    '$m===' => 'non-empty-string',
                    '$n===' => 'non-empty-string',
                ],
            ],
            'key' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = key($a);',
                'assertions' => [
                    '$b' => 'string',
                ],
            ],
            'keyEmptyArray' => [
                'code' => '<?php
                    $a = [];
                    $b = key($a);',
                'assertions' => [
                    '$b' => 'null',
                ],
            ],
            'keyNonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array $arr
                     * @return array-key
                     */
                    function foo(array $arr) {
                        return key($arr);
                    }',
            ],
            'current' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = current($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'currentEmptyArray' => [
                'code' => '<?php
                    $a = [];
                    $b = current($a);',
                'assertions' => [
                    '$b' => 'false',
                ],
            ],
            'currentNonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<int> $arr
                     * @return int
                     */
                    function foo(array $arr) {
                        return current($arr);
                    }',
            ],
            'currentOfAUnionWithATemplateKeepsEveryValueType' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, string>
                     * @param list<int>|T $a
                     */
                    function foo(array $a): void {
                        $b = current($a);
                        $c = next($a);
                        /** @psalm-check-type-exact $b = false|int|string */
                        /** @psalm-check-type-exact $c = false|int|string */
                    }',
            ],
            'resetOfANullableArrayIsAValueOfTheArray' => [
                'code' => '<?php
                    /** @param non-empty-list<int>|null $a */
                    function foo(?array $a): void {
                        /** @psalm-suppress PossiblyNullArgument */
                        $b = reset($a);
                        /** @psalm-check-type-exact $b = int */
                    }',
            ],
            'currentOfAnArrayOrAnObjectIsMixed' => [
                'code' => '<?php
                    final class Foo { public string $s = ""; }

                    /**
                     * @template T of Foo
                     * @param list<int>|Foo $a
                     * @param list<int>|T $b
                     */
                    function foo(array|Foo $a, array|Foo $b): void {
                        $c = current($a);
                        $d = current($b);
                        /** @psalm-check-type-exact $c = mixed */
                        /** @psalm-check-type-exact $d = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'reset' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'resetEmptyArray' => [
                'code' => '<?php
                    $a = [];
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'false',
                ],
            ],
            'resetNonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<int> $arr
                     * @return int
                     */
                    function foo(array $arr) {
                        return reset($arr);
                    }',
            ],
            'end' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'endEmptyArray' => [
                'code' => '<?php
                    $a = [];
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'false',
                ],
            ],
            'endNonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<int> $arr
                     * @return int
                     */
                    function foo(array $arr) {
                        return end($arr);
                    }',
            ],
            'arrayKeyFirst' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function makeArray(): array { return ["one" => 1, "two" => 3]; }
                    $a = makeArray();
                    $b = array_key_first($a);
                    $c = null;
                    if ($b !== null) {
                        $c = $a[$b];
                    }',
                'assertions' => [
                    '$b' => 'null|string',
                    '$c' => 'int|null',
                ],
            ],
            'arrayKeyFirstNonEmpty' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = array_key_first($a);
                    $c = $a[$b];',
                'assertions' => [
                    '$b' => 'string',
                    '$c' => 'int',
                ],
            ],
            'arrayKeyFirstEmpty' => [
                'code' => '<?php
                    $a = [];
                    $b = array_key_first($a);',
                'assertions' => [
                    '$b' => 'null',
                ],
            ],
            'arrayKeyLast' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function makeArray(): array { return ["one" => 1, "two" => 3]; }
                    $a = makeArray();
                    $b = array_key_last($a);
                    $c = null;
                    if ($b !== null) {
                        $c = $a[$b];
                    }',
                'assertions' => [
                    '$b' => 'null|string',
                    '$c' => 'int|null',
                ],
            ],
            'arrayKeyLastNonEmpty' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = array_key_last($a);
                    $c = $a[$b];',
                'assertions' => [
                    '$b' => 'string',
                    '$c' => 'int',
                ],
            ],
            'arrayKeyLastEmpty' => [
                'code' => '<?php
                    $a = [];
                    $b = array_key_last($a);',
                'assertions' => [
                    '$b' => 'null',
                ],
            ],
            'arrayResetNonEmptyArray' => [
                'code' => '<?php
                    /** @return non-empty-array<string, int> */
                    function makeArray(): array { return ["one" => 1, "two" => 3]; }
                    $a = makeArray();
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayResetNonEmptyList' => [
                'code' => '<?php
                    /** @return non-empty-list<int> */
                    function makeArray(): array { return [1, 3]; }
                    $a = makeArray();
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayResetNonEmptyTKeyedArray' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayResetEmptyArray' => [
                'code' => '<?php
                    $a = [];
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'false',
                ],
            ],
            'arrayResetEmptyList' => [
                'code' => '<?php
                    /** @return list<never> */
                    function makeArray(): array { return []; }
                    $a = makeArray();
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'false',
                ],
            ],
            'arrayResetMaybeEmptyArray' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function makeArray(): array { return ["one" => 1, "two" => 3]; }
                    $a = makeArray();
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'false|int',
                ],
            ],
            'arrayResetMaybeEmptyList' => [
                'code' => '<?php
                    /** @return list<int> */
                    function makeArray(): array { return []; }
                    $a = makeArray();
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'false|int',
                ],
            ],
            'arrayResetMaybeEmptyTKeyedArray' => [
                'code' => '<?php
                    /** @return array{foo?: int} */
                    function makeArray(): array { return []; }
                    $a = makeArray();
                    $b = reset($a);',
                'assertions' => [
                    '$b' => 'false|int',
                ],
            ],
            'arrayEndNonEmptyArray' => [
                'code' => '<?php
                    /** @return non-empty-array<string, int> */
                    function makeArray(): array { return ["one" => 1, "two" => 3]; }
                    $a = makeArray();
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayEndNonEmptyList' => [
                'code' => '<?php
                    /** @return non-empty-list<int> */
                    function makeArray(): array { return [1, 3]; }
                    $a = makeArray();
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayEndNonEmptyTKeyedArray' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'arrayEndEmptyArray' => [
                'code' => '<?php
                    $a = [];
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'false',
                ],
            ],
            'arrayEndEmptyList' => [
                'code' => '<?php
                    /** @return list<never> */
                    function makeArray(): array { return []; }
                    $a = makeArray();
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'false',
                ],
            ],
            'arrayEndMaybeEmptyArray' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function makeArray(): array { return ["one" => 1, "two" => 3]; }
                    $a = makeArray();
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'false|int',
                ],
            ],
            'arrayEndMaybeEmptyList' => [
                'code' => '<?php
                    /** @return list<int> */
                    function makeArray(): array { return []; }
                    $a = makeArray();
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'false|int',
                ],
            ],
            'arrayEndMaybeEmptyTKeyedArray' => [
                'code' => '<?php
                    /** @return array{foo?: int} */
                    function makeArray(): array { return []; }
                    $a = makeArray();
                    $b = end($a);',
                'assertions' => [
                    '$b' => 'false|int',
                ],
            ],
            'arrayColumnOfRowsTypedAsGenericArraysOrUnsealedShapesTakesTheirValues' => [
                'code' => '<?php
                    /**
                     * @param list<array<string, string|null>> $rows
                     * @return list<string|null>
                     */
                    function getNames(array $rows): array {
                        return array_column($rows, "name");
                    }

                    /**
                     * @param list<array{id: int, ...<string, string>}> $rows
                     * @return list<string>
                     */
                    function getOtherNames(array $rows): array {
                        return array_column($rows, "name");
                    }',
            ],
            'arrayColumnOfGenericRowsByAColumnThatMayBeNullKeepsMixed' => [
                'code' => '<?php
                    /** @return list<array<string, string|null>> */
                    function rows(): array {
                        return [];
                    }

                    function nullableColumn(): ?string {
                        return null;
                    }

                    function mixedColumn(): mixed {
                        return null;
                    }

                    function column(): string {
                        return "name";
                    }

                    $a = array_column(rows(), nullableColumn());
                    $b = array_column(rows(), mixedColumn());
                    $c = array_column(rows(), column());',
                'assertions' => [
                    '$a===' => 'list<mixed>',
                    '$b===' => 'list<mixed>',
                    '$c===' => 'list<null|string>',
                ],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'arrayColumnOfUnpackedArguments' => [
                'code' => '<?php
                    /** @return list{list<array{id: int, name: string}>, string} */
                    function rowsAndColumn(): array {
                        return [[["id" => 7, "name" => "Ada"]], "name"];
                    }

                    /** @return list{string, string} */
                    function columnAndIndex(): array {
                        return ["name", "id"];
                    }

                    /** @return list{string} */
                    function anIndex(): array {
                        return ["id"];
                    }

                    /** @param list<array{id: int, name: string}> $rows */
                    function byId(array $rows): void {
                        $names = array_column($rows, ...columnAndIndex());
                        /** @psalm-check-type-exact $names = array<array-key, mixed> */
                        $with_an_unpacked_index = array_column($rows, "name", ...anIndex());
                        /** @psalm-check-type-exact $with_an_unpacked_index = array<array-key, string> */
                    }

                    $column = array_column(...rowsAndColumn());',
                'assertions' => [
                    '$column===' => 'array<array-key, mixed>',
                ],
            ],
            'arrayColumnInference' => [
                'code' => '<?php
                    function makeMixedArray(): array { return []; }
                    /** @return array<array<int,bool>> */
                    function makeGenericArray(): array { return []; }
                    /** @return array<array{0:string}> */
                    function makeShapeArray(): array { return []; }
                    /** @return array<array{0:string}|int> */
                    function makeUnionArray(): array { return []; }
                    /** @return array<string, array{x?:int, y?:int, width?:int, height?:int}> */
                    function makeKeyedArray(): array { return []; }
                    $a = array_column([[1], [2], [3]], 0);
                    $b = array_column([["a" => 1], ["a" => 2], ["a" => 3]], "a");
                    $c = array_column([["a" => 1], ["a" => 2], ["a" => 3]], null, "a");
                    $d = array_column([["a" => 1], ["a" => 2], ["a" => 3]], null, "b");
                    $e = array_column([["a" => 1], ["a" => 2], ["a" => 3]], rand(0,1) ? "a" : "b", "b");
                    $f = array_column([["k" => "a", "v" => 1], ["k" => "b", "v" => 2]], "v", "k");
                    $g = array_column([], 0);
                    $h = array_column(makeMixedArray(), 0);
                    $i = array_column(makeMixedArray(), 0, "k");
                    $j = array_column(makeMixedArray(), 0, null);
                    $k = array_column(makeGenericArray(), 0);
                    $l = array_column(makeShapeArray(), 0);
                    $m = array_column(makeUnionArray(), 0);
                    $n = array_column([[0 => "test"]], 0);
                    $o = array_column(makeKeyedArray(), "y");
                    $p_prepare = makeKeyedArray();
                    assert($p_prepare !== []);
                    $p = array_column($p_prepare, "y");
                ',
                'assertions' => [
                    '$a===' => 'list{1, 2, 3}',
                    '$b===' => 'list{1, 2, 3}',
                    '$c' => 'array{1: array{a: int}, 2: array{a: int}, 3: array{a: int}}',
                    '$d' => 'non-empty-array<array-key, array{a: int}>',
                    '$e' => 'array<array-key, int>',
                    '$f' => 'array{a: int, b: int}',
                    '$g' => 'array<never, never>',
                    '$h' => 'list<mixed>',
                    '$i' => 'array<array-key, mixed>',
                    '$j' => 'list<mixed>',
                    '$k' => 'list<bool>',
                    '$l' => 'list<string>',
                    '$m' => 'list<string>',
                    '$n' => 'list{string}',
                    '$o' => 'list<int>',
                    '$p' => 'list<int>',
                ],
            ],
            'arrayColumnOfAnEmptyArrayIsEmpty' => [
                'code' => '<?php
                    $value = array_column([], "title");
                    $value_by_index = array_column([], "title", "id");
                    $row_by_index = array_column([], null, "id");

                    /**
                     * @param list<string> $lines
                     * @return list<string>
                     */
                    function titles(array $lines): array
                    {
                        $sections = [];
                        foreach ($lines as $line) {
                            $key = array_search($line, array_column($sections, "title"), true);
                            if ($key !== false) {
                                $sections[$key]["closed"] = true;
                                continue;
                            }
                            $sections[] = ["title" => $line, "closed" => false];
                        }

                        $titles = [];
                        foreach ($sections as $section) {
                            $titles[] = $section["title"];
                        }

                        return $titles;
                    }',
                'assertions' => [
                    '$value===' => 'array<never, never>',
                    '$value_by_index===' => 'array<never, never>',
                    '$row_by_index===' => 'array<never, never>',
                ],
            ],
            'arrayColumnIndexColumnOfASkippedRowIsNotRead' => [
                'code' => '<?php
                    /**
                     * @param list<array{0: stdClass}> $rows
                     * @return array<array-key, mixed>
                     */
                    function f(array $rows): array {
                        return array_column($rows, 1, 0);
                    }

                    final class S {
                        public function __toString(): string {
                            return "k";
                        }
                    }

                    $literal = array_column([[new stdClass]], 1, 0);
                    $stringable = array_column([[new S]], 1, 0);
                    $after = 1;',
                'assertions' => [
                    '$after===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnKeyIsCastToAnArrayKey' => [
                'code' => '<?php
                    $null = array_column([[null, 1]], 1, 0);
                    $false = array_column([[false, 1]], 1, 0);
                    $true = array_column([[true, 1]], 1, 0);
                    $float = array_column([[1.5, 1]], 1, 0);
                    $mixed = array_column([[null, 1], ["a", 2]], 1, 0);
                    $stringable = array_column([[new class { public function __toString(): string { return ""; } }, 1]], 1, 0);
                    $string = array_column([["a", 1]], 1, 0);',
                'assertions' => [
                    '$null===' => "non-empty-array<'', 1>",
                    '$false===' => 'non-empty-array<0, 1>',
                    '$true===' => 'non-empty-array<1, 1>',
                    '$float===' => 'non-empty-array<1, 1>',
                    '$mixed===' => "non-empty-array<''|'a', 1|2>",
                    '$stringable===' => 'non-empty-array<string, 1>',
                    '$string===' => 'array{a: 1}',
                ],
            ],
            'arrayColumnExactInference' => [
                'code' => '<?php
                    $a = array_column([
                        ["v" => "a"],
                        ["v" => "b"],
                        ["v" => "c"],
                        ["v" => "d"],
                    ], "v");

                    $b = array_column([
                        ["v" => "a"],
                        [],
                        ["v" => "c"],
                        ["v" => "d"],
                    ], "v");

                    $c = array_column([
                        ["v" => "a"],
                        123,
                        ["v" => "c"],
                        ["v" => "d"],
                    ], "v");

                    $d = array_column([
                        ["v" => "a", "k" => "A"],
                        ["v" => "b", "k" => "B"],
                        ["v" => "c", "k" => "C"],
                        ["v" => "d", "k" => "D"],
                    ], "v", "k");

                    $e = array_column([
                        ["v" => "a", "k" => 0],
                        ["v" => "b", "k" => 1],
                        ["v" => "c", "k" => 2],
                        ["v" => "d", "k" => 3],
                    ], "v", "k");

                    $f = array_column([
                        ["v" => "a", "k" => 3],
                        ["v" => "b", "k" => 2],
                        ["v" => "c", "k" => 1],
                        ["v" => "d", "k" => 0],
                    ], "v", "k");

                    $g = array_column([
                        ["v" => "a", "k" => 0],
                        ["v" => "b", "k" => 1],
                        ["v" => "c", "k" => 2],
                        ["v" => "d", "k" => 3],
                    ], null, "k");

                    $h = array_column([
                        "a" => ["k" => 0],
                        "b" => ["k" => 1],
                        "c" => ["k" => 2],
                    ], null, "k");

                    /** @var array{a: array{v: 0}, b?: array{v: 1}} */
                    $aa = [];
                    $i = array_column($aa, "v");

                    /** @var array{a: array{v: "a", k: 0}, b?: array{v: "b", k: 1}, c: array{v: "c", k: 2}} */
                    $aa = [];
                    $j = array_column($aa, null, "k");

                    /** @var array{a: array{v: "a", k: 0}, b: array{v: "b", k: 1}, c?: array{v: "c", k: 2}} */
                    $aa = [];
                    $k = array_column($aa, null, "k");

                    $l = array_column(["test" => ["v" => "a"], "test2" => ["v" => "b"]], "v");
                ',
                'assertions' => [
                    '$a===' => "list{'a', 'b', 'c', 'd'}",
                    '$b===' => "list{'a', 'c', 'd'}",
                    '$c===' => "list{'a', 'c', 'd'}",
                    '$d===' => "array{A: 'a', B: 'b', C: 'c', D: 'd'}",
                    '$e===' => "list{'a', 'b', 'c', 'd'}",
                    '$f===' => "array{0: 'd', 1: 'c', 2: 'b', 3: 'a'}",
                    '$g===' => "list{array{k: 0, v: 'a'}, array{k: 1, v: 'b'}, array{k: 2, v: 'c'}, array{k: 3, v: 'd'}}",
                    '$h===' => "list{array{k: 0}, array{k: 1}, array{k: 2}}",
                    '$i===' => "list{0: 0, 1?: 1}",
                    '$j===' => "array{0: array{k: 0, v: 'a'}, 1?: array{k: 1, v: 'b'}, 2: array{k: 2, v: 'c'}}",
                    '$k===' => "list{0: array{k: 0, v: 'a'}, 1: array{k: 1, v: 'b'}, 2?: array{k: 2, v: 'c'}}",
                    '$l===' => "list{'a', 'b'}",
                ],
            ],
            'arrayColumnOfAnArrayLiteralKeepsTheRowsOfAnUnknownShape' => [
                'code' => '<?php
                    /** @var array{id: int, name: string}|null $nullable */
                    $nullable = null;
                    $a = array_column([$nullable, $nullable], "name");

                    /** @var mixed $mixed */
                    $mixed = null;
                    $b = array_column([$mixed], "id");

                    /** @var array{id: int}|int $union */
                    $union = 1;
                    $c = array_column([["id" => 1], $union], "id");

                    $d = array_column([[], 5, ["a" => 1]], null);

                    $e = array_column([["id" => 1], 123, ["id" => 2]], "id");

                    $f = array_column([null, false], "id");',
                'assertions' => [
                    '$a===' => 'list<string>',
                    '$b===' => 'list<mixed>',
                    '$c===' => 'list{0: 1, 1?: int}',
                    '$d===' => 'list{array<never, never>, 5, array{a: 1}}',
                    '$e===' => 'list{1, 2}',
                    '$f===' => 'array<never, never>',
                ],
            ],
            'arrayColumnSkipsTheRowsThatHaveNoColumns' => [
                'code' => '<?php
                    /** @var list<array{id: int, name: string}|null> $nullable */
                    $nullable = [];
                    $a = array_column($nullable, "name");
                    $b = array_column($nullable, "id", "name");
                    $c = array_column($nullable, null, "name");

                    /** @var non-empty-list<array{id: int}|false> $falsable */
                    $falsable = [false];
                    $d = array_column($falsable, "id");

                    /** @var array{array{id: 1}, array{id: 2}|null} $last */
                    $last = [["id" => 1], null];
                    $e = array_column($last, "id");
                    $f = array_column($last, null, "id");

                    /** @var list<array{id: int}|callable> $callables */
                    $callables = [];
                    $g = array_column($callables, "id");',
                'assertions' => [
                    '$a===' => 'list<string>',
                    '$b===' => 'array<string, int>',
                    '$c===' => 'array<int|string, array{id: int, name: string}|null>',
                    '$d===' => 'list<int>',
                    '$e===' => 'list{0: 1, 1?: 2}',
                    '$f===' => 'non-empty-array<int, array{id: 1|2}|null>',
                    '$g===' => 'list<mixed>',
                ],
            ],
            'arrayColumnOfRowsOfSeveralTypesReadsEachOne' => [
                'code' => '<?php
                    final class A {
                        public int $id = 1;
                    }

                    final class B {
                        public string $id = "b";
                        public ?stdClass $index = null;
                    }

                    final class WithoutId {
                        public stdClass $index;

                        public function __construct() {
                            $this->index = new stdClass;
                        }
                    }

                    /** @var non-empty-list<A|B> $objects */
                    $objects = [new A];
                    $a = array_column($objects, "id");

                    /** @var non-empty-list<A|array{id: float}> $objects_and_arrays */
                    $objects_and_arrays = [new A];
                    $b = array_column($objects_and_arrays, "id");

                    // the index of a row without the value column is not read
                    /** @var list<array{id: int, index: string}|WithoutId> $rows */
                    $rows = [];
                    $c = array_column($rows, "id", "index");',
                'assertions' => [
                    '$a===' => 'non-empty-list<int|string>',
                    '$b===' => 'non-empty-list<float|int>',
                    '$c===' => 'array<string, int>',
                ],
            ],
            'arrayColumnOfATemplateReadsItsBound' => [
                'code' => '<?php
                    /**
                     * @template TRow of array{id: int, name: string}
                     * @param list<TRow> $rows
                     * @return array<int, string>
                     */
                    function ofRows(array $rows): array {
                        return array_column($rows, "name", "id");
                    }

                    /**
                     * @template TRow of array{id: int, name: string}
                     * @param list<TRow> $rows
                     * @return array<int, TRow>
                     */
                    function byId(array $rows): array {
                        return array_column($rows, null, "id");
                    }

                    /**
                     * @template TRows of list<array{id: int, name: string}>
                     * @param TRows $rows
                     * @return list<string>
                     */
                    function ofArray(array $rows): array {
                        return array_column($rows, "name");
                    }',
            ],
            'arrayColumnOfAnArrayThatMayBeFalse' => [
                'code' => '<?php
                    /** @var list<array{id: int}>|false $rows */
                    $rows = false;
                    $a = array_column($rows, "id");',
                'assertions' => [
                    '$a===' => 'list<int>',
                ],
                'ignored_issues' => ['PossiblyFalseArgument'],
            ],
            'arrayColumnByAFalsyOrNullIndexKeepsTheShape' => [
                'code' => '<?php
                    $a = array_column([["a", 1], ["b", 2]], 1, 0);
                    $b = array_column([["" => "a", "v" => 1]], "v", "");
                    $c = array_column([["a", 1], ["b", 2]], 1, null);',
                'assertions' => [
                    '$a===' => 'array{a: 1, b: 2}',
                    '$b===' => 'array{a: 1}',
                    '$c===' => 'list{1, 2}',
                ],
            ],
            'arrayColumnOfWholeRowsOfANonEmptyArrayIsNotEmpty' => [
                'code' => '<?php
                    /** @var non-empty-list<array{id: int}> $rows */
                    $rows = [["id" => 1]];
                    $a = array_column($rows, null);
                    $b = array_column($rows, null, "id");',
                'assertions' => [
                    '$a===' => 'non-empty-list<array{id: int}>',
                    '$b===' => 'non-empty-array<int, array{id: int}>',
                ],
            ],
            'arrayColumnByAColumnThatIsNotKnownTakesAnyValueOfAShape' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<array{id: int, name: string}> $rows
                     * @param list<array{id: int, ...}> $unsealed
                     */
                    function f(array $rows, array $unsealed, string $column, ?string $nullable): void {
                        $a = array_column($rows, $column);
                        /** @psalm-check-type-exact $a = list<int|string> */
                        $b = array_column($unsealed, $column);
                        /** @psalm-check-type-exact $b = list<mixed> */
                        $c = array_column($rows, $nullable);
                        /** @psalm-check-type-exact $c = list<mixed> */
                    }',
            ],
            'arrayColumnByAColumnThatMayBeNullKeepsRowsWithoutColumns' => [
                'code' => '<?php
                    /**
                     * @template C of string|null
                     * @param C $template
                     */
                    function f(?string $nullable, mixed $mixed, $template): void {
                        $a = array_column([1, 2], $nullable);
                        /** @psalm-check-type-exact $a = list<mixed> */
                        $b = array_column([[]], $nullable);
                        /** @psalm-check-type-exact $b = list<mixed> */
                        $c = array_column([1, 2], $mixed);
                        /** @psalm-check-type-exact $c = list<mixed> */
                        $d = array_column([1, 2], $template);
                        /** @psalm-check-type-exact $d = list<mixed> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'arrayColumnByOneOfSeveralColumnsReadsOnlyThose' => [
                'code' => '<?php
                    /** @var non-empty-list<array{name: string, schema: string|null, qualified: string, size?: int}> $tables */
                    $tables = [["name" => "a", "schema" => null, "qualified" => "s.a"]];
                    $a = array_column($tables, rand(0, 1) ? "qualified" : "name");
                    $b = array_column($tables, rand(0, 1) ? "size" : "name");
                    $c = array_column($tables, "size", rand(0, 1) ? "qualified" : "name");
                    $d = array_column([["x" => 1, "y" => 2]], rand(0, 1) ? "x" : "y");',
                'assertions' => [
                    '$a===' => 'non-empty-list<string>',
                    '$b===' => 'list<int|string>',
                    '$c===' => 'array<string, int>',
                    '$d===' => 'list{1|2}',
                ],
            ],
            'arrayColumnOfObjectsThatMayHaveOtherPropertiesKeepsMixed' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class Bag {
                        public int $id = 1;
                    }

                    final class ExtendsStdClass extends stdClass {
                        public int $id = 1;
                    }

                    /** @var list<object{id: int}|array{name: string}> $objects */
                    $objects = [];
                    $a = array_column($objects, "name");

                    /** @var list<UnitEnum|array{value: float}> $enums */
                    $enums = [];
                    $b = array_column($enums, "value");

                    /** @var array{Bag|null} $bags */
                    $bags = [null];
                    $c = array_column($bags, "name");

                    $with_dynamic_properties = array_column([new Bag], "name");
                    $extends_std_class = array_column([new ExtendsStdClass], "name");

                    /** @param list<object{id: int}> $rows */
                    function byAnyColumn(array $rows, string $column): void {
                        $d = array_column($rows, $column);
                        /** @psalm-check-type-exact $d = list<mixed> */
                    }

                    /**
                     * @template T of object{id: int}
                     * @param T $row
                     */
                    function ofTemplate(object $row): void {
                        $e = array_column([$row], "name");
                        /** @psalm-check-type-exact $e = list<mixed> */
                    }',
                'assertions' => [
                    '$a===' => 'list<mixed>',
                    '$b===' => 'list<mixed>',
                    '$c===' => 'list<mixed>',
                    '$with_dynamic_properties===' => 'list<mixed>',
                    '$extends_std_class===' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'arrayColumnOfObjectsOfAnUnknownClassGivesMixed' => [
                'code' => '<?php
                    /** @var list<Missing> $rows */
                    $rows = [];
                    $a = array_column($rows, "name");',
                'assertions' => [
                    '$a===' => 'list<mixed>',
                ],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'arrayColumnKeepsTheClassNamesOfTheIndexColumn' => [
                'code' => '<?php
                    /** @param class-string $class */
                    function takesClass(string $class): void {}

                    foreach (array_column([["class" => stdClass::class, "v" => 1]], "v", "class") as $class => $_) {
                        takesClass($class);
                    }',
            ],
            'arrayColumnOfShapeRowsWithAnOptionalIndexColumn' => [
                'code' => '<?php
                    /** @var list<array{k?: string, v: string}> $rows */
                    $rows = [];
                    $a = array_column($rows, "v", "k");

                    /** @var array{array{k?: "x", v: string}} $sealed */
                    $sealed = [];
                    $b = array_column($sealed, "v", "k");

                    /** @var list<array{k: string, v: string}> $required */
                    $required = [];
                    $c = array_column($required, "v", "k");

                    /** @var array{array{k: "x", v: string}} $sealed_required */
                    $sealed_required = [];
                    $d = array_column($sealed_required, "v", "k");',
                'assertions' => [
                    '$a===' => 'array<int|string, string>',
                    '$b===' => "non-empty-array<'x'|int, string>",
                    '$c===' => 'array<string, string>',
                    '$d===' => 'array{x: string}',
                ],
            ],
            'arrayColumnOfShapeRowsWithAnOptionalValueColumn' => [
                'code' => '<?php
                    /** @var array{array{v: "a"}, array{v?: "b"}} $last */
                    $last = [];
                    $a = array_column($last, "v");

                    /** @var array{array{v?: "a"}, array{v: "b"}} $first */
                    $first = [];
                    $b = array_column($first, "v");

                    /** @var array{array{v?: "a"}} $only */
                    $only = [];
                    $c = array_column($only, "v");

                    /** @var array{array{k: "x", v?: "a"}, array{k: "y", v: "b"}} $keyed */
                    $keyed = [];
                    $d = array_column($keyed, "v", "k");

                    /** @var array{array{k: 0, v?: "a"}, array{k: 1, v: "b"}} $int_keyed */
                    $int_keyed = [];
                    $e = array_column($int_keyed, "v", "k");

                    /** @var array{array{k: "x", v: "a"}, array{k: "x", v?: "b"}} $same_key */
                    $same_key = [];
                    $f = array_column($same_key, "v", "k");

                    /** @var array{0: array{v: "a"}, 1?: array{v: "b"}, 2: array{v: "c"}} $optional_row */
                    $optional_row = [];
                    $g = array_column($optional_row, "v");

                    /** @var array{array{k: 0, v?: "a"}, array{k: 1, v?: "b"}} $int_keyed_both_optional */
                    $int_keyed_both_optional = [];
                    $h = array_column($int_keyed_both_optional, "v", "k");',
                'assertions' => [
                    '$a===' => "list{0: 'a', 1?: 'b'}",
                    '$b===' => "list<'a'|'b'>",
                    '$c===' => "list{0?: 'a'}",
                    '$d===' => "array{x?: 'a', y: 'b'}",
                    '$e===' => "array{0?: 'a', 1: 'b'}",
                    '$f===' => "array{x: 'a'|'b'}",
                    '$g===' => "non-empty-list<'a'|'b'|'c'>",
                    '$h===' => "array{0?: 'a', 1?: 'b'}",
                ],
            ],
            'splatArrayIntersect' => [
                'code' => '<?php
                    $foo = [
                        [1, 2, 3],
                        [1, 2],
                    ];

                    $bar = array_intersect(... $foo);',
                'assertions' => [
                    '$bar' => 'array<int<0, 2>, int>',
                ],
            ],
            'arrayIntersectIsVariadic' => [
                'code' => '<?php
                    array_intersect([], [], [], [], []);',
                'assertions' => [],
            ],
            'arrayIntersectKeyIsVariadic' => [
                'code' => '<?php
                    array_intersect_key([], [], [], [], []);',
                'assertions' => [],
            ],
            'arrayIntersectKeyNoReturnType' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MissingReturnType
                     */
                    function unknown() {
                        return ["x" => "hello"];
                    }

                    class C {
                        /**
                         * @psalm-suppress MissingReturnType
                         */
                        public static function unknownStatic() {
                            return ["x" => "hello"];
                        }

                        /**
                         * @psalm-suppress MissingReturnType
                         */
                        public static function unknownInstance() {
                            return ["x" => "hello"];
                        }
                    }

                    /**
                     * @psalm-suppress MixedArgument
                     */
                    function sdn(array $s) : void {
                        $r = array_intersect_key(unknown(), array_filter($s));
                        if (empty($r)) {}

                        $r = array_intersect_key(C::unknownStatic(), array_filter($s));
                        if (empty($r)) {}

                        $r = array_intersect_key((new C)->unknownInstance(), array_filter($s));
                        if (empty($r)) {}
                    }',
            ],
            'arrayIntersectAssoc' => [
                'code' => '<?php
                    /**
                     * @var array<string, int> $a
                     * @var array $b
                     * @var array $c
                     */
                    $r = array_intersect_assoc($a, $b, $c);',
                'assertions' => [
                    '$r' => 'array<string, int>',
                ],
            ],
            'arrayReduce' => [
                'code' => '<?php
                    $arr = [2, 3, 4, 5];

                    function multiply (int $carry, int $item) : int {
                        return $carry * $item;
                    }

                    $f2 = function (int $carry, int $item) : int {
                        return $carry * $item;
                    };

                    $direct_closure_result = array_reduce(
                        $arr,
                        function (int $carry, int $item) : int {
                            return $carry * $item;
                        },
                        1
                    );

                    $passed_closure_result = array_reduce(
                        $arr,
                        $f2,
                        1
                    );

                    $function_call_result = array_reduce(
                        $arr,
                        "multiply",
                        1
                    );',
                'assertions' => [
                    '$direct_closure_result' => 'int',
                    '$passed_closure_result' => 'int',
                    '$function_call_result' => 'int',
                ],
            ],
            'arrayReduceInternalSignatureReturn' => [
                'code' => '<?php
                    $result = array_reduce([2, 2], "intdiv", 16);',
                'assertions' => ['$result' => 'int'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayReduceStaticMethods' => [
                'code' => '<?php
                    $arr = [2, 3, 4, 5];

                    class C {
                        public static function multiply (int $carry, int $item) : int {
                            return $carry * $item;
                        }

                        /** @param list<int> $arr */
                        public static function multiplySelf(array $arr): int {
                            return array_reduce($arr, [self::class, "multiply"], 1);
                        }

                        /** @param list<int> $arr */
                        public static function multiplyStatic(array $arr): int {
                            return array_reduce($arr, [static::class, "multiply"], 1);
                        }
                    }

                    $self_call_result = C::multiplySelf($arr);
                    $static_call_result = C::multiplyStatic($arr);',
                'assertions' => [],
            ],
            'arrayReduceMixedReturn' => [
                'code' => '<?php
                    $arr = [2, 3, 4, 5];

                    $direct_closure_result = array_reduce(
                        $arr,
                        function (int $carry, int $item) {
                            return $GLOBALS["boo"];
                        },
                        1
                    );',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType', 'MixedAssignment'],
            ],
            'arraySpliceArray' => [
                'code' => '<?php
                    $a = [1, 2, 3];
                    $c = $a;
                    $b = ["a", "b", "c"];
                    array_splice($a, rand(-10, 0), rand(0, 10), $b);',
                'assertions' => [
                    '$a' => 'non-empty-list<int|string>',
                    '$b' => 'list{string, string, string}',
                    '$c' => 'list{int, int, int}',
                ],
            ],
            'arraySpliceReturn' => [
                'code' => '<?php
                    $d = [1, 2, 3];
                    $e = array_splice($d, -1, 1);',
                'assertions' => [
                    '$e' => 'list<int>',
                ],
            ],
            'arraySpliceReturnKeepsTheTypeOfTheElements' => [
                'code' => '<?php
                    /** @var list<array{id: int}> $shapes */
                    $shapes = [];
                    /** @var array<int, bool> $bools */
                    $bools = [];
                    /** @var non-empty-list<float> $floats */
                    $floats = [1.0];
                    /** @var list<"a"|"b"> $literals */
                    $literals = [];
                    /** @var array<string, int> $named */
                    $named = [];
                    /** @var array<array-key, int> $keys */
                    $keys = [];
                    /** @var list<mixed> $mixed */
                    $mixed = [];

                    /** @var non-empty-array<string, int> $nonEmptyNamed */
                    $nonEmptyNamed = ["a" => 1];
                    $shaped = ["a" => 1, "b" => 2];

                    $a = array_splice($shapes, 0, 1);
                    $b = array_splice($bools, 0, 1);
                    $c = array_splice($floats, 0, 1);
                    $d = array_splice($literals, 0, 1);
                    $e = array_splice($named, 0, 1);
                    $f = array_splice($keys, 0, 1);
                    $g = array_splice($mixed, 0, 1);
                    $h = array_splice($nonEmptyNamed, 5);
                    $i = array_splice($shaped, 1, 0, ["x"]);',
                'assertions' => [
                    '$a===' => 'list<array{id: int}>',
                    '$b===' => 'list<bool>',
                    '$c===' => 'list<float>',
                    '$d===' => 'list<\'a\'|\'b\'>',
                    '$e===' => 'array<string, int>',
                    '$f===' => 'array<array-key, int>',
                    '$g===' => 'list<mixed>',
                    '$h===' => 'array<string, int>',
                    '$i===' => 'array<\'a\'|\'b\', 1|2>',
                ],
            ],
            'arraySpliceReturnRenumbersIntKeysNextToStringKeys' => [
                'code' => '<?php
                    /** @var array{5: int, name: int} $shape */
                    $shape = [5 => 1, "name" => 2];
                    /** @var non-empty-array<int|string, int> $nonEmpty */
                    $nonEmpty = [1];
                    /** @var array{0: int, name: int} $onlyZero */
                    $onlyZero = [1, "name" => 2];

                    $a = array_splice($shape, 0, 1);
                    $b = array_splice($nonEmpty, 5);
                    $c = array_splice($onlyZero, 0, 1);',
                'assertions' => [
                    '$a===' => 'array<\'name\'|int<0, max>, int>',
                    '$b===' => 'array<int<0, max>|string, int>',
                    '$c===' => 'array<\'name\'|0, int>',
                ],
            ],
            'arraySpliceReturnKeepsTemplateKeys' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template T
                     * @param non-empty-array<TKey, T> $arr
                     * @return array<TKey, T>
                     */
                    function takeGenericKey(array $arr): array
                    {
                        $removed = array_splice($arr, 0, 1);
                        /** @psalm-check-type-exact $removed = array<TKey, T> */
                        return $removed;
                    }

                    /**
                     * @template TIntKey of int
                     * @template T
                     * @param non-empty-array<TIntKey, T> $arr
                     * @return list<T>
                     */
                    function takeIntTemplateKey(array $arr): array
                    {
                        $removed = array_splice($arr, 0, 1);
                        /** @psalm-check-type-exact $removed = list<T> */
                        return $removed;
                    }

                    /**
                     * @template TInt of int
                     * @template TIntKey of TInt
                     * @template T
                     * @param non-empty-array<TIntKey, T> $arr
                     * @return list<T>
                     */
                    function takeNestedIntTemplateKey(array $arr): array
                    {
                        $removed = array_splice($arr, 0, 1);
                        /** @psalm-check-type-exact $removed = list<T> */
                        return $removed;
                    }',
            ],
            'arraySpliceReturnIsAcceptedWhereTheElementsAreExpected' => [
                'code' => '<?php
                    /**
                     * @param array[] $body
                     * @return object[]
                     */
                    function sendWebRequest(array $body): array
                    {
                        $result = [];
                        foreach ($body as $item) {
                            $result[] = (object) $item;
                        }
                        return $result;
                    }

                    /**
                     * @param int[] $ids
                     * @return object[]
                     */
                    function fetchListing(array $ids, string $type): array {
                        $fetch = [];
                        foreach ($ids as $id) {
                            $fetch[] = [$type => $id];
                        }

                        $output = [];
                        while (count($fetch)) {
                            $length = min(100, count($fetch));
                            $input = array_splice($fetch, 0, $length);
                            $output = array_merge($output, sendWebRequest($input));
                        }

                        return $output;
                    }',
            ],
            'arraySpliceOtherType' => [
                'code' => '<?php
                    $d = [["red"], ["green"], ["blue"]];
                    array_splice($d, -1, 1, "foo");',
                'assertions' => [
                    '$d' => 'list<list{string}|string>',
                ],
            ],
            'arraySpliceWithNamedArguments' => [
                'code' => '<?php
                    /**
                     * @param list<string> $a
                     * @param list<string> $b
                     * @param list<string> $c
                     */
                    function f(array $a, array $b, array $c): void {
                        array_splice($a, 1, replacement: [7]);
                        /** @psalm-check-type-exact $a = non-empty-list<7|string> */
                        array_splice($b, length: 1, replacement: [7], offset: 0);
                        /** @psalm-check-type-exact $b = non-empty-list<7|string> */
                        array_splice($c, length: 1, offset: 0);
                        /** @psalm-check-type-exact $c = list<string> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arraySpliceToTheEndLeavesAnEmptyArray' => [
                'code' => '<?php
                    /** @param list<string> $a */
                    function f(array $a): void {
                        array_splice($a, 0, null);
                        /** @psalm-check-type-exact $a = array<never, never> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arraySpliceOfATemplateUsesItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of list<int>
                     * @template R of list<string>
                     * @param T $a
                     * @param list<int> $b
                     * @param R $replacement
                     */
                    function f(array $a, array $b, array $replacement): void {
                        array_splice($a, 0, 1);
                        /** @psalm-check-type-exact $a = list<int> */
                        array_splice($b, 0, 1, $replacement);
                        /** @psalm-check-type-exact $b = list<int|string> */
                    }',
            ],
            'arraySpliceThatKeepsAnItemLeavesANonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @param non-empty-list<int> $b
                     * @param non-empty-list<int> $c
                     * @param list<string> $replacement
                     */
                    function f(array $a, array $b, array $c, array $replacement): void {
                        array_splice($a, 1);
                        /** @psalm-check-type-exact $a = non-empty-list<int> */
                        array_splice($b, -1, 0, $replacement);
                        /** @psalm-check-type-exact $b = non-empty-list<int|string> */
                        array_splice($c, 0, 1, $replacement);
                        /** @psalm-check-type-exact $c = list<int|string> */
                    }',
            ],
            'arraySpliceOfANullLengthRemovesNothingBeforePhp8' => [
                'code' => '<?php
                    function f(): void {
                        $a = [1, 2];
                        array_splice($a, 0, null);
                        /** @psalm-check-type-exact $a = list<1|2> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['NullArgument'],
                'php_version' => '7.4',
            ],
            'arraySpliceWithUnpackedArgumentsMayLeaveItems' => [
                'code' => '<?php
                    /**
                     * @param array{1: int} $length
                     * @param list<list<int>> $replacement
                     */
                    function f(array $length, array $replacement): void {
                        $a = ["x", "y"];
                        array_splice($a, 0, ...$length);
                        /** @psalm-check-type-exact $a = list<"x"|"y"> */
                        $b = ["x", "y"];
                        array_splice($b, 0, 1, ...$replacement);
                        /** @psalm-check-type-exact $b = list<"x"|"y"|int> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arraySpliceOfALengthThatMayBeAnyStringMayLeaveItems' => [
                'code' => '<?php
                    $a = [1, 2];
                    /** @var 5|numeric-string $length */
                    $length = 5;
                    array_splice($a, 0, $length);',
                'assertions' => [
                    '$a===' => 'list<1|2>',
                ],
                'ignored_issues' => ['InvalidScalarArgument', 'PossiblyInvalidArgument'],
            ],
            'arraySpliceWithANullReplacementCanLeaveNoItem' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        array_splice($a, 0, 1, null);
                        /** @psalm-check-type-exact $a = list<int> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['NullArgument'],
            ],
            'arraySpliceRenumbersTheIntKeysOfAListAfterAnUnset' => [
                'code' => '<?php
                    /** @param list<string> $a */
                    function f(array $a, int $i): void {
                        unset($a[$i]);
                        array_splice($a, 0, 0, "z");
                        /** @psalm-check-type-exact $a = list<string> */
                    }',
            ],
            'arraySpliceDoesNotKeepTheKeysOfTheReplacement' => [
                'code' => '<?php
                    /**
                     * @param list<string> $a
                     * @param list<string> $c
                     * @param array<string, string> $named
                     * @param array<string, int> $b
                     */
                    function f(array $a, array $c, array $named, array $b): void {
                        array_splice($a, 0, 0, ["k" => "z"]);
                        array_splice($c, 0, 0, $named);
                        array_splice($b, 0, 0, ["k" => 1]);
                        /** @psalm-check-type-exact $a = non-empty-list<string> */
                        /** @psalm-check-type-exact $c = list<string> */
                        /** @psalm-check-type-exact $b = non-empty-array<int<0, max>|string, int> */
                    }',
            ],
            'arraySpliceDoesNotKeepTheClassStringKeysOfTheReplacement' => [
                'code' => '<?php
                    class Foo {}

                    /** @param list<Foo|int> $list */
                    function takesList(array $list): void {}

                    /**
                     * @param list<int> $list
                     * @param class-string-map<T as Foo, T> $map
                     */
                    function f(array $list, array $map): void {
                        array_splice($list, 1, 0, $map);
                        takesList($list);
                        /** @psalm-check-type-exact $list = list<Foo|int> */
                    }',
            ],
            'classStringMapWithObjectBound' => [
                'code' => '<?php
                    final class Direct {
                        /** @param class-string-map<V as object, V> $e */
                        public function m(array $e): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'arrayPushUnpackedIntersectionWithATraversable' => [
                'code' => '<?php
                    interface Named {}

                    /**
                     * @param Named&Traversable<int, string> $named
                     * @return list<string>
                     */
                    function push(object $named): array {
                        $list = [];
                        array_push($list, ...$named);

                        return $list;
                    }',
            ],
            'arrayPushUnpackedIntersectionWithATemplateBoundToAUnion' => [
                'code' => '<?php
                    interface Named {}

                    /** @extends Traversable<int, string> */
                    interface Strings extends Traversable {}

                    /** @extends Traversable<int, float> */
                    interface Floats extends Traversable {}

                    /**
                     * @template T of Strings|Floats
                     * @param Traversable&T $values
                     */
                    function push(object $values): void {
                        $list = [];
                        array_push($list, ...$values);
                        /** @psalm-check-type-exact $list = list<float|string> */
                    }',
            ],
            'arraySpliceOfTwoClassStringMapsKeepsOnlyTheirBounds' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    /**
                     * @param list<int> $list
                     * @param class-string-map<T of Foo, T> $foos
                     * @param class-string-map<U of Bar, U> $bars
                     */
                    function f(array $list, array $foos, array $bars): void {
                        array_splice($list, 1, 0, $foos);
                        array_splice($list, 0, 0, $bars);
                        /** @psalm-check-type-exact $list = list<Bar|Foo|int> */
                    }',
            ],
            'arraySpliceAndShiftKeepWhatTheyKnow' => [
                'code' => '<?php
                    final class Foo {}

                    /**
                     * @param list<object> $objects
                     * @param class-string-map<T of Foo, T> $map
                     * @param array<int, string> $counted
                     */
                    function f(array $objects, array $map, array $counted): void {
                        array_splice($objects, 0, 0, $map);
                        $named = ["old" => 1];
                        array_splice($named, 0, 1, ["new" => 2]);
                        /** @psalm-check-type-exact $named = non-empty-array<\'old\'|int<0, max>, 1|2> */
                        if (count($counted) === 3) {
                            array_shift($counted);
                            /** @psalm-check-type-exact $counted = list{string, string} */
                        }
                    }',
            ],
            'arrayShiftAndUnshiftRenumberTheIntKeys' => [
                'code' => '<?php
                    /**
                     * @param list<string> $a
                     * @param list<string> $b
                     * @param array{1: string, 5: int} $c
                     * @param list<string> $d
                     * @param array<string, int> $e
                     */
                    function f(array $a, array $b, array $c, array $d, array $e, int $i): void {
                        unset($a[$i], $b[$i], $d[$i]);
                        array_shift($a);
                        array_unshift($b, "x");
                        array_shift($c);
                        array_pop($d);
                        array_shift($e);
                        /** @psalm-check-type-exact $a = list<string> */
                        /** @psalm-check-type-exact $b = non-empty-list<string> */
                        /** @psalm-check-type-exact $c = list<int|string> */
                        /** @psalm-check-type-exact $d = array<int<0, max>, string> */
                        /** @psalm-check-type-exact $e = array<string, int> */
                    }',
            ],
            'arrayShiftUnshiftAndSpliceRenumberTheIntKeysAmongStringKeys' => [
                'code' => '<?php
                    /** @param array{0: int, k: int} $zero */
                    function f(array $zero): void {
                        $a = $b = $c = ["k" => 1, 5 => 2];
                        array_shift($a);
                        array_unshift($b, 3);
                        array_splice($c, 0, 1);
                        array_shift($zero);
                        /** @psalm-check-type-exact $a = array<\'k\'|int<0, max>, 1|2> */
                        /** @psalm-check-type-exact $b = array{k: 1, ...<int<0, max>, 2|3>} */
                        /** @psalm-check-type-exact $c = array<\'k\'|int<0, max>, 1|2> */
                        /** @psalm-check-type-exact $zero = array<\'k\'|0, int> */
                    }',
            ],
            'arrayShiftRenumbersTheIntKeysOfAnItem' => [
                'code' => '<?php
                    /** @param array{k: array<int, string>} $a */
                    function f(array $a): void {
                        array_shift($a["k"]);
                        /** @psalm-check-type-exact $a = array{k: list<string>} */
                    }',
            ],
            'arraySpliceOffsetNotRepresentableAsIntIsNotZero' => [
                'code' => '<?php
                    /** @param list<int> $d */
                    function f(array $d): void {
                        array_splice($d, "1e999");
                        /** @psalm-check-type-exact $d = list<int> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidScalarArgument'],
            ],
            'arraySpliceRefWithoutReplacement' => [
                'code' => '<?php
                    $d = [1,2];
                    $o = 0;
                    array_splice($d, $o, 1);',
                'assertions' => [
                    '$d' => 'list<int>',
                ],
            ],
            'arraySpliceStringKeyedRefWithoutReplacementCanBeLeftEmpty' => [
                'code' => '<?php
                    /** @var non-empty-array<string, int> $d */
                    $d = ["a" => 1];
                    $o = 0;
                    array_splice($d, $o, 1);',
                'assertions' => [
                    '$d===' => 'array<string, int>',
                ],
            ],
            'arraySpliceEmptyRefWithoutReplacement' => [
                'code' => '<?php
                    $a = array( "hello" );
                    $_b = array_splice( $a, 0, 1 );',
                'assertions' => [
                    '$a' => 'array<never, never>',
                ],
            ],
            'arraySpliceEmptyRefWithEmptyReplacement' => [
                'code' => '<?php
                    $a = array( "hello" );
                    $_b = array_splice( $a, 0, 1, [] );',
                'assertions' => [
                    '$a' => 'array<never, never>',
                ],
            ],
            'arraySpliceWithBothMultipleLiterals' => [
                'code' => '<?php
                    $a = array( "hello" );
                    /** @var 1|2|0 **/
                    $b = 1;
                    /** @var 4|5 **/
                    $c = 4;
                    $_d = array_splice( $a, $b, $c );',
                'assertions' => [
                    '$a' => 'list<string>',
                ],
            ],
            'arraySpliceWithLengthMultipleLiterals' => [
                'code' => '<?php
                    $a = array( "hello", "world" );
                    $b = 0;
                    /** @var 2|3 **/
                    $c = 3;
                    array_splice( $a, $b, $c );',
                'assertions' => [
                    '$a' => 'array<never, never>',
                ],
            ],
            'arraySpliceWithLengthMultipleLiteralsIntersect' => [
                'code' => '<?php
                    $a = array( "hello", "world", "world" );
                    $b = 0;
                    /** @var 2|6 **/
                    $c = 3;
                    array_splice( $a, $b, $c );',
                'assertions' => [
                    '$a' => 'list<string>',
                ],
            ],
            'arraySpliceWithLengthZeroOrFive' => [
                'code' => '<?php
                    $a = [1, 2, 3];
                    /** @var 0|5 $length */
                    $length = 0;
                    array_splice($a, 0, $length);',
                'assertions' => [
                    '$a===' => 'list<1|2|3>',
                ],
            ],
            'arraySpliceWithLengthZeroOrFiveAndEmptyReplacement' => [
                'code' => '<?php
                    $a = [1, 2, 3];
                    /** @var 0|5 $length */
                    $length = 0;
                    array_splice($a, 0, $length, []);',
                'assertions' => [
                    '$a===' => 'list<1|2|3>',
                ],
            ],
            'ksortPreserveShape' => [
                'code' => '<?php
                    $a = ["a" => 3, "b" => 4];
                    ksort($a);
                    acceptsAShape($a);

                    /**
                     * @param array{a:int,b:int} $a
                     */
                    function acceptsAShape(array $a): void {}',
            ],
            'arraySlicePreserveKeys' => [
                'code' => '<?php
                    $a = ["a" => 1, "b" => 2, "c" => 3];
                    $b = array_slice($a, 1, 2, true);
                    $c = array_slice($a, 1, 2, false);
                    $d = array_slice($a, 1, 2);',
                'assertions' => [
                    '$b' => 'array<string, int>',
                    '$c' => 'array<string, int>',
                    '$d' => 'array<string, int>',
                ],
            ],
            'arraySliceDontPreserveIntKeys' => [
                'code' => '<?php
                    $a = [1 => "a", 4 => "b", 3 => "c"];
                    $b = array_slice($a, 1, 2, true);
                    $c = array_slice($a, 1, 2, false);
                    $d = array_slice($a, 1, 2);',
                'assertions' => [
                    '$b' => 'array<int, string>',
                    '$c' => 'list<string>',
                    '$d' => 'list<string>',
                ],
            ],
            'arraySliceRenumbersIntKeysNextToStringKeys' => [
                'code' => '<?php
                    /**
                     * @param array<non-empty-string|positive-int, string> $a
                     * @param array<non-empty-string|int<-5, 5>, string> $by_offset
                     */
                    function f(array $a, array $by_offset, bool $preserve): void {
                        $b = array_slice($a, 1);
                        /** @psalm-check-type-exact $b = array<int<0, max>|non-empty-string, string> */;
                        $c = array_slice($a, 1, null, true);
                        /** @psalm-check-type-exact $c = array<int<1, max>|non-empty-string, string> */;
                        $d = array_slice($by_offset, 1, null, $preserve);
                        /** @psalm-check-type-exact $d = array<int<-5, max>|non-empty-string, string> */;
                    }

                    /** @param array{name: string, 5: string} $row */
                    function g(array $row): string {
                        return array_slice($row, 0)[0];
                    }

                    $e = array_slice(["a" => 1, 5 => 2, 6 => 3], 1);',
                'assertions' => [
                    '$e===' => "array<'a'|int<0, max>, 1|2|3>",
                ],
            ],
            'arraySliceNamedPreserveKeys' => [
                'code' => '<?php
                    $a = [1 => "a", 4 => "b", 3 => "c"];
                    $b = array_slice($a, 1, preserve_keys: true);
                    $c = array_slice($a, 1, preserve_keys: false);
                    $d = array_slice(offset: 1, array: $a, preserve_keys: true);',
                'assertions' => [
                    '$b' => 'array<int, string>',
                    '$c' => 'list<string>',
                    '$d' => 'array<int, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arraySliceUnpackedArguments' => [
                'code' => '<?php
                    /** @var array<int, string> $a */
                    $a = [];
                    /** @var list<int> $rest */
                    $rest = [];
                    $b = array_slice($a, ...$rest);
                    $c = array_slice($a, ...$rest, preserve_keys: true);',
                'assertions' => [
                    '$b' => 'list<string>',
                    '$c' => 'array<int, string>',
                ],
                'ignored_issues' => ['InvalidScalarArgument'],
                'php_version' => '8.1',
            ],
            'arraySliceOfListShape' => [
                'code' => '<?php
                    $l = ["a", "b", "c"];
                    $tail = array_slice($l, 1);
                    $head = array_slice($l, 0, 2);
                    $null_length = array_slice($l, 1, null);
                    $last = array_slice($l, -1);
                    $without_last = array_slice($l, 0, -1);
                    $before_start = array_slice($l, -5, 1);
                    $too_long = array_slice($l, 2, 5);
                    $past_end = array_slice($l, 3);
                    $no_length = array_slice($l, 1, 0);',
                'assertions' => [
                    '$tail===' => "list{'b', 'c'}",
                    '$head===' => "list{'a', 'b'}",
                    '$null_length===' => "list{'b', 'c'}",
                    '$last===' => "list{'c'}",
                    '$without_last===' => "list{'a', 'b'}",
                    '$before_start===' => "list{'a'}",
                    '$too_long===' => "list{'c'}",
                    '$past_end===' => 'array<never, never>',
                    '$no_length===' => 'array<never, never>',
                ],
            ],
            'arraySliceOfListShapePreservingKeys' => [
                'code' => '<?php
                    function takesBool(bool $preserve): void {
                        $l = ["a", "b", "c"];
                        $tail = array_slice($l, 1, null, true);
                        /** @psalm-check-type-exact $tail = array{1: "b", 2: "c"} */;
                        $head = array_slice($l, 0, 2, true);
                        /** @psalm-check-type-exact $head = list{"a", "b"} */;
                        $maybe_tail = array_slice($l, 1, null, $preserve);
                        /** @psalm-check-type-exact $maybe_tail = array<int<0, 2>, "a"|"b"|"c"> */;
                        $maybe_head = array_slice($l, 0, 2, $preserve);
                        /** @psalm-check-type-exact $maybe_head = list{"a", "b"} */;
                    }',
            ],
            'arraySliceOfListShapeNamedArguments' => [
                'code' => '<?php
                    $l = ["a", "b", "c"];
                    $a = array_slice(length: 1, offset: 1, array: $l);
                    $b = array_slice($l, 1, preserve_keys: true);',
                'assertions' => [
                    '$a===' => "list{'b'}",
                    '$b===' => "array{1: 'b', 2: 'c'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arraySliceOfListShapeWithOptionalElements' => [
                'code' => '<?php
                    /** @param list{0: int, 1?: string, 2?: bool} $l */
                    function f(array $l): void {
                        $tail = array_slice($l, 1);
                        /** @psalm-check-type-exact $tail = list{0?: string, 1?: bool} */;
                        $head = array_slice($l, 0, 2);
                        /** @psalm-check-type-exact $head = list{0: int, 1?: string} */;
                        $last = array_slice($l, -1);
                        /** @psalm-check-type-exact $last = list<bool|int|string> */;
                        $without_last = array_slice($l, 0, -1);
                        /** @psalm-check-type-exact $without_last = list<bool|int|string> */;
                    }',
            ],
            'arraySliceOfUnsealedListShape' => [
                'code' => '<?php
                    /** @param list{int, string, ...<bool>} $l */
                    function f(array $l): void {
                        $tail = array_slice($l, 1);
                        /** @psalm-check-type-exact $tail = list{string, ...<bool>} */;
                        $head = array_slice($l, 0, 2);
                        /** @psalm-check-type-exact $head = list{int, string} */;
                        $longer = array_slice($l, 1, 2);
                        /** @psalm-check-type-exact $longer = list{string, ...<bool>} */;
                        $rest = array_slice($l, 2);
                        /** @psalm-check-type-exact $rest = list<bool> */;
                        $rest_with_keys = array_slice($l, 2, null, true);
                        /** @psalm-check-type-exact $rest_with_keys = array<int<0, max>, bool> */;
                        $last = array_slice($l, -1);
                        /** @psalm-check-type-exact $last = list<bool|int|string> */;
                    }',
            ],
            'arraySliceOfGenericList' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @param non-empty-list<int> $n
                     */
                    function f(array $l, array $n): void {
                        $a = array_slice($l, 0, 2);
                        /** @psalm-check-type-exact $a = list<int> */;
                        $b = array_slice($n, 1);
                        /** @psalm-check-type-exact $b = list<int> */;
                        $c = array_slice($n, 0, 2);
                        /** @psalm-check-type-exact $c = non-empty-list<int> */;
                        $d = array_slice($n, 0, -1);
                        /** @psalm-check-type-exact $d = list<int> */;
                    }',
            ],
            'arraySliceOfUnionOfListShapes' => [
                'code' => '<?php
                    /** @param list{"a", int}|list{"b", string, bool} $l */
                    function f(array $l): void {
                        $last = array_slice($l, -1);
                        /** @psalm-check-type-exact $last = list{bool|int} */;
                    }',
            ],
            'arraySliceOfTemplatedListShapes' => [
                'code' => '<?php
                    /**
                     * @template T of list{int, string}
                     * @param T|list{bool, float} $l
                     */
                    function f(array $l): void {
                        $tail = array_slice($l, 1);
                        /** @psalm-check-type-exact $tail = list{float|string} */;
                    }',
            ],
            'arraySliceOfListShapeOrNotAnArray' => [
                'code' => '<?php
                    /** @param list{int, string}|false $l */
                    function f(array|false $l): void {
                        $tail = array_slice($l, 1);
                        /** @psalm-check-type-exact $tail = list{string} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyFalseArgument'],
                'php_version' => '8.0',
            ],
            'arraySliceOfListShapeWithUnknownOffsetOrLength' => [
                'code' => '<?php
                    /** @param list<int> $rest */
                    function f(int $i, ?int $length, array $rest): void {
                        $l = ["a", "b"];
                        $a = array_slice($l, $i);
                        /** @psalm-check-type-exact $a = list<"a"|"b"> */;
                        $b = array_slice($l, 1, $i);
                        /** @psalm-check-type-exact $b = list<"a"|"b"> */;
                        $c = array_slice($l, 1, $length);
                        /** @psalm-check-type-exact $c = list<"a"|"b"> */;
                        $d = array_slice($l, 1, ...$rest);
                        /** @psalm-check-type-exact $d = list<"a"|"b"> */;
                        $e = array_slice($l, 1, null, ...$rest);
                        /** @psalm-check-type-exact $e = list<"a"|"b"> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidScalarArgument'],
            ],
            'arraySliceOfShapeDoesNotRelyOnTheOrderOfItsKeys' => [
                'code' => '<?php
                    $a = ["b" => 1, "a" => "x"];
                    ksort($a);
                    $b = array_slice($a, 0, 1);',
                'assertions' => [
                    '$b===' => "array<'a'|'b', 'x'|1>",
                ],
            ],
            'arraySliceOfListShapeInLoop' => [
                'code' => '<?php
                    $queue = ["a", "b", "c"];
                    $seen = [];
                    while ($queue) {
                        $seen[] = $queue[0];
                        $queue = array_slice($queue, 1);
                        if (rand(0, 1)) {
                            $queue[] = "d";
                        }
                    }',
                'assertions' => [
                    '$seen' => 'non-empty-list<string>',
                ],
            ],
            'arrayReverseAndSpliceInConditionImpossibleInTheFirstPassOfALoop' => [
                'code' => '<?php
                    /**
                     * @param list<int> $ns
                     * @return list<int>
                     */
                    function reversed(array $ns): array {
                        $k = [];
                        foreach ($ns as $n) {
                            $k = array_merge($k, [$n]);
                            if (count($k) > 2) {
                                $k = array_reverse($k);
                            }
                        }
                        return $k;
                    }

                    /**
                     * @param list<int> $ns
                     * @return list<int>
                     */
                    function spliced(array $ns): array {
                        $k = [];
                        foreach ($ns as $n) {
                            $k = array_merge($k, [$n]);
                            if (count($k) > 2) {
                                $k = array_splice($k, 0, 2);
                            }
                        }
                        return $k;
                    }

                    /**
                     * @param list<int> $ns
                     * @return list<int>
                     */
                    function splicedInPlace(array $ns): array {
                        $k = [];
                        foreach ($ns as $n) {
                            $k = array_merge($k, [$n]);
                            if (count($k) > 2) {
                                array_splice($k, 0, 2);
                            }
                        }
                        return $k;
                    }

                    /**
                     * @param list<int> $ns
                     * @return list<int>
                     */
                    function splicedWithReplacement(array $ns): array {
                        $k = [];
                        foreach ($ns as $n) {
                            $k = array_merge($k, [$n]);
                            if (count($k) > 2) {
                                array_splice($k, 0, 2, [$n]);
                            }
                        }
                        return $k;
                    }',
            ],
            'arraySliceInConditionImpossibleInTheFirstPassOfALoop' => [
                'code' => '<?php
                    /**
                     * @param list<int> $ns
                     * @return list<int>
                     */
                    function lastThree(array $ns): array {
                        $k = [0];
                        foreach ($ns as $n) {
                            $k = [...array_slice($k, 0, 5), $n];
                            if (count($k) > 3) {
                                $k = array_slice($k, 1);
                            }
                        }
                        return $k;
                    }

                    /**
                     * @param list<int> $ns
                     * @return list<int>
                     */
                    function lastTwo(array $ns): array {
                        $k = [];
                        foreach ($ns as $n) {
                            $k = array_merge($k, [$n]);
                            if (count($k) > 2) {
                                $k = array_slice($k, 1);
                            }
                        }
                        return $k;
                    }',
            ],
            'arrayReversePreserveNonEmptiness' => [
                'code' => '<?php
                    /** @param string[] $arr */
                    function getOrderings(array $arr): int {
                        if ($arr) {
                            $next = null;
                            foreach (array_reverse($arr) as $v) {
                                $next = 1;
                            }
                            return $next;
                        }

                        return 2;
                    }',
            ],
            'inferArrayMapReturnType' => [
                'code' => '<?php
                    /** @return array<string> */
                    function Foo(DateTime ...$dateTimes) : array {
                        return array_map(
                            function ($dateTime) {
                                return ($dateTime->format("c"));
                            },
                            $dateTimes
                        );
                    }',
            ],
            'inferArrayMapArrowFunctionReturnType' => [
                'code' => '<?php
                    /** @return array<string> */
                    function Foo(DateTime ...$dateTimes) : array {
                        return array_map(
                            fn ($dateTime) => ($dateTime->format("c")),
                            $dateTimes
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayPad' => [
                'code' => '<?php
                    $a = array_pad(["foo" => 1, "bar" => 2], 10, 123);
                    $b = array_pad(["a", "b", "c"], 10, "x");
                    /** @var list<int> $list */
                    $c = array_pad($list, 10, 0);
                    /** @var array<string, string> $array */
                    $d = array_pad($array, 10, "");',
                'assertions' => [
                    '$a' => 'non-empty-array<int|string, int>',
                    '$b' => 'list{string, string, string, string, string, string, string, string, string, string}',
                    '$c' => 'list{int, int, int, int, int, int, int, int, int, int, ...<int>}',
                    '$d' => 'non-empty-array<int|string, string>',
                ],
            ],
            'arrayPadDynamicSize' => [
                'code' => '<?php
                    function getSize(): int { return random_int(1, 10); }

                    $a = array_pad(["foo" => 1, "bar" => 2], getSize(), 123);
                    $b = array_pad(["a", "b", "c"], getSize(), "x");
                    /** @var list<int> $list */
                    $c = array_pad($list, getSize(), 0);
                    /** @var array<string, string> $array */
                    $d = array_pad($array, getSize(), "");',
                'assertions' => [
                    '$a' => 'array<int|string, int>',
                    '$b' => 'list<string>',
                    '$c' => 'list<int>',
                    '$d' => 'array<int|string, string>',
                ],
            ],
            'arrayPadZeroSize' => [
                'code' => '<?php
                    /** @var array $arr */
                    $result = array_pad($arr, 0, null);',
                'assertions' => [
                    '$result' => 'array<array-key, mixed|null>',
                ],
            ],
            'arrayPadTypeCombination' => [
                'code' => '<?php
                    $a = array_pad(["foo" => 1, "bar" => "two"], 5, false);
                    $b = array_pad(["a", 2, 3.14], 5, null);
                    /** @var list<string|bool> $list */
                    $c = array_pad($list, 5, 0);
                    /** @var array<string, string> $array */
                    $d = array_pad($array, 5, null);',
                'assertions' => [
                    '$a' => 'non-empty-array<int|string, false|int|string>',
                    '$b' => 'list{string, int, float, null, null}',
                    '$c' => 'list{bool|int|string, bool|int|string, bool|int|string, bool|int|string, bool|int|string, ...<bool|string>}',
                    '$d' => 'non-empty-array<int|string, null|string>',
                ],
            ],
            'arrayPadMixed' => [
                'code' => '<?php
                    /** @var array{foo: mixed, bar: mixed} $arr */
                    $a = array_pad($arr, 5, null);
                    /** @var mixed $mixed */
                    $b = array_pad([$mixed, $mixed], 5, null);
                    /** @var list $list */
                    $c = array_pad($list, 5, null);
                    /** @var mixed[] $array */
                    $d = array_pad($array, 5, null);',
                'assertions' => [
                    '$a' => 'non-empty-array<int|string, mixed|null>',
                    '$b' => 'list{mixed, mixed, null, null, null}',
                    '$c' => 'list{mixed|null, mixed|null, mixed|null, mixed|null, mixed|null, ...<mixed>}',
                    '$d' => 'non-empty-array<array-key, mixed|null>',
                ],
            ],
            'arrayPadListToALiteralLength' => [
                'code' => '<?php
                    /** @var string $foo */
                    $foo = "1:2";
                    [$a, $b] = array_pad(explode(":", $foo), 2, null);
                    /** @var list<string> $list */
                    $list = [];
                    $prepended = array_pad($list, -2, 0);
                    /** @var list{0: int, 1?: int} $shape */
                    $shape = [1];
                    $padded = array_pad($shape, 3, null);
                    $prependedShape = array_pad($shape, -3, null);
                    $prependedLiteral = array_pad(["a", "b"], -3, null);
                    $unchanged = array_pad(["a", "b"], 2, null);',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'null|string',
                    '$prepended===' => 'list{0|string, 0|string, ...<string>}',
                    '$padded===' => 'list{int, int|null, null}',
                    '$prependedShape===' => 'list{null, int|null, int}',
                    '$prependedLiteral===' => "list{null, 'a', 'b'}",
                    '$unchanged===' => "list{'a', 'b'}",
                ],
            ],
            'arrayPadFallback' => [
                'code' => '<?php
                    /**
                     * @var mixed $mixed
                     * @psalm-suppress MixedArgument
                     */
                    $result = array_pad($mixed, $mixed, $mixed);',
                'assertions' => [
                    '$result' => 'array<array-key, mixed>',
                ],
            ],
            'arrayPadOfAnArrayThatMayBeFalse' => [
                'code' => '<?php
                    /** @var list<string>|false $lines */
                    $a = array_pad($lines, 10, "");
                    $b = array_pad($lines, 2, null);',
                'assertions' => [
                    '$a===' => 'list{string, string, string, string, string, string, string, string, string, string, ...<string>}',
                    '$b===' => 'list{null|string, null|string, ...<string>}',
                ],
                'ignored_issues' => ['PossiblyFalseArgument'],
            ],
            'arrayPadOfAnAccumulatorInALoop' => [
                'code' => '<?php
                    /** @param list<list<int>> $rows */
                    function pad(array $rows): void {
                        $r = null;
                        foreach ($rows as $row) {
                            $r = $r === null ? $row : array_pad($r, 10, 0);
                        }
                        /** @psalm-check-type-exact $r = list<int>|null */;
                    }',
            ],
            'arrayPadOfANeverLengthForAShape' => [
                'code' => '<?php
                    /** @param list<list{1, 2}> $lengths */
                    function padToLength(array $lengths): void {
                        $r = null;
                        foreach ($lengths as $next) {
                            $r = $r === null ? $next : array_pad([1, 2], $r[0], 0);
                        }
                        /** @psalm-check-type-exact $r = list{1, 2}|null */;
                    }',
            ],
            'arrayPadOfANeverValueForAShape' => [
                'code' => '<?php
                    function padWithValue(bool $skip, string $value): void {
                        /** @var never $value */
                        $r = $skip ? ["fallback"] : array_pad(["a", "b"], 1, $value);
                        /** @psalm-check-type-exact $r = list{\'fallback\'} */;
                    }',
            ],
            'arrayChunk' => [
                'code' => '<?php
                    /** @var array{a: int, b: int, c: int, d: int} $arr */
                    $a = array_chunk($arr, 2);
                    /** @var list<string> $list */
                    $b = array_chunk($list, 2);
                    /** @var array<string, float> $arr */
                    $c = array_chunk($arr, 2);
                    ',
                'assertions' => [
                    '$a' => 'non-empty-list<non-empty-list<int>>',
                    '$b' => 'list<non-empty-list<string>>',
                    '$c' => 'list<non-empty-list<float>>',
                ],
            ],
            'arrayChunkOfANonEmptyArrayIsANonEmptyList' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $nonEmptyList
                     * @param non-empty-array<string, int> $nonEmptyArray
                     * @param array{a: int, b?: int} $shape
                     * @param array{a?: int} $optionalShape
                     * @param list<int> $list
                     * @param array<string, int> $array
                     */
                    function f(array $nonEmptyList, array $nonEmptyArray, array $shape, array $optionalShape, array $list, array $array): void {
                        $a = array_chunk($nonEmptyList, 2);
                        $b = array_chunk($nonEmptyArray, 2, true);
                        $c = array_chunk($shape, 2);
                        $d = array_chunk($optionalShape, 2);
                        $e = array_chunk($list, 2);
                        $g = array_chunk($array, 2, true);
                        /** @psalm-check-type-exact $a = non-empty-list<non-empty-list<int>> */;
                        /** @psalm-check-type-exact $b = non-empty-list<non-empty-array<string, int>> */;
                        /** @psalm-check-type-exact $c = non-empty-list<non-empty-list<int>> */;
                        /** @psalm-check-type-exact $d = list<non-empty-list<int>> */;
                        /** @psalm-check-type-exact $e = list<non-empty-list<int>> */;
                        /** @psalm-check-type-exact $g = list<non-empty-array<string, int>> */;
                    }',
            ],
            'arrayChunkOfAnArrayThatMayBeFalseOrNull' => [
                'code' => '<?php
                    /** @var list<string>|false $lines */
                    $a = array_chunk($lines, 2);
                    /** @var non-empty-array<string, int>|null $map */
                    $b = array_chunk($map, 2, true);',
                'assertions' => [
                    '$a===' => 'list<non-empty-list<string>>',
                    '$b===' => 'non-empty-list<non-empty-array<string, int>>',
                ],
                'ignored_issues' => ['PossiblyFalseArgument', 'PossiblyNullArgument'],
            ],
            'arrayChunkPreservedKeys' => [
                'code' => '<?php
                    /** @var array{a: int, b: int, c: int, d: int} $arr */
                    $a = array_chunk($arr, 2, true);
                    /** @var list<string> $list */
                    $b = array_chunk($list, 2, true);
                    /** @var array<string, float> $arr */
                    $c = array_chunk($arr, 2, true);',
                'assertions' => [
                    '$a' => 'non-empty-list<non-empty-array<string, int>>',
                    '$b' => 'list<non-empty-array<int<0, max>, string>>',
                    '$c' => 'list<non-empty-array<string, float>>',
                ],
            ],
            'arrayChunkPreservedKeysExplicitFalse' => [
                'code' => '<?php
                    /** @var array<string, string> $arr */
                    $result = array_chunk($arr, 2, false);',
                'assertions' => [
                    '$result' => 'list<non-empty-list<string>>',
                ],
            ],
            'arrayChunkPreserveKeysBool' => [
                'code' => '<?php
                    /** @var array<string, float> $arr */
                    $result = array_chunk($arr, 2, (bool) rand(0, 1));
                    /** @var list<string> $list */
                    $listResult = array_chunk($list, 2, (bool) rand(0, 1));',
                'assertions' => [
                    '$result' => 'list<non-empty-array<int<0, max>|string, float>>',
                    '$listResult' => 'list<non-empty-array<int<0, max>, string>>',
                ],
            ],
            'arrayChunkPreserveKeysAlwaysTrueTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKeep of true
                     * @param array<string, int> $arr
                     * @param TKeep $keep
                     */
                    function chunker(array $arr, bool $keep): array {
                        return array_chunk($arr, 2, $keep);
                    }

                    /**
                     * @template TKeep of true
                     * @param array<string, int> $arr
                     * @param TKeep $keep
                     */
                    function chunkerResult(array $arr, bool $keep): void {
                        $result = array_chunk($arr, 2, $keep);
                        /** @psalm-check-type-exact $result = list<non-empty-array<string, int>> */
                    }',
            ],
            'arrayChunkMixed' => [
                'code' => '<?php
                    /** @var array{a: mixed, b: mixed, c: mixed} $arr */
                    $a = array_chunk($arr, 2);
                    /** @var list<mixed> $list */
                    $b = array_chunk($list, 2);
                    /** @var mixed[] $arr */
                    $c = array_chunk($arr, 2);',
                'assertions' => [
                    '$a' => 'non-empty-list<non-empty-list<mixed>>',
                    '$b' => 'list<non-empty-list<mixed>>',
                    '$c' => 'list<non-empty-list<mixed>>',
                ],
            ],
            'arrayChunkFallback' => [
                'code' => '<?php
                    /**
                     * @var mixed $mixed
                     * @psalm-suppress MixedArgument
                     */
                    $result = array_chunk($mixed, $mixed, $mixed);',
                'assertions' => [
                    '$result' => 'list<array<array-key, mixed>>',
                ],
            ],
            'arrayMapPreserveNonEmptiness' => [
                'code' => '<?php
                    /**
                     * @psalm-param non-empty-list<string> $strings
                     * @psalm-return non-empty-list<int>
                     */
                    function foo(array $strings): array {
                        return array_map("intval", $strings);
                    }',
            ],
            'arrayMapZipOfStrSplit' => [
                'code' => '<?php
                    /**
                     * @return array<int, array{?string,?string}>
                     */
                    function getCharPairs(string $line) : array {
                        $chars = str_split($line);
                        return array_map(
                            null,
                            $chars,
                            array_slice($chars, 1)
                        );
                    }',
            ],
            'arrayFillKeysOfNonEmptyKeysIsNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<string> $list
                     * @param non-empty-array<int, int> $array
                     * @param list<string> $maybeEmpty
                     * @param array<string> $any
                     */
                    function f(array $list, array $array, array $maybeEmpty, array $any): void {
                        $a = array_fill_keys($list, 0);
                        $b = array_fill_keys($array, true);
                        $c = array_fill_keys($maybeEmpty, 0);
                        $d = array_fill_keys($any, 0);
                        /** @psalm-check-type-exact $a = non-empty-array<string, 0> */;
                        /** @psalm-check-type-exact $b = non-empty-array<int, true> */;
                        /** @psalm-check-type-exact $c = array<string, 0> */;
                        /** @psalm-check-type-exact $d = array<string, 0> */;
                    }',
            ],
            'arrayChangeKeyCaseOfNonEmptyArrayIsNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<string, int> $nonEmpty
                     * @param array<string, int> $any
                     */
                    function f(array $nonEmpty, array $any): void {
                        $a = array_change_key_case($nonEmpty);
                        $b = array_change_key_case($nonEmpty, CASE_UPPER);
                        $c = array_change_key_case($any);
                        /** @psalm-check-type-exact $a = non-empty-array<string, int> */;
                        /** @psalm-check-type-exact $b = non-empty-array<string, int> */;
                        /** @psalm-check-type-exact $c = array<string, int> */;
                    }',
            ],
            'arrayChangeKeyCaseOfLowercaseKeysIsLowercaseOnlyWhenTheKeysAreLowercased' => [
                'code' => '<?php
                    /**
                     * @param array<lowercase-string, int> $lower
                     * @param array<non-empty-lowercase-string, int> $nonEmptyLower
                     * @param array<lowercase-string|int, int> $mixedKeys
                     */
                    function f(array $lower, array $nonEmptyLower, array $mixedKeys, int $case): void {
                        $a = array_change_key_case($lower, CASE_UPPER);
                        $b = array_change_key_case($nonEmptyLower, CASE_UPPER);
                        $c = array_change_key_case($mixedKeys, CASE_UPPER);
                        $d = array_change_key_case($lower, $case);
                        $e = array_change_key_case($lower);
                        $f = array_change_key_case($lower, CASE_LOWER);
                        /** @psalm-check-type-exact $a = array<string, int> */;
                        /** @psalm-check-type-exact $b = array<non-empty-string, int> */;
                        /** @psalm-check-type-exact $c = array<int|string, int> */;
                        /** @psalm-check-type-exact $d = array<string, int> */;
                        /** @psalm-check-type-exact $e = array<lowercase-string, int> */;
                        /** @psalm-check-type-exact $f = array<lowercase-string, int> */;
                    }',
            ],
            'arrayChangeKeyCaseOfAShapeWithLowercaseFallbackKeysAndOfNumericKeys' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, ...<lowercase-string, int>} $shape
                     * @param array<lowercase-string&numeric-string, int> $numeric
                     */
                    function f(array $shape, array $numeric): void {
                        $a = array_change_key_case($shape, CASE_UPPER);
                        $b = array_change_key_case($numeric, CASE_UPPER);
                        /** @psalm-check-type-exact $a = array{A: int, ...<string, int>} */;
                        /** @psalm-check-type-exact $b = array<int|numeric-string, int> */;
                    }',
            ],
            'arrayChangeKeyCaseToUppercaseOfLowercaseKeysMayHaveAnUppercaseKey' => [
                'code' => '<?php
                    /** @param array<lowercase-string, int> $lower */
                    function f(array $lower): void {
                        foreach (array_change_key_case($lower, CASE_UPPER) as $key => $_) {
                            if ($key === "ABC") {
                                echo "upper key";
                            }
                        }
                    }',
            ],
            'arrayChangeKeyCaseOfAShapeChangesItsKeys' => [
                'code' => '<?php
                    /** @param non-empty-array $array */
                    function takesNonEmpty(array $array): void {}

                    /** @param array{Id: int, Name?: string, 3: bool} $row */
                    function shape(array $row, int $case): void {
                        $lower = array_change_key_case($row);
                        /** @psalm-check-type-exact $lower = array{3: bool, id: int, name?: string} */;
                        $explicit = array_change_key_case($row, CASE_LOWER);
                        /** @psalm-check-type-exact $explicit = array{3: bool, id: int, name?: string} */;
                        $upper = array_change_key_case($row, CASE_UPPER);
                        /** @psalm-check-type-exact $upper = array{3: bool, ID: int, NAME?: string} */;
                        $named = array_change_key_case(case: CASE_UPPER, array: $row);
                        /** @psalm-check-type-exact $named = array{3: bool, ID: int, NAME?: string} */;
                        $any = array_change_key_case($row, $case);
                        /** @psalm-check-type-exact $any = array{3: bool, ID: int, NAME?: string}|array{3: bool, id: int, name?: string} */;
                    }

                    /** @param array{Id: int} $row */
                    function unknownCase(array $row, int $case): void {
                        $any = array_change_key_case($row, $case);
                        /** @psalm-check-type-exact $any = array{ID: int}|array{id: int} */;
                        takesNonEmpty($any);
                    }

                    /** @param array{A: int}|array{B: string} $row */
                    function disjoint(array $row): void {
                        $lower = array_change_key_case($row);
                        /** @psalm-check-type-exact $lower = array{a: int}|array{b: string} */;
                        takesNonEmpty($lower);
                    }

                    /** @param non-empty-array{A?: int, B?: string} $row */
                    function nonEmptyShape(array $row): void {
                        $lower = array_change_key_case($row);
                        /** @psalm-check-type-exact $lower = non-empty-array{a?: int, b?: string} */;
                        takesNonEmpty($lower);
                    }

                    /** @param array{Id: int, id: string, NAME: int, name?: bool} $row */
                    function sameKeyInTwoCases(array $row): void {
                        $lower = array_change_key_case($row);
                        /** @psalm-check-type-exact $lower = array{id: int|string, name: bool|int} */;
                    }

                    /** @param array{Id: int, ...<string, string>} $row */
                    function unsealed(array $row): void {
                        $lower = array_change_key_case($row);
                        /** @psalm-check-type-exact $lower = array{id: int|string, ...<string, string>} */;
                    }

                    /** @param array{Id: int, ...<"Name"|"Email", string>} $row */
                    function literalFallback(array $row): void {
                        $lower = array_change_key_case($row);
                        /** @psalm-check-type-exact $lower = array{id: int, ...<"email"|"name", string>} */;
                    }

                    /** @param list{int, string} $list */
                    function listShape(array $list): void {
                        $upper = array_change_key_case($list, CASE_UPPER);
                        /** @psalm-check-type-exact $upper = list{int, string} */;
                    }

                    /** @param non-empty-array<"Id"|"name"|int, string> $literals */
                    function generic(array $literals): void {
                        $upper = array_change_key_case($literals, CASE_UPPER);
                        /** @psalm-check-type-exact $upper = non-empty-array<"ID"|"NAME"|int, string> */;
                    }',
            ],
            'arrayFillKeys' => [
                'code' => '<?php
                    /** @var list<int> */
                    $keys = [1, 2, 3];
                    $a = array_fill_keys($keys, true);

                    $keys = [1, 2, 3];
                    $b = array_fill_keys($keys, true);

                    $keys = [0, 1, 2];
                    $c = array_fill_keys($keys, true);

                    $keys = random_int(0, 1) ? [0] : [0, 1];
                    $d = array_fill_keys($keys, true);

                    $keys = random_int(0, 1) ? ["a"] : ["a", "b"];
                    $e = array_fill_keys($keys, true);
                ',
                'assertions' => [
                    '$a===' => 'array<int, true>',
                    '$b===' => 'array{1: true, 2: true, 3: true}',
                    '$c===' => 'list{true, true, true}',
                    '$d===' => 'list{0: true, 1?: true}',
                    '$e===' => 'array{a: true, b?: true}',
                ],
            ],
            'shuffle' => [
                'code' => '<?php
                    $array = ["foo" => 123, "bar" => 456];
                    shuffle($array);
                    $emptyArray = [];
                    shuffle($emptyArray);',
                'assertions' => [
                    '$array' => 'non-empty-list<int>',
                    '$emptyArray' => 'array<never, never>',
                ],
            ],
            'sort' => [
                'code' => '<?php
                    $array = ["foo" => 123, "bar" => 456];
                    sort($array);
                    $emptyArray = [];
                    sort($emptyArray);',
                'assertions' => [
                    '$array' => 'non-empty-list<int>',
                    '$emptyArray' => 'array<never, never>',
                ],
            ],
            'rsort' => [
                'code' => '<?php
                    $array = ["foo" => 123, "bar" => 456];
                    rsort($array);
                    $emptyArray = [];
                    rsort($emptyArray);',
                'assertions' => [
                    '$array' => 'non-empty-list<int>',
                    '$emptyArray' => 'array<never, never>',
                ],
            ],
            'usort' => [
                'code' => '<?php
                    function baz (int $a, int $b): int { return $a <=> $b; }
                    $array = ["foo" => 123, "bar" => 456];
                    usort($array, "baz");
                    $emptyArray = [];
                    usort($emptyArray, "baz");',
                'assertions' => [
                    '$array' => 'non-empty-list<int>',
                    '$emptyArray' => 'array<never, never>',
                ],
            ],
            'closureParamConstraintsMet' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    $test = [new A(), new B()];

                    usort(
                        $test,
                        /**
                         * @param A|B $a
                         * @param A|B $b
                         */
                        function($a, $b): int
                        {
                            return $a === $b ? 1 : -1;
                        }
                    );',
            ],
            'specialCaseArrayFilterOnSingleEntry' => [
                'code' => '<?php
                    /** @psalm-return list<int> */
                    function makeAList(int $ofThisInteger): array {
                        return array_filter([$ofThisInteger]);
                    }',
            ],
            'arrayMapWithEmptyArrayReturn' => [
                'code' => '<?php
                    /**
                     * @param array<int, array<string>> $elements
                     * @return list<string>
                     */
                    function resolvePossibleFilePaths($elements) : array
                    {
                        return array_values(
                            array_filter(
                                array_merge(
                                    ...array_map(
                                        function (array $element) : array {
                                            if (rand(0,1) == 1) {
                                                return [];
                                            }
                                            return $element;
                                        },
                                        $elements
                                    )
                                )
                            )
                        );
                    }',
            ],
            'arrayFilterArrowFunction' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    $a = \array_filter(
                        [new A(), new B()],
                        function($x) {
                            return $x instanceof B;
                        }
                    );

                    $b = \array_filter(
                        [new A(), new B()],
                        fn($x) => $x instanceof B
                    );',
                'assertions' => [
                    // TODO: improve key type
                    '$a' => 'array<int<0, 1>, B>',
                    '$b' => 'array<int<0, 1>, B>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayMergeTwoExplicitLists' => [
                'code' => '<?php
                    /**
                     * @param list<int> $foo
                     */
                    function foo(array $foo) : void {}

                    $foo1 = [1, 2, 3];
                    $foo2 = [1, 4, 5];
                    foo(array_merge($foo1, $foo2));',
            ],
            'arrayMergeTwoPossiblyFalse' => [
                'code' => '<?php
                    $a = array_merge(
                        glob(__DIR__ . \'/stubs/*.php\'),
                        glob(__DIR__ . \'/stubs/DBAL/*.php\'),
                    );',
                'assertions' => [
                    '$a' => 'list<string>',
                ],
            ],
            'arrayReplaceTwoExplicitLists' => [
                'code' => '<?php
                    /**
                     * @param list<int> $foo
                     */
                    function foo(array $foo) : void {}

                    $foo1 = [1, 2, 3];
                    $foo2 = [1, 4, 5];
                    foo(array_replace($foo1, $foo2));',
            ],
            'arrayReplaceTwoPossiblyFalse' => [
                'code' => '<?php
                    $a = array_replace(
                        glob(__DIR__ . \'/stubs/*.php\'),
                        glob(__DIR__ . \'/stubs/DBAL/*.php\'),
                    );',
                'assertions' => [
                    '$a' => 'list<string>',
                ],
            ],
            'arrayMapPossiblyFalseIgnored' => [
                'code' => '<?php
                    function takesString(string $string): void {}

                    $date = new DateTime();

                    $a = [$date->format("Y-m-d")];

                    takesString($a[0]);
                    array_map("takesString", $a);',
            ],
            'arrayMapZip' => [
                'code' => '<?php
                    $a = [1, 2, 3, 4, 5];
                    $b = ["one", "two", "three", "four", "five"];
                    $c = ["uno", "dos", "tres", "cuatro", "cinco", "seis"];

                    $d = array_map(null, $a, $b, $c);',
                'assertions' => [
                    '$d===' => "list{list{1, 'one', 'uno'}, list{2, 'two', 'dos'}, list{3, 'three', 'tres'}, list{4, 'four', 'cuatro'}, list{5, 'five', 'cinco'}, list{null, null, 'seis'}}",
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayMapMoreZip' => [
                'code' => '<?php
                    $a = array_map(null, []);
                    $b = array_map(null, [1]);
                    $c = array_map(null, ["test" => 1]);
                    $d = array_map(null, [], []);
                ',
                'assertions' => [
                    '$a===' => 'array<never, never>',
                    '$b===' => 'list{1}',
                    '$c===' => 'array{test: 1}',
                    '$d===' => 'array<never, never>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayMapZipNonSealed' => [
                'code' => '<?php
                    /** @var list<int> */
                    $a = [];
                    /** @var list<string> */
                    $b = [];
                    /** @var non-empty-list<float> */
                    $c = [1.0];
                    /** @var array<string, bool> */
                    $d = [];
                    /** @var list<int>|list<string> */
                    $e = [];
                    $lists = array_map(null, $a, $b);
                    $non_empty = array_map(null, $a, $c);
                    $map = array_map(null, $d, [1, 2]);
                    $union = array_map(null, $e, $a);
                    $empty = array_map(null, [], $b);',
                'assertions' => [
                    '$lists===' => 'list<list{int|null, null|string}>',
                    '$non_empty===' => 'non-empty-list<list{int|null, float|null}>',
                    '$map===' => 'non-empty-list<list{bool|null, 1|2|null}>',
                    '$union===' => 'list<list{int|null|string, int|null}>',
                    '$empty===' => 'list<list{null, null|string}>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayMapZipOptionalElements' => [
                'code' => '<?php
                    $list = random_int(0, 1) ? [1] : [1, 2];
                    $a = array_map(null, $list, ["a", "b"]);
                    $b = array_map(null, $list, ["a"]);

                    /** @var array{a?: int, b: string} $shape */
                    $c = array_map(null, $shape, [1]);',
                'assertions' => [
                    '$a===' => "list{list{1, 'a'}, list{2|null, 'b'}}",
                    '$b===' => "list{0: list{1, 'a'}, 1?: list{2|null, null}}",
                    '$c===' => 'non-empty-list<list{int|null|string, 1|null}>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayMapNullUnpackedOrSingleArray' => [
                'code' => '<?php
                    /** @var list{list<int>, list<string>} */
                    $pair = [[], []];
                    /** @var array<string, int> */
                    $map = [];
                    $unpacked = array_map(null, ...$pair);
                    $single = array_map(null, $map);',
                'assertions' => [
                    '$unpacked===' => 'list<list{int|null, null|string}>',
                    '$single===' => 'array<string, int>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayMapExplicitZip' => [
                'code' => '<?php
                    $as = ["key"];
                    $bs = ["value"];

                    return array_map(fn ($a, $b) => [$a => $b], $as, $bs);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'spliceTurnsintKeyedInputToList' => [
                'code' => '<?php
                    /**
                     * @psalm-param list<string> $elements
                     * @return list<string>
                     */
                    function bar(array $elements, int $index, string $element) : array {
                        array_splice($elements, $index, 0, [$element]);
                        return $elements;
                    }',
            ],
            'arrayChangeKeyCaseOfAUnionChangesTheKeysOfItsArray' => [
                'code' => '<?php
                    /**
                     * @param array{Load: int, Total: int}|null $a
                     * @param array{Load: int}|false $b
                     * @param array<"A"|"B", int>|string $c
                     */
                    function f($a, $b, $c): int {
                        $a = array_change_key_case($a);
                        $b = array_change_key_case($b, CASE_UPPER);
                        $c = array_change_key_case($c);
                        /** @psalm-check-type-exact $a = array{load: int, total: int} */
                        /** @psalm-check-type-exact $b = array{LOAD: int} */
                        /** @psalm-check-type-exact $c = array<"a"|"b", int> */

                        return $a["total"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArgument', 'PossiblyFalseArgument', 'PossiblyInvalidArgument'],
            ],
            'arrayChangeKeyCaseOfATemplateChangesTheKeysOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of array{Load: int}
                     * @template U of T
                     * @template V of array{A: array{X: int}}
                     * @param T $a
                     * @param T|array{Total: int} $b
                     * @param T|null $c
                     * @param U $d
                     * @param value-of<V>|array{load: int} $e
                     */
                    function f($a, $b, $c, $d, $e): void {
                        $a = array_change_key_case($a);
                        $b = array_change_key_case($b);
                        $c = array_change_key_case($c);
                        $d = array_change_key_case($d);
                        $e = array_change_key_case($e);
                        /** @psalm-check-type-exact $a = array{load: int} */
                        /** @psalm-check-type-exact $b = array{load: int}|array{total: int} */
                        /** @psalm-check-type-exact $c = array{load: int} */
                        /** @psalm-check-type-exact $d = array{load: int} */
                        /** @psalm-check-type-exact $e = non-empty-array<"load", int> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArgument', 'UnusedVariable'],
            ],
            'arrayChangeKeyCaseWithNonStringKeys' => [
                'code' => '<?php

                $a = [42, "A" => 42];
                echo array_change_key_case($a, CASE_LOWER)[0];',
            ],
            'mapInterfaceMethod' => [
                'code' => '<?php
                    interface MapperInterface {
                        public function map(string $s): int;
                    }

                    /**
                     * @param list<string> $strings
                     * @return list<int>
                     */
                    function mapList(MapperInterface $m, array $strings): array {
                        return array_map([$m, "map"], $strings);
                    }',
            ],
            'arrayShiftComplexArray' => [
                'code' => '<?php
                    /**
                     * @param list<string> $slugParts
                     */
                    function foo(array $slugParts) : void {
                        if (!$slugParts) {
                            $slugParts = [""];
                        }
                        array_shift($slugParts);
                        if (!empty($slugParts)) {}
                    }',
            ],
            'arrayMergeKeepLastKeysAndType' => [
                'code' => '<?php
                    /**
                     * @param array{A: int} $a
                     * @param array<string, string> $b
                     *
                     * @return array{A: int, ...}
                     */
                    function merger(array $a, array $b) : array {
                        return array_merge($b, $a);
                    }',
            ],
            'arrayMergeKeepFirstKeysSameType' => [
                'code' => '<?php
                    /**
                     * @param array{A: int} $a
                     * @param array<string, int> $b
                     *
                     * @return array{A: int, ...}
                     */
                    function merger(array $a, array $b) : array {
                        return array_merge($a, $b);
                    }',
            ],
            'arrayReplaceKeepLastKeysAndType' => [
                'code' => '<?php
                    /**
                     * @param array{A: int} $a
                     * @param array<string, string> $b
                     *
                     * @return array{A: int, ...}
                     */
                    function merger(array $a, array $b) : array {
                        return array_replace($b, $a);
                    }',
            ],
            'arrayReplaceKeepFirstKeysSameType' => [
                'code' => '<?php
                    /**
                     * @param array{A: int} $a
                     * @param array<string, int> $b
                     *
                     * @return array{A: int, ...}
                     */
                    function merger(array $a, array $b) : array {
                        return array_replace($a, $b);
                    }',
            ],
            'arrayMergeOfAnUnsealedShapeMayReplaceTheKnownKeys' => [
                'code' => '<?php
                    class a {}
                    /** @var array{b?: int, ...<string, string>} */
                    $strings = $GLOBALS["strings"];
                    /** @var array{b: int, ...<int, string>} */
                    $ints = $GLOBALS["ints"];
                    /** @var array{b: int, ...<array-key, string>} */
                    $keys = $GLOBALS["keys"];
                    /** @var array{tag: bool, ...<"id"|"x", string>} */
                    $literal = $GLOBALS["literal"];
                    /** @var array<string, string> */
                    $options = $GLOBALS["options"];
                    $options["debug"] = "1";
                    /** @var list<int> */
                    $list = $GLOBALS["list"];
                    /** @var array{id?: int} */
                    $optional = $GLOBALS["optional"];
                    /** @var array{tag: bool, ...<a::class, string>} */
                    $classes = $GLOBALS["classes"];
                    /** @var array{tag: bool, ...<numeric-string, string>} */
                    $numeric = $GLOBALS["numeric"];
                    $merged = array_merge(["a" => 1, "b" => 2], $strings);
                    $replaced = array_replace(["a" => 1, 5 => 2], $strings);
                    $merged_ints = array_merge(["a" => 1, 5 => 2], $ints);
                    $replaced_ints = array_replace(["a" => 1, 5 => 2], $ints);
                    $replaced_keys = array_replace(["a" => 1, 5 => 2], $keys);
                    $merged_last = array_merge($strings, ["a" => 1]);
                    $merged_literal = array_merge(["id" => 1], $literal);
                    $merged_options = array_merge(["timeout" => 30], $options);
                    $replaced_list = array_replace(["x", "y"], $list);
                    $merged_optional = array_merge($optional, $strings);
                    $merged_classes = array_merge(["A" => 1], $classes);
                    $merged_numeric = array_merge(["1.5" => 1, 5 => 2], $numeric);
                    $replaced_numeric = array_replace(["1.5" => 1, 5 => 2], $numeric);',
                'assertions' => [
                    '$merged===' => 'array{a: 1|string, b: int, ...<string, string>}',
                    '$replaced===' => 'array{5: 2|string, a: 1|string, b?: int, ...<string, string>}',
                    '$merged_ints===' => 'array{0: 2, a: 1, b: int, ...<int, string>}',
                    '$replaced_ints===' => 'array{5: 2|string, a: 1, b: int, ...<int, string>}',
                    '$replaced_keys===' => 'array{5: 2|string, a: 1|string, b: int, ...<array-key, string>}',
                    '$merged_last===' => 'array{a: 1, b?: int, ...<string, string>}',
                    '$merged_literal===' => 'array{id: 1|string, tag: bool, ...<\'id\'|\'x\', string>}',
                    '$merged_options===' => 'array{debug: \'1\', timeout: 30|string, ...<string, string>}',
                    '$replaced_list===' => 'list{\'x\'|int, \'y\'|int, ...<int>}',
                    '$merged_optional===' => 'array{b?: int, id?: int|string, ...<string, string>}',
                    '$merged_classes===' => 'array{A: 1|string, tag: bool, ...<a::class, string>}',
                    '$merged_numeric===' => 'array{\'1.5\': 1|string, 0: 2, tag: bool, ...<int|numeric-string, string>}',
                    '$replaced_numeric===' => 'array{\'1.5\': 1|string, 5: 2|string, tag: bool, ...<int|numeric-string, string>}',
                ],
            ],
            'arrayMergeOfAnUnsealedShapeKeepsTheKnownKeysItCannotHold' => [
                'code' => '<?php
                    /** @var array{tag: bool, ...<"other", string>} */
                    $other = $GLOBALS["other"];
                    /** @var array{tag: bool, ...<int<6, max>, string>} */
                    $above_five = $GLOBALS["above_five"];
                    /** @var list<string> */
                    $list = $GLOBALS["list"];
                    /** @var array{tag: bool, ...<non-empty-string, string>} */
                    $non_empty = $GLOBALS["non_empty"];
                    /** @var array{tag: bool, ...<numeric-string, string>} */
                    $numeric = $GLOBALS["numeric"];
                    /** @var array{tag: bool, ...<lowercase-string, string>} */
                    $lowercase = $GLOBALS["lowercase"];
                    $merged = array_merge(["id" => 1], $other);
                    $replaced = array_replace([5 => 1], $above_five);
                    $replaced_negative = array_replace([-1 => 1], $list);
                    $merged_empty_key = array_merge(["" => 1], $non_empty);
                    $merged_non_numeric = array_merge(["id" => 1], $numeric);
                    $merged_uppercase = array_merge(["ID" => 1], $lowercase);',
                'assertions' => [
                    '$merged===' => 'array{id: 1, tag: bool, ...<\'other\', string>}',
                    '$replaced===' => 'array{5: 1, tag: bool, ...<int<6, max>, string>}',
                    '$replaced_negative===' => 'array{-1: 1, 0?: string, ...<int<0, max>, string>}',
                    '$merged_empty_key===' => 'array{\'\': 1, tag: bool, ...<non-empty-string, string>}',
                    '$merged_non_numeric===' => 'array{id: 1, tag: bool, ...<int|numeric-string, string>}',
                    '$merged_uppercase===' => 'array{ID: 1, tag: bool, ...<lowercase-string, string>}',
                ],
            ],
            'arrayMergeOfAGenericArrayKeepsTheKnownKeysItCannotHold' => [
                'code' => '<?php
                    /**
                     * @param array<int, string> $ints
                     * @param array<string, string> $strings
                     * @param array<lowercase-string, string> $lowercase
                     * @param array<"x"|"y", string> $literals
                     * @param array<array-key, string> $any
                     */
                    function f(array $ints, array $strings, array $lowercase, array $literals, array $any): void {
                        $merged_ints = array_merge(["id" => 1], $ints);
                        /** @psalm-check-type-exact $merged_ints = array{id: 1, ...<int, string>} */;
                        $merged_list = array_merge([1, 2], $ints);
                        /** @psalm-check-type-exact $merged_list = list{1, 2, ...<string>} */;
                        $merged_list_and_strings = array_merge([1], $strings);
                        /** @psalm-check-type-exact $merged_list_and_strings = array{0: 1, ...<string, string>} */;
                        $merged_lowercase = array_merge(["ID" => 1, "id" => 2], $lowercase);
                        /** @psalm-check-type-exact $merged_lowercase = array{ID: 1, id: 2|string, ...<lowercase-string, string>} */;
                        $merged_literals = array_merge(["id" => 1, "x" => 2], $literals);
                        /** @psalm-check-type-exact $merged_literals = array{id: 1, x: 2|string, ...<"x"|"y", string>} */;
                        $merged_any = array_merge([1, "id" => 2], $any);
                        /** @psalm-check-type-exact $merged_any = array{0: 1, id: 2|string, ...<array-key, string>} */;

                        $replaced_ints = array_replace(["id" => 1, 5 => 2], $ints);
                        /** @psalm-check-type-exact $replaced_ints = array{5: 2|string, id: 1, ...<int, string>} */;
                        $replaced_strings = array_replace(["id" => 1, 5 => 2], $strings);
                        /** @psalm-check-type-exact $replaced_strings = array{5: 2|string, id: 1|string, ...<string, string>} */;
                    }

                    /** @param array<int<1, 5>|string, string> $ints_and_strings */
                    function hiddenIntKey(string $key, array $ints_and_strings): void {
                        $replaced = array_replace([7 => 2], [$key => "x"]);
                        if ($replaced[7] === "x") {
                        }

                        $replaced_mixed = array_replace([7 => 2], $ints_and_strings);
                        /** @psalm-check-type-exact $replaced_mixed = array{7: 2|string, ...<int<1, 5>|string, string>} */;
                    }

                    /**
                     * @template TKey as int
                     * @param array<TKey, string> $ints
                     */
                    function template(array $ints): void {
                        $merged = array_merge(["id" => 1], $ints);
                        /** @psalm-check-type-exact $merged = array{id: 1, ...<TKey, string>} */;
                    }

                    /**
                     * @param array<int, string> $ints
                     * @param array{id?: int} $optional
                     */
                    function recursive(array $ints, array $optional): void {
                        $replaced_ints = array_replace_recursive($ints, $optional);
                        /** @psalm-check-type-exact $replaced_ints = array{id?: int, ...<int, string>} */;
                        $replaced = array_replace_recursive(["id" => 1, 5 => 2], $ints);
                        /** @psalm-check-type-exact $replaced = array{5: 2|string, id: 1, ...<int, string>} */;
                    }',
            ],
            'arrayMergeOfAGenericArrayRenumbersItsIntKeys' => [
                'code' => '<?php
                    /**
                     * @param array<positive-int, string> $positive
                     * @param array<5|"a", string> $literals
                     * @param array{b: int, ...<int<5, 10>, string>} $open
                     */
                    function f(array $positive, array $literals, array $open): void {
                        $merged = array_merge(["id" => 1], $positive);
                        /** @psalm-check-type-exact $merged = array{id: 1, ...<int<0, max>, string>} */;
                        foreach ($merged as $key => $_) {
                            if ($key === 0) {
                            }
                        }

                        $merged_literals = array_merge($literals);
                        /** @psalm-check-type-exact $merged_literals = array<"a"|int<0, max>, string> */;
                        $merged_open = array_merge($open);
                        /** @psalm-check-type-exact $merged_open = array{b: int, ...<int<0, max>, string>} */;
                        $replaced = array_replace(["id" => 1], $positive);
                        /** @psalm-check-type-exact $replaced = array{id: 1, ...<int<1, max>, string>} */;
                    }',
            ],
            'arrayMergeOfAShapeThatMayHaveOtherStringKeysIsNotAList' => [
                'code' => '<?php
                    /**
                     * @param array{0: int, ...<string, float>} $strings
                     * @param array{0: int, ...<array-key, float>} $any
                     */
                    function f(array $strings, array $any): void {
                        $merged_strings = array_merge($strings);
                        /** @psalm-check-type-exact $merged_strings = array{0: int, ...<string, float>} */;
                        if (array_is_list($merged_strings)) {
                        }

                        $merged_any = array_merge($any, ["x"]);
                        /** @psalm-check-type-exact $merged_any = non-empty-array<array-key, "x"|float|int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMergeOfANonEmptyArrayIsNotEmpty' => [
                'code' => '<?php
                    /**
                     * @param array{a?: int, b?: int} $optional
                     * @param non-empty-array<string, int> $non_empty
                     * @param non-empty-array{a?: int, c?: int} $non_empty_shape
                     * @param list<non-empty-array<string, int>> $possibly_none
                     */
                    function f(array $optional, array $non_empty, array $non_empty_shape, array $possibly_none): void {
                        $merged = array_merge($optional, $non_empty);
                        /** @psalm-check-type-exact $merged = non-empty-array{a?: int, b?: int, ...<string, int>} */;
                        $merged_shape = array_merge($optional, $non_empty_shape);
                        /** @psalm-check-type-exact $merged_shape = non-empty-array{a?: int, b?: int, c?: int} */;
                        $merged_none = array_merge($optional, ...$possibly_none);
                        /** @psalm-check-type-exact $merged_none = array{a?: int, b?: int, ...<string, int>} */;
                    }',
            ],
            'arrayMergeKeepsTheValuesOfAGenericArrayUnderTheOptionalKeysOfAShape' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $counts
                     * @param array{total?: string} $options
                     * @param array{first?: int, ...<string, bool>} $flags
                     * @param list<float> $list
                     */
                    function f(array $counts, array $options, array $flags, array $list): void {
                        $merged = array_merge($counts, $options);
                        /** @psalm-check-type-exact $merged = array{total?: int|string, ...<string, int>} */;
                        if (isset($merged["total"]) && is_int($merged["total"])) {}

                        $replaced = array_replace($counts, $options);
                        /** @psalm-check-type-exact $replaced = array{total?: int|string, ...<string, int>} */;

                        $after_shape = array_merge($flags, $options);
                        /** @psalm-check-type-exact $after_shape = array{first?: int, total?: bool|string, ...<string, bool>} */;

                        $after_list = array_merge($list, $options);
                        /** @psalm-check-type-exact $after_list = array{total?: string, ...<int, float>} */;

                        $required = array_merge($counts, ["total" => "a"]);
                        /** @psalm-check-type-exact $required = array{total: "a", ...<string, int>} */;
                    }

                    /**
                     * @param array<string, int> $counts
                     * @param array{total?: string} $options
                     * @param array{total?: int, ...<string, bool>} $flags
                     * @param list<array{total?: string}> $many
                     * @param non-empty-list<array{total: true}> $required
                     * @param list<array{total: string}> $possibly_none
                     * @param non-empty-list<array{x?: string}>|Iterator<int, array{extra: bool}> $iterable
                     */
                    function severalShapes(
                        array $counts,
                        array $options,
                        array $flags,
                        array $many,
                        array $required,
                        array $possibly_none,
                        $iterable,
                    ): void {
                        $after_required = array_merge($counts, ["total" => true], $options);
                        /** @psalm-check-type-exact $after_required = array{total: string|true, ...<string, int>} */;

                        $after_known = array_merge($flags, $options);
                        /** @psalm-check-type-exact $after_known = array{total?: int|string, ...<string, bool>} */;

                        $unpacked = array_merge($counts, ...$many);
                        /** @psalm-check-type-exact $unpacked = array{total?: int|string, ...<string, int>} */;

                        $required_then_optional = array_merge($counts, ...$required, ...$many);
                        /** @psalm-check-type-exact $required_then_optional = array{total: string|true, ...<string, int>} */;

                        $maybe_none = array_merge($counts, ...$possibly_none);
                        /** @psalm-check-type-exact $maybe_none = array{total?: int|string, ...<string, int>} */;

                        $from_iterator = array_merge($counts, ...$iterable);
                        /** @psalm-check-type-exact $from_iterator = array<array-key, mixed> */;
                    }

                    /**
                     * @param array<int, bool> $by_id
                     * @param array{3?: string} $one
                     */
                    function replaceIntKey(array $by_id, array $one): void {
                        $replaced = array_replace($by_id, $one);
                        /** @psalm-check-type-exact $replaced = array{3?: bool|string, ...<int, bool>} */;
                    }',
            ],
            'filteredArrayCanBeEmpty' => [
                'code' => '<?php
                    /**
                      * @return string|null
                      */
                    function thing() {
                        if(rand(0,1) === 1) {
                            return "data";
                        } else {
                            return null;
                        }
                    }
                    $list = [thing(),thing(),thing()];
                    $list = array_filter($list);
                    if (!empty($list)) {}',
            ],
            'arrayShiftOnMixedOrEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param mixed|array<never, never> $lengths
                     */
                    function doStuff($lengths): void {
                        /** @psalm-suppress MixedArgument, MixedAssignment */
                        $length = array_shift($lengths);
                        if ($length !== null) {}
                    }',
            ],
            'countOnListIntoTuple' => [
                'code' => '<?php
                    /** @param array{string, string} $tuple */
                    function foo(array $tuple) : void {}

                    /** @param list<string> $list */
                    function bar(array $list) : void {
                        if (count($list) === 2) {
                            foo($list);
                        }
                    }',
            ],
            'countShapeWithOnlyNeverItems' => [
                'code' => '<?php
                    /** @var array{a?: never, b?: never} */
                    $shape = [];
                    $count = count($shape);',
                'assertions' => [
                    '$count===' => '0',
                ],
            ],
            'arrayColumnwithKeyedArrayWithoutRedundantUnion' => [
                'code' => '<?php
                    /**
                     * @param array<string, array{x?:int, y?:int, width?:int, height?:int}> $foos
                     */
                    function foo(array $foos): void {
                        array_multisort(array_column($foos, "y"), SORT_ASC, $foos);
                    }',
            ],
            'arrayMultisortSortRestByRef' => [
                'code' => '<?php
                    /** @var non-empty-array<array{s: int, v: string}> $test */
                    array_multisort(
                        array_column($test, "s"),
                        SORT_DESC,
                        SORT_NATURAL|SORT_FLAG_CASE,
                        $test
                    );',
                'assertions' => [
                    '$test' => 'non-empty-array<array-key, array{s: int, v: string}>',
                ],
            ],
            'arrayMultisortSort' => [
                'code' => '<?php
                    /** @var non-empty-array<array{s: int, v: string}> $test */
                    array_multisort($test);',
                'assertions' => [
                    '$test' => 'non-empty-array<array-key, array{s: int, v: string}>',
                ],
            ],
            'arrayMultisortSortOrder' => [
                'code' => '<?php
                    $a = [3, 1];
                    array_multisort($a, SORT_DESC);',
                'assertions' => [
                    '$a===' => 'non-empty-list<1|3>',
                ],
            ],
            'arrayMultisortSortOrderNotLiteral' => [
                'code' => '<?php
                    /** @var list<int> $a */
                    /** @var bool $desc */
                    array_multisort($a, $desc ? SORT_DESC : SORT_ASC, SORT_STRING);',
                'assertions' => [
                    '$a===' => 'list<int>',
                ],
            ],
            'arrayMultisortOrderOfUnknownValueMovesTheValuesOfAllItsArrays' => [
                'code' => '<?php
                    function f(int $order): void {
                        $a = ["b", "a"];
                        $b = ["x", "y"];
                        array_multisort($a, $order, $b);
                        /** @psalm-check-type-exact $a = non-empty-list<"a"|"b"> */
                        /** @psalm-check-type-exact $b = non-empty-list<"x"|"y"> */
                    }

                    function g(bool $desc): void {
                        $a = ["b", "a"];
                        $b = ["x", "y"];
                        array_multisort($a, $desc ? SORT_DESC : SORT_ASC, SORT_STRING, $b);
                        /** @psalm-check-type-exact $a = non-empty-list<"a"|"b"> */
                        /** @psalm-check-type-exact $b = non-empty-list<"x"|"y"> */
                    }',
            ],
            'arrayMultisortOrderReturnedByACall' => [
                'code' => '<?php
                    function getOrder(): int { return rand(0, 1) ? SORT_DESC : SORT_ASC; }

                    final class Sorter {
                        public static function flags(): int { return SORT_STRING; }
                        public function order(): int { return SORT_DESC; }
                    }

                    function f(Sorter $sorter): void {
                        $a = ["b", "a"];
                        $b = ["x", "y"];
                        array_multisort($a, getOrder(), Sorter::flags(), $b, $sorter->order());
                        /** @psalm-check-type-exact $a = non-empty-list<"a"|"b"> */
                        /** @psalm-check-type-exact $b = non-empty-list<"x"|"y"> */
                    }',
            ],
            'arrayMultisortFlagsBeforeOrder' => [
                'code' => '<?php
                    /** @var list<int> $a */
                    /** @var list<int> $b */
                    array_multisort($a, SORT_NUMERIC, SORT_DESC, $b, SORT_ASC, SORT_STRING);',
            ],
            'arrayMultisortRenumbersTheIntKeysOfGenericArrays' => [
                'code' => '<?php
                    /** @var array<positive-int, string> $a */
                    /** @var array<"k"|5, string> $b */
                    /** @var array<string, string> $c */
                    array_multisort($a, $b, $c);',
                'assertions' => [
                    '$a===' => 'list<string>',
                    '$b===' => "array<'k'|int<0, max>, string>",
                    '$c===' => 'array<string, string>',
                ],
            ],
            'arrayMultisortRenumbersTheIntKeysOfShapes' => [
                'code' => '<?php
                    $c = [5 => "b", 7 => "a"];
                    /** @var array{a: string, ...<int<5, max>, string>} $a */
                    /** @var array{a: int, ...<string, int>} $b */
                    array_multisort($a, $b, $c);',
                'assertions' => [
                    '$a===' => 'array{a: string, ...<int<0, max>, string>}',
                    '$b===' => 'array{a: int, ...<string, int>}',
                    '$c===' => "non-empty-list<'a'|'b'>",
                ],
            ],
            'arrayMultisortUnpackedArgumentsAfterAShape' => [
                'code' => '<?php
                    /** @var list<string> $rest */
                    $a = ["b", "a"];
                    array_multisort($a, ...[$rest]);',
                'assertions' => [
                    '$a===' => "non-empty-list<'a'|'b'>",
                ],
            ],
            'arrayMultisortUnpackedArguments' => [
                'code' => '<?php
                    /** @var list<int> $a */
                    /** @var list<string> $b */
                    /** @var non-empty-list<list<int>> $arrays */
                    array_multisort($a, ...[$b]);
                    array_multisort(...$arrays);',
                'assertions' => [
                    '$a===' => 'list<int>',
                ],
            ],
            'arrayMultisortArgumentOfUnknownKind' => [
                'code' => '<?php
                    /** @var list<int> $a */
                    /** @var array<string, list<int>> $by_key */
                    array_multisort($a, $by_key["k"] ?? []);',
                'assertions' => [
                    '$a===' => 'list<int>',
                ],
            ],
            'arrayMultisortArrayItemKeepsItsType' => [
                'code' => '<?php
                    /** @var array<string, list<int>> $m */
                    /** @var string $k */
                    array_multisort($m[$k]);',
                'assertions' => [
                    '$m===' => 'array<string, list<int>>',
                ],
            ],
            'arrayMultisortNullableArrayKeepsItsType' => [
                'code' => '<?php
                    /** @var list<int>|null $a */
                    array_multisort($a);',
                'assertions' => [
                    '$a===' => 'list<int>|null',
                ],
                'ignored_issues' => ['PossiblyNullArgument'],
            ],
            'arrayMultisortPropertiesAndConstantsKeepTheirType' => [
                'code' => '<?php
                    final class Listeners {
                        public const KEYS = [2, 1];

                        /** @var array<string, array{0: bool, 1: int[], 2: callable[]}> */
                        private array $listeners = [];

                        /** @var array<array-key, int> */
                        public array $values = [];

                        public function sort(string $event_name): void {
                            array_multisort(
                                $this->listeners[$event_name][1],
                                SORT_NUMERIC,
                                $this->listeners[$event_name][2],
                            );
                        }

                        public function sortValues(int $order): void {
                            array_multisort($this->values, SORT_ASC);
                            array_multisort(self::KEYS, $order, $this->values);
                        }
                    }',
            ],
            'arrayMapGenericObject' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Container
                    {
                        /**
                         * @return T
                         */
                        public function get(string $name);
                    }

                    /**
                     * @param Container<stdClass> $container
                     * @param array<string> $data
                     * @return array<stdClass>
                     */
                    function bar(Container $container, array $data): array {
                        return array_map(
                            [$container, "get"],
                            $data
                        );
                    }',
            ],
            'arrayMapShapeAndGenericArray' => [
                'code' => '<?php
                    /** @return string[] */
                    function getLine(): array { return ["a", "b"]; }

                    $line = getLine();

                    if (empty($line[0])) { // converts array<string> to array{0:string}<string>
                        throw new InvalidArgumentException;
                    }

                    $line = array_map( // should not destroy <string> part
                        function($val) { return (int)$val; },
                        $line
                    );
                ',
                'assertions' => [
                    '$line===' => 'array{0: int, ...<array-key, int>}',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'arrayMergeSpreadOfAListBuiltWithUnshiftOfMixed' => [
                'code' => '<?php
                    function merge(callable $get): array {
                        $parameters = [];
                        $parameters[] = $get("label");

                        do {
                            array_unshift($parameters, $get("label"));
                        } while (rand() === 0);

                        return array_merge([], ...$parameters);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'arrayPushOfUnpackedValuesAppendsToAShapedList' => [
                'code' => '<?php
                    /** @param list<string> $more */
                    function f(array $more): void {
                        $a = [1, 2];
                        array_push($a, 3, ...$more);
                        /** @psalm-check-type-exact $a = list{1, 2, 3, ...<string>} */
                    }',
            ],
            'arrayPushAfterUnpackedValuesKeepsArgumentOrder' => [
                'code' => '<?php
                    /** @param list<string> $more */
                    function f(array $more): void {
                        $a = [1];
                        array_push($a, ...$more, ...[true]);
                        array_push($a, ...$more, null);
                        /** @psalm-check-type-exact $a = list{1, null|string|true, ...<null|string|true>} */
                    }',
            ],
            'arrayPushOfUnpackedValuesToAListWithOptionalItems' => [
                'code' => '<?php
                    /**
                     * @param list{0: int, 1?: int} $a
                     * @param list<string> $more
                     */
                    function f(array $a, array $more): void {
                        array_push($a, true, ...$more);
                        /** @psalm-check-type-exact $a = list{0: int, 1: int|true, 2?: string|true, ...<string>} */
                    }',
            ],
            'arrayPushOfUnpackedValuesOnEmptyArray' => [
                'code' => '<?php
                    /** @param list<string> $more */
                    function f(array $more): void {
                        $a = [];
                        array_push($a, ...$more);
                        /** @psalm-check-type-exact $a = list<string> */
                        $b = [];
                        array_push($b, ...$more, 1);
                        /** @psalm-check-type-exact $b = list{0: 1|string, 1?: 1|string, ...<1|string>} */
                    }',
            ],
            'arrayPushOfUnpackedValuesAddsToTheCount' => [
                'code' => '<?php
                    /**
                     * @param array<int, int> $a
                     * @param array<int, int> $b
                     * @param array<int, int> $c
                     */
                    function f(array $a, array $b, array $c): void {
                        if (count($a) === 2 && count($b) === 2 && count($c) === 2) {
                            array_push($a, ...$b);
                            if (count($a) === 4) {
                                echo "pushed";
                            }
                            array_unshift($c, ...$b);
                            if (count($c) === 4) {
                                echo "unshifted";
                            }
                        }
                    }',
            ],
            'arrayPushLeavesAPossiblyUndefinedVariableDefined' => [
                'code' => '<?php
                    function f(bool $b): int {
                        if ($b) {
                            $arr = [2];
                        }
                        try {
                            $tried = [random_int(3, 4)];
                        } catch (Exception $_e) {
                        }
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        array_push($arr, 1);
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        array_push($tried, 1);
                        /** @psalm-check-type-exact $arr = list{2, 1} */
                        /** @psalm-check-type-exact $tried = list{int<3, 4>, 1} */
                        return count($arr) + count($tried);
                    }',
            ],
            'arrayPushOnASuperglobalAssignedOnSomePathsKeepsItsDefaultType' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $_SESSION = ["a" => 1];
                        }
                        array_push($_SESSION, 5);
                        /** @psalm-check-type-exact $_SESSION = non-empty-array<int<0, max>|non-empty-string, mixed> */
                    }',
            ],
            'arrayPushOnAVariableExtractMayDefineKeepsItMixed' => [
                'code' => '<?php
                    function f(array $values, bool $b): void {
                        extract($values);
                        if ($b) {
                            $arr = [2];
                        }
                        array_push($arr, 1);
                        /** @psalm-check-type-exact $arr = mixed|non-empty-list<1> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment', 'MixedArgument'],
            ],
            'arrayPushOnDefinedVariablesIsNotReported' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $arr = [];
                        }
                        if (isset($arr)) {
                            array_push($arr, 1);
                        }
                        $items[] = 1;
                        array_push($items, 2);
                        $groups = [[]];
                        array_push($groups[0], 1);
                    }
                    array_push($_SESSION, 1);',
            ],
            'arrayPushOnItemOfAnArrayChecksTheItemFirst' => [
                'code' => '<?php
                    /** @param array{k?: list<int>} $a */
                    function f(array $a, ?array $b): void {
                        if (isset($a["k"])) {
                            array_push($a["k"], 1);
                        }
                        if ($b !== null) {
                            array_push($b, 1);
                        }
                        $c = $a["k"] ?? [];
                        array_push($c, 2);
                    }',
            ],
            'arrayUnshiftOfMixedOnAListKeepsAList' => [
                'code' => '<?php
                    function unshift(callable $get): void {
                        $list = [$get()];
                        array_unshift($list, $get());
                        /** @psalm-check-type-exact $list = list{mixed, mixed} */
                    }',
            ],
            'arrayUnshiftOfSeveralValuesKeepsArgumentOrder' => [
                'code' => '<?php
                    $list = [1, 2];
                    array_unshift($list, "x", "y");
                    /** @psalm-check-type-exact $list = list{\'x\', \'y\', 1, 2} */

                    $empty = [];
                    array_unshift($empty, "x", "y");
                    /** @psalm-check-type-exact $empty = list{\'x\', \'y\'} */',
            ],
            'arrayUnshiftEvaluatesEachValueOnce' => [
                'code' => '<?php
                    $a = [1];
                    $i = 0;
                    array_unshift($a, $i++, $i++);',
                'assertions' => [
                    '$i===' => '2',
                    '$a===' => 'list{0, 1, 1}',
                ],
            ],
            'arrayUnshiftEvaluatesEachUnpackedValueOnce' => [
                'code' => '<?php
                    $a = [1];
                    $i = 0;
                    array_unshift($a, ...[$i++]);',
                'assertions' => [
                    '$i===' => '1',
                ],
            ],
            'arrayUnshiftOfUnpackedValuesPutsThemBeforeTheItems' => [
                'code' => '<?php
                    /** @param list<string> $more */
                    function f(array $more): int {
                        $a = [1];
                        array_unshift($a, ...$more);
                        /** @psalm-check-type-exact $a = list{0: 1|string, 1?: 1|string, ...<1|string>} */
                        $last = $a[1] ?? null;

                        return is_int($last) ? $last : 0;
                    }',
            ],
            'arrayUnshiftOnATemplateLeavesAnArrayOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of list<int>
                     * @param T $pushed
                     * @param T $unshifted
                     * @param list<string> $more
                     */
                    function f(array $pushed, array $unshifted, array $more): void {
                        array_push($pushed, ...$more);
                        array_unshift($unshifted, "x");
                        /** @psalm-check-type-exact $pushed = list<int|string> */
                        /** @psalm-check-type-exact $unshifted = list{0: "x", 1?: int, ...<int>} */
                    }',
            ],
            'arrayUnshiftOfUnpackedAndSingleValuesKeepsThemAll' => [
                'code' => '<?php
                    /**
                     * @param list<string> $more
                     * @param list{0: int, 1?: float} $optional
                     */
                    function f(array $more, array $optional): void {
                        $after = [1];
                        array_unshift($after, ...$more, ...[], ...$more);
                        array_unshift($after, ...$more, true);
                        /** @psalm-check-type $after = non-empty-list<1|string|true> */

                        $before = [1, 2];
                        array_unshift($before, true, ...$more);
                        /** @psalm-check-type-exact $before = list{true, 1|string, 1|2|string, ...<1|2|string>} */

                        $empty = [];
                        array_unshift($empty, ...$more, true);
                        /** @psalm-check-type $empty = non-empty-list<string|true> */

                        array_unshift($optional, null, ...$more);
                        /** @psalm-check-type $optional = list{0: null, 1: int|string, ...<float|int|string>} */
                    }',
            ],
            'arrayUnshiftOfUnpackedIterablesAddsTheirValues' => [
                'code' => '<?php
                    /**
                     * @param iterable<int, string> $iterable
                     * @param Generator<int, string> $generator
                     * @param class-string-map<T of Exception, T> $map
                     * @param non-empty-list<string> $filled
                     */
                    function f(iterable $iterable, Generator $generator, array $map, array $filled): void {
                        $a = $b = $c = [1];
                        $d = [];
                        array_unshift($a, ...$iterable);
                        /** @psalm-check-type $a = non-empty-list<1|string> */
                        array_unshift($b, ...$generator);
                        /** @psalm-check-type $b = non-empty-list<1|string> */
                        array_unshift($c, ...$map);
                        /** @psalm-check-type $c = non-empty-list<1|Exception> */
                        array_unshift($d, ...$filled);
                        /** @psalm-check-type-exact $d = non-empty-list<string> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayPushAndUnshiftKeepTheStringKeysOfAShape' => [
                'code' => '<?php
                    /**
                     * @param array{k: int, l?: string, 3?: bool} $shape
                     * @param list<float> $more
                     * @param array<int<-9, -5>, int> $negative
                     * @param array{k?: int, 3: string} $filled
                     */
                    function f(array $shape, array $more, array $negative, array $filled): void {
                        array_unshift($filled, ...$more);
                        /** @psalm-check-type-exact $filled = non-empty-array{k?: int, ...<int<0, max>, float|string>} */
                        $a = $b = $shape;
                        array_push($a, ...$more);
                        /** @psalm-check-type-exact $a = array{3?: bool|float, k: int, l?: string, ...<int<0, max>, float>} */
                        array_unshift($b, ...$more);
                        /** @psalm-check-type-exact $b = array{k: int, l?: string, ...<int<0, max>, bool|float>} */
                        array_push($negative, 2.5, ...$more);
                        /** @psalm-check-type-exact $negative = non-empty-array<int, float|int> */
                    }',
            ],
            'arrayUnshiftOfAnUnpackedArrayWithoutValuesLeavesTheArray' => [
                'code' => '<?php
                    /** @param array<never, never> $none */
                    function f(array $none): void {
                        $a = [1, 2];
                        array_unshift($a, ...$none);
                        /** @psalm-check-type-exact $a = list{1, 2} */
                        $b = [];
                        array_unshift($b, ...$none);
                        /** @psalm-check-type-exact $b = array<never, never> */
                        $c = ["k" => 1];
                        array_unshift($c, ...$none);
                        /** @psalm-check-type-exact $c = array{k: 1} */
                    }',
            ],
            'arrayPushOfUnpackedValuesDoesNotKeepTheirKeys' => [
                'code' => '<?php
                    /** @param array{5: string} $values */
                    function f(array $values): void {
                        $a = ["k" => 1];
                        array_push($a, ...$values);
                        /** @psalm-check-type-exact $a = array{k: 1, ...<int<0, max>, string>} */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayUnshiftOfMixedAndOtherValuesOnEmptyArray' => [
                'code' => '<?php
                    function unshift(callable $get): void {
                        $list = [];
                        array_unshift($list, $get(), "y");
                        /** @psalm-check-type-exact $list = list{mixed, \'y\'} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'arrayUnshiftOnEmptyArrayMeansNonEmptyList' => [
                'code' => '<?php
                    /**
                     * @return non-empty-list<string>
                     */
                    function foo(): array
                    {
                        $a = [];

                        array_unshift($a, "string");

                        return $a;
                    }',
            ],
            'keepClassStringInOffsetThroughArrayMerge' => [
                'code' => '<?php

                    class A {
                        /** @var array<class-string, string> */
                        private array $a;

                        public function __construct() {
                            $this->a = [];
                        }

                        public function handle(): void {
                            $b = [A::class => "d"];
                            $this->a = array_merge($this->a, $b);
                        }
                    }
                    ',
            ],
            'mergeBetweenSealedArrayWithPossiblyUndefinedAndMixedArrayIsMixedArray' => [
                'code' => '<?php

                    function findit(Closure $x): void
                    {
                        $closure = new ReflectionFunction($x);

                        $statics = [];

                        if (rand(0, 1)) {
                            $statics = ["this" => "a"];
                        }
                        $b = $statics + $closure->getStaticVariables();
                        /** @psalm-check-type $b = array<array-key, mixed> */

                        $_a = count($b);

                        /** @psalm-check-type $_a = int<0, max> */
                    }
                    ',
            ],
            'functionRequiringArrayWithLargeUnionTypeKeyAllowsInputArrayUsingSameUnionForItsKeys' => [
                'code' => '<?php
                    /** @psalm-type TLargeUnion = 1|2|3|4|5|6|7|8|9|10|11|12|13|14|15|16|17|18|19|20|21|22|23|24|25|26|27|28|29|30|31 */

                    /** @return TLargeUnion */
                    function makeKey(): int { throw new Exception("irrelevant"); }

                    /** @param array<TLargeUnion, mixed> $_input */
                    function consumeArray(array $_input): void {}

                    consumeArray([makeKey() => null]);
                    ',
            ],
            'arrayUniquePreservesNonEmptyInput' => [
                'code' => '<?php
                    /** @param non-empty-array<string, object> $input */
                    function takes_non_empty_array(array $input): void {}

                    takes_non_empty_array(array_unique(["test" => (object)[]]));

                    /** @param non-empty-array<int, object> $input */
                    function takes_non_empty_int_array(array $input): void {}

                    takes_non_empty_int_array(array_unique([(object)[]]));
                ',
            ],
            'arrayFlipPreservesNonEmptyInput' => [
                'code' => '<?php
                    /** @param non-empty-array<string, int> $input */
                    function takes_non_empty_array(array $input): void {}

                    $array = ["hi", "there"];
                    $flipped = array_flip($array);

                    takes_non_empty_array($flipped);
                ',
            ],
            'arrayFlipNeverProducesNonArrayKeyKeys' => [
                'code' => '<?php
                    /** @var list<float> $f */
                    $x = array_flip($f);
                    /** @var non-empty-list<numeric> $n */
                    $y = array_flip($n);',
                'assertions' => [
                    '$x===' => 'array<never, never>',
                    '$y===' => 'array<int|numeric-string, int<0, max>>',
                ],
            ],
            'arrayFlipStringValuesFlipToStringKeys' => [
                'code' => '<?php
                    /** @var list<string> $l */
                    $x = array_flip($l);',
                'assertions' => [
                    '$x===' => 'array<string, int<0, max>>',
                ],
            ],
            'arrayFlipMixedValuesOnlyFlipArrayKeyValues' => [
                'code' => '<?php
                    /** @var array<string, int|string|float> $a */
                    $x = array_flip($a);',
                'assertions' => [
                    '$x===' => 'array<int|string, string>',
                ],
            ],
            'arrayFlipLiteralValuesProduceExactFlip' => [
                'code' => '<?php
                    $x = array_flip(["a" => "x", "b" => 5]);',
                'assertions' => [
                    '$x===' => 'array{5: \'b\', x: \'a\'}',
                ],
            ],
            'arrayFlipNonEmptyListStaysNonEmpty' => [
                'code' => '<?php
                    /** @var non-empty-list<string> $l */
                    $x = array_flip($l);',
                'assertions' => [
                    '$x===' => 'non-empty-array<string, int<0, max>>',
                ],
            ],
            'arrayFlipNonEmptyArrayOfStringsStaysNonEmpty' => [
                'code' => '<?php
                    /** @var non-empty-array<string, string> $a */
                    $x = array_flip($a);',
                'assertions' => [
                    '$x===' => 'non-empty-array<string, string>',
                ],
            ],
            'arrayFlipNonEmptyArrayOfArrayKeyStaysNonEmpty' => [
                'code' => '<?php
                    /** @var non-empty-array<string, array-key> $a */
                    $x = array_flip($a);',
                'assertions' => [
                    '$x===' => 'non-empty-array<array-key, string>',
                ],
            ],
            'arrayFlipNonEmptyListOfArrayKeyStaysNonEmpty' => [
                'code' => '<?php
                    /** @var non-empty-list<array-key> $l */
                    $x = array_flip($l);',
                'assertions' => [
                    '$x===' => 'non-empty-array<array-key, int<0, max>>',
                ],
            ],
            'arrayFlipTemplateValuesFlipByTheirBound' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $a
                     */
                    function flipT(array $a): void {
                        $x = array_flip($a);
                        /** @psalm-check-type-exact $x = array<T, int<0, max>> */;
                    }',
            ],
            'arrayFlipTemplateOfArrayKeyStaysNonEmpty' => [
                'code' => '<?php
                    /**
                     * @template T of array-key
                     * @param non-empty-list<T> $a
                     */
                    function flipTOfArrayKey(array $a): void {
                        $x = array_flip($a);
                        /** @psalm-check-type-exact $x = non-empty-array<T, int<0, max>> */;
                    }',
            ],
            'arrayFlipMixedBoundTemplateKeepsTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param array<TKey, TValue> $items
                     * @return array<TValue, TKey>
                     */
                    function flipEntries(array $items): array {
                        return array_flip($items);
                    }',
            ],
            'arrayFlipOptionalDuplicateKeysCombine' => [
                'code' => '<?php
                    /** @var array{a: \'x\', b?: \'x\'} $a */
                    $x = array_flip($a);',
                'assertions' => [
                    '$x===' => 'array{x: \'a\'|\'b\'}',
                ],
            ],
            'arrayFlipShapeDuplicateValuesCombineWithoutKnownOrder' => [
                'code' => '<?php
                    /** @var array{a: \'x\', b: \'x\'} $a */
                    $x = array_flip($a);',
                'assertions' => [
                    '$x===' => 'array{x: \'a\'|\'b\'}',
                ],
            ],
            'arrayFlipConditionalShapesCombineDuplicateValues' => [
                'code' => '<?php
                    /** @var bool $c */
                    $a = $c ? ["a" => "x", "b" => "x"] : ["b" => "x", "a" => "x"];
                    $x = array_flip($a);',
                'assertions' => [
                    '$x===' => 'array{x: \'a\'|\'b\'}',
                ],
            ],
            'arrayFlipClassStringKeysStayClassStrings' => [
                'code' => '<?php
                    class Foo {}
                    $x = array_flip([Foo::class => \'foo\']);',
                'assertions' => [
                    '$x===' => 'array{foo: Foo::class}',
                ],
            ],
            'arrayFlipDisjointShapesStayNonEmpty' => [
                'code' => '<?php
                    /** @var bool $c */
                    $a = $c ? [\'a\' => \'x\'] : [\'b\' => \'y\'];
                    $x = array_flip($a);',
                'assertions' => [
                    '$x===' => 'non-empty-array{x?: \'a\', y?: \'b\'}',
                ],
            ],
            'arrayAnyAllReturnBoolWithTypedCallback' => [
                'code' => '<?php
                    $a = ["one" => 1, "two" => 3];
                    $b = array_any($a, fn (int $value, string $key): bool => $value > 1);
                    $c = array_all($a, fn (int $value, string $key): bool => $value > 1);',
                'assertions' => [
                    '$b===' => 'bool',
                    '$c===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayAnyAllInferClosureParams' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getMap(): array { return ["one" => 1]; }
                    /** @return list<DateTime> */
                    function getDates(): array { return []; }

                    $map = getMap();
                    $dates = getDates();

                    $a = array_any($map, fn ($value, $key) => strlen($key) > $value);
                    $b = array_all($map, function ($value, $key): bool {
                        return strlen($key) > $value;
                    });
                    $c = array_all($dates, fn ($date, $index) => $date->getTimestamp() > $index);
                    $d = array_find_key($map, fn ($value, $key) => strlen($key) > $value);',
                'assertions' => [
                    '$a===' => 'bool',
                    '$b===' => 'bool',
                    '$c===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayAnyAllPureCallbackInPureFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param list<int> $list
                     */
                    function hasPositive(array $list): bool {
                        return array_any($list, fn (int $i): bool => $i > 0)
                            && !array_all($list, fn (int $i): bool => $i > 10);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayFirstLastReturnValueType' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getList(): array { return []; }
                    /** @return non-empty-list<int> */
                    function getNonEmptyList(): array { return [1]; }
                    /** @return array<string, int> */
                    function getMap(): array { return []; }
                    /** @return non-empty-array<string, int> */
                    function getNonEmptyMap(): array { return ["a" => 1]; }
                    /** @return array{a: int, b?: string} */
                    function getShape(): array { return ["a" => 1]; }
                    /** @return array{a?: int, b?: string} */
                    function getOptionalShape(): array { return []; }
                    /** @return array{a: int, ...<string, float>} */
                    function getUnsealedShape(): array { return ["a" => 1]; }
                    /** @return list{0?: int, ...<string>} */
                    function getOptionalUnsealedList(): array { return []; }
                    /** @return list<int>|non-empty-list<string> */
                    function getUnion(): array { return []; }

                    $empty = array_first([]);
                    $list = array_first(getList());
                    $nonEmptyList = array_last(getNonEmptyList());
                    $map = array_last(getMap());
                    $nonEmptyMap = array_first(getNonEmptyMap());
                    $shape = array_first(getShape());
                    $optionalShape = array_last(getOptionalShape());
                    $unsealedShape = array_last(getUnsealedShape());
                    $optionalUnsealedList = array_first(getOptionalUnsealedList());
                    $optionalUnsealedListLast = array_last(getOptionalUnsealedList());
                    $union = array_first(getUnion());
                    $named = array_first(array: getNonEmptyList());',
                'assertions' => [
                    '$empty===' => 'null',
                    '$list===' => 'int|null',
                    '$nonEmptyList===' => 'int',
                    '$map===' => 'int|null',
                    '$nonEmptyMap===' => 'int',
                    '$shape===' => 'int|string',
                    '$optionalShape===' => 'int|null|string',
                    '$unsealedShape===' => 'float|int',
                    '$optionalUnsealedList===' => 'int|null',
                    '$optionalUnsealedListLast===' => 'int|null|string',
                    '$union===' => 'int|null|string',
                    '$named===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'arrayFirstLastListElement' => [
                'code' => '<?php
                    /** @return list{int, string} */
                    function getPair(): array { return [1, "a"]; }
                    /** @return list{0: int, 1: string, 2?: float} */
                    function getTriple(): array { return [1, "a"]; }
                    /** @return list{int, ...<string>} */
                    function getHeadAndTail(): array { return [1]; }
                    /** @return array{0: int, a: string} */
                    function getShapeWithKeyZero(): array { return [1, "a" => "b"]; }

                    $pairFirst = array_first(getPair());
                    $pairLast = array_last(getPair());
                    $tripleLast = array_last(getTriple());
                    $tailFirst = array_first(getHeadAndTail());
                    $tailLast = array_last(getHeadAndTail());
                    $literalFirst = array_first([1, "a"]);
                    $literalLast = array_last([1, "a"]);
                    $shapeFirst = array_first(getShapeWithKeyZero());',
                'assertions' => [
                    '$pairFirst===' => 'int',
                    '$pairLast===' => 'string',
                    '$tripleLast===' => 'float|string',
                    '$tailFirst===' => 'int',
                    '$tailLast===' => 'int|string',
                    '$literalFirst===' => '1',
                    '$literalLast===' => '\'a\'',
                    '$shapeFirst===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'arrayFirstLastTemplateArguments' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-array<string, int>
                     * @param T $arr
                     */
                    function firstOfBound(array $arr): int {
                        return array_first($arr);
                    }

                    /**
                     * @template T of list<int>
                     * @param T $arr
                     */
                    function lastOfBound(array $arr): ?int {
                        return array_last($arr);
                    }

                    /**
                     * @template T of non-empty-array<string, string>
                     * @param T|array<string, int> $arr
                     */
                    function firstOfArrayUnion(array $arr): void {
                        $first = array_first($arr);
                        /** @psalm-check-type-exact $first = int|null|string */
                    }

                    /**
                     * @template T of array{b: string}
                     * @param T|array{a?: int} $arr
                     */
                    function lastOfShapeUnion(array $arr): void {
                        $last = array_last($arr);
                        /** @psalm-check-type-exact $last = int|null|string */
                    }

                    /**
                     * @template T of non-empty-array<string, int>
                     * @template U of non-empty-array<string, string>
                     * @param T|U $arr
                     */
                    function firstOfTemplateUnion(array $arr): void {
                        $first = array_first($arr);
                        /** @psalm-check-type-exact $first = int|string */
                    }

                    /**
                     * @template T
                     * @param non-empty-list<T> $arr
                     * @return T
                     */
                    function firstElement(array $arr) {
                        return array_first($arr);
                    }

                    /**
                     * @template T
                     * @param array<string, T> $arr
                     * @return T|null
                     */
                    function lastElement(array $arr) {
                        return array_last($arr);
                    }

                    $a = firstElement([new DateTime()]);
                    $b = lastElement(["a" => 1]);',
                'assertions' => [
                    '$a===' => 'DateTime',
                    '$b===' => '1|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'arrayFirstLastIgnoreNullAndFalseArguments' => [
                'code' => '<?php
                    /** @return array<string, int>|null */
                    function getNullableMap(): ?array { return null; }
                    /** @return non-empty-list<string>|false */
                    function getFalsableList() { return false; }

                    $nullable = array_first(getNullableMap());
                    $falsable = array_last(getFalsableList());',
                'assertions' => [
                    '$nullable===' => 'int|null',
                    '$falsable===' => 'string',
                ],
                'ignored_issues' => ['PossiblyNullArgument', 'PossiblyFalseArgument'],
                'php_version' => '8.5',
            ],
            'arrayFirstLastNullFollowsIgnoreInternalFunctionNullReturn' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function first(array $list): int {
                        return array_first($list);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'arrayPopShiftListElement' => [
                'code' => '<?php
                    /** @return list{int, string} */
                    function getPair(): array { return [1, "a"]; }
                    /** @return list{0: int, 1: string, 2?: float} */
                    function getTriple(): array { return [1, "a"]; }

                    $pair = getPair();
                    $pairLast = array_pop($pair);
                    $triple = getTriple();
                    $tripleLast = array_pop($triple);
                    $literal = [1, "a"];
                    $literalLast = array_pop($literal);
                    $literalFirst = array_shift($literal);',
                'assertions' => [
                    '$pairLast===' => 'string',
                    '$tripleLast===' => 'float|string',
                    '$literalLast===' => '\'a\'',
                    '$literalFirst===' => '1',
                ],
            ],
            'arrayPopOptionalLastElement' => [
                'code' => '<?php
                    /** @return list{0: int, 1: string, 2?: float} */
                    function getTriple(): array { return [1, "a"]; }
                    /** @return list{0: int, 1?: string} */
                    function getPair(): array { return [1]; }

                    $triple = getTriple();
                    array_pop($triple);
                    $pair = getPair();
                    array_pop($pair);',
                'assertions' => [
                    '$triple===' => 'list{0: int, 1?: string}',
                    '$pair===' => 'list{0?: int}',
                ],
            ],
            'arrayPopShiftTemplateBound' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-list<int>
                     * @param T $arr
                     * @return list<int>
                     */
                    function withoutLast(array $arr): array {
                        $last = array_pop($arr);
                        /** @psalm-check-type-exact $last = int */
                        /** @psalm-check-type-exact $arr = list<int> */
                        return $arr;
                    }

                    /**
                     * @template T of list{int, string}
                     * @param T $arr
                     * @return list{string}
                     */
                    function withoutFirst(array $arr): array {
                        $first = array_shift($arr);
                        /** @psalm-check-type-exact $first = int */
                        /** @psalm-check-type-exact $arr = list{string} */
                        return $arr;
                    }

                    /**
                     * @template T
                     * @param non-empty-list<T> $arr
                     * @return T
                     */
                    function lastElement(array $arr) {
                        return array_pop($arr);
                    }

                    $a = lastElement([new DateTime()]);',
                'assertions' => [
                    '$a===' => 'DateTime',
                ],
            ],
            'arrayPopShiftUnionOfTemplateArrays' => [
                'code' => '<?php
                    /**
                     * @template T of list{int}
                     * @template U of list{string, float}
                     * @param T $t
                     * @param U $u
                     */
                    function f(array $t, array $u, bool $b): void {
                        $x = $b ? $t : $u;
                        $popped = array_pop($x);
                        /** @psalm-check-type-exact $popped = float|int */
                        /** @psalm-check-type-exact $x = list{0?: string} */
                        $y = $b ? $t : $u;
                        $shifted = array_shift($y);
                        /** @psalm-check-type-exact $shifted = int|string */
                        /** @psalm-check-type-exact $y = list{0?: float} */
                    }

                    /**
                     * @template T of list<int>
                     * @param T $t
                     * @param list{string} $l
                     */
                    function g(array $t, array $l, bool $b): void {
                        $x = $b ? $t : $l;
                        $popped = array_pop($x);
                        /** @psalm-check-type-exact $popped = int|null|string */
                        /** @psalm-check-type-exact $x = list<int> */
                    }',
            ],
            'arrayPopSeveralOptionalElements' => [
                'code' => '<?php
                    /** @return list{0: int, 1?: string, 2?: float} */
                    function get(): array { return [1]; }

                    $l = get();
                    $last = array_pop($l);',
                'assertions' => [
                    '$last===' => 'float|int|string',
                    '$l===' => 'list{0?: int, 1?: string}',
                ],
            ],
            'arrayPopShiftUnsealedList' => [
                'code' => '<?php
                    /** @return list{int, string, ...<float>} */
                    function get(): array { return [1, "a"]; }

                    $l = get();
                    $last = array_pop($l);
                    $m = get();
                    $first = array_shift($m);',
                'assertions' => [
                    '$last===' => 'float|string',
                    '$first===' => 'int',
                    '$m===' => 'list{string, ...<float>}',
                ],
            ],
            'arrayPopShiftIgnoreNonArrayMembers' => [
                'code' => '<?php
                    /** @param list<int>|string $l */
                    function f($l): void {
                        $popped = array_pop($l);
                        /** @psalm-check-type-exact $popped = int|null */
                    }

                    /** @param list{int, string}|DateTime $l */
                    function g($l): void {
                        $shifted = array_shift($l);
                        /** @psalm-check-type-exact $shifted = int */
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument'],
            ],
            'arrayFirstIgnoreNonArrayMembers' => [
                'code' => '<?php
                    /** @param non-empty-list<int>|string $l */
                    function f($l): void {
                        $first = array_first($l);
                        /** @psalm-check-type-exact $first = int */
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument'],
                'php_version' => '8.5',
            ],
            'arrayPopShiftOffset' => [
                'code' => '<?php
                    $a = [[1, "s"]];
                    array_pop($a[0]);
                    $popped = array_pop($a[0]);

                    /** @param array<string, list{int, string}> $m */
                    function f(array $m, string $k): void {
                        array_shift($m[$k]);
                        $shifted = array_shift($m[$k]);
                        /** @psalm-check-type-exact $shifted = string */
                    }

                    /** @param array<string, list{int, string}> $m */
                    function h(array $m, string $k, string $other_k): void {
                        array_shift($m[$k]);
                        $k = $other_k;
                        $shifted = array_shift($m[$k]);
                        /** @psalm-check-type-exact $shifted = int|string */
                    }

                    function g(): int {
                        $l = [[1, 2]];
                        $i = 0;
                        array_pop($l[$i++]);
                        /** @psalm-check-type-exact $i = 1 */
                        return $i;
                    }',
                'assertions' => [
                    '$popped===' => '1',
                ],
            ],
            'arrayPopShiftEmptyTemplateArray' => [
                'code' => '<?php
                    /**
                     * @template T of list<int>
                     * @param T $a
                     * @return T
                     */
                    function f(array $a): array {
                        if (!$a) {
                            array_pop($a);
                            array_shift($a);
                        }
                        return $a;
                    }',
            ],
            'arrayAnyAllCallbackOfCallResult' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getMap(): array { return ["one" => 1]; }

                    $a = array_any(getMap(), fn (int $value, mixed $key): bool => $value > 0);
                    $b = array_all(getMap(), fn (int $value, string $key): bool => $key !== "");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayIntersectKeyDropsKeysTheFirstArrayCannotHave' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<string, int> $a */
                    $a = [];
                    $r = array_intersect_key($a, [1 => 'a']);

                    /** @psalm-check-type-exact $r = array<string, int> */
                    PHP,
                'assertions' => [],
            ],
            'arrayIntersectKeyWithUnpackedArgumentKeepsTheKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<string, int> $a */
                    $a = [];
                    $others = [['x' => 1]];
                    $r = array_intersect_key($a, ...$others);

                    /** @psalm-check-type-exact $r = array<'x', int> */
                    PHP,
                'assertions' => [],
            ],
            'arrayIntersectKeyWithoutSealedShapeKeepsTheKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<string, int> $a */
                    $a = [];
                    /** @var array<string, int> $b */
                    $b = [];
                    $r = array_intersect_key($a, $b);

                    /** @psalm-check-type-exact $r = array<string, int> */
                    PHP,
                'assertions' => [],
            ],
            'arrayIntersectKeyKeepsTheKeysSharedByAllSealedShapes' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<string, int> $a */
                    $a = [];
                    /** @var array<string, int> $unknown */
                    $unknown = [];
                    $r = array_intersect_key($a, ['x' => 1, 'y' => 2, 'z' => 3], $unknown, ['y' => 1, 'z' => 1, 'w' => 1]);

                    /** @psalm-check-type-exact $r = array<'y'|'z', int> */
                    PHP,
                'assertions' => [],
            ],
            'arrayIntersectKeyKeepsTheKeysOfASealedShape' => [
                'code' => <<<'PHP'
                    <?php
                    $default = ['foo' => 'foo', 'bar' => 'bar'];

                    /** @var array<string, int> $a */
                    $a = [];
                    $r = array_intersect_key($a, $default);

                    /** @psalm-check-type-exact $r = array<'bar'|'foo', int> */
                    PHP,
                'assertions' => [],
            ],
            'arrayIntersectKeyKeepsTheShapeOfTheFirstArray' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: string, c?: bool} $x
                     * @param array{a: true, b?: true, c: true, d: true} $o
                     */
                    function f(array $x, array $o): void {
                        $one = array_intersect_key($x, ["a" => true]);
                        /** @psalm-check-type-exact $one = array{a: int} */
                        $optional = array_intersect_key($x, $o);
                        /** @psalm-check-type-exact $optional = array{a: int, b?: string, c?: bool} */
                        $several = array_intersect_key($x, $o, ["b" => 1, "c" => 1]);
                        /** @psalm-check-type-exact $several = array{b?: string, c?: bool} */
                        $none = array_intersect_key($x, ["d" => true]);
                        /** @psalm-check-type-exact $none = array<never, never> */
                        $empty = array_intersect_key($x, []);
                        /** @psalm-check-type-exact $empty = array<never, never> */
                    }',
            ],
            'arrayIntersectKeyOfAnUnsealedShapeWithASealedShape' => [
                'code' => '<?php
                    /** @param array{a: int, ...<string, bool>} $x */
                    function f(array $x): void {
                        $r = array_intersect_key($x, ["a" => 1, "b" => 1, 5 => 1], ["a" => 1, "b" => 1, "c" => 1, 5 => 1]);
                        /** @psalm-check-type-exact $r = array{a: int, b?: bool, 5?: bool} */
                        $only_rest = array_intersect_key($x, ["b" => 1]);
                        /** @psalm-check-type-exact $only_rest = array{b?: bool} */
                    }

                    /** @param array{a: int, ...<int, bool>} $x */
                    function g(array $x): void {
                        $r = array_intersect_key($x, ["a" => 1, "b" => 1, 5 => 1]);
                        /** @psalm-check-type-exact $r = array{a: int, 5?: bool} */
                    }',
            ],
            'arrayIntersectKeyOfAShapeWithUnknownKeysMakesItsKeysOptional' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: string} $x
                     * @param array{a: int, ...<string, bool>} $rest
                     * @param array<string, int> $strings
                     * @param array<int, int> $ints
                     * @param array{b: int, ...} $unsealed
                     * @param array{a: 1}|array<int, string>|null $union
                     */
                    function f(array $x, array $rest, array $strings, array $ints, array $unsealed, ?array $union): void {
                        $r1 = array_intersect_key($x, $strings);
                        /** @psalm-check-type-exact $r1 = array{a?: int, b?: string} */
                        $r2 = array_intersect_key($x, $ints);
                        /** @psalm-check-type-exact $r2 = array<never, never> */
                        $r3 = array_intersect_key($x, $unsealed);
                        /** @psalm-check-type-exact $r3 = array{a?: int, b: string} */
                        $r4 = array_intersect_key($rest, $unsealed);
                        /** @psalm-check-type-exact $r4 = array{a?: int, ...<string, bool>} */
                        /** @psalm-suppress PossiblyNullArgument */
                        $r5 = array_intersect_key($x, $union);
                        /** @psalm-check-type-exact $r5 = array{a?: int, b?: string} */
                    }',
            ],
            'arrayIntersectKeyOfAListKeepsAListOnlyWithoutAGap' => [
                'code' => '<?php
                    /**
                     * @param list{int, string, bool} $l
                     * @param list<string> $cells
                     * @param list{0: int, 1?: int} $two
                     * @param array{1?: true, 2: true} $gap
                     */
                    function f(array $l, array $cells, array $two, array $gap): void {
                        $r1 = array_intersect_key($l, $two);
                        /** @psalm-check-type-exact $r1 = list{0: int, 1?: string} */
                        $r2 = array_intersect_key($l, $cells);
                        /** @psalm-check-type-exact $r2 = list{0?: int, 1?: string, 2?: bool} */
                        $r3 = array_intersect_key($cells, [1, 2]);
                        /** @psalm-check-type-exact $r3 = list{0?: string, 1?: string} */
                        $r4 = array_intersect_key($l, $gap);
                        /** @psalm-check-type-exact $r4 = array{1?: string, 2: bool} */
                        $r5 = array_intersect_key($cells, ["0" => 1, "5" => 1]);
                        /** @psalm-check-type-exact $r5 = array{0?: string, 5?: string} */
                    }',
            ],
            'arrayIntersectKeyOfAGenericListWithUnknownKeysHasNoKnownKey' => [
                'code' => '<?php
                    /**
                     * @param list<string> $l
                     * @param non-empty-list<string> $non_empty
                     * @param array<int, bool> $ints
                     * @param list<bool> $other
                     */
                    function f(array $l, array $non_empty, array $ints, array $other): void {
                        $r1 = array_intersect_key($l, $ints);
                        /** @psalm-check-type-exact $r1 = array<int<0, max>, string> */
                        echo $r1[0];
                        $r2 = array_intersect_key($non_empty, $ints);
                        /** @psalm-check-type-exact $r2 = array<int<0, max>, string> */
                        $r3 = array_intersect_key($non_empty, $other);
                        /** @psalm-check-type-exact $r3 = list<string> */
                    }',
            ],
            'arrayIntersectKeyKeepsTheClassStringKeysOfTheShape' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @return array<class-string, int> */
                    function f(): array {
                        return array_intersect_key([Foo::class => 1, Bar::class => 2], [Foo::class => true]);
                    }

                    /**
                     * @param array{a: int, ...<class-string, int>} $x
                     * @return array<class-string, int>
                     */
                    function g(array $x): array {
                        return array_intersect_key($x, [Foo::class => true]);
                    }',
            ],
            'arrayIntersectKeyOfMergedDefaultsIsStringKeyed' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, mixed> */
                    function foo(array $values) {
                        $default = ['foo' => 'foo', 'bar' => 'bar'];

                        return array_intersect_key(array_merge($default, $values), $default);
                    }
                    PHP,
                'assertions' => [],
            ],
            'arrayFilterOfAnArrayOrMixedKeepsAnArrayType' => [
                'code' => '<?php
                    /** @var mixed $maybe */
                    $maybe = 1;
                    $bar = $maybe ?? [];
                    $filtered = array_filter($bar);',
                'assertions' => [
                    '$filtered' => 'array<array-key, non-empty-mixed>',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'arrayFilterOfAnArrayOrMixedIsNotEmpty' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $array
                     */
                    function foo(array $array): void {
                        $bar = $array["key"] ?? [];
                        $filtered = array_filter($bar);

                        if (count($filtered) !== 1) {
                            throw new Exception();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'arrayMapWithATypedVariadicCallbackAndSeveralArrays' => [
                'code' => '<?php
                    /**
                     * @param list<int> $x
                     * @param list<int> $y
                     * @param list<int> $z
                     * @return list<int>
                     */
                    function sums(array $x, array $y, array $z): array {
                        return array_map(static fn (int ...$values): int => array_sum($values), $x, $y, $z);
                    }',
            ],
            'arrayMapWithAVariadicCallbackAndSeveralArrays' => [
                'code' => '<?php
                    /**
                     * @param list<int> $x
                     * @param list<int> $y
                     * @param list<int> $z
                     * @return list<array<array-key, int>>
                     */
                    function zip(array $x, array $y, array $z): array {
                        return array_map(static fn (...$values): array => $values, $x, $y, $z);
                    }',
            ],
            'arrayMapWithACallbackUsingFuncGetArgsAndSeveralArrays' => [
                'code' => '<?php
                    /**
                     * @param list<int> $x
                     * @param list<int> $y
                     * @param list<int> $z
                     */
                    function zip(array $x, array $y, array $z): array {
                        return array_map(static fn ($_): array => func_get_args(), $x, $y, $z);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnTypeCoercion'],
            ],
            'arrayUniqueOfStringableObjects' => [
                'code' => '<?php
                    /**
                     * @param list<stringable-object> $objects
                     * @return list<stringable-object>
                     */
                    function unique(array $objects): array {
                        return array_values(array_unique($objects));
                    }',
            ],
            'arrayUniqueOfValuesThatConvertToStrings' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string {
                            return "name";
                        }
                    }

                    /** @var list<string> $strings */
                    $strings = [];
                    /** @var array<string, int|float|bool|null> $scalars */
                    $scalars = [];
                    /** @var list<Name> $names */
                    $names = [];
                    /** @var list<array<array-key, mixed>> $arrays */
                    $arrays = [];
                    /** @var list<mixed> $mixed */
                    $mixed = [];
                    /** @var list<stdClass> $objects */
                    $objects = [];

                    $a = array_unique($strings);
                    $b = array_unique($scalars, SORT_STRING);
                    $c = array_unique($names, SORT_LOCALE_STRING);
                    $d = array_unique($arrays);
                    $e = array_unique($mixed);
                    $f = array_unique($objects, SORT_REGULAR);
                    $g = array_unique(array: $objects, flags: SORT_REGULAR);
                    $h = array_unique($objects, SORT_NUMERIC);
                    $i = array_unique($objects, (int) $mixed[0]);
                    $j = array_unique($objects, ...[SORT_REGULAR]);',
                'assertions' => [
                    '$a===' => 'array<int<0, max>, string>',
                ],
                'ignored_issues' => ['DeprecatedConstant', 'MixedArgumentTypeCoercion', 'MixedArgument', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsWithKeysThatTheArrayMayHave' => [
                'code' => '<?php
                    /**
                     * @param list<int> $list
                     * @param array<int, string> $ints
                     * @param array<string, int> $strings
                     * @param array<array-key, int> $keys
                     * @param list<int>|array<string, int> $either
                     * @param array{a: int, ...} $shape
                     */
                    function f(array $list, array $ints, array $strings, array $keys, array $either, array $shape, array $any, string $s): bool {
                        return array_key_exists("5", $list)
                            || array_key_exists("5", $ints)
                            || array_key_exists("a", $strings)
                            || array_key_exists("a", $keys)
                            || array_key_exists("a", $either)
                            || array_key_exists("b", $shape)
                            || array_key_exists("a", $any)
                            || array_key_exists($s, $list)
                            || array_key_exists(1, $list);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMergeAccumulatesInALoop' => [
                'code' => '<?php
                    $array = [];

                    for ($i = 0; $i <= 5; ++$i) {
                        $array = array_merge($array, [$i]);
                    }',
                'assertions' => [
                    '$array===' => 'non-empty-list<int<0, 5>>',
                ],
            ],
            'arrayMergeWithANullableAccumulatorInALoop' => [
                'code' => '<?php
                    /** @param list<array{a: int}> $rows */
                    function merge(array $rows): void {
                        $r = null;
                        foreach ($rows as $row) {
                            $r = $r === null ? $row : array_merge($r, ["b" => "x"]);
                        }
                        $a = $r === null ? null : $r["a"];
                        /** @psalm-check-type-exact $a = int|null */;
                    }',
            ],
            'arrayMergeAfterAnArrayOfUnknownLengthPutsTheNextElementsInTheRest' => [
                'code' => '<?php
                    /** @param list{int, ...<string>} $list */
                    function f(array $list): void {
                        $merged = array_merge($list, [true]);
                        /** @psalm-check-type-exact $merged = list{int, ...<string|true>} */
                    }',
            ],
            'arrayMergeAfterStringKeysKeepsTheOffsetsOfTheNextList' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $generic
                     * @param array{a: int, ...<string, int>} $shape
                     */
                    function f(array $generic, array $shape): void {
                        $after_generic = array_merge($generic, ["x"]);
                        $after_shape = array_merge($shape, ["x"]);
                        /** @psalm-check-type-exact $after_generic = array{0: "x", ...<string, int>} */
                        /** @psalm-check-type-exact $after_shape = array{0: "x", a: int, ...<string, int>} */
                    }',
            ],
            'arrayMergeAfterAnOptionalElementPutsTheNextElementsInTheRest' => [
                'code' => '<?php
                    /** @param list{0?: string} $optional */
                    function f(array $optional): void {
                        $merged = array_merge($optional, [1]);
                        /** @psalm-check-type-exact $merged = non-empty-list<1|string> */
                    }',
            ],
            'arrayMergeAfterAnOptionalIntKeyPutsTheNextIntKeysOfTheShapeInTheRest' => [
                'code' => '<?php
                    /**
                     * @param array{0?: string, 1: int} $first
                     * @param array{0: int, 1?: string, 2: bool} $middle
                     * @param array{0?: string, b: int, 1: bool} $before_string_key
                     */
                    function f(array $first, array $middle, array $before_string_key): void {
                        $after_first = array_merge(["a" => 1], $first);
                        $after_middle = array_merge(["a" => 1], $middle);
                        $after_string_key = array_merge(["a" => 1], $before_string_key);
                        $before_list = array_merge($first, [true]);
                        $after_list = array_merge([1.5], $first);
                        /** @psalm-check-type-exact $after_first = array{a: 1, ...<int, int|string>} */
                        /** @psalm-check-type-exact $after_middle = array{a: 1, ...<int, bool|int|string>} */
                        /** @psalm-check-type-exact $after_string_key = array{a: 1, b: int, ...<int, bool|string>} */
                        /** @psalm-check-type-exact $before_list = non-empty-list<int|string|true> */
                        /** @psalm-check-type-exact $after_list = list{1.5, ...<int|string>} */
                    }',
            ],
            'arrayMergeOfAShapeThatIsNotAListPutsItsSeveralIntKeysInTheRest' => [
                'code' => '<?php
                    /**
                     * @param array{1: int, 0?: string} $optional_last
                     * @param array{5: int, 3: string} $sealed
                     * @param array{0: int, 1: string} $in_order
                     */
                    function f(array $optional_last, array $sealed, array $in_order): void {
                        $after_optional_last = array_merge(["a" => 1], $optional_last);
                        $after_sealed = array_merge(["a" => 1], $sealed);
                        $after_in_order = array_merge(["a" => 1], $in_order);
                        $before_list = array_merge($sealed, [true]);
                        $after_list = array_merge([1.5], $sealed);
                        /** @psalm-check-type-exact $after_optional_last = array{a: 1, ...<int, int|string>} */
                        /** @psalm-check-type-exact $after_sealed = array{a: 1, ...<int, int|string>} */
                        /** @psalm-check-type-exact $after_in_order = array{a: 1, ...<int, int|string>} */
                        /** @psalm-check-type-exact $before_list = non-empty-list<int|string|true> */
                        /** @psalm-check-type-exact $after_list = list{1.5, ...<int|string>} */
                    }',
            ],
            'arrayMergeOfAShapeWithUnknownIntKeysPutsItsIntKeysInTheRest' => [
                'code' => '<?php
                    /**
                     * @param array{9: int, ...<int, string>} $int_rest
                     * @param array{9: int, ...<array-key, string>} $any_rest
                     */
                    function f(array $int_rest, array $any_rest): void {
                        $after_int = array_merge(["a" => 1], $int_rest);
                        $after_any = array_merge(["a" => 1], $any_rest);
                        $alone = array_merge($int_rest);
                        /** @psalm-check-type-exact $after_int = array{a: 1, ...<int, int|string>} */
                        /** @psalm-check-type-exact $after_any = array{a: 1|string, ...<array-key, int|string>} */
                        /** @psalm-check-type-exact $alone = non-empty-list<int|string> */
                    }',
            ],
            'arrayMergeKeepsTheOffsetsOfTheIntKeysNoOtherIntKeyCanPrecede' => [
                'code' => '<?php
                    /**
                     * @param list{int, ...<string>} $list_rest
                     * @param array{9: int, ...<string, string>} $string_rest
                     * @param array{7: int} $single
                     * @param array{b?: string, 1: int} $optional_string_key
                     * @param list{0: int, 1?: string} $optional_last
                     * @param array{0?: string, 1: int} $replaced
                     */
                    function f(
                        array $list_rest,
                        array $string_rest,
                        array $single,
                        array $optional_string_key,
                        array $optional_last,
                        array $replaced
                    ): void {
                        $after_list_rest = array_merge(["a" => 1], $list_rest);
                        $after_string_rest = array_merge(["a" => 1], $string_rest);
                        $after_single = array_merge(["a" => 1], $single);
                        $after_optional_string_key = array_merge(["a" => 1], $optional_string_key);
                        $after_optional_last = array_merge($optional_last, [true]);
                        $after_replace = array_replace(["a" => 1], $replaced);
                        /** @psalm-check-type-exact $after_list_rest = array{0: int, a: 1, ...<int<0, max>, string>} */
                        /** @psalm-check-type-exact $after_string_rest = array{0: int, a: 1|string, ...<string, string>} */
                        /** @psalm-check-type-exact $after_single = array{0: int, a: 1} */
                        /** @psalm-check-type-exact $after_optional_string_key = array{0: int, a: 1, b?: string} */
                        /** @psalm-check-type-exact $after_optional_last = list{int, ...<string|true>} */
                        /** @psalm-check-type-exact $after_replace = array{0?: string, 1: int, a: 1} */
                    }',
            ],
            'arrayMapOnATemplateBoundedByAListKeepsTheList' => [
                'code' => '<?php
                    /**
                     * @template T of list<string>
                     * @param T $v
                     * @return list<string>
                     */
                    function f(array $v): array {
                        return array_map(fn(string $i) => $i, $v);
                    }',
            ],
            'arrayMapOnAUnionOfAnArrayAndATemplateBoundedByAListKeepsTheStringKeys' => [
                'code' => '<?php
                    /**
                     * @template T of list<int>
                     * @param array<string, int>|T $v
                     * @return array<array-key, int>
                     */
                    function f(array $v): array {
                        return array_map(fn(int $i) => $i + 1, $v);
                    }',
            ],
            'arrayMapOnATemplateBoundedByANonEmptyListKeepsThat' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-list<int>
                     * @param T $v
                     * @return non-empty-list<string>
                     */
                    function f(array $v): array {
                        return array_map(fn(int $i) => (string) $i, $v);
                    }',
            ],
            'arrayMapOnATemplateBoundedByAnArrayKeepsTheKeys' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $v
                     * @return array<string, string>
                     */
                    function f(array $v): array {
                        return array_map(fn(int $i) => (string) $i, $v);
                    }',
            ],
            'arrayMergeRecursiveOfShapesWithoutSharedKeys' => [
                'code' => '<?php
                    /**
                     * @param array{name: string} $a
                     * @param array{age: int} $b
                     * @return array{name: string, age: int}
                     */
                    function merge(array $a, array $b): array {
                        return array_merge_recursive($a, $b);
                    }

                    $a = ["name" => "a"];
                    $b = ["age" => 1];
                    $merged = array_merge_recursive($a, $b);',
                'assertions' => [
                    '$merged===' => "array{age: 1, name: 'a'}",
                ],
            ],
            'arrayMergeRecursiveOfShapesWithSharedKeysListsTheirValues' => [
                'code' => '<?php
                    $a = ["name" => "a"];
                    $b = ["name" => "b", "age" => 1];
                    $merged = array_merge_recursive($a, $b);
                    $three = array_merge_recursive(["a" => 1], ["b" => 2], ["a" => null, "b" => 4, 0 => "x"]);
                    $config = array_merge_recursive(
                        ["db" => ["host" => "localhost", "port" => 3306, "options" => ["timeout" => 5]]],
                        ["db" => ["host" => "db", "options" => ["timeout" => 10, "ssl" => true]], "debug" => false],
                    );
                    $scalar_and_array = array_merge_recursive(["k" => "s"], ["k" => ["a" => 1, 3 => "y"]], ["k" => []]);',
                'assertions' => [
                    '$merged===' => "array{age: 1, name: list{'a', 'b'}}",
                    '$three===' => "array{0: 'x', a: list{1, null}, b: list{2, 4}}",
                    '$config===' => "array{db: array{host: list{'localhost', 'db'}, options: array{ssl: true, timeout: list{5, 10}}, port: 3306}, debug: false}",
                    '$scalar_and_array===' => "array{k: array{0: 's', 1: 'y', a: 1}}",
                ],
            ],
            'arrayMergeRecursiveOfArraysThatMayShareAKeyMayHaveArraysUnderIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $a
                     * @param array<string, int> $b
                     * @param list<string> $c
                     * @param array{a?: int} $d
                     */
                    function f(array $a, array $b, array $c, array $d): void {
                        $strings = array_merge_recursive($a, $b);
                        /** @psalm-check-type-exact $strings = array<string, int|non-empty-array<array-key, mixed>> */;
                        $lists = array_merge_recursive($c, $c);
                        /** @psalm-check-type-exact $lists = list<string> */;
                        $optional = array_merge_recursive(["a" => 1], $d);
                        /** @psalm-check-type-exact $optional = array<"a", int|non-empty-array<array-key, mixed>> */;
                        $int_keys_kept = array_merge_recursive(["k" => [5 => "x"]], ["k" => "t"]);
                        /** @psalm-check-type-exact $int_keys_kept = array<"k", "t"|non-empty-array<array-key, mixed>> */;
                    }',
            ],
            'arrayMergeRecursiveOfArraysOfListsKeepsTheLists' => [
                'code' => '<?php
                    /**
                     * @param array<string, list<int>> $a
                     * @param array<string, non-empty-list<string>> $b
                     * @param array<string, list{int, string}> $c
                     */
                    function f(array $a, array $b, array $c): void {
                        $same = array_merge_recursive($a, $a);
                        /** @psalm-check-type-exact $same = array<string, list<int>> */;
                        $different = array_merge_recursive($a, $b);
                        /** @psalm-check-type-exact $different = array<string, list<int|string>> */;
                        $sealed = array_merge_recursive($c, $c);
                        /** @psalm-check-type-exact $sealed = array<string, list<int|string>> */;
                    }',
            ],
            'arrayMergeRecursiveOfListsUnderASharedKeyAppendsThem' => [
                'code' => '<?php
                    /**
                     * @param list<int> $a
                     * @param list<int> $b
                     * @return list<int>
                     */
                    function lists(array $a, array $b): array {
                        return array_merge_recursive(["k" => $a], ["k" => $b])["k"];
                    }

                    /**
                     * @param list<int> $a
                     * @param non-empty-list<string> $c
                     * @param array{from: list<mixed>, where: list<mixed>} $bindings
                     * @param array{from: list<mixed>, where: list<mixed>} $other
                     * @param array{a: int, ...<int, string>} $int_keys
                     */
                    function f(array $a, array $c, array $bindings, array $other, array $int_keys): void {
                        $non_empty = array_merge_recursive(["k" => $a], ["k" => $c]);
                        /** @psalm-check-type-exact $non_empty = array{k: non-empty-list<int|string>} */;
                        $scalar = array_merge_recursive(["k" => 1], ["k" => $a], ["k" => null]);
                        /** @psalm-check-type-exact $scalar = array{k: list{1, ...<int|null>}} */;
                        $merged_bindings = array_merge_recursive($bindings, $other);
                        /** @psalm-check-type-exact $merged_bindings = array{from: list<mixed>, where: list<mixed>} */;
                        $shape_and_list = array_merge_recursive(["k" => ["a" => 1]], ["k" => $a]);
                        /** @psalm-check-type-exact $shape_and_list = array{k: array{a: 1, ...<int, int>}} */;
                        $unknown_int_keys = array_merge_recursive(["a" => 1], $int_keys);
                        /** @psalm-check-type-exact $unknown_int_keys = array{a: list{1, int}, ...<int, string>} */;
                        $unknown_int_keys_first = array_merge_recursive(["k" => $int_keys], ["k" => $a]);
                        /** @psalm-check-type-exact $unknown_int_keys_first = array<"k", array<array-key, mixed>> */;
                    }',
            ],
            'writeUnderTheLastKeyOfAListKeepsAList' => [
                'code' => '<?php
                    /**
                     * @param list<string> $names
                     * @return list<array{name: string, note: ?string}>
                     */
                    function annotate(array $names, string $note): array {
                        $entries = [];
                        foreach ($names as $name) {
                            $entries[] = ["name" => $name, "note" => null];
                            $key = array_key_last($entries);
                            $entries[$key]["note"] = $note;
                        }
                        return $entries;
                    }

                    /** @param list<array{n: int}> $l */
                    function maybeEmpty(array $l): void {
                        $k = array_key_first($l);
                        if ($k !== null) {
                            $l[$k]["n"] = 2;
                        }
                        /** @psalm-check-type-exact $l = list<array{n: int}> */;
                    }

                    /** @param list<array{n: int}> $l */
                    function anyKey(array $l, int $k): void {
                        $l[$k]["n"] = 2;
                        /** @psalm-check-type-exact $l = non-empty-array<int, array{n: int}> */;
                    }',
            ],
            'writeUnderTheLastKeyOfAListPassedByNameKeepsAList' => [
                'code' => '<?php
                    /** @param non-empty-list<array{n: int}> $l */
                    function named(array $l): void {
                        $l[array_key_last(array: $l)]["n"] = 2;
                        /** @psalm-check-type-exact $l = non-empty-list<array{n: int}> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayFunctionsOfAnInvokableLaterInIntersection' => [
                'code' => '<?php
                    interface Named {}
                    class StringHandlerClass { public function __invoke(string $value): int { return 1; } }

                    /** @var list<string> $xs */
                    $xs = [];
                    /** @var Named&StringHandlerClass $class */
                    $class = null;
                    array_map($class, $xs);
                    array_walk($xs, $class);
                    $filtered = array_filter($xs, $class);',
                'assertions' => [
                    '$filtered===' => 'array<int<0, max>, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMapOfAnInvokableObject' => [
                'code' => '<?php
                    final class IsLong {
                        public function __invoke(string $value): bool { return strlen($value) > 3; }
                    }

                    final class Notify {
                        public function __invoke(string $value): void {}
                    }

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function __invoke(string $key): mixed { return $this->value; }
                    }

                    final class Identity {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public function __invoke(mixed $value): mixed { return $value; }
                    }

                    /** @var list<string> $xs */
                    $xs = [];
                    /** @var Box<int> $box */
                    $box = new Box(1);

                    $long = array_map(new IsLong(), $xs);
                    $notified = array_map(new Notify(), $xs);
                    $boxed = array_map($box, $xs);
                    $same = array_map(new Identity(), $xs);',
                'assertions' => [
                    '$long===' => 'list<bool>',
                    '$notified===' => 'list<null>',
                    '$boxed===' => 'list<int>',
                    '$same===' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayValuesPreservesGenericElement' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param array<array-key, T> $elements
                     * @return T|null
                     */
                    function firstValue(array $elements) {
                        $values = array_values($elements);
                        /** @psalm-check-type-exact $values = list<T> */
                        $first = $values[0] ?? null;
                        /** @psalm-check-type-exact $first = T|null */
                        return $first;
                    }
                    PHP,
            ],
            'arrayValuesPreservesGenericElementInLoop' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param array<array-key, T> $elements
                     * @param list<int> $items
                     * @return list<T>
                     */
                    function zip(array $elements, array $items): array {
                        $elements = array_values($elements);
                        $result = [];
                        foreach ($items as $_) {
                            $u = $elements[0] ?? null;
                            if (null === $u) {
                                break;
                            }
                            $elements = array_slice($elements, 1);
                            $result[] = $u;
                        }
                        return $result;
                    }
                    PHP,
            ],
            'arrayKeysMixedInputProvidesUsableOffsets' => [
                'code' => <<<'PHP'
                    <?php
                    function test(mixed $source, array $target): void {
                        $result = array_keys($source);
                        /** @psalm-check-type-exact $result = list<array-key> */
                        foreach ($result as $key) { $target[$key] = true; }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.2',
            ],
            'arrayValuesMixedInputResolvesBound' => [
                'code' => <<<'PHP'
                    <?php
                    function test(mixed $source, array $target): void {
                        $result = array_values($source);
                        /** @psalm-check-type-exact $result = list<mixed> */

                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.2',
            ],
            'arrayKeysNestedMixedInputProvidesUsableOffsets' => [
                'code' => <<<'PHP'
                    <?php
                    function test(array $extensions, array $target): void {
                        if (!empty($extensions['module'])) {
                            foreach (array_keys($extensions['module']) as $key) {
                                if (isset($target[$key])) {
                                    $target[$key] = true;
                                }
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'arrayWalkGivesUntypedClosureParametersTheValueAndTheKey' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $array
                     * @param array{x: int, y: list<string>} $shape
                     */
                    function f(array $array, array $shape): int {
                        $total = 0;

                        array_walk($array, function ($value, $key) use (&$total): void {
                            $total += $value + strlen($key);
                        });

                        array_walk($array, fn($value, $key) => print($key . ":" . $value));

                        array_walk_recursive($shape, function ($value, $key) use (&$total): void {
                            $total += is_int($value) ? $value : strlen($value);
                            $total += is_int($key) ? $key : strlen($key);
                        });

                        return $total;
                    }',
            ],
            'arrayWalkWithAClosureTakingNoParameter' => [
                'code' => '<?php
                    /** @param array<string, int> $array */
                    function f(array $array): int {
                        $calls = 0;

                        array_walk($array, function () use (&$calls): void {
                            $calls++;
                        });
                        array_walk($array, static fn(): string => "x");

                        return $calls;
                    }',
            ],
            'arrayWalkLeavesAnUntypedParameterTakenByReferenceMixed' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $array
                     * @return array<string, mixed>
                     */
                    function f(array $array): array {
                        array_walk($array, function (&$value, $key): void {
                            $value = $key . ":" . (string) $value;
                        });

                        return $array;
                    }',
            ],
            'arrayWalkGivesNoTypeToAVariadicClosureParameter' => [
                'code' => '<?php
                    /** @param array<string, int> $array */
                    function f(array $array): void {
                        array_walk($array, function (...$args): void {
                            echo count($args);
                        });

                        array_walk($array, function ($value, ...$rest): void {
                            echo $value, count($rest);
                        }, 42);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
            ],
            'arrayMergeShapeWithUnpackedListOfShapesKeepsRequiredKeys' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: string} $shape
                     * @param list<array{a: int}> $list
                     */
                    function f(array $shape, array $list): void {
                        $merged = array_merge($shape, ...$list);
                        /** @psalm-check-type-exact $merged = array{a: int, b: string} */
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
            'arrayReverseTemplateKeyThatMayBeIntIsNotPreserved' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @param array<K, string> $a
                     * @return array<K, string>
                     */
                    function f(array $a): array {
                        return array_reverse($a);
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'arrayMergeOfShapesTooBigToKeepWithAGenericArrayKeepsTheirValues' => [
                'code' => '<?php
                    /** @param list<float> $c */
                    function f(array $c): float {
                        $r = array_merge([1, 2, 3, 4, 5, 6, 7, 8], ["a", "b", "c", "d", "e", "f", "g", "h"], $c);
                        return $r[8];
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement',
            ],
            'arrayChangeKeyCaseOfNonEmptyLowercaseKeysKeepsTheDocblockOriginOfTheKeys' => [
                'code' => '<?php
                    /** @param array<non-empty-lowercase-string, int> $lower */
                    function f(array $lower): void {
                        foreach (array_change_key_case($lower, CASE_UPPER) as $key => $_) {
                            if ($key === "") {
                                echo "empty";
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'arrayChangeKeyCaseOfShapeFallbackKeysKeepsTheDocblockOriginOfTheKeys' => [
                'code' => '<?php
                    /** @param array{a: int, ...<non-empty-lowercase-string, int>} $shape */
                    function f(array $shape): void {
                        foreach (array_change_key_case($shape, CASE_UPPER) as $key => $_) {
                            if ($key === "") {
                                echo "empty";
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'arrayMapOfAFirstClassCallableOfAFunctionThatChangesNothingIsRedundant' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $list */
                    function f(array $list): array {
                        return array_map(array_values(...), [$list]);
                    }',
                'error_message' => 'RedundantFunctionCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:42',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayFilterNamesTheCallGivingTheArrayOfARedundantPredicate' => [
                'code' => '<?php
                    final class H {
                        /** @return list<array<string, mixed>> */
                        public static function rows(): array { return []; }
                    }
                    $a = array_filter(H::rows(), "is_array");',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:50 - Docblock-defined type array<string, mixed> for an item of H::rows() is always array',
            ],
            'arrayFilterNamesTheArrayOfAMethodThatAlwaysHolds' => [
                'code' => '<?php
                    final class Check {
                        /** @psalm-assert-if-true string $v */
                        public static function isString(mixed $v): bool { return is_string($v); }
                    }

                    /** @return list<string> */
                    function names(): array { return []; }

                    $a = array_filter(names(), "Check::isString");',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:48 - Docblock-defined type string for an item of names() is always string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterNamesThePropertyOfAnItemACallbackAsserts' => [
                'code' => '<?php
                    final class Box { public string $name = ""; }
                    final class Check {
                        /** @psalm-assert int $box->name */
                        public static function hasId(Box $box): bool { return (bool) $box->name; }
                    }

                    /** @return list<Box> */
                    function boxes(): array { return []; }

                    $a = array_filter(boxes(), "Check::hasId");',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:48 - Type string for ->name of an item of boxes() is never int',
            ],
            'arrayMapNamesTheVariableHoldingTheArrayOfARedundantCheck' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): array {
                        return array_map("is_string", $names);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:42 - Docblock-defined type string for an item of $names is always string',
            ],
            'uArrayKeyCallbackNotTakingTheKeysOfEveryArray' => [
                'code' => '<?php
                    /**
                     * @param array<positive-int, mixed> $a
                     * @param array<string, mixed> $b
                     * @param callable(positive-int, positive-int): int $kcmp
                     */
                    function f(array $a, array $b, callable $kcmp): void {
                        array_diff_ukey($a, $b, $kcmp);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'uArrayCallbackUsingAnUnknownPropertyOfTheValues' => [
                'code' => '<?php
                    final class Tag {
                        public string $name = "";
                    }

                    /** @param list<Tag> $tags */
                    function f(array $tags): void {
                        array_udiff($tags, $tags, fn($a, $b) => $a->name <=> $b->label);
                    }',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'usortCallbackOfASubtypeOfAMemberOfTheValueUnionIsPossiblyInvalid' => [
                'code' => '<?php
                    class Base {}
                    final class Child extends Base {}

                    /** @param list<Base|int> $l */
                    function f(array $l): void {
                        usort($l, fn(Child $a, Child $b): int => 0);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Type Base|int should be a subtype of Child',
            ],
            'usortCallbackOfAnUnrelatedTypeIsInvalid' => [
                'code' => '<?php
                    final class Child {}
                    final class Other {}

                    /** @param list<Other|int> $l */
                    function f(array $l): void {
                        usort($l, fn(Child $a, Child $b): int => 0);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Type Other|int should be a subtype of Child',
            ],
            'arrayKeyExistsOfAKeyTheArrayCantHaveIsNeverTrue' => [
                'code' => '<?php
                    /** @param array<"a"|"b", int> $data */
                    function g(array $data): void {
                        $key = "c";
                        if (array_key_exists($key, $data)) {}
                    }',
                'error_message' => "TypeDoesNotContainType - src" . DIRECTORY_SEPARATOR . "somefile.php:5:29 - Type 'c' for \$key is never in-array-'a'|'b",
            ],
            'arrayKeyExistsOfADocblockKeyTheArrayCantHaveIsNeverTrue' => [
                'code' => '<?php
                    /**
                     * @param array<"a"|"b", int> $data
                     * @param "c" $key
                     */
                    function g(string $key, array $data): void {
                        if (array_key_exists($key, $data)) {}
                    }',
                'error_message' => "DocblockTypeContradiction - src" . DIRECTORY_SEPARATOR . "somefile.php:7:29 - Docblock-defined type 'c' for \$key is never in-array-'a'|'b",
            ],
            'closureParameterSharingOnlyNullWithTheArrayValuesIsInvalid' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @param list<?Foo> $l */
                    function f(array $l): void {
                        array_map(function (?Bar $b): int { return 1; }, $l);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'closureParameterSharingOnlyFalseWithTheArrayValuesIsInvalid' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @param list<Foo|false> $l */
                    function f(array $l): void {
                        array_map(
                            /** @param Bar|false $b */
                            function ($b): int { return 1; },
                            $l,
                        );
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'closureParameterSharingAnObjectWithTheArrayValuesIsPossiblyInvalid' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @param list<Foo|Bar|null> $l */
                    function f(array $l): void {
                        array_map(function (?Bar $b): int { return 1; }, $l);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'keyOfAListTakenBeforeTheListShrinksIsNoKeyAnyMore' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $l
                     * @return list<int>
                     */
                    function popTwice(array $l): array {
                        $k = array_key_last($l);
                        array_pop($l);
                        array_pop($l);
                        $l[$k] = 1;

                        return $l;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'keyOfAListTakenBeforeTheListIsReassignedIsNoKeyAnyMore' => [
                'code' => '<?php
                    /**
                     * @param list<int> $a
                     * @param non-empty-list<int> $b
                     * @return list<int>
                     */
                    function reassign(array $a, array $b): array {
                        $k = array_key_last($b);
                        $b = $a;
                        $b[$k] = 1;

                        return $b;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'keyOfAListTakenInABranchIsNoKeyAnyMoreOnceTheListIsReassigned' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @return list<int>
                     */
                    function reassign(array $a): array {
                        if (rand(0, 1)) {
                            $k = array_key_first($a);
                        } else {
                            return [];
                        }

                        $a = [1];
                        $a[$k] = 5;

                        return $a;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'keyOfAListTakenInABranchIsNoKeyAnyMoreOnceTheListStoppedBeingAListBeforeItIsReassigned' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @return list<int>
                     */
                    function reassign(array $a): array {
                        if (rand(0, 1)) {
                            $j = array_key_last($a);
                        } else {
                            return [];
                        }

                        $a["x"] = 1;
                        $a = [1];
                        $a[$j] = 5;

                        return $a;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'keyOfAListTakenInALoopThatBreaksIsNoKeyAnyMoreOnceTheListIsReassigned' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @return list<int>
                     */
                    function reassign(array $a): array {
                        while (true) {
                            $k = array_key_last($a);
                            break;
                        }

                        $a = [1];
                        $a[$k] = 5;

                        return $a;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'writeUnderAnInlineKeyOfAnotherListIsNoListAnyMore' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @param non-empty-list<int> $b
                     * @return non-empty-list<int>
                     */
                    function other(array $a, array $b): array {
                        $a[array_key_last($b)] = 4;
                        return $a;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'keyOfAListTakenBeforeTheListIsSlicedIsNoKeyAnyMore' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $l
                     * @return list<int>
                     */
                    function sliced(array $l): array {
                        $k = array_key_last($l);
                        $l = array_slice($l, 1);
                        $l[$k] = 1;

                        return $l;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'keyOfAListPropertyTakenBeforeAMethodCallIsNoKeyAnyMore' => [
                'code' => '<?php
                    final class Bag {
                        /** @var list<int> */
                        public array $items = [];

                        public function reset(): void {
                            $this->items = [];
                        }

                        public function m(): void {
                            $k = array_key_last($this->items);

                            if ($k === null) {
                                return;
                            }

                            $this->reset();
                            $this->items[$k] = 1;
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'foreachKeyOfAListIsNoKeyAnyMoreOnceTheListIsReassigned' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @return list<int>
                     */
                    function f(array $l): array {
                        foreach ($l as $k => $_) {
                            $l = [];
                            $l[$k] = 1;
                        }

                        return $l;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'arrayMapOnAUnionOfAnArrayAndATemplateBoundedByAListIsNotAList' => [
                'code' => '<?php
                    /**
                     * @template T of list<int>
                     * @param array<string, int>|T $v
                     * @return list<int>
                     */
                    function f(array $v): array {
                        return array_map(fn(int $i) => $i + 1, $v);
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'arrayReduceCallbackParamOfTheWrongType' => [
                'code' => '<?php
                    /** @param list<array{tags: string}> $a */
                    function f(array $a): string {
                        return array_reduce($a, fn(string $carry, int $value): string => $carry . $value, "");
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayPopOfAListWithAnOptionalLastItemMayEmptyIt' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $a */
                    function foo(array $a): void {}

                    function bar(bool $one): void {
                        $d = [0];
                        if ($one) {
                            $d[] = 2;
                        }
                        array_pop($d);
                        foo($d);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayPadOfWhatADocblockRulesOutIsReachable' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function pad($list): void {
                        if (!is_array($list)) {
                            array_pad($list, 10, 0);
                            missingFunction();
                        }
                    }',
                'error_message' => 'UndefinedFunction',
                'error_levels' => ['DocblockTypeContradiction', 'NoValueGivenDocblockType'],
            ],
            'arrayColumnIndexColumnOfAnObjectIsNotAnArrayKey' => [
                'code' => '<?php
                    $result = array_column([[new stdClass, 1]], 1, 0);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:31 - The index column has the type stdClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnOfAStringableObjectIsNotAnArrayKeySincePhp8' => [
                'code' => '<?php
                    final class S {
                        public function __toString(): string {
                            return "k";
                        }
                    }

                    $result = array_column([[new S, 1]], 1, 0);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:31 - The index column has the type S',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnOfAnObjectIsNotAnArrayKeyWithANullValueColumn' => [
                'code' => '<?php
                    $result = array_column([[new stdClass]], null, 0);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:31 - The index column has the type stdClass, which cannot',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnOfARowThatMayBeSkippedMayBeAnObject' => [
                'code' => '<?php
                    /** @param list<array{0: stdClass, 1?: int}> $rows */
                    function f(array $rows): void {
                        array_column($rows, 1, 0);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayMapClosureParamGivenParentTypeAndInvalidType' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param list<object|int> $l */
                    function f(array $l): void {
                        array_map(fn(Foo $_f): int => 1, $l);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnOfAnUnsealedRowMayBeAnObject' => [
                'code' => '<?php
                    /** @param list<array{0: stdClass, ...}> $rows */
                    function f(array $rows): void {
                        array_column($rows, 1, 0);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnThatMayBeMissingMayBeAnObject' => [
                'code' => '<?php
                    /** @param non-empty-list<array{value: int, index?: stdClass}> $rows */
                    function f(array $rows): void {
                        array_column($rows, "value", "index");
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnOfAnObjectRowWithAMagicValueColumnMayBeAnObject' => [
                'code' => '<?php
                    final class Row {
                        public stdClass $index;

                        public function __construct() {
                            $this->index = new stdClass;
                        }

                        public function __isset(string $name): bool {
                            return $name === "value";
                        }

                        public function __get(string $name): int {
                            return 1;
                        }
                    }

                    /** @param non-empty-list<Row> $rows */
                    function f(array $rows): void {
                        array_column($rows, "value", "index");
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnMayBeAnObjectWithAnUnknownValueColumn' => [
                'code' => '<?php
                    /** @param list<array{0: stdClass, 1: int}> $rows */
                    function f(array $rows, int $column): void {
                        array_column($rows, $column, 0);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnOfAnArrayIsNotAnArrayKey' => [
                'code' => '<?php
                    $result = array_column([[[], 1]], 1, 0);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnIndexColumnMayBeAnObject' => [
                'code' => '<?php
                    $result = array_column([[new stdClass, 1], ["a", 2]], 1, 0);',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayColumnOfGenericRowsByATemplateColumnThatMayBeNullReturnsMixed' => [
                'code' => '<?php
                    /**
                     * @template T of string|null
                     * @param list<array<string, string|null>> $rows
                     * @param T $column
                     * @return list<string|null>
                     */
                    function f(array $rows, $column): array {
                        return array_column($rows, $column);
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'arrayFilterUseMethodOnInferableInt' => [
                'code' => '<?php
                    $a = array_filter([1, 2, 3, 4], function ($i) { return $i->foo(); });',
                'error_message' => 'InvalidMethodCall',
            ],
            'arrayFilterWithOnlyImpossiblePredicatesIsReported' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class C {}

                    /** @psalm-assert-if-true A $v */
                    function isA(object $v): bool { return $v instanceof A; }

                    /** @psalm-assert-if-true B $v */
                    function isB(object $v): bool { return $v instanceof B; }

                    function filter(bool $b): array {
                        $predicate = $b ? "isA" : "isB";
                        return array_filter(["a" => new C()], $predicate);
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'arrayFilterWithAPossiblePredicateOfATemplateChecksTheOtherOnes' => [
                'code' => '<?php
                    class CheckA {
                        public int $calls = 0;
                        public function check(int $v): bool { $this->calls++; return $v > 1; }
                    }
                    class CheckB {
                        /** @psalm-pure */
                        public function check(int $v): bool { return $v > 2; }
                    }

                    /**
                     * @template T of CheckB
                     * @param array<string, int> $items
                     * @param CheckA|T $checker
                     * @psalm-pure
                     */
                    function filter(array $items, object $checker): array {
                        return array_filter($items, [$checker, "check"]);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'arrayFindOfAnImpossibleDocblockTypeIsADocblockContradiction' => [
                'code' => '<?php
                    /** @psalm-assert-if-true string $value */
                    function isString(mixed $value): bool {
                        return is_string($value);
                    }

                    /** @param list<int> $list */
                    function f(array $list): void {
                        $found = array_find($list, isString(...));
                        if ($found !== null) {
                            echo "found";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayFilterThirdArgWillNotBeUsedWhenSecondNull' => [
                'code' => '<?php
                    array_filter( $arg, null, ARRAY_FILTER_USE_BOTH );',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterDoesNotTakeANullCallbackBeforePhp8' => [
                'code' => '<?php
                    /** @param array<string, ?int> $map */
                    function f(array $map): array {
                        return array_filter($map, null);
                    }',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'arrayFilterDoesNotTakeANullableCallbackBeforePhp8' => [
                'code' => '<?php
                    /**
                     * @param array<string, ?int> $map
                     * @param (callable(?int):bool)|null $callback
                     */
                    function f(array $map, ?callable $callback): array {
                        return array_filter($map, $callback);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'arrayFindDoesNotTakeANullCallback' => [
                'code' => '<?php
                    /** @param array<string, ?int> $map */
                    function f(array $map): ?int {
                        return array_find($map, null);
                    }',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayFilterChecksTheFunctionAVariableNames' => [
                'code' => '<?php
                    function wantsArray(array $key): bool { return $key !== []; }

                    $callback = "wantsArray";
                    $filtered = array_filter(["k" => 1], $callback, ARRAY_FILTER_USE_KEY);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayMapChecksACallbackGivenAfterTheArrayOfACall' => [
                'code' => '<?php
                    final class C {
                        private int $calls = 0;

                        /** @return list<string> */
                        private function names(): array {
                            $this->calls++;
                            return ["a"];
                        }

                        public function f(int $n): array {
                            return array_map(array: $this->names(), callback: fn(int $i): int => $i + $n);
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayFilterWithAModeOf0AndAVoidClosure' => [
                'code' => '<?php
                    /** @param array<string, int> $ints */
                    function f(array $ints): void {
                        array_filter($ints, function (int $i): void { echo $i; }, 0);
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'arrayFilterThirdArgInvalidBehavesLike0' => [
                'code' => '<?php
                    array_filter( $arg, "strlen", 3 );',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayFilterCallbackValidationThirdArg0' => [
                'code' => '<?php
                    /**
                     * @var array<int, string|int|float> $arg
                     */
                    array_filter($arg, "abs", 0);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayFilterCallbackValidationNumericParam' => [
                'code' => '<?php
                    /** @param numeric $n */
                    function takesNumeric($n): bool {
                        return true;
                    }

                    /**
                     * @var array<int, string|int|float> $arg
                     */
                    array_filter($arg, "takesNumeric", 0);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayFilterKeyCallbackLiteral' => [
                'code' => '<?php
                    array_filter(["a" => 5, "b" => 12, "c" => null], "abs", ARRAY_FILTER_USE_KEY);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayFilterKeyCallbackOfAConstant' => [
                'code' => '<?php
                    const ARR = ["a" => 5, "b" => 12];
                    array_filter(ARR, "abs", ARRAY_FILTER_USE_KEY);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayFilterKeyCallbackOfAConstantOfANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    const ARR = ["a" => 5, "b" => 12];
                    array_filter(ARR, "abs", ARRAY_FILTER_USE_KEY);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayFilterKeyCallbackOfAnImportedConstant' => [
                'code' => '<?php
                    namespace Foo {
                        const ARR = ["a" => 5, "b" => 12];
                    }

                    namespace Bar {
                        use const Foo\ARR;

                        array_filter(ARR, "abs", ARRAY_FILTER_USE_KEY);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayFilterBothCallback' => [
                'code' => '<?php
                    /**
                     * @var array<string, float> $arg
                     */
                    array_filter($arg, "strlen", ARRAY_FILTER_USE_BOTH);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayFilterKeyCallback' => [
                'code' => '<?php
                    /**
                     * @var array<int, string> $arg
                     */
                    array_filter($arg, "strlen", ARRAY_FILTER_USE_KEY);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'arrayMapUseMethodOnInferableInt' => [
                'code' => '<?php
                    $a = array_map(function ($i) { return $i->foo(); }, [1, 2, 3, 4]);',
                'error_message' => 'InvalidMethodCall',
            ],
            'arrayMapWithNonCallableStringArray' => [
                'code' => '<?php
                    $foo = ["one", "two"];
                    array_map($foo, ["hello"]);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayMapWithNonCallableIntArray' => [
                'code' => '<?php
                    $foo = [1, 2];
                    array_map($foo, ["hello"]);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayFilterBadArgs' => [
                'code' => '<?php
                    function foo(int $i) : bool {
                      return true;
                    }

                    array_filter(["hello"], "foo");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'arrayFillPositiveConstantLength' => [
                'code' => '<?php
                    count(array_fill(0, 1, 0)) === 0;',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'arrayFilterTooFewArgs' => [
                'code' => '<?php
                    function foo(int $i, string $s) : bool {
                      return true;
                    }

                    array_filter([1, 2, 3], "foo");',
                'error_message' => 'InvalidArgument',
            ],
            'arrayMapBadArgs' => [
                'code' => '<?php
                    function foo(int $i) : bool {
                      return true;
                    }

                    array_map("foo", ["hello"]);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'arrayMapOfUnpackedArraysWithANamedCallbackOfAnotherType' => [
                'code' => '<?php
                    function half(int $i): float { return $i / 2; }

                    /** @return array{list<string>} */
                    function arrays(): array { return [["hello"]]; }

                    array_map("half", ...arrays());',
                'error_message' => 'Argument 1 of half expects int, but string provided',
            ],
            'arrayMapOfUnpackedArraysWithTooManyForTheNamedCallback' => [
                'code' => '<?php
                    function half(int $i): float { return $i / 2; }

                    /** @return array{list<int>, list<int>} */
                    function arrays(): array { return [[1], [2]]; }

                    array_map("half", ...arrays());',
                'error_message' => 'TooManyArguments',
            ],
            'arrayFindWithoutACallbackIsTooFewArguments' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        array_find($list);
                    }',
                'error_message' => 'Too few arguments for array_find',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayAnyWithoutACallbackIsTooFewArguments' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        array_any($list);
                    }',
                'error_message' => 'Too few arguments for array_any',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayAllWithoutACallbackIsTooFewArguments' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        array_all($list);
                    }',
                'error_message' => 'Too few arguments for array_all',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayFindKeyWithoutACallbackIsTooFewArguments' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        array_find_key($list);
                    }',
                'error_message' => 'Too few arguments for array_find_key',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayFilterWithOnlyANamedCallbackIsTooFewArguments' => [
                'code' => '<?php
                    function f(): void {
                        array_filter(callback: fn(int $x): bool => true);
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
            ],
            'arrayMapTooFewArgs' => [
                'code' => '<?php
                    function foo(int $i, string $s) : bool {
                      return true;
                    }

                    array_map("foo", [1, 2, 3]);',
                'error_message' => 'TooFewArguments',
            ],
            'arrayMapTooManyArgs' => [
                'code' => '<?php
                    function foo() : bool {
                      return true;
                    }

                    array_map("foo", [1, 2, 3]);',
                'error_message' => 'TooManyArguments',
            ],
            'arrayReduceInvalidClosureTooFewArgs' => [
                'code' => '<?php
                    $arr = [2, 3, 4, 5];

                    $direct_closure_result = array_reduce(
                        $arr,
                        function() : int {
                            return 5;
                        },
                        1
                    );',
                'error_message' => 'InvalidArgument',
            ],
            'arrayReduceInvalidItemType' => [
                'code' => '<?php
                    $arr = [2, 3, 4, 5];

                    $direct_closure_result = array_reduce(
                        $arr,
                        function (int $carry, stdClass $item) {
                            return $_GET["boo"];
                        },
                        1
                    );',
                'error_message' => 'InvalidArgument',
            ],
            'arrayReduceInvalidCarryType' => [
                'code' => '<?php
                    $arr = [2, 3, 4, 5];

                    $direct_closure_result = array_reduce(
                        $arr,
                        function (stdClass $carry, int $item) {
                            return $_GET["boo"];
                        },
                        1
                    );',
                'error_message' => 'InvalidArgument',
            ],
            'arrayReduceInvalidCarryOutputType' => [
                'code' => '<?php
                    $arr = [2, 3, 4, 5];

                    $direct_closure_result = array_reduce(
                        $arr,
                        function (int $carry, int $item) : stdClass {
                            return new stdClass;
                        },
                        1
                    );',
                'error_message' => 'InvalidArgument',
            ],
            'arrayReduceCarryTypeOnlyPartOfTheResultUnion' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @return int|string
                     */
                    function f(array $l) {
                        /** @return int|string */
                        $fn = fn(int $c, int $x) => $x ? $c : "a";
                        return array_reduce($l, $fn, 0);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayReduceMethodThatDoesNotTakeTheInitialValue' => [
                'code' => '<?php
                    class A {
                        public static function add(int $carry, int $item): int {
                            return $carry + $item;
                        }
                    }

                    /** @param list<int> $l */
                    function f(array $l): void {
                        array_reduce($l, [A::class, "add"], "a");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:42',
            ],
            'arrayReduceInitialValueOnlyPartlyAccepted' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, ?int $initial): int {
                        return array_reduce($l, fn(int $carry, int $item): int => $carry + $item, $initial);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayPopNotNull' => [
                'code' => '<?php
                    function expectsInt(int $a) : void {}

                    /**
                     * @param array<array-key, array{item:int}> $list
                     */
                    function test(array $list) : void
                    {
                        while (!empty($list)) {
                            $tmp = array_pop($list);
                            if ($tmp === null) {}
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'usortInvalidCallableString' => [
                'code' => '<?php
                    $a = [[1], [2], [3]];
                    usort($a, "strcmp");',
                'error_message' => 'InvalidArgument',
            ],
            'arrayShiftUndefinedVariable' => [
                'code' => '<?php
                    /** @psalm-suppress MissingParamType */
                    function foo($data): void {
                        /** @psalm-suppress MixedArgument */
                        array_unshift($data, $a);
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'arrayShiftReportsTheNullOfAnItemWhenTheOneOfAnEmptyArrayIsIgnored' => [
                'code' => '<?php
                    /** @param list<?string> $list */
                    function f(array $list): int {
                        return strlen(array_shift($list));
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'endReportsTheFalseOfAnItemWhenTheOneOfAnEmptyArrayIsIgnored' => [
                'code' => '<?php
                    /** @param list<string|false> $list */
                    function f(array $list): int {
                        return strlen(end($list));
                    }',
                'error_message' => 'PossiblyFalseArgument',
            ],
            'arrayFindReportsTheNullOfAnElementWhenTheOneOfNoMatchIsIgnored' => [
                'code' => '<?php
                    /** @param list<?string> $list */
                    function f(array $list): int {
                        return strlen(array_find($list, fn (?string $v): bool => $v !== "x"));
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayShiftKeepsTheKeysATemplateMayMakeStrings' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @param array<int|K, int> $a
                     * @return list<int>
                     */
                    function f(array $a): array {
                        array_shift($a);
                        return $a;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'arrayPushUndefinedVariable' => [
                'code' => '<?php
                    function f(): void {
                        array_push($arr, 1);
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36 - Cannot find'
                    . ' referenced variable $arr',
            ],
            'arrayPushUndefinedGlobalVariable' => [
                'code' => '<?php
                    array_push($arr, 1);',
                'error_message' => 'UndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - Cannot find'
                    . ' referenced variable $arr in global scope',
            ],
            'arrayPushPossiblyUndefinedVariable' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $arr = [];
                        }
                        array_push($arr, 1);
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36 - Possibly'
                    . ' undefined variable $arr, first seen on line 4',
            ],
            'arrayPushVariableDefinedInTry' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            $arr = [random_int(0, 1)];
                        } catch (Exception $_e) {
                        }
                        array_push($arr, 1);
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - Possibly'
                    . ' undefined variable $arr defined in try block',
            ],
            'arrayPushItemOfUndefinedVariable' => [
                'code' => '<?php
                    function f(): void {
                        array_push($arr["k"], 1);
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36 - Cannot find'
                    . ' referenced variable $arr',
            ],
            'arrayPushUndefinedVariableInLoop' => [
                'code' => '<?php
                    function f(): void {
                        while (rand(0, 1)) {
                            array_push($arr, 1);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:40 - Possibly'
                    . ' undefined variable $arr, first seen on line 4',
            ],
            'arrayPushUndefinedVariableReadByThePushedValue' => [
                'code' => '<?php
                    function f(): void {
                        array_push($arr, count($arr));
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36 - Cannot find'
                    . ' referenced variable $arr',
            ],
            'arrayPushOnNull' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;
                        array_push($a, 1);
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36 - Argument 1 of'
                    . ' array_push cannot be null',
            ],
            'arrayPushOnPossiblyNullArray' => [
                'code' => '<?php
                    function f(?array $a): void {
                        array_push($a, 1);
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36 - Argument 1 of'
                    . ' array_push cannot be null',
            ],
            'arrayPushOnItemOfAnEmptyArray' => [
                'code' => '<?php
                    function f(): void {
                        $a = [];
                        array_push($a["k"], 1);
                    }',
                'error_message' => 'EmptyArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36',
            ],
            'arrayPushOnMaybeMissingItem' => [
                'code' => '<?php
                    /** @param array{k?: list<int>} $a */
                    function f(array $a): void {
                        array_push($a["k"], 1);
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36',
            ],
            'arrayFilterTKeyedArray' => [
                'code' => '<?php
                    /** @param list<int> $ints */
                    function ints(array $ints) : void {}
                    $brr = array_filter([2,3,0,4,5]);
                    ints($brr);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'usortOneParamInvalid' => [
                'code' => '<?php
                    $list = [3, 2, 5, 9];
                    usort($list, fn(int $a, string $b): int => (int) ($a > $b));',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'usortInvalidComparison' => [
                'code' => '<?php
                    $arr = [["one"], ["two"], ["three"]];

                    usort(
                        $arr,
                        function (string $a, string $b): int {
                            return strcmp($a, $b);
                        }
                    );',
                'error_message' => 'InvalidArgument',
            ],
            'arrayMergeKeepFirstKeysButNotType' => [
                'code' => '<?php
                    /**
                     * @param array{A: int} $a
                     * @param array<string, string> $b
                     *
                     * @return array{A: int, ...}
                     */
                    function merger(array $a, array $b) : array {
                        return array_merge($a, $b);
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - The type \'array{A: int|string, ...<string, string>}\' is more general',
            ],
            'arrayMergeAfterAnOptionalIntKeyDoesNotKeepTheOffsetOfTheNextIntKey' => [
                'code' => '<?php
                    /** @param array{0?: string, 1: int} $n */
                    function f(array $n): int {
                        $r = array_merge(["a" => 1], $n);
                        return $r[0];
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - The inferred type \'int|string\' does not match',
            ],
            'arrayMergeOfAShapeWithUnknownIntKeysDoesNotKeepTheOffsetOfItsIntKey' => [
                'code' => '<?php
                    /** @param array{9: int, ...<int, string>} $n */
                    function g(array $n): int {
                        $r = array_merge(["a" => 1], $n);
                        return $r[0];
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - The inferred type \'int|string\' does not match',
            ],
            'arrayReplaceKeepFirstKeysButNotType' => [
                'code' => '<?php
                    /**
                     * @param array{A: int} $a
                     * @param array<string, string> $b
                     *
                     * @return array{A: int, ...}
                     */
                    function merger(array $a, array $b) : array {
                        return array_replace($a, $b);
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - The type \'array{A: int|string, ...<string, string>}\' is more general',
            ],
            'arrayWalkOverObject' => [
                'code' => '<?php
                    $o = new stdClass();
                    array_walk($o, "var_dump");
                ',
                'error_message' => 'RawObjectIteration',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'arrayWalkRecursiveOverObject' => [
                'code' => '<?php
                    $o = new stdClass();
                    array_walk_recursive($o, "var_dump");
                ',
                'error_message' => 'RawObjectIteration',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'arrayWalkWithACallbackNotTakingTheValueType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $values */
                    function visit(array $values): void {
                        array_walk($values, static fn(int $value): int => $value + 1);
                    }
                    PHP,
                'error_message' => 'Parameter 1 of closure passed to function array_walk expects int, but string provided',
            ],
            'arrayFilterWithACallbackOfTheClassUsingTheTraitNotTakingTheValueType' => [
                'code' => '<?php
                    trait T {
                        /** @param list<string> $l */
                        public static function f(array $l): void {
                            array_filter($l, "self::isPositive");
                        }
                    }

                    class A {
                        use T;

                        public static function isPositive(int $i): bool {
                            return $i > 0;
                        }
                    }',
                'error_message' => 'Parameter 1 of closure passed to function array_filter expects int, but string provided',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'arrayMapWithAMethodSelfClassNamesNotTakingTheValueType' => [
                'code' => '<?php
                    class A {
                        /** @param list<string> $l */
                        public static function f(array $l): void {
                            array_map(self::class . "::isPositive", $l);
                        }

                        public static function isPositive(int $i): bool {
                            return $i > 0;
                        }
                    }',
                'error_message' => 'Argument 1 of A::isPositive expects int, but string provided',
            ],
            'arrayWalkWithACallbackRequiringAnArgumentItDoesNotGet' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $values */
                    function visit(array $values): void {
                        array_walk($values, function (int $value, int $key, string $prefix): void {});
                    }
                    PHP,
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The callable passed to array_walk will be called with 2 arguments, expecting 3',
            ],
            'arrayWalkWithACallbackRequiringMoreThanTheExtraArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function visit(int $value, int $key, string $prefix, string $suffix): void {}

                    /** @param list<int> $values */
                    function visitAll(array $values): void {
                        array_walk($values, "visit", "prefix");
                    }
                    PHP,
                'error_message' => 'The callable passed to array_walk will be called with 3 arguments, expecting 4',
            ],
            'arrayWalkRecursiveWithAMethodRequiringAnArgumentItDoesNotGet' => [
                'code' => <<<'PHP'
                    <?php
                    class Visitor {
                        public function visit(int $value, int $key, string $prefix): void {}
                    }

                    /** @param list<list<int>> $values */
                    function visitAll(array $values): void {
                        array_walk_recursive($values, [new Visitor(), "visit"]);
                    }
                    PHP,
                'error_message' => 'The callable passed to array_walk_recursive will be called with 2 arguments, expecting 3',
            ],
            'arrayWalkWithACallbackNotTakingTheShapeOfTheValues' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<array{id: string}> $values */
                    function visit(array $values): void {
                        array_walk(
                            $values,
                            /** @param array{id: int, name: string} $row */
                            static fn(array $row): bool => $row['id'] > 0,
                        );
                    }
                    PHP,
                'error_message' => 'Parameter 1 of closure passed to function array_walk expects array{id: int, name: string}, but array{id: string} provided' . "\n"
                    . '  key \'name\' is missing' . "\n"
                    . '  offset \'id\' expects int, string provided',
            ],
            'arrayWalkWithACallbackNotTakingTheKeyType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $values */
                    function visit(array $values): void {
                        array_walk($values, static function (string $value, int $key): void {});
                    }
                    PHP,
                'error_message' => 'Parameter 2 of closure passed to function array_walk expects int, but string provided',
                'error_levels' => ['UnusedClosureParam'],
            ],
            'arrayWalkWithACallbackNotTakingTheExtraArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $values */
                    function visit(array $values): void {
                        array_walk($values, static function (int $value, int $key, int $factor): void {}, "2");
                    }
                    PHP,
                'error_message' => 'Parameter 3 of closure passed to function array_walk expects int, but \'2\' provided',
                'error_levels' => ['UnusedClosureParam'],
            ],
            'arrayWalkWithAVariadicCallbackNotTakingTheKeyType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $values */
                    function visit(array $values): void {
                        array_walk($values, static function (string ...$parts): void {});
                    }
                    PHP,
                'error_message' => 'Parameter 2 of closure passed to function array_walk expects string, but int<0, max> provided',
                'error_levels' => ['UnusedClosureParam'],
            ],
            'arrayWalkWithAByRefCallbackNotTakingTheValueType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $values */
                    function visit(array $values): void {
                        array_walk($values, static function (int &$value): void {
                            $value++;
                        });
                    }
                    PHP,
                'error_message' => 'Parameter 1 of closure passed to function array_walk expects int, but string provided',
            ],
            'arrayWalkWithANamedFunctionCallbackNotTakingTheValueType' => [
                'code' => <<<'PHP'
                    <?php
                    function double(int $value): int {
                        return $value * 2;
                    }
                    /** @param list<string> $values */
                    function visit(array $values): void {
                        array_walk($values, "double");
                    }
                    PHP,
                'error_message' => 'Parameter 1 of closure passed to function array_walk expects int, but string provided',
            ],
            'arrayWalkWithAnInvokableCallbackNotTakingTheValueType' => [
                'code' => <<<'PHP'
                    <?php
                    final class Doubler {
                        public function __invoke(int $value): int {
                            return $value * 2;
                        }
                    }
                    /** @param list<string> $values */
                    function visit(array $values): void {
                        array_walk($values, new Doubler());
                    }
                    PHP,
                'error_message' => 'Parameter 1 of closure passed to function array_walk expects int, but string provided',
            ],
            'arrayWalkWithNamedArgumentsChecksTheCallback' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $values */
                    function visit(array $values): void {
                        array_walk(callback: static fn(int $value): int => $value + 1, array: $values);
                    }
                    PHP,
                'error_message' => 'Parameter 1 of closure passed to function array_walk expects int, but string provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayWalkRecursiveWithACallbackNotTakingTheLeafType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, array<int, string>|string> $values */
                    function visit(array $values): void {
                        array_walk_recursive($values, static fn(int $value): int => $value + 1);
                    }
                    PHP,
                'error_message' => 'Parameter 1 of closure passed to function array_walk_recursive expects int, but string provided',
            ],
            'arrayWalkRecursiveWithACallbackNotTakingTheKeyOfAValueItDoesNotDescendInto' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, int|list<int>> $values */
                    function visit(array $values): void {
                        array_walk_recursive($values, static function (int $value, int $key): void {});
                    }
                    PHP,
                'error_message' => 'Parameter 2 of closure passed to function array_walk_recursive expects int, but',
                'error_levels' => ['UnusedClosureParam'],
            ],
            'implodeWithNonStringableArgs' => [
                'code' => '<?php
                    implode(",", [new stdClass]);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'arrayProductOfAnArray' => [
                'code' => '<?php
                    array_product([[]]);',
                'error_message' => 'InvalidArgument',
            ],
            'arraySumOfAnArrayReadFromACollectionCountsWhatIsAddedToTheCollectionAfterTheRead' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param non-empty-list<T> $values */
                        public function __construct(private array $values) {}

                        /** @return non-empty-list<T> */
                        public function toArray(): array {
                            return $this->values;
                        }

                        /** @param T $value */
                        public function add(mixed $value): void {
                            $this->values[] = $value;
                        }
                    }

                    function takesInt(int $_i): void {}

                    $c = new Collection([1, 2]);
                    $a = $c->toArray();
                    $c->add(1.5);
                    takesInt(array_sum($a));',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arraySumOfANonNumericString' => [
                'code' => '<?php
                    array_sum(["42a"]);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayProductOfAnEmptyString' => [
                'code' => '<?php
                    array_product([""]);',
                'error_message' => 'InvalidArgument',
            ],
            'arraySumOfStringsThatMayNotBeNumeric' => [
                'code' => '<?php
                    /**
                     * @param list<string> $a
                     * @return float|int
                     */
                    function sum(array $a) {
                        return array_sum($a);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arraySumOfDocblockFloatsIsADocblockFloat' => [
                'code' => '<?php
                    /** @param non-empty-list<float> $prices */
                    function total(array $prices): string {
                        $total = array_sum($prices);
                        return is_int($total) ? "integer" : "decimal";
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'arrayProductOfATemplateOfFloatsIsAFloat' => [
                'code' => '<?php
                    /**
                     * @template TFactor of float
                     * @template TFactors of non-empty-list<TFactor>
                     * @param TFactors $factors
                     */
                    function product(array $factors): string {
                        $product = array_product($factors);
                        return is_int($product) ? "integer" : "decimal";
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'arrayCombineNotMatching' => [
                'code' => '<?php
                    array_combine(["a", "b"], [1, 2, 3]);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayReversePreserveKeysUnpackedInAnotherOrder' => [
                'code' => '<?php
                    function takes(int $i, string $s): void {}

                    /** @param array{1: int, 2: string} $a */
                    function f(array $a, bool $desc): void {
                        if ($desc) {
                            $a = array_reverse($a, true);
                        }
                        takes(...$a);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'arrayCombineNotMatchingPHP8' => [
                'code' => '<?php
                    array_combine(["a", "b"], [1, 2, 3]);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayMergeSpreadOfAnArrayThatMayHaveStringKeys' => [
                'code' => '<?php
                    /** @param array<array-key, array<int, int>> $lists */
                    function merge(array $lists): array {
                        return array_merge(...$lists);
                    }',
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'arrayMergeSpreadAfterAnotherArgumentOfAnArrayThatMayHaveStringKeys' => [
                'code' => '<?php
                    /** @param array<array-key, array<int, int>> $lists */
                    function merge(array $lists): array {
                        return array_merge([], ...$lists);
                    }',
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'arrayMergeNoNamed' => [
                'code' => '<?php
                    $map = ["a" => []];
                    array_merge(...$map);
                ',
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'arrayMergeRecursiveNoNamed' => [
                'code' => '<?php
                    $map = ["a" => []];
                    array_merge_recursive(...$map);
                ',
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'arrayUniquePreservesEmptyInput' => [
                'code' => '<?php
                    /** @param non-empty-array<string, object> $input */
                    function takes_non_empty_array(array $input): void {}

                    takes_non_empty_array(array_unique([]));
                ',
                'error_message' => 'InvalidArgument',
            ],
            'arrayUniqueConvertsListToArray' => [
                'code' => '<?php
                    /** @param non-empty-list<object> $input */
                    function takes_non_empty_list(array $input): void {}

                    takes_non_empty_list(array_unique([(object)[]]));
                ',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayFlipPreservesEmptyInput' => [
                'code' => '<?php
                    /** @param non-empty-array<string, int> $input */
                    function takes_non_empty_array(array $input): void {}

                    takes_non_empty_array(array_flip([]));
                ',
                'error_message' => 'InvalidArgument',
            ],
            'arrayMultisortInvalidFlag' => [
                'code' => '<?php
                    /** @var array<string, array<string>> $test */
                    array_multisort(
                        $test,
                        SORT_FLAG_CASE,
                    );',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Argument 2 of array_multisort sort order/flag contains an invalid value of 8',
            ],
            'arrayMultisortFirstArgumentNotArray' => [
                'code' => '<?php
                    /** @var string $s */
                    array_multisort($s);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:37 - Argument 1 of array_multisort expects array<array-key, mixed>, but string provided',
            ],
            'arrayMultisortArgumentNeitherArrayNorSortFlag' => [
                'code' => '<?php
                    /** @var list<int> $a */
                    array_multisort($a, "x");',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:41 - Argument 2 of array_multisort expects array<array-key, mixed>|int, but \'x\' provided',
            ],
            'arrayMapOfAReferenceToAnEmptyArrayIsNotPassedByReference' => [
                'code' => '<?php
                    $names = [];
                    $reference = &$names;
                    sort(array_map("trim", $reference));',
                'error_message' => 'InvalidPassByReference',
            ],
            'arrayFilterOfAReferenceToAnEmptyArrayIsNotPassedByReference' => [
                'code' => '<?php
                    $names = [];
                    $reference = &$names;
                    sort(array_filter($reference, "is_string"));',
                'error_message' => 'InvalidPassByReference',
            ],
            'arrayFilterOfAnEmptyArrayWithAVoidClosure' => [
                'code' => '<?php
                    $empty = [];
                    $a = array_filter($empty, function (int $i): void {
                        echo $i;
                    });',
                'error_message' => 'InvalidReturnType',
            ],
            'arrayFilterWithoutCallbackChecksTheArray' => [
                'code' => '<?php
                    /** @var string $s */
                    $r = array_filter($s);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:39 - Argument 1 of array_filter expects array<array-key, mixed>, but string provided',
            ],
            'arrayMultisortNullableArray' => [
                'code' => '<?php
                    /** @var list<int>|null $a */
                    array_multisort($a);',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:37 - Argument 1 of array_multisort',
            ],
            'arrayMultisortUndefinedVariable' => [
                'code' => '<?php
                    array_multisort($undefined);',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'arrayMultisortWithoutArguments' => [
                'code' => '<?php
                    array_multisort();',
                'error_message' => 'TooFewArguments',
            ],
            'arrayMultisortInvalidSortFlags' => [
                'code' => '<?php
                    /** @var array<string, array<string>> $test */
                    array_multisort(
                        array_column($test, "s"),
                        SORT_DESC,
                        SORT_ASC,
                        $test
                    );',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Argument 3 of array_multisort contains sort order flags and can only be used after an array parameter',
            ],
            'arrayMultisortInvalidSortAfterFlags' => [
                'code' => '<?php
                    /** @var array<string, array<string>> $test */
                    array_multisort(
                        array_column($test, "s"),
                        SORT_DESC,
                        SORT_NATURAL,
                        SORT_ASC,
                        $test
                    );',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Argument 4 of array_multisort contains sort order flags and can only be used after an array parameter',
            ],
            'arrayMultisortInvalidFlagsAfterFlags' => [
                'code' => '<?php
                    /** @var array<string, array<string>> $test */
                    array_multisort(
                        array_column($test, "s"),
                        $test,
                        SORT_NATURAL|SORT_FLAG_CASE,
                        SORT_LOCALE_STRING,
                    );',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Argument 4 of array_multisort are sort flags and cannot be used after a parameter with sort flags',
            ],
            'arrayMultisortNoByRef' => [
                'code' => '<?php
                    /** @var array<string, array{id: int, s: int, bar: string}> $test */
                    array_multisort(
                        array_column($test, "s"),
                        SORT_DESC,
                        array_column($test, "id")
                    );',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - At least 1 array argument of array_multisort must be a variable, since the sorting happens by reference and otherwise this function call does nothing',
            ],
            'arrayMultisortNotByRefAfterLastByRef' => [
                'code' => '<?php
                    /** @var array<string, array{id: int, s: int, bar: string}> $test */
                    array_multisort(
                        array_column($test, "s"),
                        SORT_DESC,
                        $test,
                        SORT_ASC,
                        array_column($test, "id"),
                    );',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - All arguments of array_multisort after argument 4, which are after the last by reference passed array argument and its flags, are redundant and can be removed, since the sorting happens by reference',
            ],
            'arrayMultisortNotByRefAfterLastByRefWithFlag' => [
                'code' => '<?php
                    /** @var array<string, array{id: int, s: int, bar: string}> $test */
                    array_multisort(
                        array_column($test, "s"),
                        SORT_DESC,
                        $test,
                        SORT_ASC,
                        array_column($test, "id"),
                        SORT_NATURAL
                    );',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - All arguments of array_multisort after argument 4, which are after the last by reference passed array argument and its flags, are redundant and can be removed, since the sorting happens by reference',
            ],
            'badArrayCb1' => [
                'code' => '<?php
                    $array1 = array("a" => "green", "b" => "brown", "c" => "blue", "red");
                    $array2 = array("a" => "GREEN", "B" => "brown", "yellow", "red");
                    $array3 = array("a" => "GREEN");

                    function compareKey(string $a, string $b): int { return $a <=> $b; }
                    function compareValue(mixed $a, mixed $b): int { return -1; }

                    // Key comparison
                    array_diff_ukey($array1, $array2, $array3, "compareKey", "compareKey");
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'badArrayCb2' => [
                'code' => '<?php
                    $array1 = array("a" => "green", "b" => "brown", "c" => "blue", "red");
                    $array2 = array("a" => "GREEN", "B" => "brown", "yellow", "red");
                    $array3 = array("a" => "GREEN");

                    function compareKey(string $a, string $b): int { return $a <=> $b; }
                    function compareValue(mixed $a, mixed $b): int { return -1; }

                    // Key+value comparison
                    array_udiff_uassoc($array1, $array2, $array3, "compareKey");
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'badArrayCb3' => [
                'code' => '<?php
                    $array1 = array("a" => "green", "b" => "brown", "c" => "blue", "red");
                    $array2 = array("a" => "GREEN", "B" => "brown", "yellow", "red");
                    $array3 = array("a" => "GREEN");

                    function compareKey(int $a): int { return $a; }

                    // Value comparison
                    array_udiff($array1, $array2, $array3, "compareKey");
                ',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayAnyCallbackTypeMismatch' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): bool {
                        return array_any($list, fn (string $s): bool => $s === "");
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayAllCallbackKeyTypeMismatch' => [
                'code' => '<?php
                    /** @param array<string, int> $map */
                    function f(array $map): bool {
                        return array_all($map, fn (int $v, int $k): bool => $v > $k);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayAnyImpureCallbackInPureFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param list<int> $list
                     */
                    function f(array $list): bool {
                        return array_any($list, function (int $i): bool {
                            echo $i;
                            return true;
                        });
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'arrayFirstOfIterableUnionStaysMixed' => [
                'code' => '<?php
                    /** @param list<int>|iterable<string> $values */
                    function f(iterable $values): int {
                        return array_first($values) ?? 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['PossiblyInvalidArgument'],
                'php_version' => '8.5',
            ],
            'arrayFirstOfUnpackedArgumentStaysMixed' => [
                'code' => '<?php
                    /** @param non-empty-list<list<int>> $lists */
                    function f(array $lists): int {
                        return array_first(...$lists) ?? 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'arrayPopOfIterableUnionStaysMixed' => [
                'code' => '<?php
                    /** @param list<int>|iterable<string> $l */
                    function f(iterable $l): int {
                        return array_pop($l) ?? 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['PossiblyInvalidArgument'],
            ],
            'arrayPopTemplateArrayIsNoLongerTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T
                     */
                    function f(array $a): array {
                        array_pop($a);
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'arrayPopOffsetOfUnionIndex' => [
                'code' => '<?php
                    function f(bool $b): int {
                        $a = [[1, "s"], [2, 3.5]];
                        $k = $b ? 0 : 1;
                        array_pop($a[$k]);
                        return array_pop($a[0]);
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement',
            ],
            'arrayPopOffsetMayHaveLostElements' => [
                'code' => '<?php
                    function f(): string {
                        $a = [[1, "s"]];
                        array_pop($a[0]);
                        return array_pop($a[0]);
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'arrayMapWithATypedVariadicCallbackChecksEveryArray' => [
                'code' => '<?php
                    /**
                     * @param list<int> $x
                     * @param list<string> $y
                     */
                    function sums(array $x, array $y): array {
                        return array_map(static fn (int ...$values): int => array_sum($values), $x, $y);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:42 - Parameter 2 of closure passed to function array_map expects int',
            ],
            'arrayMapWithATypedVariadicCallbackChecksTheThirdArray' => [
                'code' => '<?php
                    /**
                     * @param list<int> $x
                     * @param list<int> $y
                     * @param list<string> $z
                     */
                    function sums(array $x, array $y, array $z): array {
                        return array_map(static fn (int $first, int ...$rest): int => $first + array_sum($rest), $x, $y, $z);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:42 - Parameter 3 of closure passed to function array_map expects int',
            ],
            'arrayMapRejectsNullPaddingForNonNullableParameter' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    $empty = [];
                    $a = array_map("add", $empty, [1, 2]);',
                'error_message' => 'NullArgument',
            ],
            'arrayMapPadsTheFirstArray' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    $a = array_map("add", [1], [1, 2]);',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:43 - Argument 1 of add',
            ],
            'arrayMapPadsTheSecondArray' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    $a = array_map("add", [1, 2], [1]);',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:51 - Argument 2 of add',
            ],
            'arrayMapPadsAShapeThatMayLackAnOptionalKey' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    /** @param array{0: int, 1?: int} $shape */
                    function f(array $shape): array {
                        return array_map("add", $shape, [1, 2]);
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:49 - Argument 1 of add',
            ],
            'arrayMapPadsAnArrayShorterThanAShapeWithAnOptionalKey' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    /** @param array{0: int, 1?: int} $shape */
                    function f(array $shape): array {
                        return array_map("add", [1], $shape);
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:49 - Argument 1 of add',
            ],
            'arrayMapPadsAnArrayShorterThanTheKnownKeysOfAnOpenShape' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    /** @param list{int, int, ...<int>} $open */
                    function f(array $open): array {
                        return array_map("add", [1], $open);
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:49 - Argument 1 of add',
            ],
            'arrayMapPadsAnArrayOfAKnownCount' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    /** @param array<string, int> $map */
                    function f(array $map): array {
                        return count($map) === 1 ? array_map("add", $map, [1, 2]) : [];
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:69 - Argument 1 of add',
            ],
            'arrayMapPadsAnArrayShorterThanTheLeastCountOfAnother' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    /** @param array<string, int> $map */
                    function f(array $map): array {
                        return count($map) >= 2 ? array_map("add", [1], $map) : [];
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:68 - Argument 1 of add',
            ],
            'arrayMapNamesThePaddedArrayOfAnImpossibleAssertion' => [
                'code' => '<?php
                    final class Check {
                        /** @psalm-assert string $value */
                        public static function isString(?int $value, int $other): bool {
                            return $value === $other;
                        }
                    }

                    $short = [1];
                    $_mapped = array_map("Check::isString", $short, [1, 2]);',
                'error_message' => 'Type 1|null for an item of $short is never string',
            ],
            'arrayMapPadsAnArgumentThatMayNotBeAnArray' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    /** @param array{int}|int $array */
                    function f(array|int $array): array {
                        return array_map("add", $array, [1, 2]);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['PossiblyInvalidArgument'],
                'php_version' => '8.0',
            ],
            'arrayMapPadsAnArrayOfAnUnpackedArgument' => [
                'code' => '<?php
                    function add(int $first, int $second): int {
                        return $first + $second;
                    }

                    $a = array_map("add", ...[[1], [1, 2]]);',
                'error_message' => 'PossiblyNullArgument',
            ],
            'arrayMapPadsAnArrayForAClosure' => [
                'code' => '<?php
                    $a = array_map(fn(int $x, int $y): int => $x + $y, [1], [1, 2]);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:36 - Parameter 1 of closure passed to function array_map expects int, but possibly different type 1|null provided',
            ],
            'arrayMapPadsAnEmptyArrayForAClosure' => [
                'code' => '<?php
                    $a = array_map(fn(int $x, int $y): int => $x + $y, [], [1, 2]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:36 - Parameter 1 of closure passed to function array_map expects int, but null provided',
            ],
            'arrayMapPadsAnArrayForAVariadicClosure' => [
                'code' => '<?php
                    $a = array_map(fn(int ...$values): int => array_sum($values), [1, 2], [1]);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:36 - Parameter 2 of closure passed to function array_map expects int',
            ],
            'arrayMapWithAnInvokableObjectChecksTheElements' => [
                'code' => '<?php
                    final class Upper
                    {
                        public function __invoke(string $value): string
                        {
                            return strtoupper($value);
                        }
                    }

                    function f(Upper $upper): void {
                        $_mapped = array_map($upper, [1, 2]);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:46 - Parameter 1 of closure passed to function array_map expects string, but 1|2 provided',
            ],
            'arrayMapWithACallableOfATypeChecksTheElements' => [
                'code' => '<?php
                    /** @param callable(string): string $callback */
                    function f(callable $callback): void {
                        $_mapped = array_map($callback, [1, 2]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:46 - Parameter 1 of closure passed to function array_map expects string, but 1|2 provided',
            ],
            'arrayMapWithAnInvokableObjectChecksTheNumberOfArrays' => [
                'code' => '<?php
                    final class Pair
                    {
                        public function __invoke(int $a, int $b): int
                        {
                            return $a + $b;
                        }
                    }

                    function f(Pair $pair): void {
                        $_mapped = array_map($pair, [1, 2]);
                    }',
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:46 - The callable passed to array_map will be called with one argument, expecting 2',
            ],
            'arrayMapWithACallbackTakingFewerParametersThanArrays' => [
                'code' => '<?php
                    /**
                     * @param list<int> $x
                     * @param list<int> $y
                     */
                    function zip(array $x, array $y): array {
                        return array_map(static fn (int $a): int => $a, $x, $y);
                    }',
                'error_message' => 'TooManyArguments',
            ],
            'arrayUniqueOfObjectsThatAreNotStringable' => [
                'code' => '<?php
                    /** @var list<stdClass> $objects */
                    $objects = [];

                    array_unique($objects);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayUniqueOfObjectsWithTheStringFlag' => [
                'code' => '<?php
                    /** @var list<stdClass> $objects */
                    $objects = [];

                    array_unique($objects, SORT_STRING);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayUniqueOfObjectsWithTheLocaleStringFlag' => [
                'code' => '<?php
                    /** @var list<stdClass> $objects */
                    $objects = [];

                    array_unique($objects, SORT_LOCALE_STRING);',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['DeprecatedConstant'],
            ],
            'arrayUniqueOfObjectsWithANamedStringFlag' => [
                'code' => '<?php
                    /** @var list<stdClass> $objects */
                    $objects = [];

                    array_unique(flags: SORT_STRING, array: $objects);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayUniqueOfSomeObjectsThatAreNotStringable' => [
                'code' => '<?php
                    /** @var list<string|stdClass> $values */
                    $values = [];

                    array_unique($values);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayKeyExistsWithStringKeyOnList' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): bool {
                        return array_key_exists("a", $a);
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:49 - Cannot check offset',
            ],
            'arrayKeyExistsWithStringKeyOnIntKeyedArray' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a): bool {
                        return array_key_exists("x", $a);
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:49 - Cannot check offset',
            ],
            'keyExistsWithStringKeyOnList' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): bool {
                        return key_exists("a", $a);
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:43 - Cannot check offset',
            ],
            'arrayKeyExistsInAnotherCaseWithStringKeyOnList' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): bool {
                        return Array_Key_Exists("a", $a);
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:49 - Cannot check offset',
                'error_levels' => ['WrongCaseFunction'],
            ],
            'arrayKeyExistsWithStringKeyOnListInAForeach' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        foreach ([1, 2] as $_) {
                            if (array_key_exists("a", $a)) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:50 - Cannot check offset',
            ],
            'arrayKeyExistsWithStringKeyOnListInAWhile' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        while (rand(0, 1)) {
                            if (array_key_exists("a", $a)) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:50 - Cannot check offset',
            ],
            'negatedArrayKeyExistsWithStringKeyOnList' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): bool {
                        return !array_key_exists("a", $a);
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:50 - Cannot check offset',
            ],
            'arrayFilterWithAnInvokableLaterInIntersectionWithAWrongParamType' => [
                'code' => '<?php
                    interface Named {}
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    /** @param list<int> $xs */
                    function f(Named&StringHandler $h, array $xs): void {
                        array_filter($xs, $h);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayFirstRejectsIterableUnion' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int>|iterable<string> $v */
                    function test(iterable $v): void { array_first($v); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'arrayKeysMixedInputStillReportsMixedArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param mixed $source */
                    function test($source): void { array_keys($source); }
                    PHP,
                'error_message' => 'MixedArgument',
            ],
            'arrayWalkUntypedClosureParameterIsTheKeyType' => [
                'code' => '<?php
                    /** @param array<string, int> $array */
                    function f(array $array): void {
                        array_walk($array, function ($value, $key): void {
                            echo $key + $value;
                        });
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:34',
            ],
            'arrayShiftKeepsTheFalseOfAUserFunction' => [
                'code' => '<?php
                    /** @return list<string>|false */
                    function parts() {
                        return false;
                    }

                    function f(): void {
                        $parts = parts();
                        array_shift($parts);
                        array_shift($parts);
                    }',
                'error_message' => 'PossiblyFalseArgument',
            ],
        ];
    }
}
