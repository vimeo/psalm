<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function explode;
use function sort;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class ArgTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testRequiredParameterNoUnpackedArrayGives(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function foo(int $a, string $b, float $c): void {
                    echo $a, $b, $c;
                }

                foo(...["a" => 0], ...["b" => "b"], ...["b" => "c"]);',
        );

        $this->analyzeFile($file_path, new Context());

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame(['InvalidNamedArgument', 'TooFewArguments'], $types);
    }

    /**
     * A closure taking one shape of a union of shapes can take some of the values array_filter() gives it, while the
     * closure itself, with its narrower param, is not the callable array_filter() expects
     */
    public function testClosureParamTakingOneShapeOfAUnionForArrayFilterIsAPossiblyInvalidArgument(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<array{a: int, b: int}|array{z: int}> $shapes */
                function filter(array $shapes): void {
                    $_r = array_filter(
                        $shapes,
                        /** @param array{a: int, b: int} $s */
                        static fn(array $s): bool => $s["a"] > 0,
                    );
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame(['InvalidArgument', 'PossiblyInvalidArgument'], $types);
    }

    public function testArgumentMismatchHasNoReasonsThatWouldNotSayWhyItFails(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        // two literals whose ids read the same: an id cuts a literal after 80 characters
        $long = str_repeat('a', 81);

        $this->addFile(
            $file_path,
            '<?php
                /** @param callable(): array{a: int} $f */
                function takesCallable(callable $f): void {}

                /** @param callable(array{a: int}): void $f */
                function takesCallableTakingAShape(callable $f): void {}

                /** @param array{type: "a", a: int}|array{type: "b", b: string} $x */
                function takesDisjoint(array $x): void {}

                /** @param array{a: int, b: string} $x */
                function takesAB(array $x): void {}

                /** @param array{a: int} $x */
                function takesA(array $x): void {}

                /** @param iterable<string, int>|array{id: int, name: string} $x */
                function takesIterableOrShape(iterable $x): void {}

                /** @param array{x: "' . $long . 'A"} $x */
                function takesLongLiteral(array $x): void {}

                /** @param array{a: int, x: "' . $long . 'A"}|array{b: int, x: "' . $long . 'B"} $x */
                function takesLongLiterals(array $x): void {}

                /** @param array{x: "' . $long . 'A", y: int} $x */
                function takesLongLiteralAndInt(array $x): void {}

                /**
                 * @template T as array{a: int}|iterable<string, string>
                 * @param T $x
                 * @return T
                 */
                function returnsTemplate($x): iterable {
                    return ["a" => "no"];
                }

                /** @template T of int|string */
                final class K {
                    /** @param (T is int ? array{a: int} : array{b: string}) $x */
                    public function takesConditional(array $x): void {}

                    public function f(): void {
                        $this->takesConditional(["c" => 1]);
                    }
                }

                /** @template U of array{a: int} */
                final class C {
                    /** @param U $u */
                    public function takesTemplate(array $u): void {}

                    public function f(): void {
                        $this->takesTemplate(["a" => "x"]);
                    }
                }

                /** @param callable|list{class-string} $x */
                function takesCallableOrList($x): void {}

                /** @param array{x: "' . $long . 'A", y: "' . $long . 'B"} $x */
                function takesTwoLongLiterals(array $x): void {}

                /** @param array{id: int, ...<class-string, int>} $x */
                function takesClassKeys(array $x): void {}

                /** @param array{b: int} $x */
                function takesB(array $x): void {}

                /** @param array{t: string, a: int} $x */
                function takesTA(array $x): void {}

                /**
                 * @param Closure(): array{a: string} $c
                 * @param Closure(array{a: string, b: int}): void $p
                 * @param array{a: string}|int $u
                 * @param array{a: string, ...<string, string>} $unsealed
                 * @param array{a: int}|array{b: string} $shapes
                 * @param array{id: int, Foo::class: int} $class_key
                 * @param array{t: "x", b: string}|array{b?: int} $split
                 * @param array{t: "x", a: int}|array{t: "y", a: string} $partly
                 */
                function f(
                    Closure $c,
                    Closure $p,
                    array|int $u,
                    array $unsealed,
                    array $shapes,
                    array $class_key,
                    array $split,
                    array $partly,
                ): void {
                    takesCallable($c);
                    takesCallableTakingAShape($p);
                    takesDisjoint(["type" => "a", "a" => "1"]);
                    takesAB($u);
                    takesA($unsealed);
                    takesIterableOrShape(["id" => 1, "name" => 2, "extra" => null]);
                    takesLongLiteral(["x" => "' . $long . 'B"]);
                    takesLongLiterals(["a" => 1, "x" => "wrong"]);
                    takesLongLiteralAndInt(["x" => "' . $long . 'B", "y" => "no"]);
                    takesCallableOrList([Foo::class, "typo"]);
                    takesAB($shapes);
                    takesTwoLongLiterals(["x" => "wrong", "y" => "wrong"]);
                    takesClassKeys($class_key);
                    takesB($split);
                    takesTA($partly);
                }

                final class Foo {}',
        );

        $this->analyzeFile($file_path, new Context());

        $messages = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message');

        self::assertCount(19, $messages);

        foreach ($messages as $message) {
            self::assertStringNotContainsString("\n", $message);
        }
    }

    public function testAKeyAFallbackKeyTypeMayAllowIsNotNamedAsAnExtraKey(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->max_string_length = 20;

        $file_path = self::$src_dir_path . 'somefile.php';
        // the type of a key as long as the literal limit is no literal
        $long = str_repeat('a', 20);

        $this->addFile(
            $file_path,
            '<?php
                class A {}

                /** @param array{id: int, ...<class-string<A>, int>} $x */
                function takesClassKeys(array $x): void {}

                /** @param array{id: int, ...<lowercase-string, int>} $x */
                function takesLowercaseKeys(array $x): void {}

                /** @param array{id: int, A::class: int} $c */
                function f(array $c): void {
                    takesClassKeys($c);
                    takesLowercaseKeys(["id" => 1, "' . $long . '" => 1]);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $messages = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message');

        self::assertCount(2, $messages);

        foreach ($messages as $message) {
            self::assertStringNotContainsString("\n", $message);
        }
    }

    public function testShapeMismatchReasonsAreTheLinesAfterTheFirstOne(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Foo {}

                /** @param array{a: int, b: int, c: int, d: int, e: int, f: int, g: string, h: string} $x */
                function many(array $x): void {}

                /** @param array{user: array{zip: int, city: string}, tags: list<string>} $x */
                function nested(array $x): void {}

                /** @param array{zeta: int, b?: int, b0: int, "a b": int, Foo::class: int} $x */
                function ordered(array $x): void {}

                /** @param array{a: int, b: int, c: int, d: int, e: int, f: int, g: int} $x */
                function sevenInts(array $x): void {}

                /** @param array{a: int, b: int} $x */
                function ab(array $x): void {}

                /** @param array{id: int, ...<int, int>} $x */
                function idAndIntKeys(array $x): void {}

                /** @param array{Foo::class: int} $x */
                function fooKey(array $x): void {}

                /** @param array{t: string, a: int, b: int} $x */
                function tab(array $x): void {}

                /** @param array{5: int} $x */
                function fiveKey(array $x): void {}

                /**
                 * @param array{a: string, b: string, c: string, d: float, e: bool, f: null, g: int, i: int} $m
                 * @param array{user: array{zip: string, city: string, extra: int}, tags: list<int>} $n
                 * @param array{a: string, b: string, c: string, d: string, e: string, f: string, g: string} $s
                 * @param list{int}|array{a: string} $u
                 * @param array{id: string, typo: int} $t
                 * @param array{x: int, ...<int, int>} $i
                 * @param array{id: int, typo: string} $v
                 * @param array{t: "x", a: int, b: int}|array{t: "y", a: int} $p
                 * @param array{x: int, ...<string, int>} $k
                 * @param array{x: int, ...<non-decimal-int-string, int>} $d
                 */
                function f(
                    array $m,
                    array $n,
                    array $s,
                    array $u,
                    array $t,
                    array $i,
                    array $v,
                    array $p,
                    array $k,
                    array $d,
                ): void {
                    many($m);
                    nested($n);
                    ordered(["zeta" => "s", "b" => "s", "b0" => "s", "a b" => "s", Foo::class => "s"]);
                    sevenInts($s);
                    ab($u);
                    idAndIntKeys($t);
                    fooKey($i);
                    idAndIntKeys($v);
                    tab($p);
                    fiveKey($k);
                    fiveKey($d);
                }

                function viaAssignment(string $s): void {
                    $v = ["x" => 1];
                    $v[$s] = 2;
                    fiveKey($v);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Argument 1 of many expects array{a: int, b: int, c: int, d: int, e: int, f: int, g: string, h: string},'
                    . ' but array{a: string, b: string, c: string, d: float, e: bool, f: null, g: int, i: int} provided'
                    . "\n  key 'h' is missing"
                    . "\n  offsets 'a', 'b', 'c' expect int, string provided"
                    . "\n  offset 'd' expects int, float provided"
                    . "\n  offset 'e' expects int, bool provided"
                    . "\n  offset 'f' expects int, null provided"
                    . "\n  …and 2 more",
                'Argument 1 of nested expects array{tags: list<string>, user: array{city: string, zip: int}},'
                    . ' but array{tags: list<int>, user: array{city: string, extra: int, zip: string}} provided'
                    . "\n  offset 'tags' expects list<string>, list<int> provided"
                    . "\n  offset ['user']['zip'] expects int, string provided"
                    . "\n  extra key ['user']['extra']",
                'Argument 1 of ordered expects array{\'a b\': int, Foo::class: int, b0: int, b?: int, zeta: int},'
                    . ' but array{\'a b\': \'s\', Foo::class: \'s\', b0: \'s\', b: \'s\', zeta: \'s\'} provided'
                    . "\n  offsets 'a b', Foo::class, 'b0', 'b', 'zeta' expect int, 's' provided",
                'Argument 1 of sevenInts expects array{a: int, b: int, c: int, d: int, e: int, f: int, g: int},'
                    . ' but array{a: string, b: string, c: string, d: string, e: string, f: string, g: string} provided'
                    . "\n  offsets 'a', 'b', 'c', 'd', 'e' and 2 more expect int, string provided",
                // only what every shape of the union lacks
                'Argument 1 of ab expects array{a: int, b: int}, but array{a: string}|list{int} provided'
                    . "\n  key 'b' is missing",
                'Argument 1 of idAndIntKeys expects array{id: int, ...<int, int>},'
                    . ' but array{id: string, typo: int} provided'
                    . "\n  offset 'id' expects int, string provided"
                    . "\n  extra key 'typo'",
                'Argument 1 of fooKey expects array{Foo::class: int}, but array{x: int, ...<int, int>} provided'
                    . "\n  key Foo::class is missing"
                    . "\n  extra key 'x'",
                // a key the fallback rules out, whatever its value
                'Argument 1 of idAndIntKeys expects array{id: int, ...<int, int>},'
                    . ' but array{id: int, typo: string} provided'
                    . "\n  extra key 'typo'",
                // the shape that fits has the key
                'Argument 1 of tab expects array{a: int, b: int, t: string},'
                    . ' but possibly different type array{a: int, b: int, t: \'x\'}|array{a: int, t: \'y\'} provided'
                    . "\n  key 'b' is possibly undefined",
                // the key '5' is stored as 5
                'Argument 1 of fiveKey expects array{5: int}, but array{x: int, ...<string, int>} provided'
                    . "\n  key 5 is possibly undefined"
                    . "\n  extra key 'x'",
                'Argument 1 of fiveKey expects array{5: int},'
                    . ' but array{x: int, ...<non-decimal-int-string, int>} provided'
                    . "\n  key 5 is missing"
                    . "\n  extra key 'x'",
                'Argument 1 of fiveKey expects array{5: int}, but array{x: 1|2, ...<string, 2>} provided'
                    . "\n  key 5 is possibly undefined"
                    . "\n  extra key 'x'",
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue_data) {
            self::assertSame(explode("\n", $issue_data->message)[0], $issue_data->headline);
        }
    }

    public function testPseudoPropertyOfAClassWithoutAMagicGetterIsReadableWithTheConfigOption(): void
    {
        $this->project_analyzer->getConfig()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @property int $id */
                class Thing {}

                /** @param object{id: int} $object */
                function takesObject(object $object): int {
                    return $object->id;
                }

                takesObject(new Thing());',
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
            'nonEmptyArrayForAnUnsealedShapeWithOptionalKeys' => [
                'code' => '<?php
                    /** @param array{id?: int, ...} $row */
                    function getId(array $row): int {
                        return $row["id"] ?? 0;
                    }

                    /**
                     * @param non-empty-array<string, int> $counts
                     * @param array<string, int> $checked
                     */
                    function f(array $counts, array $checked): int {
                        return getId($counts) + (isset($checked["id"]) ? getId($checked) : 0);
                    }',
            ],
            'genericArrayWhoseKeysAreNotTheOptionalKeysOfAnUnsealedShape' => [
                'code' => '<?php
                    /** @param array{id?: int, 5?: string, ...} $row */
                    function takes(array $row): void {}

                    /**
                     * @param array<int<10, max>, bool> $ints
                     * @param array<string, never> $none
                     */
                    function f(array $ints, array $none): void {
                        takes($ints);
                        takes($none);
                        takes([]);
                    }',
            ],
            'unsealedShapeWithOptionalKeysWrittenToUnderAnUnknownKey' => [
                'code' => '<?php
                    /**
                     * @param array{id?: int, ...} $row
                     * @return array{id?: int, ...}
                     */
                    function write(array $row, int $key): array {
                        $row[$key] = "v";
                        return $row;
                    }

                    /**
                     * @param array{id?: int, ...} $row
                     * @return array{id?: int, ...}
                     */
                    function append(array $row): array {
                        $row[] = "v";
                        return $row;
                    }

                    /**
                     * @param array{id?: int, ...<string, string|int>} $row
                     * @return array{id?: int, ...}
                     */
                    function writeInt(array $row, string $key): array {
                        $row[$key] = 1;
                        return $row;
                    }',
            ],
            'arrayOfMixedForAnUnsealedShapeWithAnOptionalKey' => [
                'code' => '<?php
                    /** @param array{id?: int, ...} $row */
                    function takes(array $row): void {}

                    /** @param array<string, mixed> $row */
                    function f(array $row): void {
                        takes($row);
                    }',
            ],
            'offsetOfAGenericArrayCheckedForTruthinessMayBeMissingAfterTheCheck' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        if ($a["id"]) {
                            /** @psalm-check-type-exact $a = array{id: int, ...<string, int>} */;
                        } else {
                            /** @psalm-check-type-exact $a = array<string, int> */;
                        }

                        /** @psalm-check-type-exact $a = array<string, int> */;
                    }',
            ],
            'nonEmptyArrayWithATruthyOffsetIsAnUnsealedShapeWithARequiredKey' => [
                'code' => '<?php
                    /** @param array{id: int, ...} $row */
                    function getId(array $row): int {
                        return $row["id"];
                    }

                    /** @param non-empty-array<string, int> $a */
                    function truthy(array $a): int {
                        if ($a["id"]) {
                            return getId($a);
                        }

                        return 0;
                    }

                    /** @param non-empty-array<string, int> $a */
                    function negatedFalsy(array $a): int {
                        if (!$a["id"]) {
                            return 0;
                        }

                        return getId($a);
                    }

                    /** @param array<string, int> $a */
                    function ofAnArrayThatMayBeEmpty(array $a): int {
                        if ($a["id"]) {
                            return getId($a);
                        }

                        return 0;
                    }',
            ],
            'unsealedShapeForAnUnsealedShapeWithAnOptionalKeyItMayHold' => [
                'code' => '<?php
                    /** @param array{a: int, b?: int, ...<string, mixed>} $x */
                    function takes(array $x): int {
                        return $x["b"] ?? 0;
                    }

                    /** @param array{a: int, 0?: int, ...<array-key, mixed>} $x */
                    function takesIntKey(array $x): void {}

                    /**
                     * @param array{a: int, ...<string, int>} $ints
                     * @param array{a: int} $sealed
                     * @param array{a: int, b: int, ...<string, string>} $declared
                     * @param array{a: int, ...<string, string>} $string_keys
                     */
                    function f(array $ints, array $sealed, array $declared, array $string_keys): void {
                        takes($ints);
                        takes($sealed);
                        takes($declared);
                        takesIntKey($string_keys);
                    }',
            ],
            'arrayKeyAndNumericForTheWholeIntAndStringTypes' => [
                'code' => '<?php
                    /** @param int|string $x */
                    function takesIntOrString($x): void { echo $x; }

                    /** @param int|float|string $x */
                    function takesIntFloatOrString($x): void { echo $x; }

                    /** @param int|float|numeric-string $x */
                    function takesNumericParts($x): void { echo $x; }

                    /**
                     * @param array-key $k
                     * @param numeric $n
                     */
                    function f($k, $n): void {
                        takesIntOrString($k);
                        takesIntFloatOrString($k);
                        takesIntFloatOrString($n);
                        takesNumericParts($n);
                    }',
            ],
            'numericForAnArrayKeyOrAFloat' => [
                'code' => '<?php
                    /** @param array-key|float $x */
                    function takesArrayKeyOrFloat($x): void { echo $x; }

                    /** @param array-key|float|null $x */
                    function takesArrayKeyFloatOrNull($x): void { echo (string) $x; }

                    /** @param int|float|non-empty-string $x */
                    function takesIntFloatOrNonEmptyString($x): void { echo $x; }

                    /** @param numeric $n */
                    function f($n): void {
                        takesArrayKeyOrFloat($n);
                        takesArrayKeyFloatOrNull($n);
                        takesIntFloatOrNonEmptyString($n);
                    }',
            ],
            'unpackedShapeWithAnOptionalIntKeyPassesItsItemsByPosition' => [
                'code' => '<?php
                    /** @return array{0: string, 1?: array<int, int>} */
                    function foo(): array {
                        return ["test"];
                    }

                    /** @param array<int, int> $second */
                    function bar(string $first, array $second = []): void {
                        echo $first, count($second);
                    }

                    bar(...foo());',
            ],
            'unpackedShapeWithSeveralTrailingOptionalIntKeysIsCheckedAsAList' => [
                'code' => '<?php
                    /** @return array{0: string, 1?: int, 2?: float} */
                    function foo(): array {
                        return ["a"];
                    }

                    function bar(string $a, int $b = 0, float $c = 0.0): void {
                        echo $a, $b, $c;
                    }

                    bar(...foo());',
            ],
            'unpackedShapeWithALeadingOptionalIntKeyPassesTheNextItemInItsPlace' => [
                'code' => '<?php
                    /** @return array{0?: string, 1: int} */
                    function foo(): array {
                        return [1 => 2];
                    }

                    /**
                     * @param int|string $first
                     */
                    function bar($first, int $second = 0): void {
                        echo $first, $second;
                    }

                    bar(...foo());',
            ],
            'unpackedFilteredShapeThatIsNotEmptyPassesTheFirstArgument' => [
                'code' => '<?php
                    function connect(int $port, int ...$fallbacks): int {
                        return $port + count($fallbacks);
                    }

                    function run(?int $main, ?int $backup, ?int $last): int {
                        $ports = array_filter([$main, $backup, $last]);
                        if ($ports === []) {
                            return 0;
                        }

                        return connect(...$ports);
                    }',
            ],
            'unpackedUnionOfShapesPassesTheArgumentsEachShapeHas' => [
                'code' => '<?php
                    function one(int $a, int $b = 0): void {
                        echo $a, $b;
                    }

                    function two(int $a, int $b): void {
                        echo $a, $b;
                    }

                    /**
                     * @param array{0: int, 1?: int}|array{0?: int, 1: int} $atLeastOne
                     * @param array{0: int, 1: int}|array{1: int, 2: int} $alwaysTwo
                     */
                    function run(array $atLeastOne, array $alwaysTwo): void {
                        one(...$atLeastOne);
                        two(...$alwaysTwo);
                    }',
            ],
            'unpackedUnionOfShapesLeavesTheDefaultOfAParameterNoShapeReaches' => [
                'code' => '<?php
                    function foo(int $a, int|string $b, int $c = 0): void {
                        echo $a, $b, $c;
                    }

                    /** @param array{0: int, 1: string}|array{1: int, 2: string} $items */
                    function run(array $items): void {
                        foo(...$items);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'iterablePartOfAUnionForItsArrayAndTraversableForms' => [
                'code' => '<?php
                    /** @param string|array<int>|Traversable<int> $x */
                    function takes($x): void { echo count([$x]); }

                    /** @param string|iterable<int> $a */
                    function f($a): void {
                        takes($a);
                    }',
            ],
            'arrayOfTheScalarsOfAnIterableIsAccepted' => [
                'code' => '<?php
                    /** @param iterable<int, positive-int> $ids */
                    function loadByIds(iterable $ids): void {
                        foreach ($ids as $id) {
                            echo $id;
                        }
                    }

                    /** @param array<int, positive-int> $ids */
                    function test(array $ids): void {
                        loadByIds($ids);
                        loadByIds([1, 2]);
                    }',
            ],
            'namedArgumentsOfAVariadicParamOfAUserFunctionOrMethodAreCollected' => [
                'code' => '<?php
                    function collect(int ...$named): int {
                        return count($named);
                    }

                    final class Collector {
                        public function collect(int ...$named): int {
                            return count($named);
                        }
                    }

                    function f(array $a, array $b): array {
                        echo collect(foo: 1, bar: 2) + (new Collector())->collect(x: 1);
                        echo count(array_map(callback: static fn(int $i): int => $i, array: [1]));

                        return array_intersect($a, $b);
                    }

                    final class Named {
                        public function __construct(public int $value = 0) {}

                        public function collect(int ...$named): int {
                            return count($named);
                        }
                    }

                    function native(): void {
                        echo (new ReflectionClass(Named::class))->newInstance(value: 1)->value;
                        echo (int) (new ReflectionMethod(Named::class, "collect"))->invoke(new Named(), x: 1);
                        echo (int) (new ReflectionFunction(static fn(int ...$named): int => count($named)))->invoke(x: 1);
                        $fiber = new Fiber(static function (int ...$named): void {});
                        $fiber->start(x: 1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unsealedShapeWhoseFallbackFitsASealedShapeParam' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}
                    /** @param array{a: int, ...<"b", string>} $o */
                    function h(array $o): void { g($o); }',
            ],
            'namedArgumentsOfExtensionClassesUseThePhp8Names' => [
                'code' => '<?php
                    function soap(SoapClient $client): void {
                        $client->__call(name: "f", args: []);
                        $client->__soapCall(name: "f", args: [], inputHeaders: null);
                        $client->__setLocation(location: "http://example.com");
                        $client->__setSoapHeaders(headers: null);
                    }

                    function cache(Memcached $cache): void {
                        $cache->get("a", get_flags: 0);
                        $cache->getByKey("s", "a", get_flags: 0);
                        $cache->getMulti(["a"], get_flags: 0);
                        $cache->getMultiByKey("s", ["a"], get_flags: 0);
                        new MemcachedException(message: "x", code: 1);
                    }

                    function rows(PDOStatement $statement): void {
                        $statement->fetchObject(constructorArgs: []);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentsOfSplClassesUseThePhp8Names' => [
                'code' => '<?php
                    $fixed = SplFixedArray::fromArray([1, 2], preserveKeys: false);
                    $fixed->offsetSet(index: 0, value: 1);
                    $exists = $fixed->offsetExists(index: 0);
                    $fixed->offsetUnset(index: 0);

                    $list = new SplDoublyLinkedList();
                    $list->add(index: 0, value: 1);
                    $list->offsetSet(index: 0, value: 2);
                    $exists = $list->offsetExists(index: 0);
                    $list->offsetUnset(index: 0);

                    $directory = new DirectoryIterator(directory: ".");
                    $directory->seek(offset: 0);
                    $files = new FilesystemIterator(directory: ".");
                    $recursive = new RecursiveDirectoryIterator(directory: ".");

                    $regex = new RegexIterator(new ArrayIterator([]), pattern: "/a/", pregFlags: 0);
                    $recursiveRegex = new RecursiveRegexIterator(
                        new RecursiveArrayIterator([]),
                        pattern: "/a/",
                        pregFlags: 0,
                    );
                    $tree = new RecursiveTreeIterator(iterator: new RecursiveArrayIterator([]), cachingIteratorFlags: 16);

                    $multiple = new MultipleIterator();
                    $multiple->attachIterator(new ArrayIterator([]), info: "a");

                    $map = new WeakMap();
                    $key = new stdClass();
                    $map->offsetSet(object: $key, value: 1);
                    $exists = $map->offsetExists(object: $key);
                    $map->offsetUnset(object: $key);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'reflectionMethodInvokeTakesAnyNumberOfArgumentsBeforePhp80' => [
                'code' => '<?php
                    final class Named {
                        public function count(int ...$items): int { return count($items); }
                    }

                    $method = new ReflectionMethod(Named::class, "count");
                    $method->invoke(new Named());
                    $method->invoke(new Named(), 1);
                    $method->invoke(new Named(), 1, 2);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'reflectionFunctionInvokeTakesAnyNumberOfArgumentsBeforePhp80' => [
                'code' => '<?php
                    $function = new ReflectionFunction(static fn(int ...$items): int => count($items));
                    $function->invoke();
                    $function->invoke(1, 2);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'namedArgumentsOfArrayObjectAndArrayIteratorUseThePhp8Names' => [
                'code' => '<?php
                    $object = new ArrayObject(array: [3, 1, 2]);
                    $object->uasort(callback: fn(int $a, int $b): int => $a <=> $b);
                    $object->uksort(callback: fn(int $a, int $b): int => $a <=> $b);
                    $object->exchangeArray(array: [1]);
                    $object->setIteratorClass(iteratorClass: ArrayIterator::class);
                    $object->unserialize(data: "");

                    $iterator = new ArrayIterator([1, 2, 3]);
                    $iterator->seek(offset: 1);
                    $iterator->uasort(callback: fn(int $a, int $b): int => $a <=> $b);
                    $iterator->unserialize(data: "");',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.0',
            ],
            'namedArgumentOfSplObjectStorageUnserializeUsesThePhp8Name' => [
                'code' => '<?php
                    $storage = new SplObjectStorage();
                    $storage->unserialize(data: "");',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.0',
            ],
            'arrayIteratorSubclassMayNameTheOffsetParameterLikeArrayAccessOrLikeTheClass' => [
                'code' => '<?php
                    /**
                     * @extends ArrayIterator<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class ByOffset extends ArrayIterator {
                        /** @psalm-mutation-free */
                        #[Override]
                        public function offsetGet(mixed $offset): mixed {
                            return parent::offsetGet($offset);
                        }
                    }

                    /**
                     * @extends ArrayIterator<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class ByKey extends ArrayIterator {
                        /** @psalm-mutation-free */
                        #[Override]
                        public function offsetGet(mixed $key): mixed {
                            return parent::offsetGet($key);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedKeysSplitOverSeveralUnpackedArrays' => [
                'code' => '<?php
                    function foo(int $a, string $b, float $c): void {
                        echo $a, $b, $c;
                    }

                    foo(...["c" => 1.0], ...["a" => 0], ...["b" => "b"]);
                    foo(...["a" => 0, "b" => "b"], ...["c" => 1.0]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectWithPropertiesAcceptsAPrivatePropertyReadThroughGet' => [
                'code' => '<?php
                    /** @property-read int $id */
                    final class Thing {
                        private int $id = 1;

                        public function __get(string $name): int {
                            return $this->id;
                        }
                    }

                    /** @param object{id: int} $object */
                    function takesObject(object $object): int {
                        return $object->id;
                    }

                    takesObject(new Thing());',
            ],
            'objectWithPropertiesAcceptsAPseudoPropertyOfAClassThatAllowsDynamicProperties' => [
                'code' => '<?php
                    /** @property int $id */
                    #[AllowDynamicProperties]
                    class Thing {}

                    /** @param object{id: int} $object */
                    function takesObject(object $object): int {
                        return $object->id;
                    }

                    takesObject(new Thing());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'objectWithPropertiesAcceptsAClassWithPseudoProperties' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     * @property-read string $name
                     */
                    class Thing {
                        public function __get(string $name): mixed {
                            return 1;
                        }
                    }

                    /** @param object{id: int, name: string} $object */
                    function takesObject(object $object): int {
                        return $object->id;
                    }

                    takesObject(new Thing());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesAcceptsAGenericObjectWithTheTypeOfItsSecondTemplate' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    final class Pair {
                        /** @var K */
                        public $k;
                        /** @var V */
                        public $v;

                        /**
                         * @param K $k
                         * @param V $v
                         */
                        public function __construct($k, $v) {
                            $this->k = $k;
                            $this->v = $v;
                        }
                    }

                    /** @param object{k: int, v: string} $o */
                    function takesObject(object $o): void {}

                    /** @param Pair<int, string> $p */
                    function f(Pair $p): void {
                        takesObject($p);
                    }',
            ],
            'objectWithPropertiesAcceptsAGenericObjectWithTheTypeOfItsThirdTemplate' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @template C
                     */
                    final class Triple {
                        /**
                         * @param A $a
                         * @param B $b
                         * @param C $c
                         */
                        public function __construct(public $a, public $b, public $c) {}
                    }

                    /** @param object{a: int, b: string, c: float} $o */
                    function takesObject(object $o): void {}

                    /** @param Triple<int, string, float> $t */
                    function f(Triple $t): void {
                        takesObject($t);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesReadsAnInheritedPropertyWithTheTypeArgumentsOfTheObject' => [
                'code' => '<?php
                    /** @template T */
                    class Base {
                        /** @param T $v */
                        public function __construct(public $v) {}
                    }

                    /**
                     * @template U
                     * @extends Base<list<U>>
                     */
                    class Child extends Base {}

                    /** @extends Child<int> */
                    class GrandChild extends Child {}

                    /** @param object{v: list<int>} $o */
                    function takesObject(object $o): void {}

                    /** @param Child<int> $c */
                    function f(Child $c, GrandChild $g): void {
                        takesObject($c);
                        takesObject($g);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesReadsSelfStaticAndParentInTheTypeOfAProperty' => [
                'code' => '<?php
                    trait HasSelf {
                        public ?self $self = null;
                    }

                    class A {
                        use HasSelf;

                        public const ONE = 1;

                        /** @var static|null */
                        public $static = null;

                        /** @var self::ONE */
                        public int $constant = 1;
                    }

                    class B extends A {
                        public ?parent $parent = null;
                    }

                    /** @param object{self: ?A, static: ?B, constant: 1, parent: ?A} $o */
                    function takesObject(object $o): void {}

                    takesObject(new B());',
            ],
            'objectWithPropertiesReadsStaticInTheTypeOfAPseudoProperty' => [
                'code' => '<?php
                    /** @property static|null $me */
                    class A {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    class B extends A {}

                    /** @param object{me: ?B} $o */
                    function takesObject(object $o): void {}

                    takesObject(new B());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesInfersATemplateFromAnInheritedProperty' => [
                'code' => '<?php
                    /** @template T */
                    class Base {
                        /** @param T $v */
                        public function __construct(public $v) {}
                    }

                    /**
                     * @template U
                     * @extends Base<list<U>>
                     */
                    class Child extends Base {}

                    /**
                     * @template T
                     * @param object{v: T} $o
                     * @return T
                     */
                    function getV(object $o) {
                        return $o->v;
                    }

                    /**
                     * @param Child<int> $c
                     * @return list<int>
                     */
                    function f(Child $c): array {
                        return getV($c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesDoesNotTakeAnIntPropertyForAFloatInAConditionalType' => [
                'code' => '<?php
                    final class A {
                        public int $n = 1;
                    }

                    /**
                     * @template T
                     * @param T $o
                     * @return (T is object{n: float} ? "float" : "other")
                     */
                    function kind($o): string {
                        return $o instanceof A ? "other" : "float";
                    }

                    $kind = kind(new A());',
                'assertions' => [
                    '$kind===' => "'other'",
                ],
                'ignored_issues' => ['InvalidReturnType', 'InvalidReturnStatement'],
            ],
            'objectWithPropertiesOfAGenericClassThatGrowsAgainstARecursiveType' => [
                'code' => '<?php
                    /** @psalm-type Chain = object{next: ?Chain} */
                    final class Chains {
                        /** @param Chain $chain */
                        public static function takesChain(object $chain): void {}
                    }

                    /** @template T */
                    class Node {
                        /** @var ?SubNode<T> */
                        public ?SubNode $next = null;
                    }

                    /**
                     * @template U
                     * @extends Node<list<U>>
                     */
                    final class SubNode extends Node {}

                    /** @template T */
                    final class Growing {
                        /** @var ?Growing<list<T>> */
                        public ?Growing $next = null;
                    }

                    /**
                     * @param SubNode<int> $node
                     * @param Growing<int> $growing
                     */
                    function f(SubNode $node, Growing $growing): void {
                        Chains::takesChain($node);
                        Chains::takesChain($growing);
                    }',
            ],
            'unpackArrayOrTemplateBoundToTraversable' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /**
                     * @template T of Traversable<int, int>
                     * @param array<int, int>|T $test
                     */
                    function bar($test): void {
                        foo(...$test);
                    }',
            ],
            'unpackTemplateNarrowedToAnArray' => [
                'code' => '<?php
                    /** @template T */
                    final class Constraint {
                        /** @param Closure(mixed...): bool $callback */
                        public function __construct(private Closure $callback) {}

                        /** @param T $value */
                        public function matches(mixed $value): bool {
                            if (is_array($value)) {
                                return ($this->callback)(...$value);
                            }

                            return ($this->callback)($value);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'unpackTemplateBoundToAShapeOrATraversable' => [
                'code' => '<?php
                    function foo(string $a, int $b): void {}
                    function bar(int ...$a): void {}

                    /**
                     * @template TShape of array{string, int}
                     * @template TNested of TShape
                     * @template TTraversable of Traversable<int, int>
                     * @template TObject of object
                     * @param TShape $shape
                     * @param TNested $nested
                     * @param TTraversable $traversable
                     * @param TObject&Traversable<int, int> $intersection
                     */
                    function baz(array $shape, array $nested, Traversable $traversable, object $intersection): void {
                        foo(...$shape);
                        foo(...$nested);
                        bar(...$traversable);
                        bar(...$intersection);
                    }',
            ],
            'unpackTemplateBoundToAShapeBeforeAnotherArgument' => [
                'code' => '<?php
                    function foo(string $a, int $b, float $c): void {}

                    /**
                     * @template T of array{string, int}
                     * @param T $shape
                     */
                    function bar(array $shape): void {
                        foo(...$shape, ...[1.5]);
                    }',
            ],
            'unpackTemplateBoundToTheArgumentsOfAnOverloadedBuiltin' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-list<int>
                     * @param T $args
                     */
                    function foo(array $args): mixed {
                        return max(...$args);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
                'php_version' => '8.0',
            ],
            'unpackTemplateBoundToTheValuesOfSprintf' => [
                'code' => '<?php
                    /**
                     * @template T of list<int>
                     * @param T $args
                     */
                    function foo(array $args): string {
                        printf("%d %d", ...$args);

                        return sprintf("%d %d", ...$args);
                    }',
            ],
            'unpackArrayOrTraversable' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @var array<int, int>|Traversable<int, int> $test */
                    $test = [1, 2];
                    foo(...$test);',
            ],
            'unpackIteratorsWhoseValuesFitTheParameters' => [
                'code' => '<?php
                    function ints(int ...$a): void {}
                    function intAndString(int $a, int|string $b): void {}

                    /**
                     * @param Generator<int, int> $generator
                     * @param iterable<array-key, int> $iterable
                     * @param list<int>|ArrayIterator<int, int> $union
                     * @param Traversable<int, mixed> $unknown
                     * @param list<int>|Traversable<int, mixed> $partlyUnknown
                     */
                    function foo(
                        Generator $generator,
                        iterable $iterable,
                        array|ArrayIterator $union,
                        Traversable $unknown,
                        array|Traversable $partlyUnknown,
                    ): void {
                        ints(...$generator);
                        intAndString(...$generator);
                        ints(...$iterable);
                        ints(...$union);
                        ints(...$unknown);
                        ints(...$partlyUnknown);
                        ints(...new EmptyIterator());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateIsBoundByAllTheMembersOfAnUnpackedUnion' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T ...$a
                     * @return list<T>
                     */
                    function listOf(...$a): array {
                        return array_values($a);
                    }

                    /** @return list<int>|ArrayIterator<int, string> */
                    function arrayOrIterator() {
                        return [1];
                    }

                    /** @return Generator<int, float>|ArrayIterator<int, string> */
                    function twoIterators() {
                        return new ArrayIterator(["a"]);
                    }

                    $a = listOf(...arrayOrIterator());
                    $b = listOf(...twoIterators());',
                'assertions' => [
                    '$a===' => 'list<int|string>',
                    '$b===' => 'list<float|string>',
                ],
            ],
            'unpackingMixedValuesKeepsTheKeysOfTheArray' => [
                'code' => '<?php
                    function ints(int ...$a): void {}

                    /** @var array{a: mixed, b: mixed} */
                    $shape = ["a" => 1, "b" => 2];
                    ints(...$shape);

                    /** @var array{a?: mixed} */
                    $optional = [];
                    ints(...$optional);

                    /** @var array<string, mixed> */
                    $map = [];
                    ints(...$map);

                    /** @var non-empty-list<mixed> */
                    $list = [1];
                    ints(...$list);',
                'assertions' => [
                    '$shape===' => "non-empty-array<'a'|'b', int>",
                    '$optional===' => "array<'a', int>",
                    '$map===' => 'array<string, int>',
                    '$list===' => 'non-empty-list<int>',
                ],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'unpackingMixedValuesIntoSeveralParametersKeepsTheTypeOfTheArray' => [
                'code' => '<?php
                    function stringThenInts(string $s, int ...$a): void {}
                    function ints(int ...$a): void {}

                    /** @var non-empty-list<mixed> */
                    $list = ["a", 1];
                    stringThenInts(...$list);

                    /** @var list<mixed>|ArrayIterator<int, string> */
                    $union = new ArrayIterator(["a"]);
                    ints(...$union);',
                'assertions' => [
                    '$list===' => 'non-empty-list<mixed>',
                    '$union===' => 'ArrayIterator<int, string>|list<mixed>',
                ],
                'ignored_issues' => ['MixedArgument', 'PossiblyInvalidArgument', 'InvalidScalarArgument'],
            ],
            'namedArgumentWithVariadicParamName' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {
                        printf($message, ...$args);
                    }

                    write("Hello, %s! Have a nice %s!", "X", args: "weekend");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackedNamedArgumentWithVariadicParamName' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {
                        printf($message, ...$args);
                    }

                    write("Hello, %s! Have a nice %s!", "X", ...["args" => "weekend"]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentSelectsCallmapOverloadWithThatParameter' => [
                'code' => '<?php
                    setcookie("name", "value", path: "/");
                    setcookie("name", "value", domain: "example.com");
                    setcookie("name", "value", 1, path: "/");',
                'assertions' => [],
                'ignored_issues' => ['InsecureCookie'],
                'php_version' => '8.0',
            ],
            'namedArgumentsOfEverySignatureUseThePhp8Names' => [
                'code' => '<?php
                    function connection(): PgSql\Connection {
                        throw new Exception();
                    }
                    function text(): string {
                        throw new Exception();
                    }
                    function pg(PgSql\Connection $c): void {
                        // analysed in the order written, not by position
                        echo pg_escape_string(string: text(), connection: connection());
                        echo pg_escape_literal(connection: $c, string: "a");
                        echo pg_escape_string(connection: $c, string: "a");
                        echo pg_escape_identifier(connection: $c, string: "a");
                        echo pg_escape_bytea(connection: $c, string: "a");
                    }
                    setcookie(name: "a", value: "b", expires_or_options: ["secure" => true]);
                    setcookie(name: "a", expires_or_options: ["secure" => true]);
                    setrawcookie(name: "a", expires_or_options: ["secure" => true]);
                    session_set_cookie_params(lifetime_or_options: ["secure" => true]);
                    echo count_chars(string: "foo", mode: 3);
                    echo levenshtein(
                        string1: "a",
                        string2: "b",
                        insertion_cost: 1,
                        replacement_cost: 1,
                        deletion_cost: 1,
                    );
                    $method = new ReflectionMethod(objectOrMethod: "ArrayObject::count");',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod', 'InsecureCookie'],
                'php_version' => '8.1',
            ],
            'argumentUnpackingLiteral' => [
                'code' => '<?php
                    function add(int $a, int $b, int $c) : int {
                        return $a + $b + $c;
                    }

                    echo add(1, ...[2, 3]);',
            ],
            'arrayPushArgumentUnpackingWithGoodArg' => [
                'code' => '<?php
                    $a = ["foo"];
                    $b = ["foo", "bar"];

                    array_push($a, ...$b);',
                'assertions' => [
                    '$a' => 'list{string, string, string}',
                ],
            ],
            'classConstantForTheLiteralNameOfTheClass' => [
                'code' => '<?php
                    namespace App;

                    final class Invoice {}

                    /** @param "App\Invoice"|"App\Quote" $class */
                    function load(string $class): void { echo $class; }

                    load(Invoice::class);',
            ],
            'arrayMergeArgumentUnpacking' => [
                'code' => '<?php
                    $a = [[1, 2]];
                    $b = array_merge([], ...$a);',
                'assertions' => [
                    '$b===' => 'list{1, 2}',
                ],
            ],
            'preserveTypesWhenUnpacking' => [
                'code' => '<?php
                    /**
                     * @return array<int,array<int,string>>
                     */
                    function getData(): array
                    {
                        return [
                            ["a", "b"],
                            ["c", "d"]
                        ];
                    }

                    /**
                     * @return array<int,string>
                     */
                    function f1(): array
                    {
                        $data = getData();
                        return array_merge($data[0], $data[1]);
                    }

                    /**
                     * @return array<int,string>
                     */
                    function f2(): array
                    {
                        $data = getData();
                        return array_merge(...$data);
                    }

                    /**
                     * @return array<int,string>
                     */
                    function f3(): array
                    {
                        $data = getData();
                        return array_merge([], ...$data);
                    }',
            ],
            'unpackArg' => [
                'code' => '<?php
                    function Foo(string $a, string ...$b) : void {}

                    /** @return array<array-key, string> */
                    function Baz(string ...$c) {
                        Foo(...$c);
                        return $c;
                    }',
            ],
            'defaultOfATemplatedParamGivenByName' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $c
                     * @param T $d
                     */
                    function f(callable $c, int $x = 0, mixed $d = "a"): void {}
                    f(function (int $i): void {}, d: 5);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackByRefArg' => [
                'code' => '<?php
                    function example (int &...$x): void {}
                    $y = 0;
                    example($y);
                    $z = [0];
                    example(...$z);',
                'assertions' => [
                    '$y' => 'int',
                    '$z' => 'array<int, int>',
                ],
            ],
            'unpackShapesIntoByRefParams' => [
                'code' => '<?php
                    /** @param-out float $b */
                    function g(int &$a, string &$b, string $c): void {
                        $a = strlen($c);
                        $b = 1.5;
                    }

                    $list = [1, "b", "c"];
                    g(...$list);

                    $after = ["b", "c"];
                    $first = 1;
                    g($first, ...$after);

                    $named = ["c" => "c", "b" => "b", "a" => 1];
                    g(...$named);',
                'assertions' => [
                    '$list===' => "list{int, float, 'c'}",
                    '$after===' => "list{float, 'c'}",
                    '$named===' => "array{a: int, b: float, c: 'c'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackIntoAByRefParamThenAByRefVariadic' => [
                'code' => '<?php
                    /**
                     * @param-out float $a
                     * @param-out bool $r
                     */
                    function f(int &$a, int|string &...$r): void {}

                    $list = [1, "x", "y"];
                    f(...$list);

                    $named = ["a" => 1, "x" => "x"];
                    f(...$named);',
                'assertions' => [
                    '$list===' => 'list{float, bool, bool}',
                    '$named===' => 'array{a: float, x: bool}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackArraysOfUnknownLengthIntoByRefParams' => [
                'code' => '<?php
                    /** @param-out float $a */
                    function f(int &$a, int $b = 0): void {
                        $a = 1.5;
                    }

                    /**
                     * @param list<int> $list
                     * @param array<string, int> $map
                     * @return array{list<int|float>, array<string, int|float>}
                     */
                    function g(array $list, array $map): array {
                        f(...$list);
                        f(...$map);

                        return [$list, $map];
                    }

                    /** @param-out float $a */
                    function v(int &...$a): void {}
                    $z = [0];
                    v(...$z);',
                'assertions' => [
                    '$z===' => 'array<int, float>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackTemplateBoundToAShapeIntoAByRefParam' => [
                'code' => '<?php
                    /** @param-out string $x */
                    function change(int &$x): void {
                        $x = "a";
                    }

                    /**
                     * @template T of list{int}
                     * @param T $args
                     * @return list{string}
                     */
                    function f(array $args): array {
                        change(...$args);

                        return $args;
                    }',
            ],
            'unpackTemplatedByRefArg' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     * @param-out list<T> $a
                     */
                    function wrap(mixed &$a): void {
                        $a = [$a];
                    }

                    $x = ["a"];
                    wrap(...$x);',
                'assertions' => [
                    '$x===' => "list{list<'a'>}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackValuesThatAreNoVariablesIntoByRefParams' => [
                'code' => '<?php
                    function f(int &$a, string &$b): void {}
                    function v(int &...$a): void {}
                    /** @return array{int, string} */
                    function pair(): array { return [1, "a"]; }

                    f(...[1, "a"]);
                    f(...pair());
                    v(...[1, 2]);',
            ],
            'callMapClassOptionalArg' => [
                'code' => '<?php
                    class Hello {}
                    $m = new ReflectionMethod(Hello::class, "goodbye");
                    $m->invoke(null, "cool");',
            ],
            'sortFunctions' => [
                'code' => '<?php
                    $a = ["b" => 5, "a" => 8];
                    ksort($a);
                    $b = ["b" => 5, "a" => 8];
                    sort($b);
                    $c = [];
                    sort($c);
                ',
                'assertions' => [
                    '$a' => 'array{a: int, b: int}',
                    '$b' => 'non-empty-list<int>',
                    '$c' => 'array<never, never>',
                ],
            ],
            'arrayModificationFunctions' => [
                'code' => '<?php
                    $a = ["b" => 5, "a" => 8];
                    array_unshift($a, (bool)rand(0, 1));
                    $b = ["b" => 5, "a" => 8];
                    array_push($b, (bool)rand(0, 1));
                ',
                'assertions' => [
                    '$a' => 'array{a: int, b: int, ...<int<0, max>, bool>}',
                    '$b' => 'array{a: int, b: int, ...<int<0, max>, bool>}',
                ],
            ],
            'byRefArgAssignment' => [
                'code' => '<?php
                    $a = ["hello", "goodbye"];
                    shuffle($a);
                    $a = [0, 1];',
            ],
            'correctOrderValidation' => [
                'code' => '<?php
                    function getString(int $i) : string {
                        return rand(0, 1) ? "hello" : "";
                    }

                    function takesInt(int $i) : void {}

                    $i = rand(0, 10);

                    if (!($i = getString($i))) {}',
            ],
            'allowNullInObjectUnion' => [
                'code' => '<?php
                    /**
                     * @param string|null|object $b
                     */
                    function foo($b) : void {}
                    foo(null);',
            ],
            'allowArrayIntScalarForArrayStringWithArgumentTypeCoercionIgnored' => [
                'code' => '<?php
                    /** @param array<array-key> $arr */
                    function foo(array $arr) : void {
                    }

                    /** @return array<int, scalar> */
                    function bar() : array {
                      return [];
                    }

                    /** @psalm-suppress ArgumentTypeCoercion */
                    foo(bar());',
            ],
            'allowArrayScalarForArrayStringWithArgumentTypeCoercionIgnored' => [
                'code' => '<?php declare(strict_types=1);
                    /** @param array<string> $arr */
                    function foo(array $arr) : void {}

                    /** @return array<int, scalar> */
                    function bar() : array {
                        return [];
                    }

                    /** @psalm-suppress ArgumentTypeCoercion */
                    foo(bar());',
            ],
            'unpackObjectlikeListArgs' => [
                'code' => '<?php
                    $a = [new DateTime(), 1];
                    function f(DateTime $d, int $a): void {}
                    f(...$a);',
            ],
            'unpackWithoutAlteringArray' => [
                'code' => '<?php
                    function takeVariadicInts(int ...$inputs): void {}

                    $a = [3, 5, 7];
                    takeVariadicInts(...$a);',
                'assertions' => [
                    '$a' => 'list{int, int, int}',
                ],
            ],
            'iterableSplat' => [
                'code' => '<?php
                    /** @param iterable<int, mixed> $args */
                    function foo(iterable $args): int {
                        return intval(...$args);
                    }

                    /** @param ArrayIterator<int, mixed> $args */
                    function bar(ArrayIterator $args): int {
                        return intval(...$args);
                    }',
            ],
            'unpackListWithOptional' => [
                'code' => '<?php
                    function foo(string ...$rest):void {}

                    $rest = ["zzz"];

                    if (rand(0,1)) {
                        $rest[] = "xxx";
                    }

                    foo("first", ...$rest);',
            ],
            'unpackListOfAnyLengthLikeAnArray' => [
                'code' => '<?php
                    function echoThings(string $first, string ...$rest): void {
                        echo $first;
                    }

                    /**
                     * @param list<string> $list
                     * @param array<int, string> $array
                     */
                    function f(array $list, array $array): void {
                        echoThings(...$list);
                        echoThings(...$array);
                    }',
            ],
            'useNamedArguments' => [
                'code' => '<?php
                    class CustomerData {
                        public function __construct(
                            public string $name,
                            public string $email,
                            public int $age,
                        ) {}
                    }

                    /**
                     * @param array{age: int, name: string, email: string} $input
                     */
                    function foo(array $input) : CustomerData {
                        return new CustomerData(
                            age: $input["age"],
                            name: $input["name"],
                            email: $input["email"],
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'useNamedArgumentsSimple' => [
                'code' => '<?php
                    function takesArguments(string $name, int $age) : void {}

                    takesArguments(name: "hello", age: 5);
                    takesArguments(age: 5, name: "hello");',
            ],
            'useNamedArgumentsSpread' => [
                'code' => '<?php
                    function takesArguments(string $name, int $age) : void {}

                    $args = ["name" => "hello", "age" => 5];
                    takesArguments(...$args);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'useNamedVariadicArguments' => [
                'code' => '<?php
                    function takesArguments(int ...$args) : void {}

                    takesArguments(age: 5);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'useUnpackedNamedVariadicArguments' => [
                'code' => '<?php
                    function takesArguments(int ...$args) : void {}

                    takesArguments(...["age" => 5]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicArgsOptional' => [
                'code' => '<?php
                    bar(...["aaaaa"]);
                    function bar(string $p1, int $p3 = 10) : void {}',
            ],
            'mkdirNamedParameters' => [
                'code' => '<?php declare(strict_types=1);
                    mkdir("/var/test/123", recursive: true);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicArgumentWithNoNamedArgumentsIsList' => [
                'code' => '<?php
                    class A {
                        /**
                         * @no-named-arguments
                         * @psalm-return list<int>
                         */
                        public function foo(int ...$values): array
                        {
                            return $values;
                        }
                    }
                ',
            ],
            'SealedAcceptSealed' => [
                'code' => '<?php
                    /** @param array{test: string} $a */
                    function a(array $a): string {
                        return $a["test"];
                    }

                    $sealed = ["test" => "str"];
                    a($sealed);
                ',
            ],
            'variadicCallbackArgsCountMatch' => [
                'code' => '<?php
                /**
                 * @param callable(string, string):void $callback
                 * @return void
                 */
                function caller($callback) {}

                /**
                 * @param string ...$bar
                 * @return void
                 */
                function foo(...$bar) {}

                caller("foo");',
            ],
            'variadicCallableArgsCountMatch' => [
                'code' => '<?php
                    /**
                     * @param callable(string, ...int):void $callback
                     * @return void
                     */
                    function var_caller($callback) {}

                    /**
                     * @param string $a
                     * @param int ...$b
                     * @return void
                     */
                    function foo($a, ...$b) {}

                    var_caller("foo");',
            ],
            'nullGivenToANativeParamWithAMorePreciseDocblockIsRemoved' => [
                'code' => '<?php
                    /** @param class-string|stdClass $r */
                    function withDocblock(string|object $r): void {}

                    /** @param stdClass|class-string<stdClass>|null $to */
                    function f(mixed $to): string|object {
                        withDocblock($to);
                        return $to;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArgument'],
                'php_version' => '8.0',
            ],
            'nullGivenToAParamWhoseNativeTypeTakesNullIsKept' => [
                'code' => '<?php
                    /** @param string $s */
                    function nullableNative(?string $s): void {}

                    /** @param string $s */
                    function noNative($s): void {}

                    /** @param string $s */
                    function mixedNative(mixed $s): void {}

                    function f(?string $a, ?string $b, ?string $c): void {
                        nullableNative($a);
                        /** @psalm-check-type-exact $a = null|string */;
                        noNative($b);
                        /** @psalm-check-type-exact $b = null|string */;
                        mixedNative($c);
                        /** @psalm-check-type-exact $c = null|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArgument'],
                'php_version' => '8.0',
            ],
            'mixedNullable' => [
                'code' => '<?php
                    class A {
                        public function __construct(public mixed $default = null) {
                        }
                    }
                    $a = new A;
                    $_v = $a->default;',
                'assertions' => [
                    '$_v===' => 'mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixedOrNullForANullTypeIsOnlyMixed' => [
                'code' => '<?php
                    /** @param null $unused */
                    function takesNull($unused): void {}

                    /** @param false $flag */
                    function takesFalse($flag): void {}

                    /** @param mixed $value */
                    function f(array $data, $value, bool $b): void {
                        takesNull($data["key"] ?? null);
                        takesFalse($b ? false : $value);
                    }

                    /** @return null */
                    function g(array $data) {
                        return $data["key"] ?? null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedReturnStatement'],
            ],
            'unpackedArrayThatMayBeEmptyIsNotTooManyArguments' => [
                'code' => '<?php
                    /** @param array<int> $extra */
                    function length(string $s, array $extra = []): int {
                        return strlen($s, ...$extra);
                    }

                    function lengthOfNone(string $s): int {
                        $extra = [];

                        return strlen($s, ...$extra);
                    }

                    function userFunction(int $a): void {}

                    /** @param list<int> $items */
                    function afterAnArgument(array $items): void {
                        userFunction(1, ...$items);
                    }',
            ],
            'unpackedUnionWithAnEmptyableArrayIsNotTooManyArguments' => [
                'code' => '<?php
                    /** @param non-empty-list<int>|array<int, int> $items */
                    function fine(string $s, array $items): int {
                        return strlen($s, ...$items);
                    }',
            ],
            'unpackedArrayThatMayBeEmptyIsNotAnArgumentOfANewWithoutAConstructor' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param array<int, int> $extra */
                    function make(array $extra): void {
                        new Foo(...$extra);
                        new stdClass(...$extra);
                    }',
            ],
            'unpackedListOfTwoItemsSelectsTheOverloadThatTakesTwo' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $a): string
                     * @psalm-overload (string $a, string $b): string
                     */
                    function over(string $a, string $b = ""): string {
                        return $a . $b;
                    }

                    /** @param list{string, string} $pair */
                    function f(array $pair): string {
                        return over(...$pair);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackedListOfTwoItemsSelectsTheCallMapVariantThatTakesTwo' => [
                'code' => '<?php
                    /** @param list{class-string, non-empty-string} $pair */
                    function f(array $pair): ReflectionMethod {
                        return new ReflectionMethod(...$pair);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackedListBeyondTheDeclaredParametersFitsTheVariadic' => [
                'code' => '<?php
                    function test(int $a, int $b, int ...$rest): void {
                        echo $a, $b, count($rest);
                    }

                    test(...[1, 2, 3], ...[4]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'secondUnpackedListStartsAfterTheParametersOfTheFirst' => [
                'code' => '<?php
                    function test(int $a, int $b, array $c): void {
                        echo $a, $b, count($c);
                    }

                    test(...[1, 2], ...[[3]]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'twoUnpackedShapesPassTheirOwnParameters' => [
                'code' => '<?php
                    function test(string $a, int $b): void {
                        echo $a, $b;
                    }

                    $arg1 = ["a" => "string"];
                    $arg2 = ["b" => 9];

                    test(...$arg1, ...$arg2);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'twoUnpackedListsPassTheirOwnParameters' => [
                'code' => '<?php
                    function test(string $a, int $b): void {
                        echo $a, $b;
                    }

                    $list1 = ["string"];
                    $list2 = [9];

                    test(...$list1, ...$list2);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedShapeAndNamedArgument' => [
                'code' => '<?php
                    function add(int $a, int $b): int {
                        return $a + $b;
                    }

                    $args = ["a" => 7];

                    echo add(...$args, b: 8);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedListAndNamedArgument' => [
                'code' => '<?php
                    function add(int $a, int $b): int {
                        return $a + $b;
                    }

                    $list = [7];

                    echo add(...$list, b: 8);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentAfterAnUnpackedArrayThatMayNotPassItsParameter' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0, string $language = "en"): string {
                        return "$title ($pages, $language)";
                    }

                    /** @param array{0: string, 1?: int} $optional */
                    function show(array $optional, bool $short): void {
                        echo book(...["Dune", 3], language: "fr");
                        echo book(...$optional, pages: 4);
                        echo book(...($short ? ["Dune"] : ["Dune", 3]), pages: 4);
                        echo book(...($short ? [] : ["Dune"]), title: "x");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedDeclaredShapeMayHoldItsKeysInAnotherOrder' => [
                'code' => '<?php
                    function book(string $title = "", int $pages = 0): string {
                        return "$title ($pages)";
                    }

                    /** @param array{pages: int, 0: string} $arguments */
                    function show(array $arguments): string {
                        return book(...$arguments);
                    }

                    echo show(["Dune", "pages" => 3]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedPositionalThenNamedArguments' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0, string $language = "en"): string {
                        return "$title ($pages, $language)";
                    }

                    $arguments = ["Dune", "language" => "fr"];

                    echo book(...$arguments);
                    echo book(...["Dune", "pages" => 3]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedPositionalThenNamedArgumentsAfterOtherArguments' => [
                'code' => '<?php
                    function book(string $title, int $pages, string $language = "en"): string {
                        return "$title ($pages, $language)";
                    }

                    echo book("Dune", ...[3, "language" => "fr"]);
                    echo book(...["Dune"], ...[3, "language" => "fr"]);
                    echo book(...["Dune", "language" => "fr"], pages: 3);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedShapeWithPositionalThenNamedArguments' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0, string $language = "en"): string {
                        return "$title ($pages, $language)";
                    }

                    /**
                     * @param array{0: string, 1?: int, language: string} $optional
                     * @param array{3: string, 7: int, language?: string} $gaps
                     */
                    function show(array $optional, array $gaps, bool $translated): void {
                        echo book(...$optional);
                        echo book(...$gaps);
                        echo book(...($translated ? ["Dune", "language" => "fr"] : ["Dune"]));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatesAreBoundByTheElementsOfUnpackedPositionalThenNamedArguments' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond
                     * @param TFirst $first
                     * @param TSecond $second
                     * @return array{TFirst, TSecond}
                     */
                    function pair(mixed $first, int $unused = 0, mixed $second = null): array {
                        return [$first, $second];
                    }

                    $pair = pair(...["Dune", "second" => 1.5]);',
                'assertions' => [
                    '$pair===' => 'list{\'Dune\', float(1.5)}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatesAreBoundByTheElementOfAnUnpackedShapeEachParameterTakes' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @param B $b
                     * @return array{A, B}
                     */
                    function pair(mixed $a, mixed $b): array {
                        return [$a, $b];
                    }

                    /** @return list{int, string} */
                    function intAndString(): array {
                        return [1, "a"];
                    }

                    /** @return list{string} */
                    function aString(): array {
                        return ["a"];
                    }

                    /** @return array{b: string, a: int} */
                    function byName(): array {
                        return ["b" => "a", "a" => 1];
                    }

                    /** @return array{1: string, 0: int} */
                    function inTheOrderOfTheShape(): array {
                        return [1 => "a", 0 => 1];
                    }

                    /** @return list{int, ...<string>} */
                    function unsealed(): array {
                        return [1, "a"];
                    }

                    /**
                     * @template B
                     * @param mixed $a
                     * @param B $b
                     * @param mixed $c
                     * @return B
                     */
                    function second(mixed $a, mixed $b, mixed $c = null): mixed {
                        return $b;
                    }

                    /** @return list{string, bool} */
                    function aStringAndABool(): array {
                        return ["a", true];
                    }

                    /**
                     * @template A
                     * @param A $a
                     * @param A $b
                     * @return A
                     */
                    function same(mixed $a, mixed $b): mixed {
                        return $a;
                    }

                    /** @return array{0: int, ...<int, string>} */
                    function unsealedWithoutAnOrder(): array {
                        return [0 => 1, 5 => "a"];
                    }

                    /** @return list{0?: bool} */
                    function maybeOne(): array {
                        return random_int(0, 1) ? [true] : [];
                    }

                    /** @var list<int> $prefix */
                    $prefix = [];

                    $list = pair(...intAndString());
                    $after_an_argument = pair(5, ...aString());
                    $named = pair(...byName());
                    $int_keys = pair(...inTheOrderOfTheShape());
                    $unsealed_list = pair(...unsealed());
                    $after_a_list_of_unknown_length = second(...$prefix, ...aStringAndABool());
                    $without_an_order = same(...unsealedWithoutAnOrder());
                    $after_an_optional_element = pair(...maybeOne(), ...intAndString());',
                'assertions' => [
                    '$list===' => 'list{int, string}',
                    '$after_an_argument===' => 'list{5, string}',
                    '$named===' => 'list{int, string}',
                    '$int_keys===' => 'list{string, int}',
                    '$unsealed_list===' => 'list{int, string}',
                    '$after_a_list_of_unknown_length===' => 'bool|int|string',
                    '$without_an_order===' => 'int|string',
                    '$after_an_optional_element===' => 'list{bool, int|string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnOnAParamAnUnpackedListOfUnknownLengthMayGiveKeepsBothBranches' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     */
                    final class Items {
                        /**
                         * @param (callable(self<TValue>): int)|int|null $number
                         * @return ($number is null ? TValue : list<TValue>)
                         */
                        public function random($number = null): mixed {
                            throw new RuntimeException();
                        }

                        /** @param list<mixed> $args */
                        public function pick(array $args): void {
                            $picked = $this->random(...$args);
                            /** @psalm-check-type-exact $picked = TValue|list<TValue> */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'conditionalReturnOnANullableParamAnUnpackedArrayMayGiveKeepsBothBranches' => [
                'code' => '<?php
                    /** @return ($y is null ? "none" : "some") */
                    function describe(int $x = 0, ?int $y = null): string {
                        return $y === null ? "none" : "some";
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    /** @var array{0: int, 1?: int} $optional */
                    $optional = [1];
                    $list = describe(...$ints);
                    $shape = describe(...$optional);
                    $omitted = describe(1);',
                'assertions' => [
                    '$list===' => "'none'|'some'",
                    '$shape===' => "'none'|'some'",
                    '$omitted===' => "'none'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicTemplateIsBoundByAllTheElementsOfAnUnpackedShape' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T ...$values
                     * @return array<T>
                     */
                    function all(mixed ...$values): array {
                        return $values;
                    }

                    /** @return list{int, string} */
                    function intAndString(): array {
                        return [1, "a"];
                    }

                    $all = all(...intAndString());',
                'assertions' => [
                    '$all===' => 'array<array-key, int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicParamTakesTheElementsOfAnUnpackedListAfterTheOtherParams' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    final class Sum {
                        public function add(string $label, int ...$numbers): void {
                            echo $label, count($numbers);
                        }
                    }

                    add(...["total", 1, 2]);
                    (new Sum())->add(...["total", 1, 2]);',
            ],
            'variadicParamTakesNothingFromAnUnpackedListTheOtherParamsUseUp' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    /**
                     * @template T
                     * @param T ...$values
                     * @return list<T>
                     * @no-named-arguments
                     */
                    function rest(string $label, mixed ...$values): array {
                        echo $label;
                        return $values;
                    }

                    add(...["total"]);
                    $unpacked = rest(...["total"]);
                    $written = rest("total");
                    /** @psalm-check-type-exact $unpacked = list<never> */;
                    /** @psalm-check-type-exact $written = list<never> */;',
            ],
            'variadicTemplateIsBoundByTheElementsAfterTheOtherParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T ...$values
                     * @return list<T>
                     * @no-named-arguments
                     */
                    function rest(string $label, mixed ...$values): array {
                        echo $label;
                        return $values;
                    }

                    $rest = rest(...["total", 1, 2]);',
                'assertions' => [
                    '$rest===' => 'list<1|2>',
                ],
            ],
            'variadicParamTakesTheRestOfAnUnpackedOpenList' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    /** @param list{string, ...<int>} $args */
                    function f(array $args): void {
                        add(...$args);
                    }',
            ],
            'variadicParamTakesTheOptionalElementsOfAnUnpackedList' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    /** @param list{0: string, 1?: int, 2?: int} $args */
                    function f(array $args): void {
                        add(...$args);
                    }',
            ],
            'variadicParamTakesTheNamedElementsNoOtherParamTakes' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    add(...["label" => "total", "first" => 1, "numbers" => 2]);
                    add(...["total", 1, "second" => 2]);
                    add(...["label" => "total"]);

                    /** @param array{label: string, ...<string, int>} $args */
                    function f(array $args): void {
                        add(...$args);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'variadicParamTakesWhatSeveralUnpackedArgumentsLeave' => [
                'code' => '<?php
                    function add(string $label, string $unit, int ...$numbers): void {
                        echo $label, $unit, count($numbers);
                    }

                    add(...["total"], ...["EUR", 1], ...[2, 3]);
                    add("total", ...["EUR", 1]);
                    add(...["total"], ...["unit" => "EUR", "first" => 1]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'variadicParamTakesNothingFromTheShapesOfAUnionTheOtherParamsUseUp' => [
                'code' => '<?php
                    function join_all(string $first, string ...$rest): void {
                        echo $first, count($rest);
                    }

                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    /** @param list{string}|ArrayIterator<int, mixed> $args */
                    function f(array|ArrayIterator $args): void {
                        join_all(...$args);
                    }

                    /** @param array{0: string, 5: int}|array{3: string} $args */
                    function g(array $args): void {
                        add(...$args);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'variadicParamTakesNothingFromAnUnpackedEmptyArray' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    add("total", ...[]);',
            ],
            'variadicParamTakesNothingFromAnUnpackedListOrNullTheOtherParamsUseUp' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    /** @param list{string}|null $args */
                    function f(?array $args): void {
                        add(...$args);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument'],
            ],
            'variadicParamOfAClosureTakesTheNamedElementsNoOtherParamTakes' => [
                'code' => '<?php
                    $add = function (string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    };

                    $add(...["label" => "total", "first" => 1]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'variadicByRefParamTakesTheElementsAfterTheOtherParams' => [
                'code' => '<?php
                    final class Sum {
                        public function __construct(string $label, int &...$numbers) {
                            echo $label, count($numbers);
                        }
                    }

                    /** @param array{5: string, 2: int} $args */
                    function f(array $args): void {
                        new Sum(...$args);
                    }',
            ],
            'nonEmptyScalarParamAcceptsTruthyScalars' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    /**
                     * @param non-empty-scalar $n
                     * @param non-falsy-string $s
                     * @param positive-int $i
                     */
                    function f($n, $s, $i): void {
                        takesNonEmpty("a");
                        takesNonEmpty("00");
                        takesNonEmpty(-1);
                        takesNonEmpty(1.5);
                        takesNonEmpty(true);
                        takesNonEmpty($n);
                        takesNonEmpty($s);
                        takesNonEmpty($i);
                    }',
            ],
            'emptyScalarParamAcceptsFalsyScalars' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesEmpty("");
                        takesEmpty("0");
                        takesEmpty(0);
                        takesEmpty(0.0);
                        takesEmpty(false);
                        takesEmpty($e);
                    }',
            ],
            'scalarParamAcceptsEmptyAndNonEmptyScalars' => [
                'code' => '<?php
                    /** @param scalar $s */
                    function takesScalar($s): void {}

                    /**
                     * @param non-empty-scalar $n
                     * @param empty-scalar $e
                     */
                    function f($n, $e): void {
                        takesScalar($n);
                        takesScalar($e);
                    }',
            ],
            'spreadOfAnArrayShapeWithIntegerKeysThatIsNotAListPassesAsManyArguments' => [
                'code' => '<?php
                    function add(int $a, int $b): int {
                        return $a + $b;
                    }

                    /** @param array{2: int, 5: int} $c */
                    function f(array $c): int {
                        return add(...$c);
                    }

                    /** @param array{0: object, 1: string} $c */
                    function g(array $c): bool {
                        return method_exists(...$c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'neverIterableKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int>|Traversable<never, never> $v */
                    function accept($v): void {}
                    /** @param iterable<never, never> $v */
                    function test(iterable $v): void { accept($v); }
                    PHP,
            ],
            'objectIterableKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int>|Traversable<object, int> $v */
                    function accept($v): void {}
                    /** @param iterable<object, int> $v */
                    function test(iterable $v): void { accept($v); }
                    PHP,
            ],
            'mixedIterableKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<array-key, int>|Traversable<mixed, int> $v */
                    function accept($v): void {}
                    /** @param iterable<mixed, int> $v */
                    function test(iterable $v): void { accept($v); }
                    PHP,
            ],
            'partialIterableKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, int>|Traversable<string|object, int> $v */
                    function accept($v): void {}
                    /** @param iterable<string|object, int> $v */
                    function test(iterable $v): void { accept($v); }
                    PHP,
            ],
            'iterableIntersectionFitsUnion' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, int>|(Traversable<int, int>&Countable) $value */
                    function accept($value): void {}
                    /** @param iterable<int, int>&Countable $value */
                    function test(iterable $value): void { accept($value); }
                    PHP,
            ],
            'iterableObjectIntersectionFitsTraversable' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param Traversable<int, int>&Countable $value */
                    function accept($value): void {}
                    /** @param iterable<int, int>&Countable $value */
                    function test(iterable $value): void { accept($value); }
                    PHP,
            ],
            'untypedArgumentToUnboundedTemplateIsNotMixedArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     */
                    function f($x): void {}
                    /** @template T */
                    class C {
                        /** @param T $x */
                        public function f($x): void {}
                    }
                    class A {}
                    function g(C $c): void {
                        f((new A)->undefined());
                        $c->f((new A)->undefined());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMethod'],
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
            'offsetOfAGenericArrayInTheFalsyBranchOfATruthyCheckMayBeMissing' => [
                'code' => '<?php
                    /** @param array{id: int, ...} $row */
                    function getId(array $row): int {
                        return $row["id"];
                    }

                    /** @param array<string, int> $a */
                    function f(array $a): int {
                        if ($a["id"]) {
                            return 1;
                        } else {
                            return getId($a);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:42 - Argument 1 of getId expects array{id: int, ...<array-key, mixed>}, but parent type array<string, int> provided',
            ],
            'nonEmptyArrayForAnUnsealedShapeWithARequiredKey' => [
                'code' => '<?php
                    /** @param array{id: int, ...} $row */
                    function getId(array $row): int {
                        return $row["id"];
                    }

                    /** @param non-empty-array<string, int> $counts */
                    function f(array $counts): int {
                        return getId($counts);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:38 - Argument 1 of getId expects array{id: int, ...<array-key, mixed>}, but parent type non-empty-array<string, int> provided',
            ],
            'arrayWithKeysOfATypeTheShapeNeverHasIsACoercion' => [
                'code' => '<?php
                    /** @param array{id: int, name: string} $row */
                    function printRow(array $row): void {}

                    /** @param array<int|string, int|string> $row */
                    function a(array $row): void {
                        printRow($row);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34 - Argument 1 of printRow expects array{id: int, name: string}, but parent type array<int|string, int|string> provided',
            ],
            'unsealedShapeWithKeysOfATypeTheShapeNeverHasIsACoercion' => [
                'code' => '<?php
                    /** @param array{id: int, name: string} $row */
                    function printRow(array $row): void {}

                    /** @param array{name: string, ...<int|string, int|string>} $row */
                    function c(array $row): void {
                        printRow($row);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'arrayOfMixedWithKeysOfATypeTheShapeNeverHasIsAMixedCoercion' => [
                'code' => '<?php
                    /** @param array{id: int, ...<string, int>} $row */
                    function open(array $row): void {}

                    /** @param array<int|string, mixed> $a */
                    function b(array $a): void {
                        open($a);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30',
            ],
            'arrayWithTemplateKeysOfATypeTheShapeNeverHasIsACoercion' => [
                'code' => '<?php
                    /** @param array{id: int, name: string} $row */
                    function shape(array $row): void {}

                    /**
                     * @template K of int|string
                     * @param array<K, int|string> $a
                     */
                    function t(array $a): void {
                        shape($a);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:31',
            ],
            'arrayWithOnlyTemplateKeysOfATypeTheShapeNeverHasIsInvalid' => [
                'code' => '<?php
                    /** @param array{id: int, name: string} $row */
                    function shape(array $row): void {}

                    /**
                     * @template K of int
                     * @param array<K, int|string> $a
                     */
                    function t(array $a): void {
                        shape($a);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:31',
            ],
            'arrayWithOnlyKeysOfATypeTheShapeNeverHasIsInvalid' => [
                'code' => '<?php
                    /** @param array{id: int, name: string} $row */
                    function printRow(array $row): void {}

                    /** @param array<int, int|string> $row */
                    function d(array $row): void {
                        printRow($row);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'arrayWithKeysOfATypeTheShapeNeverHasAndValuesOfAnotherTypeIsInvalid' => [
                'code' => '<?php
                    /** @param array{id: int, name: string} $row */
                    function printRow(array $row): void {}

                    /** @param array<int|string, float> $row */
                    function e(array $row): void {
                        printRow($row);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'nonEmptyArrayReturnedAsAnUnsealedShapeWithARequiredKey' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<string, int> $counts
                     * @return array{id: int, ...<string, int>}
                     */
                    function f(array $counts): array {
                        return $counts;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - The type \'non-empty-array<string, int>\' is more general than the declared return type \'array{id: int, ...<string, int>}\' for f',
            ],
            'unpackedNonEmptyListAfterTheLastParameterIsTooManyArguments' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $extra */
                    function lengthOfSome(string $s, array $extra): int {
                        return strlen($s, ...$extra);
                    }',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Too many arguments for strlen - expecting 1 but saw 2',
            ],
            'unpackedUnionOfNonEmptyArraysAfterTheLastParameterIsTooManyArguments' => [
                'code' => '<?php
                    /** @param non-empty-list<int>|non-empty-array<int, int> $items */
                    function tooMany(string $s, array $items): int {
                        return strlen($s, ...$items);
                    }',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Too many arguments for strlen - expecting 1 but saw 2',
            ],
            'argumentsAfterTheParametersWithAnUnpackedArrayAreTooManyArguments' => [
                'code' => '<?php
                    function userFunction(int $a): void {}

                    /** @param list<int> $items */
                    function tooMany(array $items): void {
                        userFunction(1, 2, ...$items);
                    }',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - Too many arguments for userFunction - expecting 1 but saw 2',
            ],
            'unpackedListOfSeveralItemsIsSeveralArgumentsOfAUserFunction' => [
                'code' => '<?php
                    function userFunction(int $a): void {}

                    userFunction(...[1, 2]);',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:21 - Too many arguments for userFunction - expecting 1 but saw 2',
            ],
            'unpackedListOfAnItemIsAnArgumentOfANewWithoutAConstructor' => [
                'code' => '<?php
                    final class Foo {}

                    new Foo(...[1]);',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:21 - Class Foo has no __construct, but arguments were passed',
            ],
            'argumentsOfANewWithoutAConstructorAreAnalyzed' => [
                'code' => '<?php
                    final class Foo {}

                    new Foo($undefined);',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['TooManyArguments'],
            ],
            'unsealedShapeForAnUnsealedShapeWithAnOptionalKeyOfAnotherType' => [
                'code' => '<?php
                    /** @param array{a: int, b?: int, ...<string, mixed>} $x */
                    function takes(array $x): int {
                        return $x["b"] ?? 0;
                    }

                    /** @param array{a: int, ...<string, string>} $in */
                    function f(array $in): int {
                        return takes($in);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'genericArrayForAnUnsealedShapeWithAnOptionalKeyOfAnotherType' => [
                'code' => '<?php
                    /** @param array{id?: int, ...} $row */
                    function getId(array $row): int {
                        return $row["id"] ?? 0;
                    }

                    /** @param array<string, string> $row */
                    function f(array $row): int {
                        return getId($row);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:38 - Argument 1 of getId expects array{id?: int, ...<array-key, mixed>}, but array<string, string> provided' . "\n  offset 'id' expects int, string provided",
            ],
            'unsealedShapeWithAnotherRequiredKeyForAnUnsealedShapeWithARequiredKeyIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a: int, ...<string, mixed>} $x */
                    function takes(array $x): void {}

                    /** @param array{b: int, ...<string, mixed>} $in */
                    function f(array $in): void {
                        takes($in);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects array{a: int, ...<string, mixed>}, but array{b: int, ...<string, mixed>} provided' . "\n  key 'a' is possibly undefined",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsealedShapeWithARequiredKeyOfAnotherTypeForAShapeWithARequiredKeyNamesTheKey' => [
                'code' => '<?php
                    /** @param array{a: int, ...<string, string>} $x */
                    function takes(array $x): void {}

                    /** @param array{b: int, ...<string, string>} $in */
                    function f(array $in): void {
                        takes($in);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects array{a: int, ...<string, string>}, but array{b: int, ...<string, string>} provided' . "\n  key 'a' is possibly undefined\n  offset 'b' expects string, int provided",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unionOfShapesOneOfWhichFitsIsAPossiblyInvalidArgument' => [
                'code' => '<?php
                    /** @param array{a: int, b: int} $point */
                    function takes(array $point): void {}

                    /** @param array{a: int, b: int}|array{z: int} $shape */
                    function f(array $shape): void {
                        takes($shape);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31',
            ],
            'unionOfShapesOneOfWhichFitsIsAPossiblyInvalidPropertyAssignmentValue' => [
                'code' => '<?php
                    final class P {
                        /** @var array{a: int, b: int} */
                        public array $point = ["a" => 1, "b" => 2];
                    }

                    /** @param array{a: int, b: int}|array{z: int} $shape */
                    function f(P $p, array $shape): void {
                        $p->point = $shape;
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:37',
            ],
            'templateBoundedByAUnionOfShapesOneOfWhichFitsIsAPossiblyInvalidArgument' => [
                'code' => '<?php
                    /** @param array{a: int, b: int} $p */
                    function takes(array $p): void {}

                    /**
                     * @template T of array{a: int, b: int}|array{z: int}
                     * @param T $s
                     */
                    function template(array $s): void {
                        takes($s);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:31',
            ],
            'initialValueOfArrayReduceOneShapeOfWhichTheClosureTakesIsAPossiblyInvalidArgument' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @param array{a: int, b: int}|array{z: int} $init
                     */
                    function reduce(array $l, array $init): void {
                        $_r = array_reduce(
                            $l,
                            /** @param array{a: int, b: int} $c */
                            static fn(array $c, int $_i): array => $c,
                            $init,
                        );
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:40',
            ],
            'valueOfACallableOfATemplateOneShapeOfWhichTheCallableTakesIsAPossiblyInvalidArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @param callable(T): void $f
                     */
                    function apply(mixed $v, callable $f): void {}

                    /** @param array{a: int, b: int}|array{z: int} $s */
                    function callIt(array $s): void {
                        apply($s, /** @param array{a: int, b: int} $x */ static function (array $x): void {});
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25',
            ],
            'unionOfShapesNoneOfWhichFitsIsAnInvalidArgument' => [
                'code' => '<?php
                    /** @param array{a: int, b: int} $point */
                    function takes(array $point): void {}

                    /** @param array{x: int}|array{z: int} $shape */
                    function f(array $shape): void {
                        takes($shape);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31',
            ],
            'unsealedShapeReturnedAsAnUnsealedShapeWithAnOptionalKeyOfAnotherType' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, ...<string, string>} $in
                     * @return array{a: int, b?: int, ...<string, mixed>}
                     */
                    function f(array $in): array {
                        return $in;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unsealedShapeWithIntKeysForAnUnsealedShapeWithAnOptionalIntKeyOfAnotherType' => [
                'code' => '<?php
                    /** @param array{a: int, 0?: int, ...<array-key, mixed>} $x */
                    function takes(array $x): void {}

                    /** @param array{a: int, ...<int, string>} $in */
                    function f(array $in): void {
                        takes($in);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayKeyForAnIntRangeOrAString' => [
                'code' => '<?php
                    /** @param positive-int|string $x */
                    function takes($x): void { echo $x; }

                    /** @param array-key $k */
                    function f($k): void {
                        takes($k);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'arrayKeyForAnIntOrANonEmptyString' => [
                'code' => '<?php
                    /** @param int|non-empty-string $x */
                    function takes($x): void { echo $x; }

                    /** @param array-key $k */
                    function f($k): void {
                        takes($k);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'arrayKeyForALiteralIntOrString' => [
                'code' => '<?php
                    /** @param 1|"a" $x */
                    function takes($x): void { echo $x; }

                    /** @param array-key $k */
                    function f($k): void {
                        takes($k);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'numericForAnIntAFloatOrALiteralString' => [
                'code' => '<?php
                    /** @param int|float|"1" $x */
                    function takes($x): void { echo $x; }

                    /** @param numeric $n */
                    function f($n): void {
                        takes($n);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'unpackedShapeWithAnOptionalIntKeyIsCheckedByPosition' => [
                'code' => '<?php
                    /** @return array{0: string, 1?: array<int, int>} */
                    function foo(): array {
                        return ["test"];
                    }

                    function bar(int $first): void {
                        echo $first;
                    }

                    bar(...foo());',
                'error_message' => 'InvalidScalarArgument',
            ],
            'unpackedShapeWithALeadingOptionalIntKeyMayPassTheNextItemInItsPlace' => [
                'code' => '<?php
                    /** @return array{0?: string, 1: int} */
                    function foo(): array {
                        return [1 => 2];
                    }

                    function bar(string $first, int $second = 0): void {
                        echo $first, $second;
                    }

                    bar(...foo());',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:28 - Argument 1 of bar expects string, but int|string provided',
            ],
            'unpackedUnionOfShapesMayMissTheSecondArgument' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @param array{0: int, 1?: int}|array{0?: int, 1: int} $items */
                    function run(array $items): void {
                        foo(...$items);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Argument 2 of foo expects int, but possibly undefined int provided',
            ],
            'unpackedUnionOfShapesWithTheEmptyArrayMayMissTheFirstArgument' => [
                'code' => '<?php
                    function foo(int $a, int $b = 0): void {}

                    /** @param array{0: int, 1?: int}|array{0?: int, 1: int}|array{} $items */
                    function run(array $items): void {
                        foo(...$items);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Argument 1 of foo expects int, but possibly undefined int provided',
            ],
            'unpackedUnionOfShapesMayPassALaterItemAsTheFirstArgument' => [
                'code' => '<?php
                    function foo(string $a, int $b = 0): void {}

                    /** @param array{0: string, 1?: int}|array{0?: string, 1: int} $items */
                    function run(array $items): void {
                        foo(...$items);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Argument 1 of foo expects string, but int|string provided',
            ],
            'unpackedUnionOfShapesNeverPassesTheThirdArgument' => [
                'code' => '<?php
                    function foo(int $a, int $b, int $c): void {}

                    /** @param array{0: int, 1: int}|array{1: int, 2: int} $items */
                    function run(array $items): void {
                        foo(...$items);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Argument 3 of foo expects int, but possibly undefined int provided',
            ],
            'coercibleIterablePartDoesNotHideAStringNoPartAccepts' => [
                'code' => '<?php
                    /** @param list<int>|Traversable<int> $x */
                    function takes($x): void { echo count([$x]); }

                    /** @param string|iterable<int> $a */
                    function f($a): void {
                        takes($a);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'coercibleIterablePartBeforeAStringNoPartAccepts' => [
                'code' => '<?php
                    /** @param list<int>|Traversable<int> $x */
                    function takes($x): void { echo count([$x]); }

                    /** @param iterable<int>|string $a */
                    function f($a): void {
                        takes($a);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'coercibleIterableAloneIsACoercion' => [
                'code' => '<?php
                    /** @param list<int>|Traversable<int> $x */
                    function takes($x): void { echo count([$x]); }

                    /** @param iterable<int> $a */
                    function f($a): void {
                        takes($a);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayUnionPassedToASealedShapeParamIsAMixedCoercion' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}
                    function h(array $o): void { g($o + ["a" => 1]); }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'arrayOfMixedOrNullPassedToAListOfStringsIsAMixedCoercion' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function takes(array $names): void {}

                    /** @param array<string, mixed> $data */
                    function f(array $data): void {
                        takes([$data["name"] ?? null]);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects list<string>, but parent type list{',
            ],
            'arrayOfMixedOrFalsePassedToAListOfStringsIsAMixedCoercion' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function takes(array $names): void {}

                    /** @param mixed|false $value */
                    function f($value): void {
                        takes([$value]);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31',
            ],
            'closureReturningMixedOrNullPassedForAClosureReturningAStringIsAMixedCoercion' => [
                'code' => '<?php
                    /** @param Closure():string $c */
                    function takes(Closure $c): void {}

                    /** @param array<string, mixed> $data */
                    function f(array $data): void {
                        takes(fn() => $data["name"] ?? null);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31',
            ],
            'arrayWithAMixedItemAndANullItemPassedToAnArrayOfStringsIsInvalid' => [
                'code' => '<?php
                    /** @param array<string> $names */
                    function takes(array $names): void {}

                    /** @param array<string, mixed> $data */
                    function f(array $data): void {
                        takes([$data["name"], null]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects array<array-key, string>, but list{mixed, null} provided',
            ],
            'shapeWithAMixedItemAndAFalseItemPassedToAnArrayOfStringsByStringIsInvalid' => [
                'code' => '<?php
                    /** @param array<string, string> $names */
                    function takes(array $names): void {}

                    /** @param array<string, mixed> $data */
                    function f(array $data): void {
                        takes(["a" => $data["a"], "b" => false]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects array<string, string>, but array{a: mixed, b: false} provided',
            ],
            'arrayWithAMixedItemAndANullItemPassedToAnIterableOfStringsIsInvalid' => [
                'code' => '<?php
                    /** @param iterable<string> $names */
                    function takes(iterable $names): void {}

                    /** @param array<string, mixed> $data */
                    function f(array $data): void {
                        takes([$data["name"], null]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects iterable<mixed, string>, but list{mixed, null} provided',
            ],
            'arrayWithAMixedItemAndAStringItemPassedToAnIterableOfStringsIsAMixedCoercion' => [
                'code' => '<?php
                    /** @param iterable<string> $names */
                    function takes(iterable $names): void {}

                    /** @param array<string, mixed> $data */
                    function f(array $data): void {
                        takes([$data["name"], "x"]);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31',
            ],
            'arrayOfNullableStringPassedToAListOfStringsIsStillInvalid' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function takes(array $names): void {}

                    function f(?string $name): void {
                        takes([$name]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:31',
            ],
            'splObjectStorageSubclassKeepingTheLegacyUnserializeParameterNameIsAMismatch' => [
                'code' => '<?php
                    /** @extends SplObjectStorage<object, mixed> */
                    class Storage extends SplObjectStorage
                    {
                        public function unserialize($serialized): void {}
                    }',
                'error_message' => 'ParamNameMismatch',
                'error_levels' => ['ImmutableDependency'],
                'php_version' => '8.0',
            ],
            'unsealedShapeWithAStringKeyedFallbackPassedToASealedShapeParamIsACoercion' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}
                    /** @param array<string, int> $o */
                    function h(array $o): void { g($o + ["a" => 1]); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'unsealedShapePassedToASealedListParamIsACoercion' => [
                'code' => '<?php
                    /** @param list{int} $x */
                    function g(array $x): void {}
                    /** @param array<array-key, int> $o */
                    function h(array $o): void { g($o + [0 => 1]); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'unsealedListWithAnInvalidDeclaredEntryPassedToASealedListParamIsInvalid' => [
                'code' => '<?php
                    /** @param list{int} $x */
                    function g(array $x): void {}
                    /** @param list{string, ...<int>} $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'InvalidArgument',
            ],
            'unsealedShapeWithAFallbackNoKeyOfASealedShapeParamAcceptsIsInvalid' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}
                    /** @param array<string, object> $o */
                    function h(array $o): void { g($o + ["a" => 1]); }',
                'error_message' => 'InvalidArgument',
            ],
            'numericPassedToAnArrayKeyParamIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param array-key $k */
                    function takesKey($k): void {}
                    /** @param numeric $n */
                    function a($n): void { takesKey($n); }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:53 - Argument 1 of '
                    . 'takesKey expects array-key, but possibly different type numeric provided',
            ],
            'numericPassedToAPositiveIntParamIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param positive-int $id */
                    function takes(int $id): void { echo $id; }

                    /** @param numeric $value */
                    function f($value): void {
                        takes($value);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of '
                    . 'takes expects int<1, max>, but possibly different type numeric provided',
            ],
            'arrayKeyPassedToANumericParamIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param numeric $n */
                    function takesNumeric($n): void { echo $n; }

                    /** @param array-key $key */
                    function f($key): void {
                        takesNumeric($key);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:38 - Argument 1 of '
                    . 'takesNumeric expects numeric, but possibly different type array-key provided',
            ],
            'numericPassedToAnArrayParamIsInvalid' => [
                'code' => '<?php
                    function takesArray(array $a): void {}

                    /** @param numeric $value */
                    function f($value): void {
                        takesArray($value);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36 - Argument 1 of '
                    . 'takesArray expects array<array-key, mixed>, but numeric provided',
            ],
            'emptyNumericPassedToAnIntOrStringParamIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param int|string $id */
                    function takes($id): void { echo $id; }

                    /** @param numeric $value */
                    function f($value): void {
                        if (!$value) {
                            takes($value);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:35 - Argument 1 of '
                    . 'takes expects int|string, but possibly different type empty-numeric provided',
            ],
            'numericReturnedAsAnArrayKeyIsInvalid' => [
                'code' => '<?php
                    /**
                     * @param numeric $n
                     * @return array-key
                     */
                    function toKey($n) {
                        return $n;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'undefinedVariableStaysUndefinedAfterACall' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function f(): void {
                        /** @psalm-suppress UndefinedVariable */
                        takesInt($a);
                        takesInt($a);
                    }',
                'error_message' => 'UndefinedVariable',
                'error_levels' => ['MixedArgument'],
            ],
            'falseOfAValueDoesNotMakeItPossiblyValidForAScalarParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|int|string|float|bool $b): void {}

                    function f(Foo|false $foo): void {
                        takes($foo);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'intForANativeStringDocumentedNumericStringIsAScalarMismatch' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    numeric(16);',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29 - Argument 1 of '
                    . 'numeric expects numeric-string, but 16 provided',
            ],
            'floatForANativeStringDocumentedNumericStringIsAScalarMismatch' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    numeric(1.5);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'nullableIntForANativeStringDocumentedNumericStringIsAScalarMismatch' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    function f(?int $i): void {
                        numeric($i);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Argument 1 of '
                    . 'numeric expects numeric-string, but int|null provided',
            ],
            'intOrFalseForANativeStringDocumentedNumericStringIsAScalarMismatch' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    function f(string $file): void {
                        numeric(filesize($file));
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Argument 1 of '
                    . 'numeric expects numeric-string, but false|int provided',
            ],
            'nullForANativeStringDocumentedNumericStringIsInvalid' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    numeric(null);',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'boolForANativeStringDocumentedNumericStringIsInvalid' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    numeric(true);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'intForANativeStringDocumentedNumericStringWithStrictTypesIsInvalid' => [
                'code' => '<?php
                    declare(strict_types=1);

                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    numeric(16);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'intForADocumentedNumericStringWithoutANativeTypeIsInvalid' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric($number): void { echo $number; }

                    numeric(16);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'intOrStringForANativeStringDocumentedNumericStringIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    /** @param int|string $value */
                    function f($value): void {
                        numeric($value);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'intOrNumericStringForANativeStringDocumentedNumericStringIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function numeric(string $number): void { echo $number; }

                    /** @param int|numeric-string $value */
                    function f($value): void {
                        numeric($value);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33',
            ],
            'templateOfFalseDoesNotMakeAValuePossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    /**
                     * @template T of false
                     * @param Foo|T $foo
                     */
                    function f($foo): void {
                        takes($foo);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateOfBoolMakesAValuePossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    /**
                     * @template T of bool
                     * @param Foo|T $foo
                     */
                    function f($foo): void {
                        takes($foo);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseOfAValueDoesNotMakeItPossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    function f(Foo|false $foo): void {
                        takes($foo);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedOrIntMayBeValidForANullParameter' => [
                'code' => '<?php
                    /** @param null $unused */
                    function takes($unused): void {}

                    /** @param mixed $value */
                    function f($value, bool $b): void {
                        takes($b ? 1 : $value);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['MixedArgument'],
            ],
            'nonEmptyMixedOrIntIsInvalidForANullParameter' => [
                'code' => '<?php
                    /** @param null $unused */
                    function takes($unused): void {}

                    /** @param mixed $value */
                    function f($value, bool $b): void {
                        if ($value) {
                            takes($b ? 1 : $value);
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['MixedArgument'],
            ],
            'nonEmptyMixedOrIntIsInvalidForAFalseParameter' => [
                'code' => '<?php
                    /** @param false $flag */
                    function takes($flag): void {}

                    /** @param mixed $value */
                    function f($value, bool $b): void {
                        if ($value) {
                            takes($b ? 1 : $value);
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['MixedArgument'],
            ],
            'templateOfNonEmptyMixedOrIntIsInvalidForANullParameter' => [
                'code' => '<?php
                    /** @param null $unused */
                    function takes($unused): void {}

                    /**
                     * @template T of non-empty-mixed
                     * @param T $value
                     */
                    function f($value, bool $b): void {
                        takes($b ? 1 : $value);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['MixedArgument'],
            ],
            'scalarIsCoercedToAFalseParameter' => [
                'code' => '<?php
                    /** @param false $flag */
                    function takes($flag): void {}

                    /** @param scalar $value */
                    function f($value): void {
                        takes($value);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'emptyScalarIsCoercedToAFalseParameter' => [
                'code' => '<?php
                    /** @param false $flag */
                    function takes($flag): void {}

                    /** @param scalar $value */
                    function f($value): void {
                        if (!$value) {
                            takes($value);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'nonEmptyScalarIsInvalidForAFalseParameter' => [
                'code' => '<?php
                    /** @param false $flag */
                    function takes($flag): void {}

                    /** @param scalar $value */
                    function f($value): void {
                        if ($value) {
                            takes($value);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'boolOrIntMayBeValidForAFalseParameter' => [
                'code' => '<?php
                    /** @param false $flag */
                    function takes($flag): void {}

                    /** @param bool|int $value */
                    function f($value): void {
                        takes($value);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'nullOfAValueDoesNotMakeItPossiblyValidForANullParameter' => [
                'code' => '<?php
                    /** @param null $unused */
                    function takes($unused): void {}

                    function f(?string $value): void {
                        takes($value);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'boolOfAValueMakesItPossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    function f(Foo|bool $foo): void {
                        takes($foo);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'trueOfAValueMakesItPossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    function f(Foo|true $foo): void {
                        takes($foo);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'arrayObjectNamedArgumentsOfPhp7AreRejected' => [
                'code' => '<?php
                    $o = new ArrayObject([3, 1, 2]);
                    $o->uasort(cmp_function: fn(int $a, int $b): int => $a <=> $b);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedLiteralOfTheWrongTypeIntoByRefParam' => [
                'code' => '<?php
                    function f(int &$a): void {}
                    f(...["a"]);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'defaultOfAnOmittedTemplatedParamBeforeANamedArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $c
                     * @param T $d
                     */
                    function f(callable $c, mixed $d = "a", int $x = 0): void {}
                    f(function (int $i): void {}, x: 5);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedKeyOfUnpackedArrayOfTheWrongType' => [
                'code' => '<?php
                    function foo(int $a, string $b, float $c): void {
                        echo $a, $b, $c;
                    }

                    foo(...["a" => "wrong"], ...["b" => "b"], ...["c" => 1.0]);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedKeysOfUnpackedArraysMissingAParameter' => [
                'code' => '<?php
                    function foo(int $a, string $b, float $c): void {
                        echo $a, $b, $c;
                    }

                    foo(...["a" => 0], ...["b" => "b"]);',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedPositionalValueBeforeANamedOneOfTheWrongType' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0, string $language = "en"): string {
                        return "$title ($pages, $language)";
                    }

                    echo book(...[1, "language" => "fr"]);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedPositionalThenNamedArgumentsMissingAParameter' => [
                'code' => '<?php
                    function book(string $title, int $pages, string $language = "en"): string {
                        return "$title ($pages, $language)";
                    }

                    echo book(...["Dune", "language" => "fr"]);',
                'error_message' => 'Too few arguments for book - expecting pages to be passed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedPositionalValueThatMayBeMissingBeforeANamedOne' => [
                'code' => '<?php
                    function book(string $title, string $language = "en"): string {
                        return "$title ($language)";
                    }

                    /** @param array{0?: string, language: string} $arguments */
                    function show(array $arguments): string {
                        return book(...$arguments);
                    }',
                'error_message' => 'possibly undefined string provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedNamedThenPositionalArguments' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0): string {
                        return "$title ($pages)";
                    }

                    echo book(...["Dune", "pages" => 3, 4]);',
                'error_message' => 'Cannot use positional argument after named argument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedPositionalThenNamedArgumentsBeforePhp8' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0): string {
                        return "$title ($pages)";
                    }

                    echo book(...["Dune", "pages" => 3]);',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'objectWithPropertiesRejectsAPseudoPropertyOfAClassWithoutAMagicGetter' => [
                'code' => '<?php
                    /** @property int $id */
                    class Thing {}

                    /** @param object{id: int} $object */
                    function takesObject(object $object): int {
                        return $object->id;
                    }

                    takesObject(new Thing());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesRejectsAPseudoPropertyOfAnotherType' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     * @property-read string $name
                     */
                    class Thing {
                        public function __get(string $name): mixed {
                            return 1;
                        }
                    }

                    /** @param object{id: string} $object */
                    function takesObject(object $object): string {
                        return $object->id;
                    }

                    takesObject(new Thing());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesRejectsAGenericObjectWhoseSecondTemplateHasAnotherType' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    final class Pair {
                        /** @var K */
                        public $k;
                        /** @var V */
                        public $v;

                        /**
                         * @param K $k
                         * @param V $v
                         */
                        public function __construct($k, $v) {
                            $this->k = $k;
                            $this->v = $v;
                        }
                    }

                    /** @param object{v: int} $o */
                    function takesObject(object $o): void {}

                    /** @param Pair<int, string> $p */
                    function f(Pair $p): void {
                        takesObject($p);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'objectWithPropertiesRejectsAMissingPseudoProperty' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     * @property-read string $name
                     */
                    class Thing {
                        public function __get(string $name): mixed {
                            return 1;
                        }
                    }

                    /** @param object{missing: int} $object */
                    function takesObject(object $object): int {
                        return $object->missing;
                    }

                    takesObject(new Thing());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesRejectsAPrivateProperty' => [
                'code' => '<?php
                    final class A {
                        public function __construct(private int $foo) {}
                    }

                    /** @param object{foo: int} $o */
                    function takesObject(object $o): int {
                        return $o->foo;
                    }

                    takesObject(new A(1));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesRejectsAProtectedProperty' => [
                'code' => '<?php
                    final class Base {
                        protected string $name = "x";
                    }

                    /** @return object{name: string} */
                    function f(Base $b): object {
                        return $b;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'objectWithPropertiesRejectsAStaticProperty' => [
                'code' => '<?php
                    final class A {
                        public static int $foo = 1;
                    }

                    /** @param object{foo: int} $o */
                    function takesObject(object $o): int {
                        return $o->foo;
                    }

                    takesObject(new A());',
                'error_message' => 'InvalidArgument',
            ],
            'objectWithPropertiesOfAWiderScalarIsACoercion' => [
                'code' => '<?php
                    class A {
                        public int $n = -1;
                    }

                    /** @param object{n: positive-int} $o */
                    function takesObject(object $o): void {}

                    takesObject(new A());',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'objectWithPropertiesOfAMixedPropertyIsAMixedCoercion' => [
                'code' => '<?php
                    class A {
                        public mixed $n = 1;
                    }

                    /** @param object{n: int} $o */
                    function takesObject(object $o): void {}

                    takesObject(new A());',
                'error_message' => 'MixedArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesReportsThePropertyThatDoesNotFitBesideACoercion' => [
                'code' => '<?php
                    class A {
                        public int|string $a = 1;
                        public string $b = "";
                    }

                    /** @param object{a: int, b: int} $o */
                    function takesObject(object $o): void {}

                    takesObject(new A());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesReportsAStringableProperty' => [
                'code' => '<?php
                    class Name {
                        public function __toString(): string {
                            return "name";
                        }
                    }

                    class A {
                        public Name $name;

                        public function __construct() {
                            $this->name = new Name();
                        }
                    }

                    /** @param object{name: string} $o */
                    function takesObject(object $o): void {}

                    takesObject(new A());',
                'error_message' => 'ImplicitToStringCast',
            ],
            'objectWithPropertiesRejectsTheTypeArgumentOfAnInheritedProperty' => [
                'code' => '<?php
                    /** @template T */
                    class Base {
                        /** @param T $v */
                        public function __construct(public $v) {}
                    }

                    /**
                     * @template U
                     * @extends Base<list<U>>
                     */
                    class Child extends Base {}

                    /** @param object{v: list<int>} $o */
                    function takesObject(object $o): void {}

                    /** @param Child<string> $c */
                    function f(Child $c): void {
                        takesObject($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesConstrainsTheTypeArgumentOfAnObjectBuiltEmpty' => [
                'code' => '<?php
                    /** @template T */
                    class Bag {
                        /** @var list<T> */
                        public array $items = [];

                        /** @param T $item */
                        public function add($item): void {
                            $this->items[] = $item;
                        }
                    }

                    /** @param object{items: list<int>} $o */
                    function takesObject(object $o): void {}

                    function f(): void {
                        $bag = new Bag();
                        takesObject($bag);
                        $bag->add("x");
                    }',
                'error_message' => 'IncompatibleTypeParameters',
            ],
            'arrayOfAWiderScalarForAnIterableIsACoercion' => [
                'code' => '<?php
                    /** @param iterable<int, positive-int> $ids */
                    function loadByIds(iterable $ids): void {
                        foreach ($ids as $id) {
                            echo $id;
                        }
                    }

                    /** @param array<int, int> $ints */
                    function test(array $ints): void {
                        loadByIds($ints);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayOfAWiderStringKeyedLiteralForAnIterableIsACoercion' => [
                'code' => '<?php
                    /** @param iterable<string, "asc"|"desc"> $order_by */
                    function sortBy(iterable $order_by): void {
                        foreach ($order_by as $column => $direction) {
                            echo $column . $direction;
                        }
                    }

                    /** @param array<string, string> $strings */
                    function test(array $strings): void {
                        sortBy($strings);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayOfAWiderStringForAnIterableIsACoercion' => [
                'code' => '<?php
                    /** @param iterable<int, non-empty-string> $names */
                    function takesNames(iterable $names): void {
                        foreach ($names as $name) {
                            echo $name;
                        }
                    }

                    /** @param array<int, string> $strings */
                    function test(array $strings): void {
                        takesNames($strings);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayOfAWiderScalarReturnedAsAnIterableIsACoercion' => [
                'code' => '<?php
                    /**
                     * @param array<int, int> $ints
                     * @return iterable<int, positive-int>
                     */
                    function ids(array $ints): iterable {
                        return $ints;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'arrayOfAWiderScalarAssignedToAnIterablePropertyIsACoercion' => [
                'code' => '<?php
                    final class Ids {
                        /** @var iterable<int, positive-int> */
                        public iterable $ids = [];

                        /** @param array<int, int> $ints */
                        public function set(array $ints): void {
                            $this->ids = $ints;
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'arrayOfAnotherTypeForAnIterableIsInvalid' => [
                'code' => '<?php
                    /** @param iterable<int, string> $strings */
                    function takesStrings(iterable $strings): void {
                        foreach ($strings as $string) {
                            echo $string;
                        }
                    }

                    /** @param array<int, stdClass> $objects */
                    function test(array $objects): void {
                        takesStrings($objects);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'unpackClassStringMapOrInt' => [
                'code' => '<?php
                    class A {}

                    /** @var class-string-map<A, A>|int $arr */
                    $arr = [];
                    var_dump(...$arr);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Tried to unpack non-iterable',
            ],
            'unpackArrayOrTemplateBoundToInt' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /**
                     * @template T of int
                     * @param array<int, int>|T $test
                     */
                    function bar($test): void {
                        foo(...$test);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'unpackTemplateBoundToInt' => [
                'code' => '<?php
                    function foo(int ...$a): void {}

                    /**
                     * @template T of int
                     * @param T $test
                     */
                    function bar(int $test): void {
                        foo(...$test);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - Tried to unpack non-iterable',
            ],
            'nullRemovedFromADocblockRangeKeepsItFromTheDocblock' => [
                'code' => '<?php
                    /** @param int<1, 10> $i */
                    function takesRange(int $i): void { echo $i; }

                    /** @param int<1, 10>|null $i */
                    function f(?int $i): void {
                        takesRange($i);
                        if ($i < 1) {
                            throw new InvalidArgumentException("bad");
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
                'error_levels' => ['PossiblyNullArgument'],
                'php_version' => '8.0',
            ],
            'nullRemovedFromADocblockLiteralUnionKeepsItFromTheDocblock' => [
                'code' => '<?php
                    /** @param "a"|"b" $m */
                    function takesMode(string $m): void { echo $m; }

                    /** @param "a"|"b"|null $m */
                    function f(?string $m): void {
                        takesMode($m);
                        if ($m === "a") {
                            return;
                        }
                        if ($m === "b") {
                            echo "b";
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29',
                'error_levels' => ['PossiblyNullArgument'],
                'php_version' => '8.0',
            ],
            'unpackIterableWhoseKeyTypeIsUnknown' => [
                'code' => '<?php
                    function joinAll(string ...$args): string {
                        return implode(",", $args);
                    }

                    /** @param iterable<string> $strings */
                    function a(iterable $strings): string {
                        return joinAll(...$strings);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43 - Method joinAll called with unpacked iterable iterable<mixed, string> with keys of an unknown type (must be int|string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackGeneratorWhoseKeyTypeIsUnknown' => [
                'code' => '<?php
                    function joinAll(string ...$args): string {
                        return implode(",", $args);
                    }

                    /** @param Generator<string> $strings */
                    function b(Generator $strings): string {
                        return joinAll(...$strings);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43 - Method joinAll called with unpacked iterable Generator<mixed, string, mixed, mixed> with keys of an unknown type (must be int|string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackIterableWhoseKeyTypeIsUnknownBeforePhp8' => [
                'code' => '<?php
                    function joinAll(string ...$args): string {
                        return implode(",", $args);
                    }

                    /** @param iterable<string> $strings */
                    function a(iterable $strings): string {
                        return joinAll(...$strings);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43 - Method joinAll called with unpacked iterable iterable<mixed, string> with keys of an unknown type (must be int',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'unpackUnionOfAnIterableWithInvalidKeysAndAGeneratorWithUnknownKeys' => [
                'code' => '<?php
                    function joinAll(string ...$args): string {
                        return implode(",", $args);
                    }

                    /** @param iterable<object, string>|Generator<string> $strings */
                    function a(iterable $strings): string {
                        return joinAll(...$strings);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43 - Method joinAll called with unpacked iterable',
            ],
            'unpackIterableWhoseKeysCannotBeArrayKeys' => [
                'code' => '<?php
                    function joinAll(string ...$args): string {
                        return implode(",", $args);
                    }

                    /** @param iterable<object, string> $strings */
                    function a(iterable $strings): string {
                        return joinAll(...$strings);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43 - Method joinAll called with unpacked iterable iterable<object, string> with invalid key',
            ],
            'unpackTemplateBoundToAnArrayOfAnotherType' => [
                'code' => '<?php
                    function foo(int ...$a): void {}

                    /**
                     * @template T of array<int, string>
                     * @param T $test
                     */
                    function bar(array $test): void {
                        foo(...$test);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'unpackTemplateBoundToAShapeTooShort' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /**
                     * @template T of array{int}
                     * @param T $test
                     */
                    function bar(array $test): void {
                        foo(...$test);
                    }',
                'error_message' => 'TooFewArguments',
            ],
            'unpackArrayOrObject' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @var array<int, int>|object $test */
                    $test = [1, 2];
                    foo(...$test);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:28 - Tried to unpack non-iterable array<int, int>|object',
            ],
            'unpackIteratorOfAnotherType' => [
                'code' => '<?php
                    function foo(int ...$a): void {}

                    /** @param Generator<int, string> $test */
                    function bar(Generator $test): void {
                        foo(...$test);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:32 - Argument 1 of foo expects int, but string provided',
            ],
            'unpackIterableOfNullableValues' => [
                'code' => '<?php
                    function foo(int ...$a): void {}

                    /** @param iterable<int, ?int> $test */
                    function bar(iterable $test): void {
                        foo(...$test);
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32',
            ],
            'unpackArrayOrIteratorOfAnotherType' => [
                'code' => '<?php
                    function foo(int ...$a): void {}

                    /** @param list<int>|ArrayIterator<int, string> $test */
                    function bar($test): void {
                        foo(...$test);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:32 - Argument 1 of foo expects int, but int|string provided',
            ],
            'unpackArrayOrInt' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @var array<int, int>|int $test */
                    $test = [1, 2];
                    foo(...$test);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:28 - Tried to unpack non-iterable array<int, int>|int',
            ],
            'unpackArrayOrNull' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @var array<int, int>|null $test */
                    $test = [1, 2];
                    foo(...$test);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:28 - Tried to unpack non-iterable array<int, int>|null',
            ],
            'namedArgumentsRepeatingVariadicParamName' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {}

                    write("Hi", args: "X", args: "Y");',
                'error_message' => 'InvalidNamedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:44',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedArgumentOfABuiltinNamedByAnEmptyString' => [
                'code' => '<?php
                    echo strlen(...["" => "a"]);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => ['TooFewArguments'],
                'php_version' => '8.1',
            ],
            'unpackedVariableArgumentOfABuiltinNamedByAnEmptyString' => [
                'code' => '<?php
                    $args = ["" => "a"];
                    echo strlen(...$args);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => ['TooFewArguments'],
                'php_version' => '8.1',
            ],
            'unpackedKeyRepeatedByNamedVariadicParamName' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {}

                    write("Hi", ...["args" => "X"], args: "Y");',
                'error_message' => 'InvalidNamedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:53',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentUsedTwiceBesideVariadic' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {
                        printf($message, ...$args);
                    }

                    write("Hello, %s!", message: "Hi", args: "X");',
                'error_message' => 'InvalidNamedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentNamingTheVariadicParamOfANativeFunction' => [
                'code' => '<?php
                    function f(array $a, array $b): void {
                        array_intersect(array: $a, arrays: $b);
                    }',
                'error_message' => 'Parameter $arrays does not exist on function array_intersect',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unknownNamedArgumentAfterAPositionalOneOfANativeVariadicFunction' => [
                'code' => '<?php
                    function f(array $a, array $b): void {
                        array_intersect($a, hello: $b);
                    }',
                'error_message' => 'Parameter $hello does not exist on function array_intersect',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedUnknownStringKeyOfANativeVariadicFunction' => [
                'code' => '<?php
                    function f(array $a, array $b): void {
                        array_intersect($a, ...["hello" => $b]);
                    }',
                'error_message' => 'Parameter $hello does not exist on function array_intersect',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedStringKeyOfANativeVariadicFunction' => [
                'code' => '<?php
                    function f(array $a, array $b): void {
                        array_merge($a, ...["key" => $b]);
                    }',
                'error_message' => 'NamedArgumentNotAllowed - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:44',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentUnknownToEveryCallmapOverload' => [
                'code' => '<?php
                    setcookie("name", "value", nonexistent: "/");',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => ['InsecureCookie'],
                'php_version' => '8.0',
            ],
            'namedArgumentOfTheVariadicParameterOfArrayUdiff' => [
                'code' => '<?php
                    array_udiff(array: [1], rest: [2], arr3: static fn(int $a, int $b): int => $a <=> $b);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentOfTheVariadicParameterOfArrayUdiffUassoc' => [
                'code' => '<?php
                    array_udiff_uassoc(
                        array: [1],
                        arr2: [2],
                        value_compare_func: static fn(int $a, int $b): int => $a <=> $b,
                        key_compare_func: static fn(int $a, int $b): int => $a <=> $b,
                    );',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentOfDbaFetchForTheHandleHasTheNameOfPhp82' => [
                'code' => '<?php
                    /** @param resource $dba */
                    function fetch($dba): string|false {
                        return dba_fetch(key: "a", skip: $dba);
                    }',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'namedArgumentWithANameOnlyPsalmGaveToASignature' => [
                'code' => '<?php
                    setcookie("name", "value", options: ["secure" => true]);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => ['InsecureCookie'],
                'php_version' => '8.0',
            ],
            'namedArgumentUnknownToEveryCallmapOverloadIsNotTakenByTheVariadicOne' => [
                'code' => '<?php
                    max([1, 2], foo: 3);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'iterableInUnionPassedToArrayParam' => [
                'code' => '<?php
                    function takesArray(array $a): void {}

                    /** @param list<int>|iterable<string> $values */
                    function f(iterable $values): void {
                        takesArray($values);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayPushArgumentUnpackingWithBadArg' => [
                'code' => '<?php
                    $a = [];
                    $b = "hello";

                    $a[] = "foo";

                    array_push($a, ...$b);',
                'error_message' => 'InvalidArgument',
            ],
            'possiblyInvalidArgument' => [
                'code' => '<?php
                    $foo = [
                        "a",
                        ["b"],
                    ];

                    $a = array_map(
                        function (string $uuid): string {
                            return $uuid;
                        },
                        $foo[rand(0, 1)]
                    );',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'possiblyInvalidArgumentWithOverlap' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}

                    $foo = rand(0, 1) ? new A : new B;

                    /** @param B|C $b */
                    function bar($b) : void {}

                    bar($foo);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'possiblyInvalidArgumentWithMixed' => [
                'code' => '<?php declare(strict_types=1);
                    /** @psalm-suppress MixedArgument */
                    function foo($a) : void {
                        if (rand(0, 1)) {
                            $a = 0;
                        }

                        echo strlen($a);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'expectsNonNullAndPassedPossiblyNull' => [
                'code' => '<?php
                    /**
                     * @param mixed|null $mixed_or_null
                     */
                    function foo($mixed, $mixed_or_null): void {
                        /**
                         * @psalm-suppress MixedArgument
                         */
                        new Exception($mixed_or_null);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'useInvalidNamedArgument' => [
                'code' => '<?php
                    class CustomerData {
                        public function __construct(
                            public string $name,
                            public string $email,
                            public int $age,
                        ) {}
                    }

                    /**
                     * @param array{age: int, name: string, email: string} $input
                     */
                    function foo(array $input) : CustomerData {
                        return new CustomerData(
                            aage: $input["age"],
                            name: $input["name"],
                            email: $input["email"],
                        );
                    }',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'usePositionalArgAfterNamed' => [
                'code' => '<?php
                    final class Person
                    {
                        public function __construct(
                            public string $name,
                            public int $age,
                        ) { }
                    }

                    new Person(name: "", 0);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'useUnpackedInvalidNamedArgument' => [
                'code' => '<?php
                    class CustomerData {
                        public function __construct(
                            public string $name,
                            public string $email,
                            public int $age,
                        ) {}
                    }

                    /**
                     * @param array{aage: int, name: string, email: string} $input
                     */
                    function foo(array $input) : CustomerData {
                        return new CustomerData(...$input);
                    }',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noNamedArgsMethod' => [
                'code' => '<?php
                    class CustomerData
                    {
                        /** @no-named-arguments */
                        public function __construct(
                            public string $name,
                            public string $email,
                            public int $age,
                        ) {}
                    }

                    /**
                     * @param array{age: int, name: string, email: string} $input
                     */
                    function foo(array $input) : CustomerData {
                        return new CustomerData(
                            age: $input["age"],
                            name: $input["name"],
                            email: $input["email"],
                        );
                    }',
                'error_message' => 'NamedArgumentNotAllowed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noNamedArgsFunction' => [
                'code' => '<?php
                    /** @no-named-arguments */
                    function takesArguments(string $name, int $age) : void {}

                    takesArguments(age: 5, name: "hello");',
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'arrayWithoutAllNamedParameters' => [
                'code' => '<?php
                    class User {
                        public function __construct(
                            public int $id,
                            public string $name,
                            public int $age
                        ) {}
                    }

                    /**
                     * @param array{id: int, name: string} $data
                     */
                    function processUserDataInvalid(array $data) : User {
                        return new User(...$data);
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedArgumentShowsExactParamType' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param non-empty-string $a
                         */
                        public function f(string $a): void;
                    }

                    function g(I $i, mixed $m): void {
                        $i->f($m);
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:31 - Argument 1 of'
                    . ' I::f cannot be mixed, expecting non-empty-string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedArgumentFromUntypedExpressionShowsExactParamType' => [
                'code' => '<?php
                    /** @param numeric-string $s */
                    function f(string $s): void {}
                    f(eval(\'return "42";\'));',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting numeric-string',
            ],
            'nonNumericStringInListOfScalarsWithNumericString' => [
                'code' => '<?php
                    /** @param list<int|float|bool|numeric-string> $a */
                    function d(array $a): void {}
                    d(["a42"]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:23 - Argument 1 of d'
                    . ' expects list<bool|float|int|numeric-string>, but list{\'a42\'} provided',
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfGeneratedTemplate' => [
                'code' => '<?php
                    class A {}
                    trim((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Argument 1 of'
                    . ' trim cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfConditionalParam' => [
                'code' => '<?php
                    /** @return ($s is non-empty-string ? int : bool) */
                    function f(string $s): int|bool {
                        return $s !== "" ? 1 : false;
                    }
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
                'php_version' => '8.0',
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $s
                     */
                    function f(string $s): void {}
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfClassStringOfTemplate' => [
                'code' => '<?php
                    class A {}
                    /**
                     * @template T of A
                     * @param class-string<T> $c
                     */
                    function f(string $c): void {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting class-string<A',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsValueOfTemplateBoundByPreviousArgument' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $a
                     * @param value-of<T> $v
                     */
                    function f(array $a, int $v): void {}
                    class A {}
                    f(["a" => 1], (new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:35 - Argument 2 of'
                    . ' f cannot be mixed, expecting 1',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfTemplateTheArgumentWouldWiden' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     * @param T $a
                     * @param T $b
                     */
                    function f($a, $b): void {}
                    class A {}
                    f(1, (new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:26 - Argument 2 of'
                    . ' f cannot be mixed, expecting int|string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfTemplateBoundedByATemplateDeclaredAfter' => [
                'code' => '<?php
                    /**
                     * @template K of key-of<T>
                     * @template T of array<string, int>
                     * @param K $k
                     */
                    function f(string $k): void {}
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfTemplateBoundedByAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of key-of<T>
                     * @param K $k
                     */
                    function f(string $k): void {}
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsClassTemplateBoundByReceiver' => [
                'code' => '<?php
                    /** @template T */
                    class C {
                        /** @param T $x */
                        public function f($x): void {}
                    }
                    class A {}
                    /** @param C<int> $c */
                    function g(C $c): void {
                        $c->f((new A)->undefined());
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:31 - Argument 1 of'
                    . ' C::f cannot be mixed, expecting int',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionToAVariadicTemplateParam' => [
                'code' => '<?php
                    class A {}
                    function f(array $x): array {
                        return array_merge((new A)->undefined(), $x);
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:44 - Argument 1 of'
                    . ' array_merge cannot be mixed, expecting array<array-key, mixed',
                'error_levels' => ['UndefinedMethod', 'MixedReturnTypeCoercion'],
            ],
            'mixedArgumentFromUntypedExpressionAfterTheFirstOfAVariadicTemplateParam' => [
                'code' => '<?php
                    class A {}
                    function f(array $x): array {
                        return array_merge($x, (new A)->undefined());
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:48 - Argument 2 of'
                    . ' array_merge cannot be mixed, expecting array<array-key, mixed',
                'error_levels' => ['UndefinedMethod', 'MixedReturnTypeCoercion'],
            ],
            'mixedArgumentFromUntypedExpressionShowsTheTypeOfEachArgumentOfAVariadicParam' => [
                'code' => '<?php
                    /** @param list<int> ...$xs */
                    function f(array ...$xs): void {}
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting list<int',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionToAVariadicScalarParam' => [
                'code' => '<?php
                    function f(int ...$xs): void {}
                    class A {}
                    f(1, (new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Argument 2 of'
                    . ' f cannot be mixed, expecting int',
                'error_levels' => ['UndefinedMethod'],
            ],
            'arrayWithoutAllNamedParametersSuppressMixed' => [
                'code' => '<?php
                    class User {
                        public function __construct(
                            public int $id,
                            public string $name,
                            public int $age
                        ) {}
                    }

                    /**
                     * @param array{id: int, name: string} $data
                     */
                    function processUserDataInvalid(array $data) : User {
                        /** @psalm-suppress MixedArgument */
                        return new User(...$data);
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'wrongTypeVariadicArguments' => [
                'code' => '<?php
                    function takesArguments(int ...$args) : void {}

                    takesArguments(age: "abc");',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byrefVarSetsPossible' => [
                'code' => '<?php
                    /**
                     * @param mixed $a
                     * @psalm-param-out int $a
                     */
                    function takesByRef(&$a) : void {
                        $a = 5;
                    }

                    if (rand(0, 1)) {
                        takesByRef($b);
                    }

                    echo $b;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'overwriteNamedParam' => [
                'code' => '<?php
                    function test(int $param, int $param2): void {
                        echo $param + $param2;
                    }

                    test(param: 1, param: 2);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overwriteOrderedNamedParam' => [
                'code' => '<?php
                    function test(int $param, int $param2): void {
                        echo $param + $param2;
                    }

                    test(1, param: 2);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overwriteOrderedWithUnpackedNamedParam' => [
                'code' => '<?php
                    function test(int $param, int $param2): void {
                        echo $param + $param2;
                    }

                    test(1, ...["param" => 2]);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overwriteUnpackedPositionalWithANameOfTheSameArray' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0): string {
                        return "$title ($pages)";
                    }

                    echo book(...["Dune", 3, "pages" => 4]);',
                'error_message' => 'Parameter $pages has already been used in book',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overwriteUnpackedPositionalWithANamedArgument' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0): string {
                        return "$title ($pages)";
                    }

                    echo book(...["Dune", 3], pages: 4);',
                'error_message' => 'Parameter $pages has already been used in book',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedNameAfterPositionalValuesThatMayBeMissingIsChecked' => [
                'code' => '<?php
                    function book(string $title, int $pages = 0, string $language = "en"): string {
                        return "$title ($pages, $language)";
                    }

                    /** @param array{0: string, 1?: int, language: string} $arguments */
                    function show(array $arguments): string {
                        return book(...$arguments, ...["pages" => "many"]);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicArgumentIsNotList' => [
                'code' => '<?php
                    /** @psalm-return list<int> */
                    function foo(int ...$values): array
                    {
                        return $values;
                    }
                ',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventUnpackingPossiblyIterable' => [
                'code' => '<?php
                    function foo(int $arg1, int $arg2): void {}

                    /** @var iterable<int, int>|object */
                    $test = [1, 2];
                    foo(...$test);
                ',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'preventUnpackingPossiblyArray' => [
                'code' => '<?php
                    function foo(int $arg1, int $arg2): void {}

                    /** @var array<int, int>|object */
                    $test = [1, 2];
                    foo(...$test);
                ',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'noNamedArguments' => [
                'code' => '<?php
                    /** @no-named-arguments */
                    function foo(int $arg1, int $arg2): void {}

                    foo(arg2: 0, arg1: 1);
                ',
                'error_message' => 'NamedArgumentNotAllowed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noNamedArgumentsUnpackIterable' => [
                'code' => '<?php
                    /** @no-named-arguments */
                    function foo(int $arg1, int $arg2): void {}

                    /** @var iterable<string, int> */
                    $test = ["arg1" => 1, "arg2" => 2];
                    foo(...$test);
                ',
                'error_message' => 'NamedArgumentNotAllowed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicArgumentWithNoNamedArgumentsPreventsPassingArrayWithStringKey' => [
                'code' => '<?php
                    /**
                     * @no-named-arguments
                     * @psalm-return list<int>
                     */
                    function foo(int ...$values): array
                    {
                        return $values;
                    }

                    foo(...["a" => 0]);
                ',
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'unpackNonArrayKeyIterable' => [
                'code' => '<?php
                    function foo(string ...$args): void {}

                    /** @var Iterator<float, string> */
                    $test = null;
                    foo(...$test);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'numericStringIsNotNonFalsy' => [
                'code' => '<?php
                    /** @param non-falsy-string $arg */
                    function foo(string $arg): string
                    {
                        return $arg;
                    }

                    /** @return numeric-string */
                    function bar(): string
                    {
                        return "0";
                    }

                    foo(bar());
                ',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'objectIsNotObjectWithProperties' => [
                'code' => '<?php

                    function makeObj(): object {
                        return (object)["a" => 42];
                    }

                    /** @param object{hmm:float} $_o */
                    function takesObject($_o): void {}

                    takesObject(makeObj()); // expected: ArgumentTypeCoercion
                ',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'stdClassIsNotObjectWithProperties' => [
                'code' => '<?php
                    /** @param object{foo: string} $_o */
                    function takesObject(object $_o): void {}

                    takesObject(new stdClass());',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'stdClassSubclassIsNotObjectWithProperties' => [
                'code' => '<?php
                    class Bag extends stdClass {}

                    /** @param object{foo: string} $_o */
                    function takesObject(object $_o): void {}

                    takesObject(new Bag());',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'stdClassParameterWithAnAssignedPropertyMayHoldOthers' => [
                'code' => '<?php
                    /** @param object{foo: string, bar: int} $_o */
                    function takesObject(object $_o): void {}

                    function fill(stdClass $o): void {
                        $o->foo = "a";
                        takesObject($o);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37',
            ],
            'stdClassWrittenByACalleeMayHoldOtherProperties' => [
                'code' => '<?php
                    /** @param object{foo: string, bar: int} $_o */
                    function takesObject(object $_o): void {}

                    function addBar(stdClass $o): void {
                        $o->bar = 1;
                    }

                    $o = new stdClass();
                    $o->foo = "a";
                    addBar($o);
                    takesObject($o);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'stdClassWrittenUnderAnUnknownNameMayHoldOtherProperties' => [
                'code' => '<?php
                    /** @param object{foo: string, bar: int} $_o */
                    function takesObject(object $_o): void {}

                    /** @param array<string, int> $row */
                    function build(array $row): void {
                        $o = new stdClass();
                        $o->foo = "a";
                        foreach ($row as $name => $value) {
                            $o->$name = $value;
                        }
                        takesObject($o);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'stdClassWrittenThroughAnAliasMayHoldOtherProperties' => [
                'code' => '<?php
                    /** @param object{foo: string, bar: int} $_o */
                    function takesObject(object $_o): void {}

                    $o = new stdClass();
                    $alias = $o;
                    $o->foo = "a";
                    $alias->bar = 1;
                    takesObject($o);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'propertyOfAStdClassOverwrittenThroughAnAliasMayHoldEitherValue' => [
                'code' => '<?php
                    /** @param object{foo: int} $_o */
                    function takesObject(object $_o): void {}

                    $o = new stdClass();
                    $alias = $o;
                    $o->foo = 1;
                    $alias->foo = "a";
                    takesObject($o);',
                'error_message' => "ArgumentTypeCoercion - src" . DIRECTORY_SEPARATOR . "somefile.php:9:33 - Argument 1 of takesObject expects object{foo:int}, but parent type object{foo:'a'|1}&stdClass provided",
            ],
            'cloneOfAStdClassMayHoldOtherProperties' => [
                'code' => '<?php
                    /** @param object{foo: string, bar: int} $_o */
                    function takesObject(object $_o): void {}

                    function copyOf(stdClass $input): void {
                        $copy = clone $input;
                        $copy->foo = "a";
                        takesObject($copy);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'castObjectWrittenByACalleeMayHoldOtherProperties' => [
                'code' => '<?php
                    /** @param object{foo: string, bar: int} $_o */
                    function takesObject(object $_o): void {}

                    function addBar(stdClass $o): void {
                        $o->bar = 1;
                    }

                    $o = (object) ["foo" => "a"];
                    addBar($o);
                    takesObject($o);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'castObjectsWithOtherPropertiesMayHoldEitherSet' => [
                'code' => '<?php
                    /** @param object{a: int, b: int} $_o */
                    function takesObject(object $_o): void {}

                    $o = rand(0, 1) ? (object) ["a" => 1] : (object) ["a" => 1, "b" => 2];
                    takesObject($o);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'castObjectMissingAPropertyIsNotObjectWithProperties' => [
                'code' => '<?php
                    /** @param object{foo: string, bar: int} $_o */
                    function takesObject(object $_o): void {}

                    $o = (object) ["foo" => "a"];
                    takesObject($o);',
                'error_message' => 'InvalidArgument',
            ],
            'unsetPropertyOfAStdClassIsNotInItsShape' => [
                'code' => '<?php
                    /** @param object{foo: string} $_o */
                    function takesObject(object $_o): void {}

                    $o = new stdClass();
                    $o->foo = "a";
                    unset($o->foo);
                    takesObject($o);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33 - Argument 1 of takesObject expects object{foo:string}, but object{foo?:never}&stdClass provided',
            ],
            'unsetPropertyOfAStdClassByAnUnknownNameMayBeAnyOfItsShape' => [
                'code' => '<?php
                    /** @param object{foo: string} $_o */
                    function takesObject(object $_o): void {}

                    function f(string $name): void {
                        $o = (object) ["foo" => "a"];
                        unset($o->{$name});
                        takesObject($o);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:37 - Argument 1 of takesObject expects object{foo:string}, but object{foo?:\'a\'}&stdClass provided',
            ],
            'stdClassWithAnAssignedPropertyOfAnotherTypeIsNotObjectWithProperties' => [
                'code' => '<?php
                    /** @param object{foo: string} $_o */
                    function takesObject(object $_o): void {}

                    $o = new stdClass();
                    $o->foo = 1;
                    takesObject($o);',
                'error_message' => 'InvalidArgument',
            ],
            'stdClassWithAnAssignedPropertyIsNotAnObjectOfAnotherClass' => [
                'code' => '<?php
                    final class Snoopy {}
                    function takesSnoopy(Snoopy $_s): void {}

                    $o = new stdClass();
                    $o->status = 1;
                    takesSnoopy($o);',
                'error_message' => 'InvalidArgument',
            ],
            'castObjectIsNotAnObjectOfAnotherClass' => [
                'code' => '<?php
                    final class Snoopy {}
                    function takesSnoopy(Snoopy $_s): void {}

                    takesSnoopy((object) ["status" => 1]);',
                'error_message' => 'InvalidArgument',
            ],
            'stdClassWithAnAssignedPropertyMayBeOfASubclass' => [
                'code' => '<?php
                    class Child extends stdClass {}
                    function takesChild(Child $_c): void {}

                    $o = new stdClass();
                    $o->status = 1;
                    takesChild($o);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'objectRedundantCast' => [
                'code' => '<?php

                    function makeObj(): object {
                        return (object)["a" => 42];
                    }

                    function takesObject(object $_o): void {}

                    takesObject((object)makeObj()); // expected: RedundantCast
                ',
                'error_message' => 'RedundantCast',
            ],
            'MissingMandatoryParamWithNamedParams' => [
                'code' => '<?php
                class User
                {
                    public function __construct(
                        protected string $name,
                        protected string $problematicOne,
                        protected string $id = "",
                    ){}
                }

                new User(
                name: "John",
                id: "asd",
                );
                ',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'SealedCoercesUnsealed' => [
                'code' => '<?php
                    /** @param array{test: string} $a */
                    function a(array $a): string {
                        return $a["test"];
                    }

                    /** @var array{test: string, ...} */
                    $unsealed = [];
                    a($unsealed);
                ',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'listPassedToASealedListParamIsACoercion' => [
                'code' => '<?php
                    /** @param list{int} $x */
                    function g(array $x): void {}
                    /** @param list<int> $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:5',
            ],
            'unsealedShapeWithAnOptionalKeyPassedToAShapeRequiringItIsACoercion' => [
                'code' => '<?php
                    /** @param array{a: int} $x */
                    function g(array $x): void {}
                    /** @param array{a?: int, ...<string, int>} $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'unsealedShapeWithAnInvalidOptionalKeyPassedToAShapeRequiringItIsInvalid' => [
                'code' => '<?php
                    /** @param array{a: int} $x */
                    function g(array $x): void {}
                    /** @param array{a?: string, ...<string, int>} $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'InvalidArgument',
            ],
            'unsealedArrayWithAnInvalidDeclaredEntryPassedToASealedListParamIsInvalid' => [
                'code' => '<?php
                    /** @param list{int} $x */
                    function g(array $x): void {}
                    /** @param array{0: string, ...<array-key, int>} $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'InvalidArgument',
            ],
            'SealedRefuseSealedExtra' => [
                'code' => '<?php
                    /** @param array{test: string} $a */
                    function a(array $a): string {
                        return $a["test"];
                    }

                    $sealedExtraKeys = ["test" => "str", "somethingElse" => "test"];
                    a($sealedExtraKeys);
                ',
                'error_message' => 'InvalidArgument - src'  . DIRECTORY_SEPARATOR . 'somefile.php:8:23 - Argument 1 of a expects array{test: string}, but array{somethingElse: \'test\', test: \'str\'} provided' . "\n"
                    . '  extra key \'somethingElse',
            ],
            'shapeMismatchNamesEachKeyThatDoesNotFit' => [
                'code' => '<?php
                    /**
                     * @param array{id: int, email: string, name: string, plan: string, period: string, expires: string, country: string, ua: string, ip: string, version: string} $context
                     */
                    function report(array $context): void { echo count($context); }

                    /**
                     * @param array{id: string, email: string, name: string, plan: string, expires: string, country: string, ua: ?string, ip: string, version: string} $row
                     */
                    function f(array $row): void {
                        report($row);
                    }',
                'error_message' => 'ua: null|string, version: string} provided' . "\n"
                    . '  key \'period\' is missing' . "\n"
                    . '  offset \'id\' expects int, string provided' . "\n"
                    . '  offset \'ua\' expects string, null|string provided',
            ],
            'shapeMismatchNamesKeysThatArePossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a: int, b: int, ...<string, int>} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{a?: int, ...<string, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  keys \'a\', \'b\' are possibly undefined',
            ],
            'shapeMismatchNamesAKeyTheFallbackOfAnUnsealedArrayRulesOutAsMissing' => [
                'code' => '<?php
                    /** @param array{a: int, ...<array-key, int>} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{b: int, ...<int, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key \'a\' is missing',
            ],
            'shapeMismatchNamesAKeyATemplateFallbackKeyMayAllowAsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a: int} $x */
                    function takes(array $x): void { echo count($x); }

                    /**
                     * @template TKey of array-key
                     * @param array{x: int, ...<TKey, int>} $v
                     */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key \'a\' is possibly undefined' . "\n" . '  extra key \'x',
            ],
            'shapeMismatchNamesAClassStringKeyAClassStringFallbackMayHaveAsPossiblyUndefined' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param array{Foo::class: int} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{x: int, ...<class-string, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key Foo::class is possibly undefined' . "\n" . '  extra key \'x',
            ],
            'shapeMismatchNamesAClassStringKeyALiteralFallbackMayHaveAsPossiblyUndefined' => [
                'code' => '<?php
                    final class A {}

                    /** @param array{A::class: int, b: int, ...<array-key, int>} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{b: int, ...<"A", int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key A::class is possibly undefined',
            ],
            'shapeMismatchNamesAKeyTooLongForALiteralTypeAsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{' . str_repeat('a', 1000) . ': int, b: int, ...<array-key, int>} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{b: int, ...<lowercase-string, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key \'' . str_repeat('a', 1000) . '\' is possibly undefined',
            ],
            'shapeMismatchWithAClassStringKeyTooLongForALiteralTypeIsReported' => [
                'code' => '<?php
                    final class A' . str_repeat('a', 999) . ' {}

                    /** @param array{A' . str_repeat('a', 999) . '::class: int, b: int, ...<array-key, int>} $x */
                    function takes($x): void {}

                    /** @param array{b: int, ...<string, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:56 - Argument 1 of takes'
                    . ' expects array{A' . str_repeat('a', 999) . '::class: int, b: int, ...<array-key, int>},'
                    . ' but array{b: int, ...<string, int>} provided' . "\n"
                    . '  key A' . str_repeat('a', 999) . '::class is possibly undefined',
            ],
            'shapeMismatchNamesTheCallableEntryNotTheShapeItReturns' => [
                'code' => '<?php
                    /** @param array{cb: callable(): array{a: int}} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param Closure(): array{a: string} $c */
                    function f(Closure $c): void { takes(["cb" => $c]); }',
                'error_message' => 'provided' . "\n"
                    . '  offset \'cb\' expects callable[impure]():array{a: int}, Closure[impure]():array{a: string} provided',
            ],
            'shapeCoercionNamesTheKeysOfTheParentType' => [
                'code' => '<?php
                    /** @param array{a: int, b: int} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{a: ?int, b: int} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:56 - Argument 1 of takes expects array{a: int, b: int}, but parent type array{a: int|null, b: int} provided' . "\n"
                    . '  offset \'a\' expects int, int|null provided',
            ],
            'callbackArgsCountMismatch' => [
                'code' => '<?php
                    /**
                     * @param callable(string, string):void $callback
                     * @return void
                     */
                    function caller($callback) {}

                    /**
                     * @param string $a
                     * @return void
                     */
                    function foo($a) {}

                    caller("foo");',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'callableArgsCountMismatch' => [
                'code' => '<?php
                    /**
                     * @param callable(string):void $callback
                     * @return void
                     */
                    function caller($callback) {}

                    /**
                     * @param string $a
                     * @param string $b
                     * @return void
                     */
                    function foo($a, $b) {}

                    caller("foo");',
                'error_message' => 'InvalidArgument',
            ],
            'unpackedListBeyondTheDeclaredParametersIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    function test(int $a, int $b, int ...$rest): void {
                        echo $a, $b, count($rest);
                    }

                    test(...[1, 2, 3], ...["bad"]);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedListAfterPositionalArgumentsBeyondTheParametersIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    function test(int $a, int $b, int ...$rest): void {
                        echo $a, $b, count($rest);
                    }

                    test(1, 2, 3, ...["bad"]);',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:38 - Argument 4 of test expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedElementAfterTheOtherParametersIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    add(...["total", 1, "bad"]);',
                'error_message' => 'Argument 2 of add expects int, but \'bad\'|1 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedOptionalElementIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    /** @param list{0: string, 1?: string} $args */
                    function f(array $args): void {
                        add(...$args);
                    }',
                'error_message' => 'Argument 2 of add expects int, but string provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedNamedElementIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    function add(string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    add(...["label" => "total", "first" => "bad"]);',
                'error_message' => 'Argument 2 of add expects int, but \'bad\' provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedListAfterAnArrayOfUnknownLengthIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    function add(int|string $label, int ...$numbers): void {
                        echo $label, count($numbers);
                    }

                    /** @param non-empty-list<int> $labels */
                    function f(array $labels): void {
                        add(...$labels, ...["bad", 1]);
                    }',
                'error_message' => 'Argument 2 of add expects int, but \'bad\'|1 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedListBeyondTheParametersOfAMethodIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    final class C {
                        public function m(int $a, int ...$rest): void {
                            echo $a, count($rest);
                        }
                    }

                    (new C())->m(...[1, 2], ...["bad"]);',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:48 - Argument 3 of C::m expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'secondUnpackedListIsCheckedAgainstTheNextParameter' => [
                'code' => '<?php
                    function test(int $a, int $b, array $c): void {
                        echo $a, $b, count($c);
                    }

                    test(...[1, 2], ...["bad"]);',
                'error_message' => 'Argument 3 of test expects array',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentsAreNumberedByTheirParameter' => [
                'code' => '<?php
                    final class Style {
                        public function __construct(?int $a = null, ?string $b = null, ?bool $c = null) {}
                    }

                    /** @param array<string, mixed> $slots */
                    function f(array $slots): Style {
                        return new Style(
                            c: $slots["c"] ?? null,
                            b: $slots["b"] ?? null,
                        );
                    }',
                'error_message' => 'Argument 3 of Style::__construct cannot be mixed|null, expecting bool|null',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentAfterAPositionalOneIsNumberedByItsParameter' => [
                'code' => '<?php
                    function test(int $a, string $b = "", int $c = 0): void {
                        echo $a, $b, $c;
                    }

                    test(1, c: "bad");',
                'error_message' => 'Argument 3 of test expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentCollectedByTheVariadicIsNumberedAfterTheParameters' => [
                'code' => '<?php
                    function test(int $a = 0, int ...$rest): void {
                        echo $a, count($rest);
                    }

                    test(foo: "bad");',
                'error_message' => 'Argument 2 of test expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedNamedValueIsNumberedByItsParameter' => [
                'code' => '<?php
                    function test(int $a = 0, string $b = "", int $c = 0): void {
                        echo $a, $b, $c;
                    }

                    test(...["c" => "bad"]);',
                'error_message' => 'Argument 3 of test expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedByRefArgumentOfAFunctionIsNumberedByItsParameter' => [
                'code' => '<?php
                    function test(int $a, ?int &$b): void {
                        $b = $a;
                    }

                    test(b: 1, a: 1);',
                'error_message' => 'Parameter 2 of test expects a variable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedByRefArgumentOfAnInternalFunctionMustBeAVariable' => [
                'code' => '<?php
                    preg_match("/a/", matches: [], subject: "a");',
                'error_message' => 'Parameter 3 of preg_match expects a variable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedVariadicIsCheckedNextToANamedArgumentOfTheSameName' => [
                'code' => '<?php
                    function test(int ...$args): void {
                        echo count($args);
                    }

                    test(...["bad"], args: 1);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedShapeStillChecksTheTypeOfItsOwnParameter' => [
                'code' => '<?php
                    function test(string $a, int $b): void {
                        echo $a, $b;
                    }

                    $arg1 = ["a" => 5];
                    $arg2 = ["b" => 9];

                    test(...$arg1, ...$arg2);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedListStillChecksTheTypeOfItsOwnParameter' => [
                'code' => '<?php
                    function test(string $a, int $b): void {
                        echo $a, $b;
                    }

                    $list1 = [5];
                    $list2 = [9];

                    test(...$list1, ...$list2);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedShapeAndNamedArgumentWithBadType' => [
                'code' => '<?php
                    function add(int $a, int $b): int {
                        return $a + $b;
                    }

                    $args = ["a" => 7];

                    echo add(...$args, b: "x");',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedArrayStillChecksTheParamsNotPassedByName' => [
                'code' => '<?php
                    function f(int $a, int $b, int $c): int {
                        return $a + $b + $c;
                    }

                    /** @var array<string, string> $args */
                    $args = [];

                    echo f(...$args, c: 3);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nonEmptyScalarParamRejectsEmptyString' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    takesNonEmpty("");',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyScalarParamRejectsZero' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    takesNonEmpty(0);',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyScalarParamRejectsEmptyScalar' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesNonEmpty($e);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyScalarParamCoercesScalar' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    function f(int $i): void {
                        takesNonEmpty($i);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'emptyScalarParamRejectsNonEmptyString' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    takesEmpty("a");',
                'error_message' => 'InvalidArgument',
            ],
            'emptyScalarParamRejectsNonZeroInt' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    takesEmpty(1);',
                'error_message' => 'InvalidArgument',
            ],
            'emptyScalarParamRejectsNonEmptyScalar' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    /** @param non-empty-scalar $n */
                    function f($n): void {
                        takesEmpty($n);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'trueParamCoercesBool' => [
                'code' => '<?php
                    /** @param true $t */
                    function takesTrue(bool $t): void {}

                    function f(bool $b): void {
                        takesTrue($b);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'nativeTrueParamCoercesBool' => [
                'code' => '<?php
                    declare(strict_types=1);

                    function takesTrue(true $t): void {}

                    function f(bool $b): void {
                        takesTrue($b);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'stringOrFalseParamCoercesBool' => [
                'code' => '<?php
                    /** @param string|false $s */
                    function takesStringOrFalse($s): void {}

                    function f(bool $b): void {
                        takesStringOrFalse($b);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'stringOrFalseParamRejectsTrue' => [
                'code' => '<?php
                    /** @param string|false $s */
                    function takesStringOrFalse($s): void {}

                    takesStringOrFalse(true);',
                'error_message' => 'InvalidArgument',
            ],
            'literalsParamCoercesScalar' => [
                'code' => '<?php
                    /** @param "a"|"b" $s */
                    function takesLiteral(string $s): void {}

                    /** @param scalar $s */
                    function f($s): void {
                        takesLiteral($s);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'trueParamRejectsEmptyScalar' => [
                'code' => '<?php
                    function takesTrue(true $t): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesTrue($e);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'positiveIntParamRejectsEmptyScalar' => [
                'code' => '<?php
                    /** @param positive-int $i */
                    function takesPositive(int $i): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesPositive($e);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'nonFalsyStringParamRejectsEmptyScalar' => [
                'code' => '<?php
                    /** @param non-falsy-string $s */
                    function takesNonFalsy(string $s): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesNonFalsy($e);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'zeroRangeParamRejectsNonEmptyScalar' => [
                'code' => '<?php
                    /** @param int<0, 0> $z */
                    function takesZero(int $z): void {}

                    /** @param non-empty-scalar $n */
                    function f($n): void {
                        takesZero($n);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'trueParamCoercesNonEmptyScalar' => [
                'code' => '<?php
                    function takesTrue(true $t): void {}

                    /** @param non-empty-scalar $n */
                    function f($n): void {
                        takesTrue($n);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'emptyScalarParamCoercesScalar' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    /** @param scalar $s */
                    function f($s): void {
                        takesEmpty($s);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'spreadOfAnArrayShapeWithIntegerKeysPassesTheValuesInTheOrderOfTheShape' => [
                'code' => '<?php
                    /** @param array{1: string, 0: object} $c */
                    function f(array $c): bool {
                        return method_exists(...$c);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'spreadOfAnArrayShapeWithIntegerKeysStillReportsTooFewArguments' => [
                'code' => '<?php
                    function add(int $a, int $b, int $c): int {
                        return $a + $b + $c;
                    }

                    /** @param array{2: int, 5: int} $c */
                    function f(array $c): int {
                        return add(...$c);
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayForANonEmptyArrayOrTraversableParam' => [
                'code' => '<?php
                    /** @param non-empty-array<int, int>|Traversable<int, int> $x */
                    function nonEmpty($x): void {}

                    nonEmpty([]);',
                'error_message' => 'InvalidArgument',
            ],
            'iterableToListOrTraversableParentChildCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    interface Item {}
                    final class ConcreteItem implements Item {}
                    /** @param list<ConcreteItem>|Traversable<int, ConcreteItem> $v */
                    function accept($v): void {}
                    /** @param iterable<int, Item> $v */
                    function test($v): void { accept($v); }
                    PHP,
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'mixedIterableToListOrTraversableCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    interface Item {}
                    final class ConcreteItem implements Item {}
                    /** @param list<string>|Traversable<string> $v */
                    function accept($v): void {}
                    /** @param iterable<mixed, mixed> $v */
                    function test($v): void { accept($v); }
                    PHP,
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'arrayToIterableMixedCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    interface Item {}
                    final class ConcreteItem implements Item {}
                    /** @param iterable<string> $v */
                    function accept($v): void {}
                    /** @param array $v */
                    function test($v): void { accept($v); }
                    PHP,
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'mixedIterableReturnToListOrTraversableCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param iterable<mixed, mixed> $v
                     * @return list<string>|Traversable<string>
                     */
                    function f($v) { return $v; }
                    PHP,
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'arrayReturnToIterableMixedCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array $v
                     * @return iterable<string>
                     */
                    function f($v) { return $v; }
                    PHP,
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'iterableParentChildCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    interface Item {}
                    final class ConcreteItem implements Item {}
                    /** @param iterable<array-key, ConcreteItem> $values */
                    function accept(iterable $values): void {}
                    /** @param iterable<array-key, Item> $values */
                    function test(iterable $values): void { accept($values); }
                    PHP,
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'mixedIterableArgumentCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable<array-key, string> $values */
                    function accept(iterable $values): void {}
                    /** @param iterable<mixed, mixed> $values */
                    function test(iterable $values): void { accept($values); }
                    PHP,
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'iterableMayBeAnArray' => [
                'code' => <<<'PHP'
                    <?php
                    function arrayOnly(array $items): int { return count($items); }
                    function ofIterable(iterable $items): int { return arrayOnly($items); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'iterableMayBeTraversable' => [
                'code' => <<<'PHP'
                    <?php
                    function objectsOnly(Traversable $items): void {}
                    function ofIterable(iterable $items): void { objectsOnly($items); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'mixedIterableMayBeAnArrayOfStrings' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string> $values */
                    function accept(array $values): void {}
                    /** @param iterable<mixed, mixed> $values */
                    function test(iterable $values): void { accept($values); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'iterableMayMatchListAlongsideIterableIntersection' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int>|(iterable<int, int>&Iterator) $x */
                    function accept($x): void {}
                    /** @param iterable<int, int> $i */
                    function test(iterable $i): void { accept($i); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'incompatibleIterableArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int>|Traversable<int, int> $x */
                    function accept($x): void {}
                    /** @param iterable<string, string> $i */
                    function test(iterable $i): void { accept($i); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'nestedTraversableArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, Traversable>|int $x */
                    function accept($x): void {}
                    /** @param iterable<string, string> $i */
                    function test(iterable $i): void { accept($i); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'iterableIntersectionPreservesConstraint' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, int>|(Traversable<int, int>&Iterator) $value */
                    function accept($value): void {}
                    /** @param iterable<int, int>&Countable $value */
                    function test(iterable $value): void { accept($value); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'iterableIntersectionPreservesGenerics' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string>|Traversable<string, string> $value */
                    function accept($value): void {}
                    /** @param iterable<int, int>&Countable $value */
                    function test(iterable $value): void { accept($value); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'hardArrayKeyMismatchArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable<string, int> $v */
                    function accept(iterable $v): void {}
                    /** @param array<int, mixed> $v */
                    function test(array $v): void { accept($v); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
            ],
            'hardArrayKeyMismatchReturn' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<int, mixed> $v
                     * @return iterable<string, int>
                     */
                    function test(array $v): iterable { return $v; }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
            ],
            'hardArrayKeyMismatchArgumentWithMixedSuppressed' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable<string, int> $v */
                    function accept(iterable $v): void {}
                    /** @param array<int, mixed> $v */
                    function test(array $v): void { accept($v); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['MixedArgumentTypeCoercion', 'MixedReturnTypeCoercion'],
            ],
            'hardArrayKeyMismatchReturnWithMixedSuppressed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<int, mixed> $v
                     * @return iterable<string, int>
                     */
                    function test(array $v): iterable { return $v; }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedArgumentTypeCoercion', 'MixedReturnTypeCoercion'],
            ],
            'unpackSealedListWithAnOptionalItem' => [
                'code' => '<?php
                    function two(string $a, string $b): void {}

                    /** @param list{0: string, 1?: string} $list */
                    function f(array $list): void {
                        two(...$list);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Argument 2 of two expects string, but possibly undefined string provided',
            ],
        ];
    }
}
