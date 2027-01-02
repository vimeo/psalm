<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function explode;
use function getcwd;
use function ksort;
use function sort;
use function str_contains;

use const DIRECTORY_SEPARATOR;
use const PHP_VERSION_ID;

final class ArrayAccessTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testOptionalOffsetReadAddsNullInsideLoops(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array{a?: 1} $row */
                function straightLine(array $row): void {
                    $value = $row["a"];
                    /** @psalm-trace $value */;
                    if ($value === null) {}
                }

                /** @param list<array{a?: 1}> $rows */
                function foreachBody(array $rows): void {
                    foreach ($rows as $row) {
                        $fromForeach = $row["a"];
                        /** @psalm-trace $fromForeach */;
                        if ($fromForeach === null) {}
                    }
                }

                /** @param list<array{a?: 1, b?: 2}> $rows */
                function nestedBody(array $rows): void {
                    foreach ($rows as $row) {
                        while (random_int(0, 1)) {
                            $fromNested = $row["a"];
                            /** @psalm-trace $fromNested */;
                            if ($fromNested === null) {}

                            /** @psalm-suppress PossiblyUndefinedArrayOffset */
                            $suppressed = $row["b"];
                            /** @psalm-trace $suppressed */;
                        }
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        self::assertEqualsCanonicalizing(
            [
                'PossiblyUndefinedArrayOffset',
                'PossiblyUndefinedArrayOffset',
                'PossiblyUndefinedArrayOffset',
                '$value: 1|null',
                '$fromForeach: 1|null',
                '$fromNested: 1|null',
                '$suppressed: 2',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type === 'Trace' ? $issue->message : $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testEmptyBranchOffsetMayBeUndefined(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset - somefile.php:8');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array<string, int> $arr
                 * @psalm-suppress RiskyTruthyFalsyComparison
                 */
                function f(array $arr): void {
                    if (empty($arr["x"])) {
                        echo $arr["x"];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCoalesceOfMissingKeyOfSealedShapeIsNull(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return null */
                function g(): ?int {
                    $map = ["a" => 1];
                    $nested = ["a" => ["x" => 1]];
                    return $map["b"] ?? ($nested["a"]["y"] ?? null);
                }

                final class Keys {
                    public const MAP = ["a" => 1];
                }

                /** @return null */
                function h(): ?int {
                    return Keys::MAP["b"] ?? null;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['InvalidArrayOffset', 'InvalidArrayOffset', 'InvalidArrayOffset'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testCoalesceOfMissingKeyInOtherSealedShapes(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Holder {
                    /** @var array{a: int} */
                    public array $map = ["a" => 1];
                    public const KEY = "b";
                }

                /** @return null */
                function fromProperty(Holder $o): ?int {
                    return $o->map[Holder::KEY] ?? null;
                }

                /** @return null */
                function fromNullableProperty(?Holder $o): ?int {
                    return $o->map["b"] ?? null;
                }

                /** @return null */
                function fromCall(): ?int {
                    return makeMap()["b"] ?? null;
                }

                /** @return array{a: int} */
                function makeMap(): array {
                    return ["a" => 1];
                }

                /**
                 * @param array{a: int}|array{c: int} $map
                 * @return null
                 */
                function fromUnion(array $map): ?int {
                    return $map["b"] ?? null;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['InvalidArrayOffset', 'InvalidArrayOffset', 'InvalidArrayOffset', 'InvalidArrayOffset'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testCoalesceOfMissingKeyOfSealedShapeIsRightSide(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return 3 */
                function g(): int {
                    $map = ["a" => 1];
                    return $map["b"] ?? 3;
                }

                /** @return bool */
                function h(): bool {
                    $map = ["a" => 1];
                    return isset($map["b"]);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['InvalidArrayOffset', 'InvalidArrayOffset'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testCoalesceOnUntypedArrayReportsNoMixedAccess(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function shouldBuffer(array $headers): bool {
                    return ($headers["content-type"][0] ?? null) !== null;
                }

                final class Text {
                    /** @var array */
                    public $options = [];

                    /** @return mixed */
                    public function render() {
                        return $this->options["content"]["format"] ?? "x";
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame([], array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'));
    }

    public function testEnsureArrayOffsetsExist(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-mutation-free */
                function takesString(string $s): void {}

                /**
                 * @param array<string, string> $arr
                 * @psalm-mutation-free
                 */
                function takesArrayIteratorOfString(array $arr): void {
                    echo $arr["hello"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayOffsetsExistAtTheKeyOfAForeach(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            <<<'PHP'
                <?php
                /**
                 * @param array<'a'|'b', string> $by_name
                 * @param array<1|2, string> $by_number
                 * @param array{a: string, ...<'x'|'y', string>} $shape
                 */
                function f(array $by_name, array $by_number, array $shape): void {
                    foreach ($by_name as $k => $_) {
                        echo $by_name[$k];
                    }
                    foreach ($by_number as $k => $_) {
                        echo $by_number[$k];
                    }
                    foreach ($shape as $k => $_) {
                        echo $shape[$k];
                    }
                }
            PHP,
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayOffsetsExistWithIssetCheck(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-mutation-free */
                function takesString(string $s): void {}

                /**
                 * @param array<string, string> $arr
                 */
                function takesArrayIteratorOfString(array $arr): void {
                    if (isset($arr["hello"])) {
                        echo $arr["hello"];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayOffsetsExistAfterNarrowingTheIssetKey(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<string, string> $arr */
                function takesArray(array $arr, string $key): void {
                    if (isset($arr[$key])) {
                        if ("foo" === $key) {
                            echo $arr[$key];
                        } elseif ("bar" === $key) {
                            echo $arr[$key];
                        } else {
                            echo $arr[$key];
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayOffsetsExistAfterIssetOfANestedOffsetOfAMixedItem(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;
        Config::getInstance()->setCustomErrorLevel('MixedArrayAccess', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<array-key, mixed> $composer */
                function f(array $composer): void {
                    if (isset($composer["config"]["platform"]["php"])) {
                        echo gettype($composer["config"]["platform"]["php"]);
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayOffsetsExistAfterAssigningTheIssetKey(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<string, string> $arr */
                function takesArray(array $arr, string $key): void {
                    if (isset($arr[$key])) {
                        $key = "foo";
                        echo $arr[$key];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayOffsetsExistForOffsetsPassedByReference(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array<string, int>|null $dst
                 * @param-out array<string, int> $dst
                 */
                function fill(?array &$dst): void {
                    $dst = ["n" => 1];
                }

                /**
                 * @param array<string, array<string, int>> $loc
                 * @param list<array<string, int>> $list
                 */
                function f(array $loc, array $list, string $k): void {
                    fill($loc["a"]);
                    fill($loc[$k]);
                    fill($list[0]);
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayIntOffsetsExistForTheFirstItemOfAListAfterANestedIssetCheck(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset - somefile.php:5');

        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<array{host?: string, path: string}> $a */
                function f(array $a): string {
                    if (!isset($a[0]["host"])) {
                        return $a[0]["path"];
                    }
                    return "";
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testOffsetPassedByReferenceIsNullWhenItMayBeMissing(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyNullArgument');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<string, int> $dst */
                function sortIt(array &$dst): void {}

                /** @param array<string, array<string, int>> $loc */
                function f(array $loc): void {
                    sortIt($loc["a"]);
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testOffsetPassedByReferenceOnlyByAStubIsStillChecked(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<int, resource> $pipes */
                function f(array $pipes): void {
                    fclose($pipes[1]);
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPropertyOfAMixedVariableAssignedEarlierIsKeptInTheBodyOfAnAndCondition(): void
    {
        Config::getInstance()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return mixed */
                function get_post_m() { return null; }
                function can(mixed ...$args): bool { return $args !== []; }

                function f(string $base): void {
                    $post = get_post_m();
                    $pto = $base ? new stdClass() : null;

                    if (\'post\' === $base && $pto && can($post->ID) && $pto->public) {
                        echo (string) $post->ID;
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['MixedAssignment 7', 'MixedPropertyFetch 10'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testDontEnsureArrayOffsetsExist(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-mutation-free */
                function takesString(string $s): void {}

                /** @param array<string, string> $arr */
                function takesArrayIteratorOfString(array $arr): void {
                    echo $arr["hello"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testLiteralKeyOnTemplateBoundedByShapeIsShaped(): void
    {
        $this->project_analyzer->getCodebase()->literal_array_key_check = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @template T of array{a?: bool, ...}
                 * @param T $arr
                 */
                function f(array $arr): bool {
                    return array_key_exists("a", $arr) && $arr["a"];
                }

                /** @template T of array{a: int, ...} */
                final class C {
                    /** @param T $arr */
                    public function g(array $arr): int {
                        return $arr["a"];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testLiteralKeyOnTemplateBoundedByUnshapedArrayIsUnshaped(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('LiteralKeyUnshapedArray - somefile.php:7');

        $this->project_analyzer->getCodebase()->literal_array_key_check = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @template T of array<string, int>
                 * @param T $arr
                 */
                function f(array $arr): int {
                    return $arr["a"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayOffsetsExistWithIssetCheckFollowedByIsArray(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array<string, mixed> $s
                 * @psalm-mutation-free
                 */
                function foo(array $s) : void {
                    if (isset($s["a"]) && \is_array($s["a"])) {}
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testComplainAfterFirstIsset(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    function foo(array $arr) : void {
                        if (isset($arr["a"]) && $arr["b"]) {}
                    }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testComplainAboutAStringOffsetThatMayBeAKeyNotCheckedYet(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array<string, string> $input
                 * @param "foo"|"bar" $key
                 */
                function show(array $input, string $key): void {
                    if (array_key_exists("foo", $input)) {
                        echo $input["foo"];
                        echo $input[$key];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testComplainAboutAnIntOffsetThatMayBeAKeyNotCheckedYet(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array<int, string> $input
                 * @param 1|2 $key
                 */
                function show(array $input, int $key): void {
                    if (isset($input[1])) {
                        echo $input[$key];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoIssueForTheOnlyKeyOfANonEmptyArray(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param non-empty-array<"foo", string> $by_name
                 * @param non-empty-array<5, string> $by_index
                 */
                function show(array $by_name, array $by_index): void {
                    echo $by_name["foo"];
                    echo $by_index[5];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoIssueWhenEachKeyTheOffsetMayBeIsSet(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array<array-key, string> $input
                 * @param "foo"|"bar" $key
                 * @param 1|2 $index
                 */
                function show(array $input, string $key, int $index): void {
                    if (isset($input["foo"], $input["bar"], $input[1], $input[2])) {
                        echo $input[$key];
                        echo $input[$index];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoIssueForAnOffsetArrayKeyExistsFindsInAnArrayOfLiteralKeys(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Columns {
                    /** @var array<"a"|"b", int>|array{} */
                    private array $columns = [];

                    public function get(string $key): int {
                        if (!array_key_exists($key, $this->columns)) {
                            return 0;
                        }

                        return $this->columns[$key];
                    }

                    /** @param "a"|"b" $key */
                    public function getLiteral(string $key): int {
                        if (array_key_exists($key, $this->columns)) {
                            return $this->columns[$key];
                        }

                        return 0;
                    }
                }

                /**
                 * @param array<1|2, string> $input
                 * @param 1|2 $index
                 */
                function show(array $input, int $index): string {
                    return array_key_exists($index, $input) ? $input[$index] : "";
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testComplainAboutAnOffsetOfAnArrayOfLiteralKeysArrayKeyExistsDoesNotFind(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset - somefile.php:8');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array<"a"|"b", int> $input
                 * @param "a"|"b" $key
                 */
                function show(array $input, string $key): int {
                    if (!array_key_exists($key, $input)) {
                        return $input[$key];
                    }

                    return 0;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayIntOffsetsExist(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-mutation-free */
                function takesString(string $s): void {}

                /**
                 * @param array<int, string> $arr
                 * @psalm-mutation-free
                 */
                function takesArrayIteratorOfString(array $arr): void {
                    echo $arr[4];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDontEnsureArrayIntOffsetsExistForALiteralBesideAnIntRange(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array<int, string> $a
                 * @param -1|positive-int $i
                 */
                function f(array $a, int $i): string {
                    return $a[$i];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayIntOffsetsExistInADestructuringWithAVariableKey(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array{known: int, ...<int, int>} $arr */
                function f(array $arr, int $key): int {
                    [$key => $value] = $arr;

                    return $value;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayStringOffsetsExistInADestructuringWithAVariableKey(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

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

    public function testEnsureArrayIntOffsetsExistIgnoresADestructuringWithAStringKey(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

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

    public function testEnsureArrayIntOffsetsExistInADestructuringWithAKeyOfIntegerStrings(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array{known: int, ...<array-key, int>} $arr
                 * @param "1"|"2" $key
                 */
                function f(array $arr, string $key): int {
                    [$key => $value] = $arr;

                    return $value;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayStringOffsetsExistIgnoresADestructuringWithAKeyOfAShapePropertyOrAnInt(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array{known: int, ...<int, int>} $arr
                 * @param "known"|1 $key
                 */
                function f(array $arr, $key): int {
                    [$key => $value] = $arr;

                    return $value;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureArrayStringOffsetsExistInADestructuringWithAKeyOfATemplateOfString(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset');

        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @template K of string
                 * @param K $key
                 * @param array{known: int, ...<string, int>} $arr
                 */
                function f(array $arr, string $key): int {
                    [$key => $value] = $arr;

                    return $value;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureBothArrayOffsetsExistInADestructuringWithAMixedKey(): void
    {
        $this->assertBothOffsetIssuesInADestructuringWith(
            '/**
                 * @param array{known: int, ...<array-key, int>} $arr
                 * @param mixed $key
                 */
                function f(array $arr, $key): int {
                    [$key => $value] = $arr;

                    return $value;
                }',
        );
    }

    public function testEnsureBothArrayOffsetsExistInADestructuringWithAKeyOfATemplateWithoutABound(): void
    {
        $this->assertBothOffsetIssuesInADestructuringWith(
            '/**
                 * @template K
                 * @param K $key
                 * @param array{known: int, ...<array-key, int>} $arr
                 */
                function f(array $arr, $key): int {
                    [$key => $value] = $arr;

                    return $value;
                }',
        );
    }

    public function testEnsureBothArrayOffsetsExistInADestructuringWithAStringOrIntKey(): void
    {
        $this->assertBothOffsetIssuesInADestructuringWith(
            '/**
                 * @param array{known: int, ...<array-key, int>} $arr
                 */
                function f(array $arr, string|int $key): int {
                    [$key => $value] = $arr;

                    return $value;
                }',
        );
    }

    public function testItemDestructuredFromAnArrayAccessIsWhatAnOffsetFetchGivesWithTheDefaultConfig(): void
    {
        $config = Config::getInstance();
        $config->throw_exception = false;
        $config->ignore_internal_nullable_issues = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function takesFloat(float $f): void {}

                /** @param ArrayIterator<int, float> $x */
                function i($x): float {
                    [$v] = $x;
                    return $v;
                }

                /** @param ArrayAccess<int, float> $x */
                function h($x): void {
                    [$v] = $x;
                    takesFloat($v);
                    takesFloat($x[0]);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'NullableReturnStatement 7',
                'InvalidNullableReturnType 5',
                'PossiblyNullArgument 13',
                'PossiblyNullArgument 14',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    private function assertBothOffsetIssuesInADestructuringWith(string $function): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $config = Config::getInstance();
        $config->ensure_array_string_offsets_exist = true;
        $config->ensure_array_int_offsets_exist = true;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php ' . $function);

        $this->analyzeFile($file_path, new Context());

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame(['PossiblyUndefinedIntArrayOffset', 'PossiblyUndefinedStringArrayOffset'], $types);
    }

    public function testEnsureStringOffsetsExistReportsAStringThatMayBeEmpty(): void
    {
        $this->assertSame(
            [
                4 => 'Possibly undefined string offset 0: $s of type string may be empty.'
                    . ' Consider using isset beforehand.',
                7 => 'Possibly undefined string offset 2: $s of type string may be empty.'
                    . ' Consider using isset beforehand.',
                10 => 'Possibly undefined string offset -1: $s of type lowercase-string may be empty.'
                    . ' Consider using isset beforehand.',
                13 => 'Possibly undefined string offset 0: $s of type string may be empty.'
                    . ' Consider using isset beforehand.',
                16 => 'Possibly undefined string offset 0: $parts[0] of type string may be empty.'
                    . ' Consider using isset beforehand.',
                19 => 'Possibly undefined string offset 0: $o->p of type string may be empty.'
                    . ' Consider using isset beforehand.',
                22 => 'Possibly undefined string offset 0|1: $s of type string may be empty.'
                    . ' Consider using isset beforehand.',
                25 => 'Possibly undefined string offset 0: $s of type string may be empty.'
                    . ' Consider using isset beforehand.',
                28 => 'Possibly undefined string offset 0: $s of type string may be empty.'
                    . ' Consider using isset beforehand.',
                31 => 'Possibly undefined string offset 0: $s of type literal-string may be empty.'
                    . ' Consider using isset beforehand.',
                38 => 'Possibly undefined string offset 0: $s of type string may be empty.'
                    . ' Consider using isset beforehand.',
            ],
            $this->getStringOffsetIssues('<?php
                final class O { public string $p = ""; }
                function first(string $s): bool {
                    return $s[0] === "-";
                }
                function third(string $s): bool {
                    return $s[2] === "-";
                }
                /** @param lowercase-string $s */ function last(string $s): string {
                    return $s[-1];
                }
                function afterLtrim(string $s): string { $s = ltrim($s, "-");
                    return $s[0];
                }
                /** @param non-empty-list<string> $parts */ function nested(array $parts): string {
                    return $parts[0][0];
                }
                function property(O $o): string {
                    return $o->p[0];
                }
                /** @param 0|1 $i */ function severalOffsets(string $s, int $i): string {
                    return $s[$i];
                }
                /** @param array<string, int>|string $s */ function inAUnion(array|string $s): void {
                    if (is_string($s)) { echo $s[0]; }
                }
                function checkedAfterRead(string $s): bool {
                    return $s[0] === "-" && $s !== "";
                }
                /** @param literal-string $s */ function literalString(string $s): string {
                    return $s[0];
                }
                /**
                 * @template T of string
                 * @param T $s
                 */
                function template(string $s): string {
                    return $s[0];
                }'),
        );
    }

    public function testEnsureStringOffsetsExistAcceptsAStringKnownNotToBeEmpty(): void
    {
        $this->assertSame([], $this->getStringOffsetIssues('<?php
            final class O { public string $p = ""; }
            function issetFirst(string $s): string { return isset($s[0]) ? $s[0] : ""; }
            function issetThird(string $s): string { return isset($s[2]) ? $s[0] . $s[2] : ""; }
            function coalesce(string $s): string { return $s[0] ?? ""; }
            function emptyOffset(string $s): bool { return empty($s[0]); }
            function notEmpty(string $s): bool { return $s !== "" && $s[0] === "-"; }
            function orEmpty(string $s): bool { return $s === "" || $s[0] === "-"; }
            function length(string $s): bool { return strlen($s) > 2 && $s[0] === "-" && $s[2] === "="; }
            function startsWith(string $s): string { return str_starts_with($s, "-") ? $s[0] : ""; }
            function comparedOffset(string $s): void { if (($s[0] ?? "") !== "" && isset($s[0])) { echo $s[0]; } }
            /** @param list<string> $parts */
            function nested(array $parts): string { return isset($parts[0][0]) ? $parts[0][0] : ""; }
            function property(O $o): string { return $o->p !== "" ? $o->p[0] : ""; }
            function issetProperty(O $o): string { return isset($o->p[0]) ? $o->p[0] : ""; }
            /** @param non-empty-string $s */ function nonEmpty(string $s): string { return $s[0]; }
            /** @param non-empty-lowercase-string $s */ function nonEmptyLower(string $s): string { return $s[0]; }
            /** @param non-empty-literal-string $s */ function nonEmptyLiteral(string $s): string { return $s[0]; }
            /** @param numeric-string $s */ function numeric(string $s): string { return $s[0]; }
            /** @param class-string $s */ function className(string $s): string { return $s[0]; }
            /** @param class-string<O> $s */ function classNameOfO(string $s): string { return $s[0]; }
            /** @param trait-string $s */ function traitName(string $s): string { return $s[0]; }
            /** @param callable-string $s */ function callableName(string $s): string { return $s[0]; }
            /** @param "ab"|"cd" $s */ function literals(string $s): string { return $s[0]; }
            /**
             * @template T of non-empty-string
             * @param T $s
             */
            function template(string $s): string { return $s[0]; }
            function typeName(int $i, object $o): string { return gettype($i)[0] . get_debug_type($i)[0] . get_class($o)[0]; }
            function letter(string $s): string { return $s === "" ? "" : $s[0][0]; }
            function unknownOffset(string $s, int $i): string { return $s[$i]; }
            /** @param 0|int<2, max> $i */ function partlyUnknownOffset(string $s, int $i): string { return $s[$i]; }
            function unsetOffset(string $s): void { unset($s[0]); }
            function write(string $s): string { $s[0] = "a"; return $s; }'));
    }

    public function testEnsureStringOffsetsExistReadsAStringThatHoldsAnInt(): void
    {
        $this->assertSame(
            [
                3 => 'Possibly undefined string offset 1: $s of type string may be empty. Consider using isset beforehand.',
            ],
            $this->getStringOffsetIssues('<?php
                function read(string $s): string {
                    return $s["1"];
                }
                function checked(string $s): string {
                    return isset($s["1"]) ? $s["1"] : "";
                }
                /** @param decimal-int-string $offset */
                function unknownOffset(string $s, string $offset): string {
                    return $s[$offset];
                }'),
        );
    }

    public function testStringOffsetsAreNotCheckedByDefault(): void
    {
        $code = '<?php function f(string $s): string { return $s[0]; }';
        $xml = static fn(string $attribute): Config => Config::loadFromXML(
            (string) getcwd(),
            '<?xml version="1.0"?>
            <psalm ' . $attribute . '>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );

        $this->assertFalse($xml('')->ensure_string_offsets_exist);
        $this->assertTrue($xml('ensureStringOffsetsExist="true"')->ensure_string_offsets_exist);
        $this->assertSame([], $this->getStringOffsetIssues($code, false));
    }

    /**
     * @return array<int, string> the messages by line
     */
    private function getStringOffsetIssues(string $code, bool $ensure_string_offsets_exist = true): array
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->ensure_array_int_offsets_exist = true;
        $config->ensure_string_offsets_exist = $ensure_string_offsets_exist;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $messages = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'PossiblyUndefinedStringOffset') {
                $messages[$issue->line_from] = $issue->message;
            }
        }

        ksort($messages);

        return $messages;
    }

    public function testNoIssueWhenUsingArrayValuesOnNonEmptyArray(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @psalm-mutation-free
                 * @param string[][] $arr
                 */
                function foo(array $arr) : void {
                    if (count($arr) === 1 && count(array_values($arr)[0]) === 1) {}
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoIssueWhenUsingArrayValuesOnNonEmptyArrayCheckedWithSizeof(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param string[][] $arr
                 * @psalm-mutation-free
                 */
                function foo(array $arr) : void {
                    if (sizeof($arr) === 1 && sizeof(array_values($arr)[0]) === 1) {}
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoIssueAfterManyIssets(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @return mixed
                 * @psalm-pure
                 */
                function f(array $a) {
                    if (isset($a[1])
                        && is_array($a[1])
                        && isset($a[1][2])
                    ) {
                        return $a[1][2];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureListOffsetExistsNotEmpty(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<string> $arr */
                function takesList(array $arr) : void {
                    if ($arr) {
                        echo $arr[0];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureListOffsetExistsAfterArrayPop(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<string> $arr */
                function takesList(array $arr) : void {
                    if ($arr) {
                        echo $arr[0];
                        array_pop($arr);
                        echo $arr[0];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureOffsetExistsAfterArrayPush(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                $a = [1, 2, 3];
                array_push($a, 4);
                echo $a[3];',
        );
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureOffsetExistsAfterNestedIsset(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    public int $foo = 0;
                }

                /**
                 * @psalm-mutation-free
                 * @param array<string, A> $value
                 */
                function test(array $value): int
                {
                    return isset($value["a"]->foo) ? $value["a"]->foo : 0;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureStringOffsetExistsOnKeyedDestructuringOfGenericArray(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<string, int> $counts */
                function test(array $counts): void {
                    ["c" => $b] = $counts;
                    echo $b;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureIntOffsetExistsOnKeyedDestructuringOfGenericArray(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<int, int> $map */
                function test(array $map): void {
                    [3 => $d] = $map;
                    echo $d;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoEnsureStringOffsetExistsOnDynamicKeyedDestructuringOfGenericArray(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<string, int> $counts */
                function test(array $counts, string $k): void {
                    [$k => $b] = $counts;
                    echo $b;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoEnsureStringOffsetExistsOnSingleLiteralKeyNonEmptyArrayDestructuring(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param non-empty-array<"c", int> $counts */
                function test(array $counts): void {
                    ["c" => $b] = $counts;
                    echo $b;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoEnsureIntOffsetExistsOnStringKeyedArrayDestructuring(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<string, int> $counts */
                function test(array $counts): void {
                    [0 => $b] = $counts;
                    echo $b;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureListOffsetExistsAfterCountValueInRange(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<string> $arr */
                function takesList(array $arr) : void {
                    if (count($arr) >= 3) {
                        echo $arr[0];
                        echo $arr[1];
                        echo $arr[2];
                    }

                    if (count($arr) > 2) {
                        echo $arr[0];
                        echo $arr[1];
                        echo $arr[2];
                    }

                    if (count($arr) === 3) {
                        echo $arr[0];
                        echo $arr[1];
                        echo $arr[2];
                    }

                    if (3 === count($arr)) {
                        echo $arr[0];
                        echo $arr[1];
                        echo $arr[2];
                    }

                    if (3 <= count($arr)) {
                        echo $arr[0];
                        echo $arr[1];
                        echo $arr[2];
                    }

                    if (2 < count($arr)) {
                        echo $arr[0];
                        echo $arr[1];
                        echo $arr[2];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCountOnKeyedArrayInRange(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param non-empty-list<string> $list */
                function bar(array $list) : void {
                    if (rand(0, 1)) {
                        $list = ["a"];
                    }
                    if (count($list) > 1) {
                        echo $list[1];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCountOnKeyedArrayInRangeWithUpdate(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param non-empty-list<string> $list */
                function bar(array $list) : void {
                    if (rand(0, 1)) {
                        $list = ["a"];
                    }
                    if (count($list) > 1) {
                        if ($list[1][0] === "a") {
                            $list[1] = "foo";
                        }
                        echo $list[1];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCountOnKeyedArrayOutOfRange(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param non-empty-list<string> $list */
                function bar(array $list) : void {
                    if (rand(0, 1)) {
                        $list = ["a"];
                    }
                    if (count($list) > 1) {
                        echo $list[2];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureListOffsetExistsAfterCountValueOutOfRange(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<string> $arr */
                function takesList(array $arr) : void {
                    if (count($arr) >= 2) {
                        echo $arr[0];
                        echo $arr[1];
                        echo $arr[2];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEnsureListOffsetExistsAfterCountValueOutOfRangeSmallerThan(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<string> $arr */
                function takesList(array $arr) : void {
                    if (2 <= count($arr)) {
                        echo $arr[0];
                        echo $arr[1];
                        echo $arr[2];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDontWorryWhenUnionedWithPositiveInt(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param list<string> $a
                 * @param 0|positive-int $b
                 */
                function foo(array $a, int $b): void {
                    echo $a[$b];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAnIndexableObjectOrFalseOrNullReportsOnlyTheArrayAccessOnTheFalseOrNullPart(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function ao(ArrayObject|false $s): mixed { return $s[0]; }
                function dom(DOMNodeList|false $s): mixed { return $s[0]; }
                function aoIsset(ArrayObject|false $s): bool { return isset($s[0]); }
                function domIsset(DOMNodeList|false $s): bool { return isset($s[0]); }
                function aoWrite(ArrayAccess|false $s): void { $s[0] = 1; }
                function aoNull(ArrayObject|null $s): mixed { return $s[0]; }
                function domNull(DOMNodeList|null $s): mixed { return $s[0]; }
                function aoNullIsset(ArrayAccess|null $s): bool { return isset($s[0]); }
                function aoNullWrite(ArrayAccess|null $s): void { $s[0] = 1; }',
        );
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ' ' . $issue->type;
        }
        sort($issues);

        $this->assertSame(
            [
                '2 PossiblyInvalidArrayAccess',
                '3 PossiblyInvalidArrayAccess',
                '6 PossiblyInvalidArrayAssignment',
                '7 PossiblyNullArrayAccess',
                '8 PossiblyNullArrayAccess',
            ],
            $issues,
        );
    }

    public function testAWriteIntoTheNullPartOfAnIndexableObjectCallsNoOffsetMethodOnIt(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param ArrayObject<string, array<string, int>>|null $s */
                function nested(?ArrayObject $s): void { $s["a"]["b"] = 1; }
                /** @param ArrayObject<string, string>|null $s */
                function inPlace(?ArrayObject $s): void { $s["a"] .= "b"; }
                /** @param ArrayObject<int, int>|null $s */
                function append(?ArrayObject $s): void { $s[] = 1; }',
        );
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ' ' . $issue->type;
        }
        sort($issues);

        $this->assertSame(
            [
                '3 PossiblyNullArrayAssignment',
                '5 PossiblyNullArrayAccess',
                '5 PossiblyNullOperand',
            ],
            $issues,
        );
    }

    public function testAFalseOffsetIsReportedOnceAndOnlyWhenItIsTheOnlyProblem(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<int, string> $a */
                function onlyFalse(array $a): string { return $a[false]; }

                /** @param array{a: int, b: int} $s */
                function shape(array $s, string|false $k): int { return $s[$k]; }

                /** @param array<int, string> $a */
                function floatFalse(array $a, float|false $k): void { $a[$k] = "y"; }

                /** @param array<int, string> $a */
                function coalesceAssign(array $a, int|false $k): void { $a[$k] ??= "x"; }

                /** @param list<string> $l */
                function search(array $l): string { return $l[array_search("a", $l, false)]; }

                /** @param array<int, string> $a */
                function narrowed(array $a): string {
                    $k = array_search("a", $a, false);
                    if ($k !== false) {
                        return $a[$k];
                    }

                    return "";
                }

                function byRef(array &$x): void {}

                /** @param array<int, array> $a */
                function refArg(array $a, int|false $k): void { byRef($a[$k]); }

                /** @param array<int, int> $a */
                function incr(array $a, int|false $k): void { $a[$k]++; }

                /** @param array<int, int> $a */
                function plusEq(array $a, int|false $k): void { $a[$k] += 1; }

                /** @param array<string, array> $a */
                function refArgStrFalse(array $a, string|false $k): void { byRef($a[$k]); }

                /** @param array<int, string> $a */
                function readInLoop(array $a, int|false $k): void {
                    for ($i = 0; $i < 3; $i++) {
                        echo $a[$k];
                    }
                }

                /** @param array<int, string> $a */
                function writeInLoop(array $a, int|false $k): void {
                    while (rand(0, 1)) {
                        $a[$k] = "x";
                    }
                }

                /** @param array<int, int> $a */
                function incrInLoop(array $a, int|false $k): void {
                    foreach ([1, 2] as $_) {
                        $a[$k]++;
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if (str_contains($issue->message, 'Cannot access')) {
                $messages[] = $issue->line_from . ' ' . $issue->type . ': ' . $issue->message;
            }
        }

        $this->assertSame(
            [
                '3 InvalidArrayOffset: Cannot access value on variable $a using a false offset, expecting array-key',
                '6 PossiblyInvalidArrayOffset: Cannot access value on variable $s using a false|string offset $k, '
                    . 'expecting \'a\'|\'b\'',
                '9 InvalidArrayOffset: Cannot access value on variable $a using a false|float offset $k, '
                    . 'expecting array-key',
                '12 PossiblyInvalidArrayOffset: Cannot access value on variable $a using possibly false offset '
                    . '$k of type false|int, which is 0',
                '15 PossiblyInvalidArrayOffset: Cannot access value on variable $l using possibly false offset '
                    . 'array_search(\'a\', $l, false) of type false|int<0, max>, which is 0',
                '30 PossiblyInvalidArrayOffset: Cannot access value on variable $a using possibly false offset '
                    . '$k of type false|int, which is 0',
                '33 PossiblyInvalidArrayOffset: Cannot access value on variable $a using possibly false offset '
                    . '$k of type false|int, which is 0',
                '36 PossiblyInvalidArrayOffset: Cannot access value on variable $a using possibly false offset '
                    . '$k of type false|int, which is 0',
                '39 PossiblyInvalidArrayOffset: Cannot access value on variable $a using a false|string offset $k, '
                    . 'expecting string',
                '44 PossiblyInvalidArrayOffset: Cannot access value on variable $a using possibly false offset '
                    . '$k of type false|int, which is 0',
                '51 PossiblyInvalidArrayOffset: Cannot access value on variable $a using possibly false offset '
                    . '$k of type false|int, which is 0',
                '58 PossiblyInvalidArrayOffset: Cannot access value on variable $a using possibly false offset '
                    . '$k of type false|int, which is 0',
            ],
            $messages,
        );
    }

    public function testAScalarOffsetIsPossiblyInvalid(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<int, string> $items */
                function read(array $items, mixed $key): string {
                    if (!is_scalar($key)) {
                        return "";
                    }

                    return $items[$key];
                }

                /** @param array<int, string> $items */
                function write(array $items, mixed $key): array {
                    if (!is_scalar($key)) {
                        return [];
                    }

                    $items[$key] = "x";

                    return $items;
                }

                /** @return array<array-key, int> */
                function literal(mixed $key): array {
                    if (!is_scalar($key)) {
                        return [];
                    }

                    return [$key => 1];
                }

                /** @param array<int, string> $items */
                function inIsset(array $items, mixed $key): string {
                    if (!is_scalar($key)) {
                        return "";
                    }

                    return $items[$key] ?? "";
                }

                /** @param array<int, string> $items */
                function fromBool(array $items, bool $key): string {
                    return $items[$key];
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $messages[] = $issue->line_from . ' ' . $issue->type . ': ' . $issue->message;
        }

        self::assertSame(
            [
                '8 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a scalar offset $key, '
                    . 'expecting array-key',
                '17 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a scalar offset $key, '
                    . 'expecting array-key',
                '28 PossiblyInvalidArrayOffset: Cannot create offset of type scalar, expecting array-key',
                '42 InvalidArrayOffset: Cannot access value on variable $items using a bool offset $key, '
                    . 'expecting array-key',
            ],
            $messages,
        );
    }

    public function testAScalarOffsetOfATemplateOrOnANullableArray(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @template K of scalar
                 * @param array<int, string> $items
                 * @param K $key
                 * @return array<array-key, mixed>
                 */
                function ofATemplate(array $items, $key): array {
                    echo $items[$key];
                    $items[$key] = "x";
                    return [$key => 1];
                }

                /**
                 * @param ?array<int, string> $items
                 * @param scalar $key
                 */
                function onANullableArray(?array $items, $key): array {
                    $items[$key] = "x";
                    return $items;
                }

                /**
                 * @param array<"name", int> $a
                 * @param empty-scalar $key
                 */
                function emptyScalarForATruthyKey(array $a, $key): int {
                    return $a[$key];
                }

                /**
                 * @template T of array<string, scalar>
                 * @param T $t
                 * @param value-of<T> $key
                 * @param array<int, string> $items
                 * @return array<array-key, mixed>
                 */
                function valueOf(array $t, $key, array $items): array {
                    echo $items[$key];
                    $items[$key] = "x";
                    return [$key => 1];
                }

                /**
                 * @template T of array<string, scalar>
                 * @template K of key-of<T>
                 * @param T $t
                 * @param K $i
                 * @param array<int, string> $items
                 * @return array<array-key, mixed>
                 */
                function indexedAccess(array $t, $i, array $items): array {
                    $key = $t[$i];
                    echo $items[$key];
                    $items[$key] = "x";
                    return [$key => 1];
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $messages[] = $issue->line_from . ' ' . $issue->type . ': ' . $issue->message;
        }

        self::assertSame(
            [
                '9 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a K:fn-ofatemplate as '
                    . 'scalar offset $key, expecting array-key',
                '10 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a K:fn-ofatemplate as '
                    . 'scalar offset $key, expecting array-key',
                '11 PossiblyInvalidArrayOffset: Cannot create offset of type K:fn-ofatemplate as scalar, expecting '
                    . 'array-key',
                '19 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a scalar offset $key, '
                    . 'expecting array-key',
                '28 InvalidArrayOffset: Cannot access value on variable $a using a empty-scalar offset $key, '
                    . 'expecting array-key',
                '39 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a value-of<T:fn-valueof '
                    . 'as array<string, scalar>> offset $key, expecting array-key',
                '40 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a value-of<T:fn-valueof '
                    . 'as array<string, scalar>> offset $key, expecting array-key',
                '41 PossiblyInvalidArrayOffset: Cannot create offset of type value-of<T:fn-valueof as '
                    . 'array<string, scalar>>, expecting array-key',
                '54 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a T[K] offset $key, '
                    . 'expecting array-key',
                '55 PossiblyInvalidArrayOffset: Cannot access value on variable $items using a T[K] offset $key, '
                    . 'expecting array-key',
                '56 PossiblyInvalidArrayOffset: Cannot create offset of type T[K], expecting array-key',
            ],
            $messages,
        );
    }

    public function testAnOffsetReadAndWrittenIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<string, int> $a */
                function incr(array $a, mixed $k): void { $a[$k]++; }

                /** @param array<string, int> $a */
                function plusEq(array $a, mixed $k): void { $a[$k] += 1; }

                function byRef(?int &$i): void { $i = 1; }

                /** @param array<string, int> $a */
                function refArg(array $a, mixed $k): void { byRef($a[$k]); }

                /** @param array<string, int> $a */
                function invalid(array $a, stdClass $k): void { $a[$k]++; }

                /** @param array<string, int> $a */
                function possiblyInvalid(array $a, stdClass|string $k): void { $a[$k] += 1; }

                /** @param array<string, array<string, int>> $a */
                function nested(array $a, mixed $k, mixed $j): void { $a[$k][$j]++; }

                /** @param array<string, int> $a */
                function incrInLoop(array $a, mixed $k): void {
                    foreach ([1, 2] as $_) {
                        $a[$k]++;
                    }
                }

                /** @param array<string, int> $a */
                function coalesceAssign(array $a, stdClass|string $k): void { $a[$k] ??= 1; }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if (str_contains($issue->message, 'Cannot access')) {
                $messages[] = $issue->line_from . ' ' . $issue->type . ': ' . $issue->message;
            }
        }

        $this->assertSame(
            [
                '3 MixedArrayOffset: Cannot access value on variable $a using mixed offset $k',
                '6 MixedArrayOffset: Cannot access value on variable $a using mixed offset $k',
                '11 MixedArrayOffset: Cannot access value on variable $a using mixed offset $k',
                '14 InvalidArrayOffset: Cannot access value on variable $a using a stdClass offset $k, '
                    . 'expecting array-key',
                '17 PossiblyInvalidArrayOffset: Cannot access value on variable $a using a stdClass|string offset $k, '
                    . 'expecting string',
                '20 MixedArrayOffset: Cannot access value on variable $a using mixed offset $k',
                '20 MixedArrayOffset: Cannot access value on variable $a[$k] using mixed offset $j',
                '25 MixedArrayOffset: Cannot access value on variable $a using mixed offset $k',
                '30 PossiblyInvalidArrayOffset: Cannot access value on variable $a using a stdClass|string offset $k, '
                    . 'expecting array-key',
            ],
            $messages,
        );
    }

    public function testAnOffsetThatMayBeAKeyOfAShapeIsPossiblyInvalid(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array{debug?: string, ...<non-empty-string, string>} $a */
                function unsealed(array $a, string $k): string { return $a[$k]; }

                /**
                 * @param array{debug?: string, ...<non-empty-string, string>} $a
                 * @param string|false $k
                 */
                function possiblyFalse(array $a, $k): string { return $a[$k]; }

                /** @param array{debug: int, ...<lowercase-string, int>} $a */
                function increment(array $a, string $k): void { $a[$k]++; }

                /**
                 * @param array{a: string, b: string} $a
                 * @param int|string $k
                 */
                function sealed(array $a, $k): string { return $a[$k]; }

                /**
                 * @param array{string, string} $a
                 * @param int|float $k
                 */
                function intKeys(array $a, $k): string { return $a[$k]; }

                /**
                 * @template T of string
                 * @param array{debug?: string, ...<non-empty-string, string>} $a
                 * @param T $k
                 */
                function template(array $a, string $k): string { return $a[$k]; }

                /** @param array{debug?: string, ...<non-empty-string, string>} $a */
                function neverAKey(array $a, int $k): void { echo $a[$k]; }

                /** @param array{a: string, b: string} $a */
                function neverAKeyOfASealedShape(array $a, int $k): void { echo $a[$k]; }

                /** @param array{debug?: string, ...<non-empty-string, string>} $a */
                function checked(array $a, string $k): string { return $a[$k] ?? ""; }

                /**
                 * @param array{a: string, b: string} $a
                 * @param int|"a" $k
                 */
                function issetSealed(array $a, $k): bool { return isset($a[$k]); }

                /**
                 * @param array{a: string, b: string} $a
                 * @param int|"a" $k
                 */
                function coalesceSealed(array $a, $k): ?string { return $a[$k] ?? null; }

                /** @param array{debug?: string, ...<non-empty-string, string>} $a */
                function unsetOffset(array $a, string $k): void { unset($a[$k], $_ENV[$k], $_SERVER[$k]); }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $messages[] = $issue->line_from . ' ' . $issue->type . ': ' . $issue->message;
        }

        $cannot_access = 'Cannot access value on variable $a using a ';

        $this->assertSame(
            [
                '3 PossiblyInvalidArrayOffset: ' . $cannot_access . 'string offset $k, expecting non-empty-string',
                '9 PossiblyInvalidArrayOffset: ' . $cannot_access . 'false|string offset $k, expecting non-empty-string',
                '12 PossiblyInvalidArrayOffset: ' . $cannot_access . 'string offset $k, expecting lowercase-string',
                '18 PossiblyInvalidArrayOffset: ' . $cannot_access . 'int|string offset $k, expecting \'a\'|\'b\'',
                '24 PossiblyInvalidArrayOffset: ' . $cannot_access . 'float|int offset $k, expecting int<0, 1>',
                '31 PossiblyInvalidArrayOffset: ' . $cannot_access
                    . 'T:fn-template as string offset $k, expecting non-empty-string',
                '34 InvalidArrayOffset: ' . $cannot_access . 'int offset $k, expecting non-empty-string',
                '34 MixedArgument: Argument 1 of echo cannot be mixed, expecting string',
                '37 InvalidArrayOffset: ' . $cannot_access . 'int offset $k, expecting \'a\'|\'b\'',
                '37 MixedArgument: Argument 1 of echo cannot be mixed, expecting string',
            ],
            $messages,
        );
    }

    public function testAnOffsetThatMayBeOneOfALiteralStringIsPossiblyInvalid(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function anyInt(int $i): string { $s = "ab"; return $s[$i]; }

                /** @param int<1, max> $i */
                function atLeastOne(int $i): string { $s = "ab"; return $s[$i]; }

                /** @param 0|5 $i */
                function union(int $i): string { $s = "ab"; return $s[$i]; }

                /** @param int|false $i */
                function possiblyFalse($i): string { $s = "ab"; return $s[$i]; }

                /**
                 * @template T of int
                 * @param T $i
                 */
                function template(int $i): string { $s = "ab"; return $s[$i]; }

                function singleLetter(string $s, int $i): string { return $s[0][$i]; }

                /** @param int<-3, max> $i */
                function write(int $i): string { $s = "ab"; $s[$i] = "x"; return $s; }

                /** @param int<2, max> $i */
                function pastTheEnd(int $i): void { $s = "ab"; echo $s[$i]; }

                /** @param int<min, -3> $i */
                function beforeTheStart(int $i): void { $s = "ab"; echo $s[$i]; }

                /** @param 2|5 $i */
                function unionPastTheEnd(int $i): void { $s = "ab"; echo $s[$i]; }

                function emptyString(int $i): void { $s = ""; echo $s[$i]; }

                function notAnInt(float $i): void { $s = "ab"; echo $s[$i]; }

                function mixedOffset(mixed $i): void { $s = "ab"; echo $s[$i]; }

                /** @param int<-2, 1> $i */
                function inside(int $i): string { $s = "ab"; return $s[$i]; }

                function coalesce(int $i): ?string { $s = "ab"; return $s[$i] ?? null; }

                function checked(int $i): bool { $s = "ab"; return isset($s[$i]); }

                function longerStringLast(bool $b): string { $s = $b ? "ab" : "abcd"; return $s[3]; }

                function longerStringFirst(bool $b): string { $s = $b ? "abcd" : "ab"; return $s[3]; }

                function maybeEmpty(bool $b, int $i): string { $s = $b ? "" : "ab"; return $s[$i]; }

                /** @param array-key $i */
                function arrayKey(string $s, $i): string { return $s[$i]; }

                function mixedOffsetOfAnyString(string $s, mixed $i): string { return $s[$i]; }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $messages[] = $issue->line_from . ' ' . $issue->type . ': ' . $issue->message;
        }

        $cannot_access = 'Cannot access value on variable $s using ';
        $expecting = ' offset $i, expecting -2|-1|0|1';
        $mixed_argument = 'MixedArgument: Argument 1 of echo cannot be mixed, expecting string';

        $this->assertSame(
            [
                '2 PossiblyInvalidArrayOffset: ' . $cannot_access . 'a int' . $expecting,
                '5 PossiblyInvalidArrayOffset: ' . $cannot_access . 'a int<1, max>' . $expecting,
                '8 PossiblyInvalidArrayOffset: ' . $cannot_access
                    . "offset \$i of value '0|5', expecting -2|-1|0|1",
                '11 PossiblyInvalidArrayOffset: ' . $cannot_access . 'a false|int' . $expecting,
                '17 PossiblyInvalidArrayOffset: ' . $cannot_access . 'a T:fn-template as int' . $expecting,
                '19 PossiblyInvalidArrayOffset: Cannot access value on variable $s[0] using a int offset $i, '
                    . 'expecting 0',
                '22 PossiblyInvalidArrayOffset: Cannot access value on variable $s using a int<-3, max> offset $i, '
                    . 'expecting int<-2, max>',
                '25 InvalidArrayOffset: ' . $cannot_access . 'a int<2, max>' . $expecting,
                '25 ' . $mixed_argument,
                '28 InvalidArrayOffset: ' . $cannot_access . 'a int<min, -3>' . $expecting,
                '28 ' . $mixed_argument,
                '31 InvalidArrayOffset: ' . $cannot_access . "offset \$i of value '2|5', expecting -2|-1|0|1",
                '31 ' . $mixed_argument,
                '33 InvalidArrayOffset: ' . $cannot_access . 'a int offset $i, expecting never',
                '33 ' . $mixed_argument,
                '35 InvalidArrayOffset: ' . $cannot_access . 'a float' . $expecting,
                '35 ' . $mixed_argument,
                '37 MixedArrayOffset: ' . $cannot_access . 'mixed offset $i',
                '46 PossiblyInvalidArrayOffset: ' . $cannot_access . "offset value of '3', expecting -2|-1|0|1",
                '48 PossiblyInvalidArrayOffset: ' . $cannot_access . "offset value of '3', expecting -2|-1|0|1",
                '50 PossiblyInvalidArrayOffset: ' . $cannot_access . 'a int offset $i, expecting never',
                '53 PossiblyInvalidArrayOffset: ' . $cannot_access . 'a array-key offset $i, expecting int',
                '55 MixedArrayOffset: ' . $cannot_access . 'mixed offset $i',
            ],
            $messages,
        );
    }

    public function testMessagesNameAnArrayWithoutVariable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return array{11: string} */
                function shape(): array { return [11 => "foo"]; }
                /** @return ?array<string, string> */
                function nullableArr() { return []; }
                function mixedVal(): mixed { return 1; }
                function plainInt(): int { return 1; }
                /** @return array<string, string>|false */
                function falsable() { return []; }
                /** @return array{} */
                function emptyArr(): array { return []; }

                function t(?string $n, mixed $m): void {
                    shape()[null];
                    shape()[$n];
                    shape()["a"];
                    shape()[$m];
                    nullableArr()["a"];
                    mixedVal()["a"];
                    plainInt()["a"];
                    falsable()["a"];
                    emptyArr()["a"];
                    shape()[1.5];
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if (str_contains($issue->message, 'Cannot access')) {
                $messages[$issue->type][] = $issue->message;
            }
        }

        ksort($messages);
        $this->assertSame([], array_filter(
            array_merge(...array_values($messages)),
            static fn(string $message): bool => !str_contains($message, '(expression)'),
        ));
        $this->assertSame(
            [
                'EmptyArrayAccess',
                'InvalidArrayAccess',
                'InvalidArrayOffset',
                'MixedArrayOffset',
                'NullArrayOffset',
                'PossiblyInvalidArrayAccess',
                'PossiblyNullArrayAccess',
                'PossiblyNullArrayOffset',
            ],
            array_keys($messages),
        );
    }

    public function testOffsetOfATypeThatMayHaveNoOffsets(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function read(string|false $s): string { return $s[0]; }
                function readInt(string|int $s): string { return $s[0]; }
                function write(string|false $s): string|false { $s[0] = "a"; return $s; }
                function inIsset(string|false $s): bool { return isset($s[0]); }
                function coalesce(string|false $s): string { return $s[0] ?? ""; }
                function noOffsets(int|false $s): void { echo $s[0]; }
                /**
                 * @template T of list<string>|string
                 * @param T|false $s
                 */
                function template($s): string { return $s[0]; }
                /**
                 * @template T of list<string>|string
                 * @param T|false $s
                 */
                function templateWrite($s): void { $s[0] = "a"; echo is_string($s) ? $s : ""; }
                /**
                 * @template T of int|float
                 * @param T|false $s
                 */
                function templateNoOffsets($s): void { echo $s[0]; }
                /**
                 * @template T
                 * @param T|false $s
                 */
                function templateOfMixed($s): void { $s[0]; }
                function xml(SimpleXMLElement|false $s): ?SimpleXMLElement { return $s[0]; }
                function xmlWrite(SimpleXMLElement|false $s): void { $s[0] = "a"; }
                function xmlIsset(SimpleXMLElement|false $s): bool { return isset($s[0]); }
                function dom(DOMNodeList|false $s): mixed { return $s[0]; }
                function objectIsset(string|object $s): bool { return isset($s[0]); }
            ',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ' ' . $issue->type . ' ' . $issue->message;
        }

        $read = 'ArrayAccess Cannot access array value on non-array variable $s of type ';
        $write = 'ArrayAssignment Cannot access array value on non-array variable $s of type ';
        self::assertSame(
            [
                '2 PossiblyInvalid' . $read . 'false',
                '3 PossiblyInvalid' . $read . 'int',
                '4 PossiblyInvalid' . $write . 'false',
                '7 Invalid' . $read . 'false',
                '7 MixedArgument Argument 1 of echo cannot be mixed, expecting string',
                '12 PossiblyInvalid' . $read . 'false',
                '17 PossiblyInvalid' . $write . 'false',
                '22 Invalid' . $read . 'int',
                '22 MixedArgument Argument 1 of echo cannot be mixed, expecting string',
                '27 MixedArrayAccess Cannot access array value on mixed variable $s',
                '27 PossiblyInvalid' . $read . 'false',
                '28 PossiblyInvalid' . $read . 'false',
                '29 PossiblyInvalid' . $write . 'false',
                '31 PossiblyInvalid' . $read . 'false',
                '32 PossiblyInvalid' . $read . 'object',
            ],
            $issues,
        );
    }

    public function testOffsetOfANullableArrayIsReportedWhereItIsFirstRead(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<string, string>|null $a */
                function truthy(?array $a): void {
                    if ($a["k"] && strlen($a["k"]) > 1) { echo 1; }
                }

                /** @param array<string, string|null>|null $a */
                function notNull(?array $a): void {
                    if ($a["k"] !== null && strlen($a["k"]) > 1) { echo 1; }
                }

                /** @param array<string, list<string>|int>|null $a */
                function isArr(?array $a): void {
                    if (is_array($a["k"]) && count($a["k"]) > 0) { echo 1; }
                }

                /** @param array<string, list<string>>|null $lists */
                function unguarded(?array $lists): void {
                    if (isset($lists["codes"]) && is_array($lists["codes"])) { echo 1; }
                    if (is_array($lists["codes"])) { echo 2; }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'PossiblyNullArrayAccess') {
                $lines[] = $issue->line_from;
            }
        }

        $this->assertSame([4, 9, 14, 20], $lines);
    }

    public function testRepeatedReadOfAnOffsetOfANullableArrayIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<string>|null $m */
                function repeated(?array $m): void {
                    echo $m[0];
                    echo $m[0];
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'PossiblyNullArrayAccess') {
                $lines[] = $issue->line_from;
            }
        }

        $this->assertSame([4], $lines);
    }

    public function testALoopThatDoesNotAssignTheArrayKeepsTheDeduplicationOfItsNull(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /** @return list<int>|null */
                function get(): ?array {
                    return null;
                }

                /** @param list<int> $xs */
                function loopWithoutAssignment(array $xs): void {
                    $m = get();
                    echo $m[0]; // issue
                    foreach ($xs as $x) {
                        echo $x;
                    }
                    echo $m[0];
                }

                /** @param list<int> $xs */
                function loopAssigningAnotherVariable(array $xs): void {
                    $m = get();
                    echo $m[0]; // issue
                    while ($xs) {
                        $other = array_pop($xs);
                    }
                    echo $m[0];
                }

                /** @param list<int> $xs */
                function loopAssigningTheArray(array $xs): void {
                    $m = get();
                    echo $m[0]; // issue
                    foreach ($xs as $x) {
                        $m = get();
                    }
                    echo $m[0]; // issue
                }',
        );
    }

    public function testAnAssignmentOfTheArrayInASwitchCaseEndsTheDeduplicationOfItsNull(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function assignedInACase(?array $m, ?array $n, int $k): void {
                    echo $m[0]; // issue
                    switch ($k) {
                        case 1:
                            $m = $n;
                            break;
                        default:
                    }
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function assignedInTheDefaultOnly(?array $m, ?array $n, int $k): void {
                    echo $m[0]; // issue
                    switch ($k) {
                        case 1:
                            echo 1;
                            break;
                        default:
                            $m = $n;
                    }
                    echo $m[0]; // issue
                }

                /** @param list<string>|null $m */
                function notAssignedInTheSwitch(?array $m, int $k): void {
                    echo $m[0]; // issue
                    switch ($k) {
                        case 1:
                            echo 1;
                            break;
                        default:
                    }
                    echo $m[0];
                }',
        );
    }

    public function testAnAssignmentOfTheArrayInACatchEndsTheDeduplicationOfItsNull(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function assignedInACatch(?array $m, ?array $n): void {
                    echo $m[0]; // issue
                    try {
                        echo 1;
                    } catch (Exception $e) {
                        $m = $n;
                    }
                    echo $m[0]; // issue
                }

                /** @param list<string>|null $m */
                function notAssignedInTheCatch(?array $m): void {
                    echo $m[0]; // issue
                    try {
                        echo 1;
                    } catch (Exception $e) {
                        echo 2;
                    }
                    echo $m[0];
                }',
        );
    }

    public function testAnAssignmentOfTheArrayInATernaryOrMatchEndsTheDeduplicationOfItsNull(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function assignedInATernary(?array $m, ?array $n): void {
                    echo $m[0]; // issue
                    $x = rand(0, 1) ? ($m = $n) : null;
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function assignedInAMatchArm(?array $m, ?array $n, int $k): void {
                    echo $m[0]; // issue
                    $x = match ($k) {
                        1 => ($m = $n),
                        default => null,
                    };
                    echo $m[0]; // issue
                }

                /** @param list<string>|null $m */
                function notAssignedInTheTernary(?array $m): void {
                    echo $m[0]; // issue
                    $x = rand(0, 1) ? 1 : 2;
                    echo $m[0];
                }',
            '8.1',
        );
    }

    public function testAnAssignmentNestedInABranchOfAnIfOrALoopEndsTheDeduplicationOfItsNull(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 * @param list<int> $xs
                 */
                function switchInALoop(?array $m, ?array $n, array $xs): void {
                    echo $m[0]; // issue
                    foreach ($xs as $k) { switch ($k) { case 1: $m = $n; break; default: } }
                    if (isset($m[0]) && is_string($m[0])) { echo 1; }
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function switchInAnIf(?array $m, ?array $n, int $k): void {
                    echo $m[0]; // issue
                    if (rand(0, 1)) { switch ($k) { case 1: $m = $n; break; default: } }
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function ternaryInAnIf(?array $m, ?array $n): void {
                    echo $m[0]; // issue
                    if (rand(0, 1)) { $x = rand(0, 1) ? ($m = $n) : null; }
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 * @param list<int> $xs
                 */
                function loopInAnIf(?array $m, ?array $n, array $xs): void {
                    echo $m[0]; // issue
                    if (rand(0, 1)) { foreach ($xs as $_) { $m = $n; } }
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 * @param list<int> $xs
                 */
                function catchInALoop(?array $m, ?array $n, array $xs): void {
                    echo $m[0]; // issue
                    foreach ($xs as $_) { try { echo 1; } catch (Exception $e) { $m = $n; } }
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 * @param list<int> $xs
                 */
                function assignedBeforeABreak(?array $m, ?array $n, array $xs): void {
                    echo $m[0]; // issue
                    foreach ($xs as $_) { if (rand(0, 1)) { $m = $n; break; } }
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function ifInAFinally(?array $m, ?array $n): void {
                    echo $m[0]; // issue
                    try { echo 1; } finally { if (rand(0, 1)) { $m = $n; } }
                    echo $m[0]; // issue
                }

                /**
                 * @param list<string>|null $m
                 * @param list<int> $xs
                 */
                function notAssignedInTheNestedBranches(?array $m, array $xs, int $k): void {
                    echo $m[0]; // issue
                    foreach ($xs as $_) { switch ($k) { case 1: echo 1; break; default: } }
                    if (rand(0, 1)) { $x = rand(0, 1) ? 1 : 2; }
                    echo $m[0];
                }',
        );
    }

    public function testAReadInTheAndConditionOfATernaryIsKeptAfterTheTernary(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /** @param array{generation: array{expression: string|null, type: string}|null}|null $column */
                function g(?array $column): void {
                    $a = ! is_null($column["generation"]) && $column["generation"]["type"] === "v" ? 1 : null; // issue
                    $b = ! is_null($column["generation"]) ? 1 : null;
                    echo $a, $b;
                }',
        );
    }

    public function testABreakThatOnlyLeavesASwitchKeepsTheReadAtTheEndOfTheLoopBody(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 * @param list<int> $xs
                 */
                function f(?array $m, ?array $n, array $xs, int $k): void {
                    echo $m[0]; // issue
                    foreach ($xs as $_) {
                        switch ($k) { case 1: $m = $n; break; default: }
                        echo $m[0]; // issue
                    }
                    echo $m[0];
                }

                /**
                 * @param list<string>|null $m
                 * @param list<int> $xs
                 */
                function continueInASwitch(?array $m, array $xs, int $k): void {
                    foreach ($xs as $_) {
                        switch ($k) { case 1: continue; default: }
                        echo $m[0]; // issue
                    }
                    echo $m[0]; // issue
                }',
        );
    }

    public function testAReadInTheOrConditionOfAnIfOrATernaryIsKeptAfterIt(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /** @param array{g: array{t: string}|null}|null $c */
                function inAnIf(?array $c): void {
                    if (is_null($c["g"]) || $c["g"]["t"] === "v") { echo 1; } // issue
                    echo $c["g"] === null ? 1 : 2;
                }

                /** @param array{g: array{t: string}|null}|null $c */
                function inATernary(?array $c): void {
                    $a = is_null($c["g"]) || $c["g"]["t"] === "v" ? 1 : null; // issue
                    echo $c["g"] === null ? 1 : 2;
                    echo $a;
                }

                /** @param array{g: array{t: string}|null}|null $c */
                function withFiveOperands(?array $c, bool $a, bool $b, bool $d): void {
                    if (is_null($c["g"]) || $a || $b || $d || $c["g"]["t"] === "v") { echo 1; } // issue
                    echo $c["g"] === null ? 1 : 2;
                }

                /** @param array{g: array{t: string}|null}|null $c */
                function onTheRight(?array $c, bool $b): void {
                    if ($b || $c["g"] === null) { echo 1; } // issue
                    echo $c["g"] === null ? 1 : 2; // issue
                }',
        );
    }

    public function testAnOffsetReadInEveryBranchIsReadAfterTheMerge(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /** @param list<string>|null $m */
                function ifElse(?array $m, int $k): void {
                    if ($k > 0) {
                        echo $m[0]; // issue
                    } else {
                        echo $m[0]; // issue
                    }
                    echo $m[0];
                }

                /** @param list<string>|null $m */
                function ifElseifElse(?array $m, int $k): void {
                    if ($k > 0) {
                        echo $m[0]; // issue
                    } elseif ($k < 0) {
                        echo $m[0]; // issue
                    } else {
                        echo $m[0]; // issue
                    }
                    echo $m[0];
                }

                /** @param list<string>|null $m */
                function ifWithoutElse(?array $m, int $k): void {
                    if ($k > 0) { echo $m[0]; } // issue
                    echo $m[0]; // issue
                }

                /** @param list<string>|null $m */
                function switchWithADefault(?array $m, int $k): void {
                    switch ($k) {
                        case 1: echo $m[0]; break; // issue
                        default: echo $m[0]; // issue
                    }
                    echo $m[0];
                }

                /** @param list<string>|null $m */
                function switchWithoutADefault(?array $m, int $k): void {
                    switch ($k) {
                        case 1: echo $m[0]; break; // issue
                        case 2: echo $m[0]; break; // issue
                    }
                    echo $m[0]; // issue
                }

                /** @param list<string>|null $m */
                function breakBeforeTheRead(?array $m, int $k): void {
                    switch ($k) {
                        case 1:
                            if (rand(0, 1)) { break; }
                            echo $m[0]; // issue
                            break;
                        default: echo $m[0]; // issue
                    }
                    echo $m[0]; // issue
                }',
        );
    }

    public function testALoopThatChangesTheTypeOfTheArrayKeepsTheReadItDoesAfterTheAssignment(): void
    {
        $this->assertPossiblyNullArrayAccessLines(
            '<?php
                /**
                 * @param list<string>|null $m
                 * @param list<int> $xs
                 */
                function switchInTheBody(?array $m, array $xs, int $k): void {
                    echo $m[0]; // issue
                    foreach ($xs as $_) {
                        switch ($k) {
                            case 1:
                                $m = ["x"];
                                break;
                            default:
                        }
                        echo $m[0]; // issue
                    }
                    echo $m[0];
                }

                /**
                 * @param list<string>|null $m
                 * @param list<int> $xs
                 */
                function assignedAtTheEndOfTheBody(?array $m, array $xs): void {
                    echo $m[0]; // issue
                    foreach ($xs as $_) {
                        $m = ["x"];
                    }
                    echo $m[0]; // issue
                }',
            '8.1',
        );
    }

    /**
     * Asserts that PossiblyNullArrayAccess is reported on the lines of the code marked `// issue`, and nowhere else
     */
    private function assertPossiblyNullArrayAccessLines(string $code, string $php_version = '8.1'): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $expected = [];
        foreach (explode("\n", $code) as $index => $line) {
            if (str_contains($line, '// issue')) {
                $expected[] = $index + 1;
            }
        }

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'PossiblyNullArrayAccess') {
                $lines[] = $issue->line_from;
            }
        }

        $this->assertSame($expected, $lines);
    }

    public function testOffsetOfANullableArrayIsReportedAgainAfterTheArrayChanged(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function branch(?array $m, ?array $n): void {
                    echo $m[0];
                    if (rand(0, 1)) { $m = $n; }
                    if (isset($m[0]) && is_string($m[0])) { echo 1; }
                    echo $m[0];
                }

                final class P {
                    /** @var list<string>|null */
                    public ?array $d = null;
                    public function mutate(): void { $this->d = null; }
                    public function f(): void {
                        echo $this->d[0];
                        $this->mutate();
                        if (isset($this->d[0]) && is_string($this->d[0])) { echo 1; }
                        echo $this->d[0];
                    }
                }

                /** @param list<string>|null $m */
                function loop(?array $m): void {
                    echo $m[0];
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) { $m = null; }
                    }
                    if (isset($m[0]) && is_string($m[0])) { echo 1; }
                    echo $m[0];
                }

                /** @param list<string>|null $m */
                function unchangedByTheBranch(?array $m): void {
                    echo $m[0];
                    if (rand(0, 1)) { echo 2; }
                    echo $m[0];
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'PossiblyNullArrayAccess') {
                $lines[] = $issue->line_from;
            }
        }

        sort($lines);

        $this->assertSame([7, 10, 18, 21, 27, 32, 37], $lines);
    }

    public function testTheFlagOfAReadOffsetFollowsTheFlowOfTheBranches(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function f(?array $m, ?array $n): void {
                    echo $m[0];
                    if (rand(0, 1)) { $m = $n; } else { echo $m[0]; }
                }

                /**
                 * @param list<string>|null $m
                 * @param list<string>|null $n
                 */
                function g(?array $m, ?array $n): void {
                    echo $m[0];
                    if (rand(0, 1)) { $m = $n; return; }
                    echo $m[0];
                }

                final class G {
                    /** @var list<string>|null */
                    public ?array $p = null;
                    public int $n = 0;
                    public function wrap(): void { $this->n++; }
                    public function f(): void {
                        echo $this->p[0];
                        $this->wrap();
                        echo $this->p[0];
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'PossiblyNullArrayAccess') {
                $lines[] = $issue->line_from;
            }
        }

        sort($lines);

        // each offset is reported where it is first read: the branch that assigns `$m` and returns does not end the
        // flag after the if, a call that only writes `$this->n` does not end it for `$this->p`
        $this->assertSame([7, 16, 27], $lines);
    }

    public function testAnAssertionDoesNotEndTheDeduplicationOfTheNullOfAnArray(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<string, string|int>|null $b */
                function asserted(?array $b): void {
                    echo $b["a"];
                    if (is_string($b["c"])) { echo 1; }
                    echo $b["a"];
                }

                final class S {
                    /** @var list<string>|null */
                    public static ?array $d = null;
                    public function f(): void {
                        echo self::$d[0];
                        echo self::$d[0];
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'PossiblyNullArrayAccess') {
                $lines[] = $issue->line_from;
            }
        }

        sort($lines);

        // `$b["a"]` and `self::$d[0]` are reported where they are first read, `$b["c"]` where it is read
        $this->assertSame([4, 5, 13], $lines);
    }

    /**
     * With data flow tracked, the branches of the check redefine the list, and their merge gives its first item a
     * type that is not from the docblock, unlike its other items.
     */
    public function testListOffsetAfterIssetCheckWithTaintAnalysis(): void
    {
        $this->project_analyzer->trackTaintedInputs();
        $this->testValidCode(
            '<?php
                /**
                 * @param list<mixed> $l
                 * @return mixed
                 */
                function f(array $l) {
                    if (isset($l[0])) {}
                    return $l[0];
                }',
        );
    }

    public function testListOffsetFromVariableAfterIssetCheckWithTaintAnalysis(): void
    {
        $this->project_analyzer->trackTaintedInputs();
        $this->testValidCode(
            '<?php
                /**
                 * @param list<mixed> $l
                 * @return mixed
                 */
                function g(array $l) {
                    if (isset($l[0])) {}
                    $i = 0;
                    return $l[$i];
                }',
        );
    }

    public function testListOffsetAfterAssignmentInABranchWithTaintAnalysis(): void
    {
        $this->project_analyzer->trackTaintedInputs();
        $this->testValidCode(
            '<?php
                /**
                 * @param list<string> $l
                 * @param string $s
                 */
                function g(array $l, $s): string {
                    if (rand(0, 1)) {
                        $l[0] = $s;
                    }
                    $i = 0;
                    return $l[$i];
                }',
        );
    }

    public function testOffsetsOfDomNamespaceCollectionsAreReadByPositionOrName(): void
    {
        if (PHP_VERSION_ID < 8_04_00) {
            $this->markTestSkipped('The Dom namespace needs PHP 8.4');
        }

        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function domAttributeAt(Dom\\NamedNodeMap $attributes): ?Dom\\Attr {
                    return $attributes[0];
                }

                function domAttributeNamed(Dom\\NamedNodeMap $attributes): ?Dom\\Attr {
                    return $attributes["href"];
                }

                function childAt(Dom\\NodeList $children): ?Dom\\Node {
                    return $children[0];
                }

                function elementAt(Dom\\HTMLCollection $elements): ?Dom\\Element {
                    return $elements[0];
                }

                function elementNamed(Dom\\HTMLCollection $elements): ?Dom\\Element {
                    return $elements["main"];
                }

                function entityAt(Dom\\DocumentType $doctype): ?Dom\\Node {
                    return $doctype->entities[0];
                }

                function entityNamed(Dom\\DocumentType $doctype): ?Dom\\Node {
                    return $doctype->entities["e"];
                }',
        );

        $this->analyzeFile($file_path, new Context());
        $this->assertTrue(true);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'issetOfANumericOffsetOfAnArrayOfStringKeysIsNotReported' => [
                'code' => '<?php
                    /** @param array<string, int> $items */
                    function has(array $items, mixed $key): bool {
                        if (!is_numeric($key)) {
                            return false;
                        }

                        return isset($items[$key]);
                    }

                    /** @param array<string, int> $items */
                    function count_of(array $items, mixed $key): int {
                        if (!is_numeric($key)) {
                            return 0;
                        }

                        return $items[$key] ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intOffsetOfAShapeReadsOnlyItsIntKeysAndAFallbackOfIntKeys' => [
                'code' => '<?php
                    /** @param array{0: int, name: string, ...<string, float>} $p */
                    function stringFallback(array $p, int $i): void {
                        $w = $p[$i] ?? null;
                        /** @psalm-check-type-exact $w = float|int|null */;
                        $v = $p[$i];
                        /** @psalm-check-type-exact $v = float|int */;
                    }

                    /** @param array{\'0\': int, name: string} $p */
                    function numericStringKey(array $p, int $i): void {
                        $v = $p[$i] ?? null;
                        /** @psalm-check-type-exact $v = int|null */;
                    }

                    /**
                     * @param array{0: int, 1: bool, name: string} $p
                     * @param int<0, 1> $r
                     * @param 0|1 $u
                     * @param non-negative-int $n
                     */
                    function offsets(array $p, int $r, int $u, int $n): void {
                        $x = $p[$r];
                        /** @psalm-check-type-exact $x = bool|int */;
                        $y = $p[$u];
                        /** @psalm-check-type-exact $y = bool|int */;
                        $z = $p[$n] ?? null;
                        /** @psalm-check-type-exact $z = bool|int|null */;
                        if (isset($p[$n])) {
                            $q = $p[$n];
                            /** @psalm-check-type-exact $q = bool|int */;
                        }
                    }',
            ],
            'intOffsetOfAShapeReadsTheIntKeysAFallbackOfStringKeysMayHide' => [
                'code' => '<?php
                    /** @param array{0: string, ...<string, int>} $s */
                    function isIntValue(array $s, int $i): bool {
                        $v = $s[$i] ?? null;
                        /** @psalm-check-type-exact $v = int|null|string */;
                        return is_int($v);
                    }

                    /** @param array{0: string, ...<string, int>} $s */
                    function issetOffset(array $s, int $i): void {
                        if (isset($s[$i])) {
                            $v = $s[$i];
                            /** @psalm-check-type-exact $v = int|string */;
                        }
                    }

                    /**
                     * @template K of string
                     * @param array{0: string, ...<K, int>} $s
                     */
                    function templateKey(array $s, int $i): void {
                        $v = $s[$i] ?? null;
                        /** @psalm-check-type-exact $v = int|null|string */;
                    }

                    /** @param array{0: string, ...<non-decimal-int-string, int>} $s */
                    function neverAnIntKey(array $s, int $i): void {
                        $v = $s[$i] ?? null;
                        /** @psalm-check-type-exact $v = null|string */;
                    }

                    /** @param array{0: string, ...<class-string, int>} $s */
                    function classStringKey(array $s, int $i): void {
                        $v = $s[$i] ?? null;
                        /** @psalm-check-type-exact $v = null|string */;
                    }

                    /**
                     * @param array{0: string, 1: string, ...<string, int>} $s
                     * @param int<0, 1> $listed
                     * @param int<0, 2> $partly_listed
                     */
                    function rangeOfKeys(array $s, int $listed, int $partly_listed): void {
                        $v = $s[$listed];
                        /** @psalm-check-type-exact $v = string */;
                        $w = $s[$partly_listed] ?? null;
                        /** @psalm-check-type-exact $w = int|null|string */;
                    }',
            ],
            'intOffsetOfAShapeDoesNotReadItsStringKeys' => [
                'code' => '<?php
                    /** @param array{data: string, 0: int, ...<int, float>} $p */
                    function intOffset(array $p, int $i): void {
                        $v = $p[$i];
                        /** @psalm-check-type-exact $v = float|int */;
                    }

                    /**
                     * @template T of int
                     * @param array{data: string, 0: int, ...<int, float>} $p
                     * @param T $i
                     */
                    function templateOffset(array $p, $i): void {
                        $v = $p[$i];
                        /** @psalm-check-type-exact $v = float|int */;
                    }

                    /** @param array{data: string, 0: int, ...<array-key, float>} $p */
                    function stringOffset(array $p, string $s): void {
                        $v = $p[$s];
                        /** @psalm-check-type-exact $v = float|int|string */;
                    }

                    /** @param array<array-key, array<string, int>> $p */
                    function nestedWriteInALoop(array $p, int $n): array {
                        $p["data"] = "x";
                        $i = 0;
                        while ($n-- > 0) {
                            $p[$i]["a"] = 1;
                            $i++;
                        }
                        return $p;
                    }

                    /** @param array<int, array<string, int>> $p */
                    function nestedWrite(array $p, int $i): array {
                        $p["data"] = "x";
                        $p[$i]["a"] = 1;
                        return $p;
                    }
',
            ],
            'intOffsetOfAShapeWithAMixedFallbackIsMixed' => [
                'code' => '<?php
                    /** @param array{data: string, 0: int, ...<int, mixed>} $p */
                    function mixedFallback(array $p, int $i): void {
                        $v = $p[$i];
                        /** @psalm-check-type-exact $v = mixed */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'intOffsetOfAShapeWithAFallbackKeyedByATemplateOfInt' => [
                'code' => '<?php
                    /**
                     * @template K of int
                     * @param array{0: int, name: string, ...<K, float>} $p
                     */
                    function ofInt(array $p, int $i): void {
                        $v = $p[$i];
                        /** @psalm-check-type-exact $v = float|int */;
                    }

                    /**
                     * @template K of array-key
                     * @param array{0: int, name: string, ...<K, float>} $p
                     */
                    function ofArrayKey(array $p, int $i): void {
                        $v = $p[$i];
                        /** @psalm-check-type-exact $v = float|int */;
                    }',
            ],
            'intOffsetOfAShapeWithAFallbackKeyedByTheKeyOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $keys
                     * @param array{name: string, 0: int, ...<key-of<T>, float>} $p
                     */
                    function f(array $keys, array $p, int $i): void {
                        $v = $p[$i];
                        /** @psalm-check-type-exact $v = float|int */;
                        if (is_float($v)) {
                            echo "float";
                        }
                    }',
            ],
            'nestedIssetOnAShapeWithAFallbackKeyedByATemplateOfInt' => [
                'code' => '<?php
                    /**
                     * @template K of int
                     * @param array{data: array{b: string}, 0: array{a: int}, ...<K, array{c: float}>} $p
                     */
                    function g(array $p, int $i): void {
                        if (isset($p[$i]["c"])) {
                            $w = $p[$i];
                            /** @psalm-check-type-exact $w = array{c: float} */;
                        }
                    }',
            ],
            'templateThatIsAnArrayKeyAsAnArrayOffset' => [ // #11477
                'code' => '<?php
                    /**
                     * @template Tk of array-key
                     * @template Tv
                     * @param iterable<Tk, Tv> $iterable
                     * @return array<Tk, Tv>
                     */
                    function my_to_array(iterable $iterable): array
                    {
                        $result = [];
                        foreach ($iterable as $k => $v) {
                            $result[$k] = $v;
                        }

                        return $result;
                    }

                    /**
                     * @template K
                     * @template V
                     * @param array<K, V> $array
                     * @return array<K, V>
                     */
                    function keyOfAnArray(array $array): array
                    {
                        $result = [];
                        foreach ($array as $k => $v) {
                            $result[$k] = $v;
                        }

                        return $result;
                    }

                    /**
                     * @template T
                     * @param T $k
                     * @return array<array-key, int>
                     */
                    function narrowed(mixed $k): array
                    {
                        $result = [];
                        if (is_string($k) || is_int($k)) {
                            $result[$k] = 1;
                        }

                        return $result;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfTheSameArrayAsAnOffsetOfAnArrayKeyedByATemplate' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     * @param array<K, V> $a
                     * @return list<V>
                     */
                    function f(array $a): array
                    {
                        $values = [];

                        $first = array_key_first($a);
                        if ($first !== null) {
                            $values[] = $a[$first];
                        }

                        foreach (array_keys($a) as $k) {
                            $values[] = $a[$k];
                        }

                        $found = array_search(1, $a, true);
                        if ($found !== false) {
                            $values[] = $a[$found];
                        }

                        $match = array_find_key($a, static fn(mixed $v): bool => $v === 1);
                        if ($match !== null) {
                            $values[] = $a[$match];
                        }

                        return $values;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgumentTypeCoercion'],
                'php_version' => '8.4',
            ],
            'keyOfTheArrayAsAnOffsetItIsWrittenAt' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @param array<K, int> $a
                     * @return array<K, int>
                     */
                    function f(array $a): array
                    {
                        foreach (array_keys($a) as $k) {
                            echo $a[$k];
                            $a[$k] = 0;
                            $a[$k]++;
                        }

                        return $a;
                    }

                    /** @template K */
                    final class Counts
                    {
                        /** @var array<K, int> */
                        private array $counts = [];

                        /** @param K $k */
                        public function add(mixed $k): void
                        {
                            $this->counts[$k] = 1;
                        }

                        public function reset(): void
                        {
                            foreach (array_keys($this->counts) as $k) {
                                $this->counts[$k] = 0;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgumentTypeCoercion'],
                'php_version' => '8.0',
            ],
            'templateWithoutABoundAsAnOffsetOfAKnownArrayIsOnlyACoercion' => [
                'code' => '<?php
                    /**
                     * @template Tk
                     * @param Tk $k
                     * @param array<string, int> $known
                     */
                    function read(mixed $k, array $known): int
                    {
                        return $known[$k];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayTypeCoercion'],
                'php_version' => '8.0',
            ],
            'listReadByARangeOnlyPartlyWithinItsKeysGivesItsValues' => [
                'code' => '<?php
                    /**
                     * @param list<int> $ranked
                     * @param int<-4, max> $i
                     */
                    function read(array $ranked, int $i): int {
                        /** @psalm-suppress PossiblyInvalidArrayOffset */
                        return $ranked[$i];
                    }

                    /**
                     * @param array<int, bool> $kept
                     * @param list<int> $ranked
                     * @return array<int, bool>
                     */
                    function keep(array $kept, array $ranked, int $count, int $limit): array {
                        while ($limit > 1) {
                            $next = max(1, $limit - $count);
                            for ($i = $limit - 1; $i >= $next; --$i) {
                                $kept[$ranked[$i]] = false;
                                if ($count > 5) {
                                    --$count;
                                }
                            }
                            $limit = $next;
                        }

                        return $kept;
                    }',
            ],
            'refinedStringOffsetOfAShapeMayBeOneOfItsKeys' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: int} $shape
                     * @param non-falsy-string&lowercase-string $lowercase
                     * @param non-falsy-string&literal-string $literal
                     * @param non-decimal-int-string $nonDecimal
                     */
                    function sum(array $shape, string $lowercase, string $literal, string $nonDecimal): int {
                        return $shape[$lowercase] + $shape[$literal] + $shape[$nonDecimal];
                    }

                    /**
                     * @param array{ArrayObject: int, SplStack: int} $byClass
                     * @param class-string $class
                     */
                    function ofClass(array $byClass, string $class): int {
                        return $byClass[$class];
                    }',
            ],
            'stringOffsetCombinedWithOtherNonEmptyStrings' => [
                'code' => '<?php
                    /**
                     * @param non-empty-string $non_empty
                     * @param non-falsy-string $non_falsy
                     * @param numeric-string $numeric
                     */
                    function f(string $s, string $non_empty, string $non_falsy, string $numeric): void {
                        if ($s === "") {
                            return;
                        }

                        $letter = $s[0];
                        $with_non_empty = rand(0, 1) ? $letter : $non_empty;
                        $non_empty_first = rand(0, 1) ? $non_empty : $letter;
                        $with_non_falsy = rand(0, 1) ? $letter : $non_falsy;
                        $with_numeric = rand(0, 1) ? $numeric : $letter;
                        $with_empty = rand(0, 1) ? $letter : "";

                        /** @psalm-check-type-exact $with_non_empty = non-empty-string */;
                        /** @psalm-check-type-exact $non_empty_first = non-empty-string */;
                        /** @psalm-check-type-exact $with_non_falsy = non-empty-string */;
                        /** @psalm-check-type-exact $with_numeric = non-empty-string */;
                        /** @psalm-check-type-exact $with_empty = string */;
                    }',
            ],
            'stringOffsetEliminatesDomNamedNodeMapFromArrayUnion' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array<string, int|string> $a */
                    function keysOfStringOffset(DOMNamedNodeMap|array $a): void {
                        if (isset($a["x"]) && is_string($a["x"])) {
                            array_keys($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'stringOffsetEliminatesIntersectedDomNamedNodeMapFromArrayUnion' => [
                'code' => '<?php
                    interface Marker {}

                    /** @param (Marker&DOMNamedNodeMap<DOMAttr>)|array<string, int|string> $a */
                    function keysOfStringOffset(DOMNamedNodeMap|array $a): void {
                        if (isset($a["x"]) && is_string($a["x"])) {
                            array_keys($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dynamicStringOffsetEliminatesDomNamedNodeMapFromArrayUnion' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array<string, int|string> $a */
                    function keysOfDynamicStringOffset(DOMNamedNodeMap|array $a, string $key): void {
                        if (isset($a[$key]) && is_string($a[$key])) {
                            array_keys($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetAllowsReadingOneOfSeveralOffsetsInDomNamedNodeMapUnion' => [
                'code' => '<?php
                    /**
                     * @param DOMNamedNodeMap|array<string, int|string> $a
                     * @param "x"|"y" $key
                     */
                    function hasStringAtSetOffset(DOMNamedNodeMap|array $a, string $key): bool {
                        return isset($a[$key]) && is_string($a[$key]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'positionalOrNamedOffsetEliminatesDomNamedNodeMapFromArrayUnion' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array<array-key, int|string> $a */
                    function keysOfPositionalOrNamedOffset(DOMNamedNodeMap|array $a, int|string $key): void {
                        if (isset($a[$key]) && is_string($a[$key])) {
                            array_keys($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dynamicIntOffsetEliminatesModernDomNodeListFromArrayUnion' => [
                'code' => '<?php
                    /** @param Dom\NodeList|list<int|string> $a */
                    function keysOfDynamicIntOffset(Dom\NodeList|array $a, int $key): void {
                        if (isset($a[$key]) && is_string($a[$key])) {
                            array_keys($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'dynamicOffsetNarrowsTheDomCollectionTemplateBound' => [
                'code' => '<?php
                    /**
                     * @template T of DOMNamedNodeMap|array<string, int|string>
                     * @param T $a
                     */
                    function keysOfTemplateOffset(DOMNamedNodeMap|array $a, string $key): void {
                        if (isset($a[$key]) && is_string($a[$key])) {
                            array_keys($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dynamicOffsetNarrowsTheNestedDomCollectionUnion' => [
                'code' => '<?php
                    /** @param array{items: DOMNamedNodeMap|array<string, int|string>} $outer */
                    function keysOfNestedOffset(array $outer, string $key): void {
                        if (isset($outer["items"][$key]) && is_string($outer["items"][$key])) {
                            array_keys($outer["items"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'stringOffsetEliminatesDomNamedNodeMapFromDisjointShapes' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array{x: string, s: int}|array{x: int, n: int} $a */
                    function valueFromStringOffsetShape(DOMNamedNodeMap|array $a): int {
                        if (isset($a["x"]) && is_string($a["x"])) {
                            array_keys($a);
                            return $a["s"];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'stringOffsetEliminatesModernDomNodeListFromArrayUnion' => [
                'code' => '<?php
                    /** @param Dom\NodeList|list<int|string> $a */
                    function keysOfStringItem(Dom\NodeList|array $a): void {
                        if (isset($a[0]) && is_string($a[0])) {
                            array_keys($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'objectOffsetKeepsDomNamedNodeMapInArrayUnion' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array<string, DOMNode|string> $a */
                    function countItemsWithObjectOffset(DOMNamedNodeMap|array $a): int {
                        if (isset($a["x"]) && is_object($a["x"])) {
                            return $a instanceof DOMNamedNodeMap ? $a->length : count($a);
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unsetOffsetKeepsDomNamedNodeMapInArrayUnion' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array<string, int|string> $a */
                    function countItemsWithoutOffset(DOMNamedNodeMap|array $a): int {
                        if (!isset($a["x"])) {
                            return $a instanceof DOMNamedNodeMap ? $a->length : count($a);
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dynamicOffsetKeepsDomNamedNodeMapWhenItsItemCanMatch' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array<array-key, DOMNode|string> $a */
                    function countWithCompatibleOffset(DOMNamedNodeMap|array $a, int|string $key): int {
                        if (isset($a[$key]) && is_object($a[$key])) {
                            return $a instanceof DOMNamedNodeMap ? $a->length : count($a);
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'missingDynamicOffsetKeepsDomNamedNodeMapInArrayUnion' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array<string, int|string> $a */
                    function countWithoutDynamicOffset(DOMNamedNodeMap|array $a, string $key): int {
                        if (!isset($a[$key])) {
                            return $a instanceof DOMNamedNodeMap ? $a->length : count($a);
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetOfADomNamedNodeMapOfEitherKindIsRead' => [
                'code' => '<?php
                    function either(DOMNamedNodeMap $attributes, int|string $key): ?DOMNode {
                        return $attributes[$key];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAResourceBundleIsRead' => [
                'code' => '<?php
                    function read(ResourceBundle $bundle, int|string $key): void {
                        $by_name = $bundle["Currencies"];
                        $by_position = $bundle[0];
                        $by_either = $bundle[$key];
                        $with_default = $bundle["Currencies"] ?? false;
                        /** @psalm-check-type-exact $by_name = ResourceBundle|array<array-key, mixed>|int|string|null */
                        /** @psalm-check-type-exact $by_position = ResourceBundle|array<array-key, mixed>|int|string|null */
                        /** @psalm-check-type-exact $by_either = ResourceBundle|array<array-key, mixed>|int|string|null */
                        /** @psalm-check-type-exact $with_default = ResourceBundle|array<array-key, mixed>|false|int|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'nestedOffsetOfAResourceBundleIsReadWithADefault' => [
                'code' => '<?php
                    function read(ResourceBundle $bundle): mixed {
                        return $bundle["Currencies"]["USD"] ?? null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'offsetOfAResourceBundleComparedToNullIsNotNull' => [
                'code' => '<?php
                    function show(ResourceBundle|array|int|string $item): void {}
                    function read(ResourceBundle $bundle): void {
                        if (($bundle["Currencies"] ?? null) !== null) {
                            show($bundle["Currencies"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'issetOfAnOffsetOfAResourceBundleImplementingArrayAccess' => [
                'code' => '<?php
                    /** @param ResourceBundle&ArrayAccess<string, int> $bundle */
                    function has(ResourceBundle $bundle): bool {
                        return isset($bundle["a"]) && !empty($bundle["b"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'coalesceOfAnOffsetOfATemplateBoundedByAnObjectAndAShape' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<string, int>|array{a?: int}
                     * @param T $p
                     */
                    function tplCoalesce($p): int {
                        return $p["a"] ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetThenReadOfAnOffsetOfATemplateBoundedByAnObjectAndAShape' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<string, int>|array{a?: int, b?: int}
                     * @param T $p
                     */
                    function tplIsset($p): ?int {
                        if (isset($p["a"])) {
                            return $p["a"];
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAnOffsetOfATemplateBoundedByLiteralsThatPartlyMatchTheKeys' => [
                'code' => '<?php
                    /**
                     * @template T of \'a\'|\'z\'
                     * @param array{a: int, b: int} $array
                     * @param T $o
                     */
                    function partialIsset(array $array, $o): bool {
                        return isset($array[$o]);
                    }

                    /**
                     * @template T of \'x\'|\'y\'
                     * @param array{a: true, b: true} $array
                     * @param T|\'a\' $o
                     */
                    function unionWithTemplate(array $array, $o): bool {
                        return isset($array[$o]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetsOfADomNamedNodeMapAreReadByPositionOrName' => [
                'code' => '<?php
                    function attributeAt(DOMNamedNodeMap $attributes): ?DOMNode {
                        return $attributes[0];
                    }

                    function attributeNamed(DOMNamedNodeMap $attributes): ?DOMNode {
                        return $attributes["href"];
                    }',
            ],
            'issetOfADomNodeListOffsetKeepsTheCollection' => [
                'code' => '<?php
                    /** @param DOMNodeList<DOMNode> $nodes */
                    function countWhenPresent(DOMNodeList $nodes): int {
                        if (isset($nodes[0])) {
                            return $nodes->length;
                        }

                        return 0;
                    }',
            ],
            'issetOfAnOffsetKeepsADomNodeListInAnArrayUnion' => [
                'code' => '<?php
                    /** @param DOMNodeList<DOMNode>|array<int, DOMNode> $nodes */
                    function countCollectionWhenPresent(DOMNodeList|array $nodes): int {
                        if (isset($nodes[0]) && $nodes instanceof DOMNodeList) {
                            return $nodes->length;
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfADomNodeListItemPropertyInAnArrayUnionMakesTheItemNotNull' => [
                'code' => '<?php
                    /** @param DOMNodeList<DOMElement>|array<int, DOMElement> $nodes */
                    function readTagName(DOMNodeList|array $nodes): void {
                        if (isset($nodes[0]->nodeValue)) {
                            echo $nodes[0]->tagName;
                            $item = $nodes[0];
                            $value = $nodes[0]->nodeValue;
                            /** @psalm-check-type-exact $item = DOMElement */;
                            /** @psalm-check-type-exact $value = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfADynamicDomNodeListOffsetMakesTheItemNotNull' => [
                'code' => '<?php
                    /** @return DOMNodeList<DOMNode>|array<int, DOMNode> */
                    function nodes(): DOMNodeList|array {
                        return [];
                    }

                    $nodes = nodes();
                    $key = random_int(0, 10);
                    if (!isset($nodes[$key])) {
                        exit;
                    }
                    $node = $nodes[$key];',
                'assertions' => ['$node===' => 'DOMNode'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfANamedDomNodeMapOffsetKeepsTheCollection' => [
                'code' => '<?php
                    function countWhenNamedAttributeIsPresent(DOMNamedNodeMap $attributes): int {
                        if (isset($attributes["href"])) {
                            return $attributes->length;
                        }

                        return 0;
                    }',
            ],
            'issetOfANamedDomNodeMapOffsetMakesTheItemNotNull' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap<DOMAttr> $attributes */
                    function readAttributeName(DOMNamedNodeMap $attributes): void {
                        if (isset($attributes["href"])) {
                            echo $attributes["href"]->name;
                        }
                    }',
            ],
            'issetOfANamedDomNodeMapOffsetInAnArrayUnionMakesTheItemNotNull' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap<DOMAttr>|array<string, DOMAttr> $attributes */
                    function readAttributeName(DOMNamedNodeMap|array $attributes): void {
                        if (isset($attributes["href"])) {
                            echo $attributes["href"]->name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfADomNamedNodeMapItemPropertyMakesTheItemNotNull' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap<DOMAttr> $attributes */
                    function readAttributeName(DOMNamedNodeMap $attributes): void {
                        if (isset($attributes["href"]->nodeValue)) {
                            echo $attributes["href"]->name;
                            $item = $attributes["href"];
                            $value = $attributes["href"]->nodeValue;
                            /** @psalm-check-type-exact $item = DOMAttr */;
                            /** @psalm-check-type-exact $value = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfADomNamedNodeMapItemPropertyInAnArrayUnionMakesTheItemNotNull' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap<DOMAttr>|array<string, DOMAttr> $attributes */
                    function readAttributeName(DOMNamedNodeMap|array $attributes): void {
                        if (isset($attributes["href"]->nodeValue)) {
                            echo $attributes["href"]->name;
                            $item = $attributes["href"];
                            $value = $attributes["href"]->nodeValue;
                            /** @psalm-check-type-exact $item = DOMAttr */;
                            /** @psalm-check-type-exact $value = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedIssetOfADomNamedNodeMapItemPropertyLeavesTheItemNullable' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap<DOMAttr> $attributes */
                    function readUncheckedAttribute(DOMNamedNodeMap $attributes): void {
                        if (!isset($attributes["href"]->nodeValue)) {
                            $item = $attributes["href"];
                            /** @psalm-check-type-exact $item = DOMAttr|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfADomNamedNodeMapItemPropertyWithANullAlternativeLeavesTheItemNullable' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap<DOMAttr> $attributes */
                    function readPossiblyMissingAttribute(DOMNamedNodeMap $attributes, bool $allowMissing): void {
                        if (isset($attributes["href"]->nodeValue)
                            || ($allowMissing && $attributes["href"]?->nodeValue === null)
                        ) {
                            $item = $attributes["href"];
                            /** @psalm-check-type-exact $item = DOMAttr|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyExistsOnADomNamedNodeMapItemLeavesThePropertyNullable' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap<DOMAttr> $attributes */
                    function readPossiblyNullNodeValue(DOMNamedNodeMap $attributes, bool $checkNodeValue): void {
                        $name = $checkNodeValue ? "nodeValue" : "other";
                        if (isset($attributes["href"]) && property_exists($attributes["href"], $name)) {
                            $value = $attributes["href"]->nodeValue;
                            /** @psalm-check-type-exact $value = null|string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAPositionalDomNodeMapOffsetKeepsTheCollection' => [
                'code' => '<?php
                    function countWhenPositionalAttributeIsPresent(DOMNamedNodeMap $attributes): int {
                        if (isset($attributes[0])) {
                            return $attributes->length;
                        }

                        return 0;
                    }',
            ],
            'issetOfAnOffsetKeepsADomCollectionTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of DOMNodeList<DOMNode>
                     * @param T $nodes
                     * @return T
                     */
                    function withCount(DOMNodeList $nodes): DOMNodeList {
                        if (isset($nodes[0])) {
                            echo $nodes->length;
                        }

                        return $nodes;
                    }',
            ],
            'issetOfAPositionalOffsetKeepsAModernDomNodeList' => [
                'code' => '<?php
                    /** @param Dom\NodeList<Dom\Node> $nodes */
                    function countModernNodes(Dom\NodeList $nodes): int {
                        if (isset($nodes[0])) {
                            return $nodes->length;
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'issetOfAModernDomNodeListOffsetMakesTheItemNotNull' => [
                'code' => '<?php
                    /** @param Dom\NodeList<Dom\Node>|array<int, Dom\Node> $nodes */
                    function readNodeName(Dom\NodeList|array $nodes): void {
                        if (isset($nodes[0])) {
                            echo $nodes[0]->nodeName;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'issetOfNamedOffsetsKeepsModernDomCollections' => [
                'code' => '<?php
                    function countNamedAttributes(Dom\NamedNodeMap $attributes): int {
                        if (isset($attributes["class"])) {
                            return $attributes->length;
                        }

                        return 0;
                    }

                    function countNamedDtdEntities(Dom\DtdNamedNodeMap $entities): int {
                        if (isset($entities["example"])) {
                            return $entities->length;
                        }

                        return 0;
                    }

                    function countNamedElements(Dom\HTMLCollection $elements): int {
                        if (isset($elements["main"])) {
                            return $elements->length;
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'issetOfASealedArrayWithATemplateOffsetBoundedByAUnion' => [
                'code' => '<?php
                    final class Types {
                        const SCALAR = ["int" => true, "bool" => true];

                        /**
                         * @template TObject of object
                         * @template TType of string|class-string<TObject>
                         * @param TType $type
                         */
                        public static function isScalar(string $type): bool {
                            return isset(self::SCALAR[$type]);
                        }
                    }',
            ],
            'issetOfASealedArrayWithATemplateOffsetBoundedByATemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey of int|string
                     * @template TOffset of TKey
                     * @param array{a: true, b: true} $array
                     * @param TOffset $offset
                     */
                    function has(array $array, $offset): bool {
                        return isset($array[$offset]);
                    }',
            ],
            'issetOfAStringOffsetOfIntKeysLooksForANumericString' => [
                'code' => '<?php
                    function label(string $id): string {
                        $labels = ["1" => "foo", "2" => "bar"];

                        if (isset($labels[$id])) {
                            return $labels[$id];
                        }

                        return "";
                    }

                    function labelOrEmpty(string $id): string {
                        $labels = ["1" => "foo", "2" => "bar"];

                        return $labels[$id] ?? "";
                    }

                    /** @param array<int, string> $names */
                    function name(array $names, string $id): string {
                        if (isset($names[$id])) {
                            return $names[$id];
                        }

                        return "";
                    }',
            ],
            'appendToATypedArrayObjectOrArrayIterator' => [
                'code' => '<?php
                    final class Bag {
                        public ArrayObject $items;
                        /** @var ArrayObject<int, int> */
                        public ArrayObject $typed;
                        /** @var ArrayIterator<int, int> */
                        public ArrayIterator $iterator;

                        public function __construct() {
                            $this->items = new ArrayObject();
                            $this->typed = new ArrayObject();
                            $this->iterator = new ArrayIterator();
                        }
                    }

                    $bag = new Bag();
                    $bag->items[] = 1;
                    $bag->typed[] = 1;
                    $bag->iterator[] = 1;
                    $bag->typed->offsetSet(null, 2);',
            ],
            'writeUnderAKeyOfANewArrayObjectOrArrayIterator' => [
                'code' => '<?php
                    final class Storage {
                        /** @var ArrayObject */
                        private $config;

                        public function __construct(string $collection) {
                            $this->config = new ArrayObject();
                            $this->config[$collection] = [];
                        }
                    }

                    $object = new ArrayObject();
                    $object["x"] = 1;
                    $object[] = 2;
                    $iterator = new ArrayIterator();
                    $iterator["y"] = 3;',
                'assertions' => [],
                'ignored_issues' => ['UnusedProperty'],
            ],
            'issetOnArrayOrArrayAccessKeepsTheArrayValueType' => [
                'code' => '<?php
                    /** @var array<string, string>|ArrayAccess<string, string> $test */
                    $test = $_GET["x"];
                    $a = $test["a"] ?? "a";',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'offsetOfAnArrayOrArrayAccessAfterIssetHasTheSignatureTypeOfOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class Counts implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): int { return 1; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    /** @var array<string, int>|Counts $counts */
                    $counts = $_GET["x"];
                    /** @var string $key */
                    $key = $_GET["k"];
                    $a = isset($counts["a"]) ? $counts["a"] : 0;
                    $b = isset($counts[$key]) ? $counts[$key] : 0;',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isArrayOfAnOffsetByAVariableIsKeptAfterAnIfThatNarrowsTheVariableAndHasALoop' => [
                'code' => '<?php
                    final class Parts {
                        /** @var array<string, mixed> */
                        private array $parts = ["select" => [], "join" => []];

                        public function add(string $name, array $part, bool $append = false): void {
                            $isMultiple = is_array($this->parts[$name]) && ! ($name === "join" && ! $append);

                            if ($name === "join") {
                                $new = [];

                                foreach ($part as $k => $v) {
                                    $new[$k] = $v;
                                }

                                $part = $new;
                            }

                            if ($append && $isMultiple) {
                                $this->parts[$name][] = 1;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'refinementOfAnOffsetOfAShapeIsKeptWhenTheIndexIsNarrowed' => [
                'code' => '<?php
                    /**
                     * @param array{foo: ?string, bar: int} $a
                     * @param array{foo: ?string, bar: int}|array{foo: string|false, bar: float} $u
                     * @param list{?string, int} $l
                     * @param "foo"|"bar" $k
                     * @param 0|1 $i
                     * @return list<mixed>
                     */
                    function f(array $a, array $u, array $l, string $k, int $i): array {
                        $same_condition = $nested = $else = $union = $list = false;

                        if ($a[$k] !== null && $k === "foo") {
                            $same_condition = $a[$k];
                        }

                        if ($a[$k] !== null) {
                            if ($k === "foo") {
                                $nested = $a[$k];
                            } else {
                                $else = $a[$k];
                            }
                        }

                        if ($u[$k] !== null && $k === "foo") {
                            $union = $u[$k];
                        }

                        if ($l[$i] !== null && $i === 0) {
                            $list = $l[$i];
                        }

                        /** @psalm-check-type-exact $same_condition = false|string */;
                        /** @psalm-check-type-exact $nested = false|string */;
                        /** @psalm-check-type-exact $else = false|int */;
                        /** @psalm-check-type-exact $union = false|string */;
                        /** @psalm-check-type-exact $list = false|string */;

                        return [$same_condition, $nested, $else, $union, $list];
                    }',
            ],
            'refinementOfAnOffsetOfAShapeIsDroppedWhenTheIndexOrTheShapeChanges' => [
                'code' => '<?php
                    /** @return "foo"|"bar" */
                    function getKey(): string {
                        return "foo";
                    }

                    /** @param "foo"|"bar" $k */
                    function changeKey(string &$k): bool {
                        $k = "foo";

                        return true;
                    }

                    /**
                     * @param array{foo: ?string, bar: int} $a
                     * @param "foo"|"bar" $k
                     * @return list<mixed>
                     */
                    function f(array $a, string $k): array {
                        $reassigned = $written = $reassigned_in_another_conjunct = $by_ref_in_another_conjunct = "";
                        $by_ref_in_a_nested_condition = "";

                        if ($a[$k] !== null && ($k = getKey()) === "foo") {
                            $reassigned = $a[$k];
                        }

                        if ($a[$k] !== null && ($k = getKey()) && $k === "foo") {
                            $reassigned_in_another_conjunct = $a[$k];
                        }

                        if ($a[$k] !== null && changeKey($k) && $k === "foo") {
                            $by_ref_in_another_conjunct = $a[$k];
                        }

                        if ($a[$k] !== null) {
                            if (changeKey($k) && $k === "foo") {
                                $by_ref_in_a_nested_condition = $a[$k];
                            }
                        }

                        if ($a[$k] !== null) {
                            $a["foo"] = null;

                            if ($k === "foo") {
                                $written = $a[$k];
                            }
                        }

                        /** @psalm-check-type-exact $reassigned = null|string */;
                        /** @psalm-check-type-exact $written = \'\'|null */;
                        /** @psalm-check-type-exact $reassigned_in_another_conjunct = null|string */;
                        /** @psalm-check-type-exact $by_ref_in_another_conjunct = null|string */;
                        /** @psalm-check-type-exact $by_ref_in_a_nested_condition = null|string */;

                        return [
                            $reassigned,
                            $written,
                            $reassigned_in_another_conjunct,
                            $by_ref_in_another_conjunct,
                            $by_ref_in_a_nested_condition,
                        ];
                    }',
            ],
            'optionalKeyAssertedUnderTheIndexIsThereWhenTheIndexIsNarrowed' => [
                'code' => '<?php
                    /**
                     * @param array{a?: array{days: int}, b?: int} $f
                     * @param "a"|"b" $k
                     */
                    function f(array $f, string $k): int {
                        if (array_key_exists($k, $f)) {
                            if ($k === "a") {
                                return $f[$k]["days"];
                            }
                        }

                        if (isset($f[$k]) && $k === "b") {
                            return $f[$k];
                        }

                        return 0;
                    }',
            ],
            'checkOfAnOffsetSaysNothingOnceAnOperandAfterItReassignsTheIndex' => [
                'code' => '<?php
                    /** @return "foo"|"bar" */
                    function getKey(): string {
                        return "foo";
                    }

                    /** @param "foo"|"bar" $k */
                    function changeKey(string &$k): bool {
                        $k = "foo";

                        return true;
                    }

                    /**
                     * @param array{foo: ?string, bar: int} $a
                     * @param "foo"|"bar" $k
                     */
                    function assigned(array $a, string $k): bool {
                        return $a[$k] !== null && ($k = getKey()) && $a[$k] === null;
                    }

                    /**
                     * @param array{foo: ?string, bar: int} $a
                     * @param "foo"|"bar" $k
                     */
                    function byRef(array $a, string $k): bool {
                        return $a[$k] !== null && changeKey($k) && $a[$k] === null;
                    }

                    /**
                     * @param array{foo: ?string, bar: int} $a
                     * @param "foo"|"bar" $k
                     */
                    function elseOfAnOr(array $a, string $k): bool {
                        if ($a[$k] === null || !changeKey($k)) {
                            return false;
                        }

                        return $a[$k] === null;
                    }

                    /**
                     * @param array{foo: ?string, bar: int} $a
                     * @param "foo"|"bar" $k
                     */
                    function laterCase(array $a, string $k): bool {
                        switch (true) {
                            case $a[$k] === null:
                                return false;
                            case changeKey($k):
                                return $a[$k] === null;
                        }

                        return false;
                    }

                    /**
                     * @param array{foo: ?string, bar: int} $a
                     * @param "foo"|"bar" $k
                     */
                    function byRefInAnAssignedCallOfAnEnclosingCondition(array $a, string $k): bool {
                        if ($a[$k] !== null) {
                            return ($changed = changeKey($k)) && $a[$k] === null;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAShapeIsRecomputedWhenTheIndexIsNarrowed' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    /** @return array{foo: string, bar: int} */
                    function getShape(): array {
                        return ["foo" => "a", "bar" => 1];
                    }

                    /** @return "foo"|"bar" */
                    function getKey(): string {
                        return "foo";
                    }

                    $a = getShape();
                    $k = getKey();
                    $narrowed = "";
                    echo (string) $a[$k];
                    if ($k === "foo") {
                        takesString($a[$k]);
                        $narrowed = $a[$k];
                    }

                    $b = getShape();
                    $l = getKey();
                    $narrowedAfterIsset = "";
                    if (isset($b[$l]) && $l === "foo") {
                        takesString($b[$l]);
                        $narrowedAfterIsset = $b[$l];
                    }',
                'assertions' => [
                    '$narrowed===' => 'string',
                    '$narrowedAfterIsset===' => 'string',
                ],
            ],
            'offsetOfAShapeIsRecomputedWhateverTheOrderOfItsNameAndOfTheConditions' => [
                'code' => '<?php
                    /** @return array{foo: string, bar: int} */
                    function getShape(): array {
                        return ["foo" => "a", "bar" => 1];
                    }

                    /** @return "foo"|"bar" */
                    function getKey(): string {
                        return "foo";
                    }

                    $z = getShape();
                    $a = getKey();
                    $indexSortedFirst = "";
                    if (isset($z[$a]) && $a === "foo") {
                        $indexSortedFirst = $z[$a];
                    }

                    $b = getShape();
                    $l = getKey();
                    $indexCheckedFirst = "";
                    if ($l === "foo" && isset($b[$l])) {
                        $indexCheckedFirst = $b[$l];
                    }',
                'assertions' => [
                    '$indexSortedFirst===' => 'string',
                    '$indexCheckedFirst===' => 'string',
                ],
            ],
            'issetOnAnIndexIsKeptWhenTheIndexIsNarrowedInALoop' => [
                'code' => '<?php
                    /** @param string[] $in */
                    function strip(array $in): array {
                        $out = [];
                        foreach (["foo", "bar"] as $key) {
                            if (isset($in[$key])) {
                                if ("foo" === $key) {
                                    $out["baz"] = 1;
                                } else {
                                    $out[$key] = substr($in[$key], 0, -1);
                                }
                            }
                        }
                        return $out;
                    }',
                'assertions' => [],
            ],
            'issetOnANullableObjectOffsetKeepsTheOffsetUnknown' => [
                'code' => '<?php
                    function f(?SimpleXMLElement $a, bool $b): void {
                        if (!(isset($a["r"]) || $b)) {
                            return;
                        }
                        echo isset($a["r"]) && $a["r"] ? 1 : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'issetOnAnObjectOrFalseOffsetKeepsTheOffsetUnknown' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, mixed> */
                    final class SomeObject implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        public function offsetGet(mixed $offset): mixed {
                            return 1;
                        }

                        public function offsetSet(mixed $offset, mixed $value): void {}

                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(SomeObject|false $a, bool $b): void {
                        if (!(isset($a["r"]) || $b)) {
                            return;
                        }
                        echo isset($a["r"]) && $a["r"] ? 1 : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyFalseReference', 'MixedArgument'],
                'php_version' => '8.0',
            ],
            'issetOnArrayOrArrayAccessNarrowsTheArray' => [
                'code' => '<?php
                    /** @var array<string, string>|ArrayAccess<string, string> $test */
                    $test = $_GET["x"];
                    if (isset($test["a"])) {
                        $a = $test;
                    } else {
                        $a = null;
                    }',
                'assertions' => [
                    '$a===' => 'ArrayAccess<string, string>|array{a: string, ...<string, string>}|null',
                ],
            ],
            'issetOnArrayOrArrayAccessWithKnownOffset' => [
                'code' => '<?php
                    /** @var array{a: int}|ArrayAccess<string, int> $test */
                    $test = $_GET["x"];
                    if (isset($test["a"])) {
                        $a = $test;
                    } else {
                        $a = null;
                    }',
                'assertions' => [
                    '$a===' => 'ArrayAccess<string, int>|array{a: int}|null',
                ],
            ],
            'issetOnMixedArrayOrArrayAccessHasNoValueType' => [
                'code' => '<?php
                    /** @var array<string, mixed>|ArrayAccess<string, mixed> $test */
                    $test = $_GET["x"];
                    if (isset($test["a"])) {
                        $a = $test;
                    } else {
                        $a = null;
                    }',
                'assertions' => [
                    '$a===' => 'ArrayAccess<string, mixed>|array{a: mixed, ...<string, mixed>}|null',
                ],
            ],
            'issetOnNestedArrayOrArrayAccess' => [
                'code' => '<?php
                    /** @var array<string, array<string, int>|ArrayAccess<string, int>> $test */
                    $test = $_GET["x"];
                    if (isset($test["a"]["b"])) {
                        $a = $test["a"];
                    } else {
                        $a = null;
                    }',
                'assertions' => [
                    '$a===' => 'ArrayAccess<string, int>|array{b: int, ...<string, int>}|null',
                ],
            ],
            'issetOnANestedOffsetOfAnArrayOrArrayAccessDefinesTheOuterOffset' => [
                'code' => '<?php
                    /** @var array{a?: array{b?: int}}|ArrayAccess<string, int> $test */
                    $test = $_GET["x"];
                    if (isset($test["a"]["b"])) {
                        $a = $test["a"]["b"];
                    } else {
                        $a = 0;
                    }',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'issetOnANestedOffsetOfAnArrayOrArrayAccessKeepsTheValueTypeOfTheObject' => [
                'code' => '<?php
                    /** @var array{a?: array{b?: int}}|ArrayAccess<string, array{b?: string}> $test */
                    $test = $_GET["x"];
                    if (isset($test["a"]["b"])) {
                        $a = $test["a"]["b"];
                    } else {
                        $a = 0;
                    }',
                'assertions' => [
                    '$a===' => 'int|string',
                ],
            ],
            'issetOnArrayOrArrayAccessKeepsTheValueTypeOfTheObject' => [
                'code' => '<?php
                    /** @var array{a?: int}|ArrayAccess<string, string> $test */
                    $test = $_GET["x"];
                    if (isset($test["a"])) {
                        $a = $test["a"];
                    } else {
                        $a = 0;
                    }',
                'assertions' => [
                    '$a===' => 'int|null|string',
                ],
            ],
            'issetOnAnEmptyArrayOrAnObjectLeavesTheObject' => [
                'code' => '<?php
                    /** @param ArrayObject<string, string> $o */
                    function withStringKey(ArrayObject $o, bool $b): string {
                        $x = [];
                        if ($b) {
                            $x = $o;
                        }

                        return isset($x["k"]) ? $x["k"] . $x->count() : "";
                    }

                    /** @param ArrayObject<int, string> $o */
                    function withIntKey(ArrayObject $o, bool $b, int $i): string {
                        $x = $b ? [] : $o;

                        return isset($x[$i]) ? $x[$i] . $x->count() : "";
                    }

                    function inALoop(SimpleXMLElement $xml): void {
                        $attributes = [];
                        foreach ([1, 2] as $_) {
                            if (isset($attributes["iso_code"])) {
                                echo (string) $attributes["iso_code"];
                            }
                            $attributes = $xml;
                        }
                    }',
            ],
            'issetOnATemplateOfAnEmptyArrayOrAnObjectLeavesTheObject' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayObject<string, string>|array{}
                     * @param T $x
                     */
                    function f($x): string {
                        if (isset($x["a"])) {
                            return $x["a"];
                        }

                        return $x["k"] ?? "d";
                    }

                    /** @template T of ArrayObject<int, string>|array{}|null */
                    final class C {
                        /** @param T $x */
                        public function __construct(private $x) {}

                        public function g(int $i): string {
                            return isset($this->x[$i]) ? $this->x[$i] : ($this->x[$i + 1] ?? "q");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOnAnEmptyArrayAnIncludedFileMayFillLeavesTheArray' => [
                'code' => '<?php
                    /** @param ArrayObject<string, string> $o */
                    function f(ArrayObject $o, bool $b, string $file): void {
                        $x = [];
                        /** @psalm-suppress UnresolvableInclude */
                        include $file;
                        if ($b) {
                            $x = $o;
                        }
                        if (isset($x["k"]) && is_array($x)) {
                            echo "filled";
                        }
                    }',
            ],
            'coalesceOfAnOffsetOfAnObjectOrAnEmptyArrayHasTheTypesOfBoth' => [
                'code' => '<?php
                    /** @param ArrayObject<string, bool> $o */
                    function f(ArrayObject $o, bool $b): int {
                        $x = $b ? $o : [];
                        $r = $x["nullable"] ?? 5;

                        return $r === 5 ? 1 : ($r === false ? 2 : 3);
                    }

                    /** @param list<ArrayObject<string, bool>> $list */
                    function g(array $list): void {
                        foreach ([1, 2] as $n) {
                            $x = $list[$n] ?? [];
                            echo $x["nullable"] ?? "none";
                        }
                    }',
            ],
            'destructuringAndForeachIntoAnArrayAccessItemHaveNoValueToCheck' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, list<int>> */
                    final class Bag implements ArrayAccess {
                        #[Override]
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        /** @return list<int> */
                        #[Override]
                        public function offsetGet(mixed $offset): array {
                            return [];
                        }

                        /** @param list<int> $value */
                        #[Override]
                        public function offsetSet(mixed $offset, mixed $value): void {}

                        #[Override]
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function fill(Bag $bag): void {
                        [$bag["a"]] = [[1]];

                        foreach ([[2]] as $bag["b"]) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'nullOffsetOfAnObjectThatAcceptsItInArrayAccess' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string|null, int> */
                    final class Bag implements ArrayAccess {
                        #[Override]
                        public function offsetExists(mixed $offset): bool {
                            return $offset === null;
                        }

                        #[Override]
                        public function offsetGet(mixed $offset): int {
                            return $offset === null ? 1 : 2;
                        }

                        #[Override]
                        public function offsetSet(mixed $offset, mixed $value): void {}

                        #[Override]
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(Bag $bag, ?string $key): int {
                        $bag[null] = 3;
                        unset($bag[null]);

                        return $bag[null] + $bag[$key] + (isset($bag[null]) ? 1 : 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'nullOffsetOfAnArrayAccessInterfaceOrItsChild' => [
                'code' => '<?php
                    /** @extends ArrayAccess<string|null, int> */
                    interface Bag extends ArrayAccess {}

                    /** @param ArrayAccess<string|null, int> $a */
                    function f(ArrayAccess $a, Bag $bag, Countable&ArrayAccess $c): void {
                        echo $a[null];
                        echo $bag[null];
                        echo (string) $c[null];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'emptyNestedOffsetIsForgottenWhenItsParentOffsetIsAssigned' => [
                'code' => '<?php
                    function g(array $m, string $l, string $p): string {
                        if (!empty($m[$l][$p])) {
                            return $p;
                        }

                        $m[$l] = array_merge($m[$l] ?? [], ["x" => 1]);

                        if (!empty($m[$l][$p])) {
                            return $p;
                        }

                        return $p;
                    }

                    final class B {
                        /** @var array */
                        protected $m = [];

                        public function h(string $l, string $p): string {
                            if (!empty($this->m[$l][$p])) {
                                return $p;
                            }

                            $this->m[$l] = ["x" => 1];

                            if (!empty($this->m[$l][$p])) {
                                return $p;
                            }

                            return $p;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedAssignment', 'MixedArrayAccess', 'MixedArrayAssignment', 'MixedArrayOffset'],
                'php_version' => '8.0',
            ],
            'emptyOffsetOfArrayKeepsValueType' => [
                'code' => '<?php
                    /** @var array<string, int> $arr */
                    $arr = [];
                    /** @var array<int, string> $list */
                    $list = [];

                    $v = empty($arr["x"]) ? $arr["x"] : 0;
                    $w = empty($list[0]) ? $list[0] : "";
                    $x = !empty($arr["x"]) ? 0 : $arr["x"];',
                'assertions' => [
                    '$v' => 'int',
                    '$w' => 'string',
                    '$x' => 'int',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'emptyNestedOffsetOfArrayKeepsValueType' => [
                'code' => '<?php
                    /** @var array<string, array<string, int>> $arr */
                    $arr = [];

                    $v = empty($arr["x"]["y"]) ? $arr["x"]["y"] : 0;',
                'assertions' => [
                    '$v' => 'int',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'checkOfAnArrayAccessOffsetNarrowsTheSignatureTypeOfOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, ?string> */
                    final class Names implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): ?string { return null; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    /** @var Names $names */
                    $names = $_GET["n"];
                    /** @var array<string, string>|Names $both */
                    $both = $_GET["b"];

                    $a = !empty($names["a"]) ? $names["a"] : null;
                    $b = $names["b"] ? $names["b"] : null;
                    $c = $names["c"] !== null ? $names["c"] : null;
                    $d = empty($names["d"]) ? null : $names["d"];
                    $e = !empty($both["e"]) ? $both["e"] : null;',
                'assertions' => [
                    '$a===' => 'non-falsy-string|null',
                    '$b===' => 'non-falsy-string|null',
                    '$c===' => 'null|string',
                    '$d===' => 'non-falsy-string|null',
                    '$e===' => 'non-falsy-string|null',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'checkOfAnArrayAccessOffsetKeepsAConditionalReturnTypeOfOffsetGetToTheRead' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int|string> */
                    final class Cfg implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        /** @return ($offset is "n" ? int : string) */
                        public function offsetGet(mixed $offset): int|string { return $offset === "n" ? 1 : ""; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function takesInt(int $_i): void {}

                    function f(Cfg $cfg): void {
                        takesInt($cfg["n"]);
                        if ($cfg["n"] !== 0) {
                            takesInt($cfg["n"]);
                        }
                        if ($cfg["n"]) {
                            takesInt($cfg["n"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'destructureNullableShapeByKey' => [
                'code' => '<?php
                    /** @return array{x: int}|null */
                    function f(): ?array {
                        return null;
                    }

                    ["x" => $a] = f();',
                'assertions' => ['$a' => 'int|null'],
            ],
            'destructureNullableShapeByKeyKeepsTheTypesOfTheOtherShapes' => [
                'code' => '<?php
                    /** @return array{x: int}|array{x: string}|null */
                    function f(): ?array {
                        return null;
                    }

                    ["x" => $a] = f();',
                'assertions' => ['$a' => 'int|null|string'],
            ],
            'directWriteToAnArrayAccessObjectDoesNotCallOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class Box implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        /** @deprecated */
                        public function offsetGet(mixed $offset): int { return 1; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(Box $b): void {
                        $b["k"] = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'missingKeyOfAShapeOrArrayAccessHasTheValueOfTheObject' => [
                'code' => '<?php
                    /** @param ArrayObject<string, int>|array{a: 1} $values */
                    function f(ArrayObject|array $values): int {
                        return $values["b"];
                    }

                    /** @param ArrayObject<string, int>|null $values */
                    function g(?ArrayObject $values): int {
                        $values["a"] = 1;

                        return $values["b"];
                    }

                    /** @param ArrayObject<int, int>|array{a: 1} $values */
                    function h(ArrayObject|array $values, int $key): int {
                        return $values[$key];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset', 'PossiblyNullArrayAssignment'],
                'php_version' => '8.0',
            ],
            'offsetAnArrayMayHaveOrArrayAccessKeepsTheMixedValueOfTheArray' => [
                'code' => '<?php
                    /** @param array<int, mixed>|ArrayObject<array-key, int> $values */
                    function f(ArrayObject|array $values, int|string $key): void {
                        $value = $values[$key];
                        /** @psalm-check-type-exact $value = int|mixed */;
                    }

                    /**
                     * @param array{a: mixed}|ArrayObject<string, int> $values
                     * @param "a"|"b" $key
                     */
                    function g(ArrayObject|array $values, string $key): void {
                        $value = $values[$key];
                        /** @psalm-check-type-exact $value = int|mixed */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'itemOfAnObjectNotImplementingArrayAccessDoesNotLeakIntoTheItemOfAUnion' => [
                'code' => '<?php
                    final class Markup {}

                    /** @return ArrayObject<string, int>|Markup */
                    function u() {
                        return new Markup();
                    }

                    $u = u();
                    /** @psalm-suppress PossiblyInvalidArrayAccess */
                    $v = $u["k"];',
                'assertions' => [
                    '$v===' => 'int',
                ],
            ],
            'arrayAccessOnAnIntersectionWithArrayAccess' => [
                'code' => '<?php
                    interface I {}

                    /** @param I&ArrayAccess<string, int> $x */
                    function f($x): ?int {
                        return $x["k"];
                    }',
            ],
            'falseOffsetOfAnArrayAccessObjectIsNotReportedAsZero' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int|false, string> */
                    final class Bag implements ArrayAccess {
                        #[Override]
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        #[Override]
                        public function offsetGet(mixed $offset): string {
                            return "x";
                        }

                        #[Override]
                        public function offsetSet(mixed $offset, mixed $value): void {}

                        #[Override]
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function read(Bag $bag): string {
                        $key = array_search("a", ["a"], false);
                        $bag[$key] = "y";
                        unset($bag[$key]);

                        return $bag[$key];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetNarrowedInIfAndForgottenInElseIsNotNarrowedAfterTheIf' => [
                'code' => '<?php
                    /** @param array<string, mixed> $options */
                    function f(array $options): string {
                        if ($options["with_minutes"]) {
                            echo "m";
                        }
                        if ("single_text" === $options["widget"]) {
                            if (null !== $options["reference_date"]) {
                                echo "r";
                            }
                        } else {
                            if (isset($options["invalid_message_parameters"])) {
                                foreach ($options["hours"] as $_) {
                                    echo "h";
                                }
                            }
                            if ($options["with_minutes"]) {
                                echo "m";
                            }
                        }
                        return "text" === $options["widget"] ? "a" : "b";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'offsetNarrowedInIfAndForgottenInElseifIsNotNarrowedAfterTheIf' => [
                'code' => '<?php
                    /** @param array<string, mixed> $o */
                    function f(array $o, bool $b): string {
                        if ($o["m"]) {
                            echo "m";
                        }
                        if ("single_text" === $o["w"]) {
                            if (null !== $o["r"]) {
                                echo "r";
                            }
                        } elseif ($b) {
                            if (isset($o["i"])) {
                                foreach ($o["h"] as $_) {
                                    echo "h";
                                }
                            }
                            if ($o["m"]) {
                                echo "m";
                            }
                        } else {
                            if ($o["m"]) {
                                echo "m";
                            }
                        }
                        return "text" === $o["w"] ? "a" : "b";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'offsetNarrowedInIfAndForgottenInElseIsNotNarrowedAfterTheIfInLoop' => [
                'code' => '<?php
                    /** @param array<string, mixed> $o */
                    function f(array $o): void {
                        $i = 0;
                        while ($i < 3) {
                            $i++;
                            if ($o["m"]) {
                                echo "m";
                            }
                            if ("single_text" === $o["w"]) {
                                if (null !== $o["r"]) {
                                    echo "r";
                                }
                            } else {
                                if (isset($o["i"])) {
                                    foreach ($o["h"] as $_) {
                                        echo "h";
                                    }
                                }
                                if ($o["m"]) {
                                    echo "m";
                                }
                            }
                            echo "text" === $o["w"] ? "a" : "b";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'propertyOffsetNarrowedInIfAndForgottenInElseIsNotNarrowedAfterTheIf' => [
                'code' => '<?php
                    final class Q {
                        /** @var array<string, mixed> */
                        private array $o = [];

                        public function f(): string {
                            if ($this->o["m"]) {
                                echo "m";
                            }
                            if ("single_text" === $this->o["w"]) {
                                if (null !== $this->o["r"]) {
                                    echo "r";
                                }
                            } else {
                                if (isset($this->o["i"])) {
                                    foreach ($this->o["h"] as $_) {
                                        echo "h";
                                    }
                                }
                                if ($this->o["m"]) {
                                    echo "m";
                                }
                            }
                            return "text" === $this->o["w"] ? "a" : "b";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'offsetWithAVariableKeyKeepsWhatEveryBranchLeavesIt' => [
                'code' => '<?php
                    /** @param array<string, mixed> $config */
                    function implicitElse(array $config, string $key): void {
                        if (!is_array($config[$key])) {
                            $config[$key] = [$config[$key]];
                        }

                        $t = $config[$key];
                        /** @psalm-check-type-exact $t = array<array-key, mixed> */
                        $config[$key][] = 1;
                    }

                    /** @param array<string, mixed> $config */
                    function inElseif(array $config, string $key, bool $b): void {
                        if (!is_array($config[$key])) {
                            $config[$key] = [$config[$key]];
                        } elseif ($b) {
                            $config[$key] = [];
                        }

                        $t = $config[$key];
                        /** @psalm-check-type-exact $t = array<array-key, mixed> */
                    }

                    final class C {
                        /** @var array<string, mixed> */
                        public array $config = [];

                        public function f(string $key): void {
                            if (!is_array($this->config[$key])) {
                                $this->config[$key] = [$this->config[$key]];
                            }

                            $t = $this->config[$key];
                            /** @psalm-check-type-exact $t = array<array-key, mixed> */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetIsUnknownAfterABranchChangingWhatItDependsOn' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function keyChanged(array $a, string $k, bool $c): void {
                        if (is_int($a[$k])) {
                            if ($c) {
                                $k = "zz";
                            }
                            $t = $a[$k];
                            /** @psalm-check-type-exact $t = mixed */
                        }
                    }

                    /** @param array<string, mixed> $a */
                    function arrayReassigned(array $a, string $k, bool $c): void {
                        if (is_int($a[$k])) {
                            if ($c) {
                                $a = ["other" => "s"];
                            }
                            $t = $a[$k];
                            /** @psalm-check-type-exact $t = mixed */
                        }
                    }

                    /** @param array<string, int|string> $a */
                    function offsetUnset(array $a, string $k, bool $c): void {
                        if (!is_int($a[$k])) {
                            return;
                        }
                        if ($c) {
                            unset($a[$k]);
                        }
                        $t = $a[$k];
                        /** @psalm-check-type-exact $t = int|string */
                    }

                    final class O {
                        public ?int $p = null;
                    }

                    function objectReassigned(O $o, bool $c): void {
                        if ($o->p !== null) {
                            if ($c) {
                                $o = new O();
                            }
                            $t = $o->p;
                            /** @psalm-check-type-exact $t = int|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'PossiblyUndefinedArrayOffset'],
                'php_version' => '8.0',
            ],
            'propertyIsKeptAfterABranchOnlyNarrowingItsObject' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    class S {
                        public ?Foo $r = null;
                    }

                    final class M extends S {
                        public bool $h = false;
                    }

                    function f(S $s): void {
                        $s->r = new Foo();
                        if ($s instanceof M) {
                            $s->h = true;
                        }
                        $s->r->bar();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWithAVariableKeyIsUnknownAfterABranchReassigningItsArray' => [
                'code' => '<?php
                    /** @param array<string, mixed> $config */
                    function f(array $config, string $key): void {
                        if (!is_array($config[$key])) {
                            $config[$key] = [$config[$key]];
                        } else {
                            $config = [$key => 5];
                        }

                        $t = $config[$key];
                        /** @psalm-check-type-exact $t = 5|list{mixed}|mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'offsetOfAnUnsealedShapeByAUnionOfAListedAndAnUnlistedKeyIsEitherValue' => [
                'code' => '<?php
                    /** @param array{id: int, ...<string, string>} $row */
                    function listedFirst(array $row, bool $useId): void {
                        $key = $useId ? "id" : "name";
                        $v = $row[$key];
                        /** @psalm-check-type-exact $v = int|string */
                    }

                    /** @param array{id: int, ...<string, string>} $row */
                    function unlistedFirst(array $row, bool $useId): void {
                        $key = $useId ? "name" : "id";
                        $v = $row[$key];
                        /** @psalm-check-type-exact $v = int|string */
                    }

                    /** @param array{id: int, ...<string, string>}|array{id: float, ...<string, bool>} $row */
                    function ofEitherShape(array $row, bool $useId): void {
                        $key = $useId ? "id" : "name";
                        $v = $row[$key];
                        /** @psalm-check-type-exact $v = scalar */
                    }',
            ],
            'offsetWithAVariableKeyOfAShapeWhoseOtherKeysHoldAnyValueIsAnyValue' => [
                'code' => '<?php
                    function getData(): array {
                        return [];
                    }

                    /** @return array{status: int, ...<string, string>} */
                    function getTypedData(): array {
                        return ["status" => 1];
                    }

                    function getField(): string {
                        return "x";
                    }

                    $field = getField();

                    $data = getData();
                    if ($data["status"] !== "spam") {
                        $data["status"] = 1;
                    }
                    if (!isset($data[$field])) {
                        exit;
                    }
                    $afterConditionalWrite = $data[$field];

                    $data = getData();
                    $data["status"] = 1;
                    $afterWrite = $data[$field];

                    $typedData = getTypedData();
                    $typedFallback = $typedData[$field];

                    $listedField = rand(0, 1) ? "x" : "status";
                    $oneOfTheKeysIsListed = $data[$listedField];',
                'assertions' => [
                    '$afterConditionalWrite===' => 'mixed',
                    '$afterWrite===' => 'mixed',
                    '$typedFallback===' => 'int|string',
                    '$oneOfTheKeysIsListed===' => '1|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'offsetWithARangeKeyPartlyOutsideTheKeysOfAShapeWhoseOtherKeysHoldAnyValueIsAnyValue' => [
                'code' => '<?php
                    /** @return array{0: int, ...<int<0, 5>, mixed>} */
                    function getData(): array {
                        return [1];
                    }

                    $data = getData();
                    $i = rand(3, 10);
                    $value = $data[$i];',
                'assertions' => [
                    '$value===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment', 'PossiblyInvalidArrayOffset'],
            ],
            'offsetOfALiteralAndARangePartlyOutsideTheKeysOfAShapeIsAValueOfTheShape' => [
                'code' => '<?php
                    /** @return array{0: int, 1?: int} */
                    function getData(): array {
                        return [1];
                    }

                    /** @return 0|int<2, 3> */
                    function getOffset(): int {
                        return 0;
                    }

                    $data = getData();
                    $value = $data[getOffset()];',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'offsetOfATemplateWithSeveralTypesWithoutOffsetsAndAStringIsTheOffsetOfTheString' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T|string $s
                     * @return non-empty-string
                     */
                    function f($s): string {
                        return $s[0];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'issetOffsetOfATemplateWithSeveralTypesWithoutOffsetsAndAStringIsNotInvalid' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T|string $s
                     */
                    function f($s): bool {
                        return isset($s[0]);
                    }',
            ],
            'offsetOfLiteralsPartlyOutsideTheKeysOfAShapeIsAValueOfTheShape' => [
                'code' => '<?php
                    /** @var array{a: string, b: int} $shape */
                    $shape = [];
                    /** @var \'a\'|\'c\' $key */
                    $key = \'a\';
                    /** @var list{string, int} $list */
                    $list = [];
                    /** @var 1|5 $index */
                    $index = 1;
                    /** @var \'a\'|\'b\'|\'c\' $any */
                    $any = \'a\';

                    $from_shape = $shape[$key];
                    $from_list = $list[$index];
                    $from_both = $shape[$any];',
                'assertions' => [
                    '$from_shape===' => 'string',
                    '$from_list===' => 'int',
                    '$from_both===' => 'int|string',
                ],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'stringOffsetOfAnUnsealedShapeWithNonEmptyStringKeysIsAValueOfTheShape' => [
                'code' => '<?php
                    /** @param array{debug?: 1, ...<non-empty-string, string>} $options */
                    function option(string $name, array $options): string|int
                    {
                        $value = $options[$name];
                        /** @psalm-check-type-exact $value = string|1 */

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
                'php_version' => '8.0',
            ],
            'unsetAStringOffsetOfAnUnsealedShapeWithNonEmptyStringKeys' => [
                'code' => '<?php
                    function clear(string $name): void
                    {
                        unset($_ENV[$name], $_SERVER[$name]);
                    }',
            ],
            'offsetAssignedInElseKeepsItsTypeAfterTheIf' => [
                'code' => '<?php
                    /** @param array<string, mixed> $o */
                    function f(array $o): string {
                        if ($o["m"]) {
                            echo "m";
                        }
                        if (is_string($o["w"])) {
                            if (null !== $o["r"]) {
                                echo "r";
                            }
                        } else {
                            $o["w"] = "x";
                            if (isset($o["i"])) {
                                foreach ($o["h"] as $_) {
                                    echo "h";
                                }
                            }
                            if ($o["m"]) {
                                echo "m";
                            }
                        }
                        return $o["w"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'offsetOfAnArrayUnionCombinedWithAShapeDeclaringItIsNotOptional' => [
                'code' => '<?php
                    function f(array $a, bool $c): int {
                        $x = $c ? $a + ["alpha" => 0] : ["red" => 1, "alpha" => 2];
                        return (int) $x["red"];
                    }',
            ],
            'offsetOfAnIntArrayUnionCombinedWithAShapeDeclaringItIsNotOptional' => [
                'code' => '<?php
                    /** @param array<array-key, int> $a */
                    function f(array $a, bool $c): int {
                        $x = $c ? $a + ["alpha" => 0] : ["red" => 1, "alpha" => 2];
                        return $x["red"];
                    }',
            ],
            'offsetOfUnsealedArrayNarrowedInIfWithoutElseIsNotOptional' => [
                'code' => '<?php
                    function f(array $a): string {
                        if ($a["c"] === null) {
                            if (is_string($a["k"])) {
                                echo "x";
                            }
                            return (string) $a["k"];
                        }
                        return "";
                    }',
            ],
            'offsetOfUnsealedArrayNarrowedInIfAndElseifIsNotOptional' => [
                'code' => '<?php
                    function f(array $a): string {
                        if ($a["c"] === null) {
                            if (is_string($a["k"])) {
                                echo "x";
                            } elseif (is_int($a["j"])) {
                                echo "y";
                            }
                            return (string) $a["k"] . (string) $a["j"];
                        }
                        return "";
                    }',
            ],
            'offsetOfUnsealedArrayNarrowedInLoopIsNotOptional' => [
                'code' => '<?php
                    function f(array $a): void {
                        if ($a["c"] === null) {
                            foreach ([1, 2] as $_) {
                                if (is_string($a["k"])) {
                                    echo "x";
                                }
                            }
                        }
                    }',
            ],
            'offsetOfGenericArrayAssignedItsValueTypeInIfWithoutElseIsNotOptional' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a, bool $b): int {
                        $a["c"] = 1;
                        if ($b) {
                            $a["k"] = 5;
                        }
                        return $a["k"];
                    }',
            ],
            'offsetOfUnsealedArrayComparedInIfWithoutElseStaysDefined' => [
                'code' => '<?php
                    /** @param array{c: null, ...<string, int>} $a */
                    function f(array $a): int {
                        if ($a["k"] === 5) {
                            echo "x";
                        }
                        return $a["k"];
                    }',
            ],
            'nullCoalesceOnArrayAccessObjectIsNeverNull' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}

                    /** @implements ArrayAccess<string, Foo> */
                    final class FooMap implements ArrayAccess
                    {
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                        public function offsetExists(mixed $offset): bool { return false; }
                        public function offsetGet(mixed $offset): ?Foo { return null; }
                    }

                    $map = new FooMap();
                    $key = (string) rand();
                    $foo = $map[$key] ?? new Foo();
                    $int = $map[$key] ?? 5;
                    $null = $map[$key] ?? null;
                    PHP,
                'assertions' => [
                    '$foo===' => 'Foo',
                    '$int===' => '5|Foo',
                    '$null===' => 'Foo|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfANullableArrayIsReadInsideTheGuardsThatNarrowIt' => [
                'code' => '<?php
                    /** @param array<string, list<string>>|null $lists */
                    function guarded(?array $lists): int {
                        if (isset($lists["codes"]) && is_array($lists["codes"])) {
                            return count($lists["codes"]);
                        }

                        if ($lists !== null && is_array($lists["codes"] ?? null)) {
                            return 1;
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType', 'DocblockTypeContradiction'],
                'php_version' => '8.1',
            ],
            'coalesceOnAnIntKeyThatMayBeMissingKeepsTheFoundType' => [
                'code' => '<?php
                    $a = [1 => "Hello"];
                    $s = $a[rand(0, 1) ? 1 : 0] ?? "World";',
                'assertions' => [
                    '$s===' => "'Hello'|'World'",
                ],
            ],
            'coalesceOnAStringKeyThatMayBeMissingKeepsTheFoundType' => [
                'code' => '<?php
                    $a = ["x" => 5];
                    $s = $a[rand(0, 1) ? "x" : "y"] ?? 0;',
                'assertions' => [
                    '$s===' => '0|5',
                ],
            ],
            'issetOnAKeyThatMayBeMissingIsNotRedundant' => [
                'code' => '<?php
                    $a = [1 => "Hello"];
                    if (isset($a[rand(0, 1) ? 1 : 0])) {
                        $s = $a[1];
                    } else {
                        $s = null;
                    }',
                'assertions' => [
                    '$s===' => "'Hello'|null",
                ],
            ],
            'coalesceOnAKeyOfOneShapeOfAUnionKeepsItsType' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: string} $x */
                    function f(array $x): int {
                        return $x["a"] ?? 0;
                    }',
            ],
            'issetOfSeveralLiteralKeysOnAShapeOrArrayAccessDefinesTheOffset' => [
                'code' => '<?php
                    /** @var array{num?: int, track?: int}|ArrayAccess<string, int> $tags */
                    $tags = $_GET["x"];
                    /** @var "num"|"track" $key */
                    $key = $_GET["y"];
                    if (isset($tags[$key])) {
                        $a = $tags[$key];
                    } else {
                        $a = 0;
                    }

                    $b = isset($tags[$key]) && $tags[$key] > 1;',
                'assertions' => [
                    '$a===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceOfSeveralLiteralKeysOnAShapeOrArrayAccessIsNotPossiblyUndefined' => [
                'code' => '<?php
                    /** @var array{num?: int, track?: int}|ArrayAccess<string, int> $tags */
                    $tags = $_GET["x"];
                    /** @var "num"|"track" $key */
                    $key = $_GET["y"];
                    $a = $tags[$key] ?? 0;',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfSeveralLiteralKeysOnAnArrayOrUntypedArrayAccessIsNotPossiblyUndefined' => [
                'code' => '<?php
                    /** @var array<string, int|string>|ArrayAccess $tags */
                    $tags = $_GET["x"];
                    /** @var "num"|"track" $key */
                    $key = $_GET["y"];
                    $a = $tags[$key] ?? 0;
                    $b = isset($tags[$key]) ? $tags[$key] : 0;
                    $c = isset($tags[$key]) && is_string($tags[$key]) ? $tags[$key] : "";',
                'assertions' => [
                    '$a===' => 'int|mixed|string',
                    '$b===' => 'int|mixed|string',
                    '$c===' => 'string',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'checkOfTheValueOfACoalescedOffsetOnAnArrayOrArrayAccessNarrowsTheRead' => [
                'code' => '<?php
                    /** @var array<string, int|string>|ArrayAccess<string, int|string> $t */
                    $t = $_GET["x"];
                    $a = is_string($t["k"] ?? null) ? $t["k"] : "";
                    /** @var array<string, mixed> $p */
                    $p = $_GET["y"];
                    $b = is_string($p["data"]["n"] ?? null) ? $p["data"]["n"] : "";',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'issetOfSeveralLiteralKeysKeepsTheValueTypesOfAllObjects' => [
                'code' => '<?php
                    /** @var array{num?: int}|ArrayAccess<string, int>|ArrayObject<string, string> $tags */
                    $tags = $_GET["x"];
                    /** @var "num"|"track" $key */
                    $key = $_GET["y"];
                    if (isset($tags[$key])) {
                        $a = $tags[$key];
                    } else {
                        $a = 0;
                    }',
                'assertions' => [
                    '$a===' => 'int|null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceOfSeveralLiteralKeysOnAShapeOrAnUntypedArrayAccessIsNotPossiblyUndefined' => [
                'code' => '<?php
                    /**
                     * @param array{num?: int, track?: int}|ArrayAccess $tags
                     * @param "num"|"track" $key
                     */
                    function f(array|ArrayAccess $tags, string $key): mixed {
                        return $tags[$key] ?? [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'issetAndCheckOfSeveralLiteralKeysOnAShapeOrAnUntypedArrayAccessNarrowsTheOffset' => [
                'code' => '<?php
                    /** @var array{num?: int, track?: int}|ArrayAccess $tags */
                    $tags = $_GET["x"];
                    /** @var "num"|"track" $key */
                    $key = $_GET["y"];
                    if (isset($tags[$key]) && is_string($tags[$key])) {
                        $a = $tags[$key];
                    } else {
                        $a = "";
                    }',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'checkInACoalesceOfAnOffsetOfAMixedOffsetNarrowsTheOffset' => [
                'code' => '<?php
                    /** @param array<string, mixed> $payload */
                    function commandName(array $payload): string {
                        if (is_string($payload["data"]["commandName"] ?? null)) {
                            return $payload["data"]["commandName"];
                        }
                        return "";
                    }

                    /** @param array<string, mixed> $config */
                    function firstHost(array $config): string {
                        if (is_array($config["write"]["host"] ?? null)) {
                            $host = $config["write"]["host"][0];
                            return is_string($host) ? $host : "";
                        }
                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'offsetsOfANestedPathOfAMixedItemAfterAnIssetOfItAreNoMixedAccess' => [
                'code' => '<?php
                    function f(array $a, string $k): mixed {
                        if (isset($a["x"]["y"])) {
                            return isset($a["x"]["y"][$k]["css"]) ? $a["x"]["y"][$k]["css"] : null;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
                'php_version' => '8.1',
            ],
            'coalesceOfSeveralLiteralKeysOnAShapeOrAnArrayAccessOfATemplateIsNotPossiblyUndefined' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{num?: T, track?: T}|ArrayAccess<string, T> $tags
                     * @param "num"|"track" $key
                     * @return T|null
                     */
                    function f(array|ArrayAccess $tags, string $key): mixed {
                        return $tags[$key] ?? null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceOfAnOffsetOfAnArrayAccessWhoseOffsetGetHasItsOwnTemplateKeepsTheReadType' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, string> */
                    final class Same implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return $offset !== ""; }
                        /**
                         * @template K of string
                         * @param K $offset
                         * @return K
                         */
                        public function offsetGet(mixed $offset): string { return $offset; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    /**
                     * @param array{num?: "num"}|Same $r
                     * @return "num"
                     */
                    function f(array|Same $r): string {
                        return $r["num"] ?? "num";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'appendToASplDoublyLinkedList' => [
                'code' => '<?php
                    /** @var SplDoublyLinkedList<int> $dll */
                    $dll = new SplDoublyLinkedList();
                    $dll[] = 42;
                    $dll[0] = 43;

                    $queue = new SplQueue();
                    $queue[] = "a";',
            ],
            'coalesceOnOptionalKeysWithComputedOffset' => [
                'code' => '<?php
                    /** @return array{a?: int, b?: int} */
                    function getKeys(): array {
                        return [];
                    }

                    /** @return "a"|"b" */
                    function getKey(): string {
                        return "a";
                    }

                    $keys = getKeys();
                    $call = $keys[getKey()] ?? "none";
                    $concat = $keys[getKey() . ""] ?? 0;
                    $nullable = rand(0, 1) ? getKey() : null;
                    $nested = $keys[$nullable ?? "a"] ?? 0;
                ',
                'assertions' => [
                    '$call===' => "'none'|int",
                    '$concat' => 'int',
                    '$nested' => 'int',
                ],
            ],
            'coalesceOffsetAssignmentsStayInContext' => [
                'code' => '<?php
                    /** @var array<int, int> $arr */
                    $arr = [];
                    $value = $arr[($key = rand(0, 9)) + 1] ?? 1;
                    $used = $key;
                ',
                'assertions' => [
                    '$value' => 'int',
                    '$used' => 'int<0, 9>',
                ],
            ],
            'offsetsOfAClassWithAMissingParentMayBeThoseOfAnArrayAccess' => [
                'code' => '<?php
                    final class Container extends Vendor\Container {}

                    final class A {
                        public function __construct(private Container $container) {}

                        public function read(): mixed {
                            return $this->container["logger"];
                        }

                        public function write(): void {
                            $this->container["logger"] = 1;
                            $this->container[] = 1;
                        }

                        public function forget(): bool {
                            unset($this->container["logger"]);

                            return isset($this->container["logger"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'MissingDependency', 'UndefinedMethod'],
                'php_version' => '8.1',
            ],
            'offsetsOfAnObjectWithAMissingInterfaceMayBeThoseOfAnArrayAccess' => [
                'code' => '<?php
                    interface Items extends Vendor\Items {}
                    abstract class Collection implements Vendor\Items {}

                    function read(Items $items): mixed {
                        return $items["k"];
                    }

                    function write(Collection $collection): void {
                        $collection["k"] = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'MissingDependency', 'UndefinedInterfaceMethod', 'UndefinedMethod'],
                'php_version' => '8.1',
            ],
            'offsetOfAnAliasedClassWithAMissingGrandparent' => [
                'code' => '<?php
                    class Base extends Vendor\Container {}
                    final class Container extends Base {}
                    class_alias(Container::class, "ContainerAlias");

                    /** @param ContainerAlias $container */
                    function read($container): mixed {
                        return $container["logger"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'MissingDependency', 'UndefinedMethod'],
                'php_version' => '8.1',
            ],
            'missingOffsetPassedByReferenceIsNull' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|null $dst
                     * @param-out array<string, int> $dst
                     */
                    function fill(?array &$dst): void {
                        $dst = ["n" => 1];
                    }

                    /** @param list<int> $dst */
                    function sortIt(array &$dst): void {}

                    function f(): void {
                        $empty = [];
                        fill($empty["x"]);

                        $nested = [];
                        fill($nested["a"]["b"]);

                        $shape = ["present" => [1]];
                        fill($shape["missing"]);
                        sortIt($shape["present"]);
                    }',
            ],
            'offsetThatIsNoKeyOfTheRestOfAShapeIsCreatedByReferenceAndByCoalesceAssignment' => [
                'code' => '<?php
                    function set(?string &$s): void { $s = "x"; }

                    /** @param array{id: string, ...<int, string>} $a */
                    function passed(array $a): void { set($a["name"]); }

                    /** @param array{id: string, ...<int, string>} $a */
                    function referenced(array $a): void {
                        $r = &$a["name"];
                        $r = "x";
                    }

                    /** @param array{id: string, ...<int, string>} $a */
                    function coalesced(array $a): string {
                        $a["name"] ??= "x";
                        return $a["name"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'issetArrayAccessOffsetHasTheValueTypeOfTheObject' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @implements ArrayAccess<int, T>
                     */
                    abstract class Coll implements ArrayAccess {
                        /** @return T|null */
                        abstract public function offsetGet(mixed $offset): mixed;
                    }

                    /** @param ArrayAccess<string, stdClass> $a */
                    function f(ArrayAccess $a): bool {
                        return !empty($a["x"]);
                    }

                    /** @param ArrayObject<int, stdClass> $a */
                    function h(ArrayObject $a): bool {
                        return !empty($a[0]);
                    }

                    /** @param Coll<stdClass> $c */
                    function i(Coll $c): bool {
                        return !empty($c[0]);
                    }

                    function j(ArrayAccess $a): bool {
                        return !empty($a[0]);
                    }

                    /** @param mixed $owner */
                    function g($owner): bool {
                        return empty($owner["type"]) || empty($owner["id"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'destructureArrayAccessObjectThatIsNotTraversable' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, string> */
                    final class Bag implements ArrayAccess {
                        /** @param int $offset */
                        public function offsetExists($offset): bool { return true; }
                        /** @param int $offset */
                        public function offsetGet($offset): string { return ""; }
                        /**
                         * @param ?int $offset
                         * @param string $value
                         */
                        public function offsetSet($offset, $value): void {}
                        /** @param int $offset */
                        public function offsetUnset($offset): void {}
                    }

                    [$first, $second] = new Bag();',
                'assertions' => [
                    '$first===' => 'string',
                    '$second===' => 'string',
                ],
            ],
            'destructureArrayAccessObjectOfSelf' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, self> */
                    final class Bag implements ArrayAccess {
                        /** @param int $offset */
                        public function offsetExists($offset): bool { return true; }
                        /** @param int $offset */
                        public function offsetGet($offset): self { return $this; }
                        /**
                         * @param ?int $offset
                         * @param self $value
                         */
                        public function offsetSet($offset, $value): void {}
                        /** @param int $offset */
                        public function offsetUnset($offset): void {}
                        public function value(): int { return 1; }
                    }

                    function f(Bag $b): int {
                        [$v] = $b;
                        return $v->value();
                    }

                    [$first] = new Bag();',
                'assertions' => [
                    '$first===' => 'Bag',
                ],
            ],
            'destructureArrayAccessObjectOfSelfDeclaredInParent' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, self> */
                    class Bag implements ArrayAccess {
                        /** @param int $offset */
                        public function offsetExists($offset): bool { return true; }
                        /** @param int $offset */
                        public function offsetGet($offset): self { return $this; }
                        /**
                         * @param ?int $offset
                         * @param self $value
                         */
                        public function offsetSet($offset, $value): void {}
                        /** @param int $offset */
                        public function offsetUnset($offset): void {}
                    }

                    final class SubBag extends Bag {}

                    [$first] = new SubBag();',
                'assertions' => [
                    '$first===' => 'Bag',
                ],
            ],
            'destructureArrayAccessObjectOfStatic' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, static> */
                    abstract class Bag implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): static { return $this; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    final class SubBag extends Bag {}

                    [$first] = new SubBag();',
                'assertions' => [
                    '$first===' => 'SubBag',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'destructureTraversableArrayAccessInterfaceOfSelf' => [
                'code' => '<?php
                    /**
                     * @extends ArrayAccess<int, self>
                     * @extends Traversable<int, self>
                     */
                    interface Bag extends ArrayAccess, Traversable {
                        public function value(): int;
                    }

                    function f(Bag $b): int {
                        [$v] = $b;
                        return $v->value();
                    }',
            ],
            'destructureArrayAccessObjectGivesWhatOffsetGetGivesNotWhatItIterates' => [
                'code' => '<?php
                    /**
                     * @implements ArrayAccess<string, int>
                     * @implements IteratorAggregate<int, string>
                     */
                    final class WordCounts implements ArrayAccess, IteratorAggregate {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): int { return 0; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                        public function getIterator(): Iterator { return new ArrayIterator(["the"]); }
                    }

                    /** @implements IteratorAggregate<int, string> */
                    final class Counts implements ArrayAccess, IteratorAggregate {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): int { return 0; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                        public function getIterator(): Iterator { return new ArrayIterator(["the"]); }
                    }

                    final class Item {}

                    /** @var SplObjectStorage<Item, string> */
                    $labels = new SplObjectStorage();

                    ["the" => $n] = new WordCounts();
                    [["the" => $nested]] = [new WordCounts()];
                    [$unannotated] = new Counts();
                    [$label] = $labels;',
                'assertions' => [
                    '$n===' => 'int',
                    '$nested===' => 'int',
                    '$unannotated===' => 'int',
                    '$label===' => 'string',
                ],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'destructureAnArrayAccessIntersectedWithATraversable' => [
                'code' => '<?php
                    /** @param Traversable<int, string>&ArrayAccess<int, float> $x */
                    function f($x): float {
                        [$v] = $x;
                        return $v;
                    }

                    /** @param ArrayAccess<int, float> $x */
                    function g($x): float {
                        [$v] = $x;
                        return $v;
                    }',
            ],
            'destructureADomCollectionOrASimpleXmlElementGivesWhatTheirOffsetGives' => [
                'code' => '<?php
                    /** @param DOMNodeList<DOMNode> $nodes */
                    function first(DOMNodeList $nodes): ?DOMNode {
                        [$first] = $nodes;
                        return $first;
                    }

                    /** @param DOMNamedNodeMap<DOMAttr> $attributes */
                    function attribute(DOMNamedNodeMap $attributes): ?DOMAttr {
                        ["x" => $x] = $attributes;
                        return $x;
                    }

                    function element(SimpleXMLElement $element): ?SimpleXMLElement {
                        [$first] = $element;
                        return $first;
                    }

                    /** @param DOMNodeList<DOMNode>|list{int} $nodes */
                    function firstOfEither($nodes): DOMNode|int|null {
                        [$first] = $nodes;
                        return $first;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'destructureAnIterableIntersectedWithATemplateOfAnArrayAccess' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<int, string>
                     * @param iterable<int, string>&T $value
                     */
                    function first($value): ?string {
                        [$first] = $value;
                        return $first;
                    }',
            ],
            'destructureATemplateBoundToADomCollectionOrASimpleXmlElement' => [
                'code' => '<?php
                    /**
                     * @template T of DOMNodeList<DOMNode>
                     * @param Countable&T $nodes
                     */
                    function first($nodes): ?DOMNode {
                        [$first] = $nodes;
                        return $first;
                    }

                    /**
                     * @template T of SimpleXMLElement
                     * @param Countable&T $element
                     */
                    function element($element): ?SimpleXMLElement {
                        [$first] = $element;
                        return $first;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'destructureAResourceBundleGivesWhatItsOffsetGives' => [
                'code' => '<?php
                    function read(ResourceBundle $bundle): void {
                        ["Currencies" => $currencies, 0 => $first] = $bundle;
                        /** @psalm-check-type-exact $currencies = ResourceBundle|array<array-key, mixed>|int|string|null */
                        /** @psalm-check-type-exact $first = ResourceBundle|array<array-key, mixed>|int|string|null */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'destructureAnObjectOfAClassWithAnUnknownParentAsItsOffsetIsRead' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    final class Container extends Vendor\Container {}

                    function unknownParent(): mixed {
                        /** @psalm-suppress MissingDependency */
                        $c = new Container();
                        /** @psalm-suppress MixedAssignment */
                        ["a" => $x] = $c;
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'destructureAnObjectOfAnUnknownClassAsItsOffsetIsRead' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    function unknownClassDestructuring(Vendor\Unknown $u): mixed {
                        /** @psalm-suppress MixedAssignment */
                        ["a" => $x] = $u;
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'destructureArrayAccessObjectGivesTheReturnTypeOfItsOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int|string> */
                    final class Narrow implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): int { return 0; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    final class Foo {}

                    /** @implements ArrayAccess<string, Foo> */
                    final class FooMap implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): ?Foo { return null; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    /** @implements ArrayAccess<int, mixed> */
                    abstract class Bag implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): static { return $this; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    final class SubBag extends Bag {}

                    /**
                     * @implements ArrayAccess<string, int>
                     * @implements IteratorAggregate<int, string>
                     */
                    final class WordCounts implements ArrayAccess, IteratorAggregate {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): int { return 0; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                        public function getIterator(): Iterator { return new ArrayIterator(["the"]); }
                    }

                    /**
                     * @implements ArrayAccess<int, WordCounts>
                     * @implements IteratorAggregate<int, string>
                     */
                    final class Documents implements ArrayAccess, IteratorAggregate {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): WordCounts { return new WordCounts(); }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                        public function getIterator(): Iterator { return new ArrayIterator(["the"]); }
                    }

                    /** @implements ArrayAccess<int, string> */
                    final class IgnoredNullMap implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        /**
                         * @psalm-ignore-nullable-return
                         */
                        public function offsetGet(mixed $offset): ?string { return null; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    ["k" => $narrower] = new Narrow();
                    ["x" => $nullable] = new FooMap();
                    [$first] = new SubBag();
                    [["the" => $nested]] = new Documents();
                    [$ignored] = new IgnoredNullMap();',
                'assertions' => [
                    '$narrower===' => 'int',
                    '$nullable===' => 'Foo|null',
                    '$first===' => 'SubBag',
                    '$nested===' => 'int',
                    '$ignored===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'listIsLongerWhenItsCountIsNotTheNumberOfItsRequiredItems' => [
                'code' => '<?php
                    function first(string $cell): string {
                        $parts = explode("|", $cell, 2);
                        if (count($parts) === 1) {
                            return "";
                        }

                        return $parts[1];
                    }

                    function second(string $cell): string {
                        $parts = explode("|", $cell, 2);
                        if (count($parts) !== 1) {
                            return $parts[1];
                        }

                        return "";
                    }

                    function third(string $cell): string {
                        $parts = explode("|", $cell, 2);
                        if (count($parts) == 1) {
                            return "";
                        }

                        return $parts[1];
                    }',
            ],
            'listWithSeveralOptionalItemsIsLongerWhenItsCountIsNotTheNumberOfItsRequiredItems' => [
                'code' => '<?php
                    /** @var list{0: string, 1?: string, 2?: string} $parts */
                    $parts = [];
                    if (count($parts) === 1) {
                        exit;
                    }

                    $x = $parts;',
                'assertions' => [
                    '$x===' => 'list{0: string, 1: string, 2?: string}',
                ],
            ],
            'listIsShorterWhenItsCountIsNotTheNumberOfAllItsItems' => [
                'code' => '<?php
                    /** @param list{string, int}|list{string, int, bool} $row */
                    function parse(array $row): string {
                        if (count($row) === 3) {
                            return $row[2] ? "yes" : "no";
                        }

                        return pair($row);
                    }

                    /** @param list{string, int} $pair */
                    function pair(array $pair): string {
                        return $pair[0] . $pair[1];
                    }',
            ],
            'listWithSeveralOptionalItemsIsShorterWhenItsCountIsNotTheNumberOfAllItsItems' => [
                'code' => '<?php
                    /** @var list{0: string, 1?: string, 2?: string} $parts */
                    $parts = [];
                    if (count($parts) === 3) {
                        exit;
                    }

                    $x = $parts;',
                'assertions' => [
                    '$x===' => 'list{0: string, 1?: string}',
                ],
            ],
            'listOfOneOptionalItemIsEmptyWhenItsCountIsNotOne' => [
                'code' => '<?php
                    /** @var list{0?: string} $parts */
                    $parts = [];
                    if (count($parts) === 1) {
                        exit;
                    }

                    $x = $parts;',
                'assertions' => [
                    '$x===' => 'array<never, never>',
                ],
            ],
            'unsealedListIsNotShorterWhenItsCountIsNotTheNumberOfItsKnownItems' => [
                'code' => '<?php
                    /** @var list{0: string, 1?: string, 2?: string, ...<string>} $parts */
                    $parts = [];
                    if (count($parts) === 3) {
                        exit;
                    }

                    $x = $parts;',
                'assertions' => [
                    '$x===' => 'list{0: string, 1?: string, 2?: string, ...<string>}',
                ],
            ],
            'sealedListLosesTheItemsPastItsUpperCount' => [
                'code' => '<?php
                    /** @var list{0: string, 1?: int, 2?: bool, 3?: float} $parts */
                    $parts = [];
                    if (count($parts) >= 3) {
                        exit;
                    }

                    $x = $parts;',
                'assertions' => [
                    '$x===' => 'list{0: string, 1?: int}',
                ],
            ],
            'listIsNotNarrowedWhenItsCountIsNotAnotherNumber' => [
                'code' => '<?php
                    /** @var list{0: string, 1?: string, 2?: string} $parts */
                    $parts = [];
                    if (count($parts) === 2) {
                        exit;
                    }

                    $x = $parts;',
                'assertions' => [
                    '$x===' => 'list{0: string, 1?: string, 2?: string}',
                ],
            ],
            'shapeIsNotNarrowedWhenItsCountIsNotTheNumberOfItsRequiredItems' => [
                'code' => '<?php
                    /** @var array{a: string, b?: string} $parts */
                    $parts = [];
                    if (count($parts) === 1) {
                        exit;
                    }

                    $x = $parts;',
                'assertions' => [
                    '$x===' => 'array{a: string, b?: string}',
                ],
            ],
            'allowEmptyList' => [
                'code' => '<?php
                    function test(): void {
                        $a = [];
                        /** @psalm-suppress RedundantFunctionCall */
                        $a = array_values($a);

                        /** @psalm-suppress RedundantConditionGivenDocblockType, NoValue, NullArrayOffset, PossiblyNullArrayOffset */
                        if (empty($a)
                            || count($a) > 1
                            || empty($a[array_key_first($a)])
                        ) {
                        }
                    }',
            ],
            'testBuildList' => [
                'code' => '<?php
                    $a = [];

                    if (random_int(0, 1)) {
                        $a []= 0;
                    }

                    if (random_int(0, 1)) {
                        $a []= 1;
                    }

                    $pre = $a;

                    $a []= 2;

                ',
                'assertions' => [
                    '$pre===' => 'list{0?: 0|1, 1?: 1}',
                    '$a===' => 'list{0: 0|1|2, 1?: 1|2, 2?: 2}',
                ],
            ],
            'testBuildListOther' => [
                'code' => '<?php
                    $list = [];
                    $entropy = random_int(0, 2);
                    if ($entropy === 0) {
                        $list[] = "A";
                    } elseif ($entropy === 1) {
                        $list[] = "B";
                    }

                    $list[] = "C";
                ',
                'assertions' => [
                    '$list===' => "list{0: 'A'|'B'|'C', 1?: 'C'}",
                ],
            ],
            'testBuildList3' => [
                'code' => '<?php
                    $a = [0];
                    if (random_int(0, 1)) {
                        $a []= 1;
                    }
                    if (random_int(0, 1)) {
                        $a []= 2;
                    }
                    $a []= 3;
                ',
                'assertions' => [
                    '$a===' => "list{0: 0, 1: 1|2|3, 2?: 2|3, 3?: 3}",
                ],
            ],
            'instanceOfStringOffset' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(): void { }
                    }
                    function bar (array $a): void {
                        if ($a["a"] instanceof A) {
                            $a["a"]->fooFoo();
                        }
                    }',
            ],
            'instanceOfIntOffset' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(): void { }
                    }
                    function bar (array $a): void {
                        if ($a[0] instanceof A) {
                            $a[0]->fooFoo();
                        }
                    }',
            ],
            'nonEmptyStringAccess' => [
                'code' => '<?php
                    /** @var non-empty-string $a */
                    $a = "blah";
                    $b = $a[0];',
                'assertions' => [
                    '$b===' => 'non-empty-string',
                ],
            ],
            'notEmptyStringOffset' => [
                'code' => '<?php
                    /**
                     * @param  array<string>  $a
                     */
                    function bar (array $a): string {
                        if ($a["bat"]) {
                            return $a["bat"];
                        }

                        return "blah";
                    }',
            ],
            'issetPropertyStringOffset' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, string> */
                        public $arr = [];
                    }
                    $a = new A();
                    if (!isset($a->arr["bat"]) || strlen($a->arr["bat"])) { }',
            ],
            'issetPropertyStringOffsetUndefinedClass' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    $a = new A();
                    /**
                     * @psalm-suppress UndefinedClass
                     */
                    if (!isset($a->arr["bat"]) || strlen($a->arr["bat"])) { }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArrayAccess'],
            ],
            'notEmptyIntOffset' => [
                'code' => '<?php
                    /**
                     * @param  array<string>  $a
                     */
                    function bar (array $a): string {
                        if ($a[0]) {
                            return $a[0];
                        }

                        return "blah";
                    }',
            ],
            'ignorePossiblyNullArrayAccess' => [
                'code' => '<?php
                    $a = rand(0, 1) ? [1, 2] : null;
                    echo $a[0];',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAccess'],
            ],
            'ignoreEmptyArrayAccess' => [
                'code' => '<?php
                    $arr = [];
                    $x = $arr[0];
                    if (isset($arr[0]) && $arr[0]) { }',
                'assertions' => [
                    '$x' => 'mixed',
                ],
                'ignored_issues' => ['EmptyArrayAccess', 'MixedAssignment'],
            ],
            'objectLikeWithoutKeys' => [
                'code' => '<?php
                    function takesInt(int $i): void {}
                    function takesString(string $s): void {}
                    function takesBool(bool $b): void {}

                    /**
                     * @param array{int, string, bool} $b
                     */
                    function a(array $b): void {
                        takesInt($b[0]);
                        takesString($b[1]);
                        takesBool($b[2]);
                    }',
            ],
            'stringKeysWithInts' => [
                'code' => '<?php
                    $array = ["01" => "01", "02" => "02"];

                    foreach ($array as $key => $value) {
                        $len = strlen($key);
                    }',
            ],
            'listAssignmentKeyOffset' => [
                'code' => '<?php
                    $a = [];
                    list($a["foo"]) = explode("+", "a+b");
                    echo $a["foo"];',
            ],
            'objectlikeOptionalNamespacedParam' => [
                'code' => '<?php
                    namespace N;

                    /**
                     * @psalm-param array{key?:string} $p
                     */
                    function f(array $p): void
                    {
                        echo isset($p["key"]) ? $p["key"] : "";
                    }',
            ],
            'unsetOfAnElementOfAnArrayAccessItemReadsTheItemWithOffsetGet' => [
                'code' => '<?php
                    /** @param ArrayObject<string, ArrayObject<string, int>> $collections */
                    function removeFromObject(ArrayObject $collections, string $collection, string $name): void
                    {
                        unset($collections[$collection][$name]);
                    }

                    /** @param ArrayObject<string, ArrayObject<string, ArrayObject<string, int>>> $collections */
                    function removeFromDeepObject(ArrayObject $collections, string $a, string $b, string $c): void
                    {
                        unset($collections[$a][$b][$c]);
                    }

                    /** @param ArrayObject<string, array<string, int>> $collections */
                    function removeFromArray(ArrayObject $collections, string $collection, string $name): void
                    {
                        unset($collections[$collection][$name]);
                    }

                    /** @param array<string, ArrayObject<string, int>> $collections */
                    function removeFromArrayOfObjects(array $collections, string $collection, string $name): void
                    {
                        unset($collections[$collection][$name]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unsetTKeyedArrayOffset' => [
                'code' => '<?php
                    $x1 = ["a" => "value"];
                    unset($x1["a"]);

                    $x2 = ["a" => "value", "b" => "value"];
                    unset($x2["a"]);

                    $x3 = ["a" => "value", "b" => "value"];
                    $k = "a";
                    unset($x3[$k]);',
                'assertions' => [
                    '$x1===' => 'array<never, never>',
                    '$x2===' => "array{b: 'value'}",
                    '$x3===' => "array{b: 'value'}",
                ],
            ],
            'possiblyUndefinedArrayOffsetKeyedArray' => [
                'code' => '<?php
                    $d = [];
                    if (!rand(0,1)) {
                        $d[0] = "a";
                    }

                    $x = $d[0];',
                'assertions' => [
                    '$x===' => '\'a\'',
                ],
                'ignored_issues' => ['PossiblyUndefinedArrayOffset'],
            ],
            'domNodeListAccessible' => [
                'code' => '<?php
                    $doc = new DOMDocument();
                    $doc->loadXML("<node key=\"value\"/>");
                    $e = $doc->getElementsByTagName("node")[0];',
                'assertions' => [
                    '$e' => 'DOMElement|null',
                ],
            ],
            'getOnArrayAccess' => [
                'code' => '<?php
                    /** @param ArrayAccess<int, string> $a */
                    function foo(ArrayAccess $a) : string {
                        return $a[0];
                    }',
            ],
            'mixedKeyMixedOffset' => [
                'code' => '<?php
                    function example(array $x, $y) : void {
                        echo $x[$y];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArrayOffset', 'MissingParamType'],
            ],
            'suppressPossiblyUndefinedStringArrayOffset' => [
                'code' => '<?php
                    /** @var array{a?:string} */
                    $entry = ["a"];

                    ["a" => $elt] = $entry;
                    strlen($elt);
                    strlen($entry["a"]);',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedArrayOffset'],
            ],
            'noRedundantConditionOnMixedArrayAccess' => [
                'code' => '<?php
                    /** @var array<int, int> */
                    $b = [];

                    /** @var array<int, int> */
                    $c = [];

                    /** @var array<int, mixed> */
                    $d = [];

                    if (!empty($d[0]) && !isset($c[$d[0]])) {
                        if (isset($b[$d[0]])) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayOffset'],
            ],
            'unsetOfAnOffsetOfAnEmptyArrayIsNoEmptyArrayAccess' => [
                'code' => '<?php
                    /** @param array<string, int> $defaults */
                    function withoutDefaults(array $defaults): array {
                        $properties = [];
                        foreach ($defaults as $key => $_default) {
                            unset($properties[$key]);
                            unset($properties[$key]["nested"]);
                        }

                        return $properties;
                    }',
            ],
            'noEmptyArrayAccessInLoop' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedAssignment
                     * @psalm-suppress MixedOperand
                     * @psalm-suppress MixedArrayAssignment
                     * @param mixed[] $line
                     */
                    function _renderCells(array $line): void {
                      foreach ($line as $cell) {
                        $cellOptions = [];
                        if (is_array($cell)) {
                          $cellOptions = $cell[1];
                        }
                        if (isset($cellOptions[0])) {
                          $cellOptions[0] = $cellOptions[0] . "b";
                        } else {
                          $cellOptions[0] = "b";
                        }
                      }
                    }',
            ],
            'arrayAccessPropertyAssertion' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        /** @var array<int, string> */
                        public $arr = [];
                    }

                    /** @var array<A> */
                    $as = [];

                    if (!$as
                        || !$as[0] instanceof B
                        || !$as[0]->arr
                    ) {
                        return null;
                    }

                    $b = $as[0]->arr;',
            ],
            'arrayAccessAfterPassByref' => [
                'code' => '<?php
                    class Arr {
                        /**
                         * @param mixed $c
                         * @return mixed
                         */
                        public static function pull(array &$a, string $b, $c = null) {
                            return $a[$b] ?? $c;
                        }
                    }

                    function _renderButton(array $settings): void {
                        Arr::pull($settings, "a", true);

                        if (isset($settings["b"])) {
                            Arr::pull($settings, "b");
                        }

                        if (isset($settings["c"])) {}
                    }',
            ],
            'arrayKeyChecks' => [
                'code' => '<?php
                    /**
                     * @param  string[] $arr
                     */
                    function foo(array $arr) : void {
                        if (!$arr) {
                            return;
                        }

                        foreach ($arr as $i => $_) {}

                        if ($i === "hello") {}
                        if ($i !== "hello") {}
                        if ($i === 5) {}
                        if ($i !== 5) {}
                        if (is_string($i)) {}
                        if (is_int($i)) {}

                        foreach ($arr as $i => $_) {}

                        if ($i === "hell") {
                            $i = "hellp";
                        }

                        if ($i === "hel") {}
                    }',
            ],
            'arrayKeyChecksAfterDefinition' => [
                'code' => '<?php
                    /**
                     * @param  string[] $arr
                     */
                    function foo(array $arr) : void {
                        if (!$arr) {
                            return;
                        }

                        foreach ($arr as $i => $_) {}

                        if ($i === "hell") {
                            $i = "hellp";
                        }

                        if ($i === "hel") {}
                    }',
            ],
            'allowMixedTypeCoercionArrayKeyAccess' => [
                'code' => '<?php
                    /**
                     * @param array<array-key, int> $i
                     * @param array<int, string> $arr
                     */
                    function foo(array $i, array $arr) : void {
                        foreach ($i as $j => $k) {
                            echo $arr[$j];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayTypeCoercion'],
            ],
            'allowNegativeStringOffset' => [
                'code' => '<?php
                    $a = "hello";
                    echo $a[-5];
                    echo $a[-4];
                    echo $a[-3];
                    echo $a[-2];
                    echo $a[-1];
                    echo $a[0];
                    echo $a[1];
                    echo $a[2];
                    echo $a[3];
                    echo $a[4];',
            ],
            'offsetOfAStringThatHoldsAnInt' => [
                'code' => '<?php
                    /** @param decimal-int-string $digits */
                    function f(string $s, string $digits): string {
                        $s[$digits] = "x";
                        return $s[$digits];
                    }

                    $letters = "abcdefghijklmnop";
                    $first = $letters["1"];
                    $second = $letters["-2"];
                    $third = "abc"[" 2"];',
                'assertions' => [
                    '$first===' => 'non-empty-string',
                    '$second===' => 'non-empty-string',
                    '$third===' => 'non-empty-string',
                ],
            ],
            'templateOffsetOfAStringThatHoldsAnInt' => [
                'code' => '<?php
                    /**
                     * @template T of decimal-int-string
                     * @param T $digits
                     */
                    function f(string $s, string $digits): string {
                        return $s[$digits];
                    }',
            ],
            'offsetOfAStringOrAListThatHoldsAnInt' => [
                'code' => '<?php
                    /** @param list<string>|string $s */
                    function f($s): string {
                        return $s["1"];
                    }',
            ],
            'shortLiteralStringReadAtARandomOffsetIsAString' => [
                'code' => '<?php
                    function octalDigit(): string {
                        $digits = "01234567";
                        return $digits[random_int(0, strlen($digits) - 1)];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayOffset'],
            ],
            'writePastTheEndOfALiteralStringPadsIt' => [
                'code' => '<?php
                    function pad(): string {
                        $s = "abc";
                        $s[5] = "x";
                        return $s;
                    }

                    function fromEmpty(): string {
                        $s = "";
                        $s[3] = "x";
                        return $s;
                    }

                    function fromLetter(string $s): string {
                        $c = $s[0];
                        $c[2] = "x";
                        return $c;
                    }

                    function mark(int $col): string {
                        $line = "..........";
                        $line[$col] = "*";
                        return $line;
                    }',
            ],
            'arrayAccessAfterPossibleGeneralisation' => [
                'code' => '<?php
                    function getArray() : array { return []; }
                    $params = array(
                        "a" => 1,
                        "b" => [
                            "c" => "a",
                        ]
                    );

                    if (rand(0, 1)) {
                        $params = getArray();
                    }

                    echo $params["b"]["c"];',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedArgument'],
            ],
            'arrayAccessOnObjectWithNullGet' => [
                'code' => '<?php
                    $array = new C([]);
                    $array["key"] = [];
                    /** @psalm-suppress PossiblyInvalidArrayAssignment */
                    $array["key"][] = "testing";

                    $c = isset($array["foo"]) ? $array["foo"] : null;

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class C implements ArrayAccess
                    {
                        /**
                         * @var array<C|scalar>
                         */
                        protected $data = [];

                        /**
                         * @param array<scalar|array> $array
                         * @psalm-suppress MixedArgumentTypeCoercion
                         */
                        final public function __construct(array $array)
                        {
                            foreach ($array as $key => $value) {
                                if (is_array($value)) {
                                    $this->data[$key] = new static($value);
                                } else {
                                    $this->data[$key] = $value;
                                }
                            }
                        }

                        /**
                         * @param string $name
                         * @return C|scalar
                         */
                        public function offsetGet($name)
                        {
                            return $this->data[$name];
                        }

                        /**
                         * @param ?string $offset
                         * @param scalar|array $value
                         * @psalm-suppress MixedArgumentTypeCoercion
                         */
                        public function offsetSet($offset, $value) : void
                        {
                            if (is_array($value)) {
                                $value = new static($value);
                            }

                            if (null === $offset) {
                                $this->data[] = $value;
                            } else {
                                $this->data[$offset] = $value;
                            }
                        }

                        public function __isset(string $name) : bool
                        {
                            return isset($this->data[$name]);
                        }

                        public function __unset(string $name) : void
                        {
                            unset($this->data[$name]);
                        }

                        /**
                         * @psalm-suppress MixedArgument
                         */
                        public function offsetExists($offset) : bool
                        {
                            return $this->__isset($offset);
                        }

                        /**
                         * @psalm-suppress MixedArgument
                         */
                        public function offsetUnset($offset) : void
                        {
                            $this->__unset($offset);
                        }
                    }',
                'assertions' => [
                    '$c' => 'C|null|scalar',
                ],
            ],
            'singleLetterOffset' => [
                'code' => '<?php
                    ["s" => "str"]["str"[0]];',
            ],
            'arrayAccessAfterByRefArrayOffsetAssignment' => [
                'code' => '<?php
                    /**
                     * @param array{param1: array} $params
                     */
                    function dispatch(array $params) : void {
                        $params["param1"]["foo"] = "bar";
                    }

                    $ar = [];
                    dispatch(["param1" => &$ar]);
                    $value = "foo";
                    if (isset($ar[$value])) {
                        echo (string) $ar[$value];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'byRefArrayAccessWithoutKnownVarNoNotice' => [
                'code' => '<?php
                    $a = new stdClass();
                    /** @psalm-suppress MixedPropertyFetch */
                    print_r([&$a->foo->bar]);',
            ],
            'accessOffsetOnList' => [
                'code' => '<?php
                    /** @param list<int> $arr */
                    function foo(array $arr) : void {
                        echo $arr[3] ?? null;
                    }',
            ],
            'destructureMixed' => [
                'code' => '<?php
                    class S {
                        protected array $a = [];
                        protected array $b = [];
                        protected array $c = [];

                        /**
                         * @psalm-suppress MixedAssignment
                         */
                        public function pop(): void {
                            if (!$this->a) {
                                return;
                            }

                            $popped = array_pop($this->a);

                            /** @psalm-suppress MixedArrayAccess */
                            [$this->b, $this->c] = $popped;
                        }
                    }',
            ],
            'simpleXmlArrayFetch' => [
                'code' => '<?php
                    function foo(SimpleXMLElement $s) : ?SimpleXMLElement {
                        return $s["a"];
                    }',
            ],
            'simpleXmlArrayFetchChildren' => [
                'code' => '<?php
                    function iterator(SimpleXMLElement $xml): iterable {
                        $children = $xml->children();
                        assert($children !== null);
                        foreach ($children as $img) {
                            yield $img["src"] ?? "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertOnArrayAccess' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class C implements ArrayAccess
                    {
                        /**
                         * @var array
                         */
                        protected $data = [];

                        /**
                         * @param string $name
                         * @return mixed
                         */
                        public function offsetGet($name)
                        {
                            return $this->data[$name];
                        }

                        /**
                         * @param string $offset
                         * @param mixed $value
                         */
                        public function offsetSet($offset, $value) : void
                        {
                            $this->data[$offset] = $value;
                        }

                        public function __isset(string $name) : bool
                        {
                            return isset($this->data[$name]);
                        }

                        public function __unset(string $name) : void
                        {
                            unset($this->data[$name]);
                        }

                        /**
                         * @psalm-suppress MixedArgument
                         */
                        public function offsetExists($offset) : bool
                        {
                            return $this->__isset($offset);
                        }

                        /**
                         * @psalm-suppress MixedArgument
                         */
                        public function offsetUnset($offset) : void
                        {
                            $this->__unset($offset);
                        }
                    }

                    $container = new C();
                    if ($container["a"] instanceof A) {
                        $container["a"]->foo();
                    }',
            ],
            'assignmentListCheckForNull' => [
                'code' => '<?php
                    /**
                     * @return array{0: int, 1:string}|null
                     */
                    function bar(int $i) {
                        if ( $i < 0)
                            return [$i, "hello"];
                        else
                            return null;
                    }

                    [1 => $foo] = bar(0);

                    if ($foo !== null) {}',
            ],
            'accessKnownArrayWithPositiveInt' => [
                'code' => '<?php
                    /** @param list<int> $arr */
                    function foo(array $arr) : void {
                        $o = [4, 15, 18, 21, 51];
                        $i = 0;
                        foreach ($arr as $a) {
                            if ($i < 5 && $o[$i] === $a) {}
                            $i++;
                        }
                    }',
            ],
            'arrayAccessOnArraylikeObjectOrArray' => [
                'code' => '<?php
                    /**
                     * @param arraylike-object<int, string>|array<int, string> $arr
                     */
                    function test($arr): string {
                        return $arr[0];
                    }

                    test(["a", "b"]);
                    test(new ArrayObject(["a", "b"]));',
            ],
            'nullCoalesceArrayAccess' => [
                'code' => '<?php
                    /** @param ArrayAccess<int, string> $a */
                    function foo(?ArrayAccess $a) : void {
                        echo $a[0] ?? "default";
                    }',
            ],
            'allowUnsettingNested' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class test {
                        public function __construct(public int $value) {}
                    }
                    $test = new test(1);
                    $a = [1 => $test];
                    unset($a[$test->value]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedUnsetAfterIssetOnMixedArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $data
                     * @return array<string, mixed>
                     * @psalm-suppress MixedArrayAccess
                     */
                    function clean(array $data): array {
                        if (isset($data["d"]["items"]["list"])) {
                            echo "has items";
                        }
                        unset($data["d"]["result"]["meta"]);
                        return $data;
                    }
                    echo count(clean([]));',
            ],
            'unsetOnPossiblyNullIntermediateArray' => [
                'code' => '<?php
                    /** @param array<string, array<string, int>|null> $data */
                    function clearNested(array $data): array {
                        unset($data["d"]["meta"]);
                        return $data;
                    }
                    clearNested(["d" => null]);',
            ],
            'unsetOnNullArray' => [
                'code' => '<?php
                    function clearNull(): void {
                        $data = null;
                        unset($data["d"]["meta"]);
                    }
                    clearNull();',
            ],
            'unsetThroughPropertyOfPossiblyNullArray' => [
                'code' => '<?php
                    final class Holder {
                        /** @var array<string, int> */
                        public array $items = [];
                    }
                    /** @param array<string, Holder>|null $holders */
                    function clearHeld(?array $holders): void {
                        unset($holders["h"]->items["x"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullPropertyFetch'],
            ],
            'nestedUnsetUpdatesRootArray' => [
                'code' => '<?php
                    /** @param array{a: int, b: array{c: int}} $a */
                    function f(array $a): void {
                        unset($a["b"]["c"]);
                        /** @psalm-check-type-exact $a = array{a: int, b: array<never, never>} */;
                    }',
            ],
            'nestedUnsetInLoopReachesLoopCondition' => [
                'code' => '<?php
                    /** @param array{a: int, b: array{c: int}} $a */
                    function f(array $a): void {
                        while ($a["b"]) {
                            if (rand(0, 1)) {
                                unset($a["b"]["c"]);
                            }
                        }
                    }',
            ],
            'nestedUnsetInBranchUpdatesRootArray' => [
                'code' => '<?php
                    /** @param array{a: int, b: array{c: int}} $a */
                    function f(array $a): void {
                        if (rand(0, 1)) {
                            unset($a["b"]["c"]);
                        }
                        /** @psalm-check-type-exact $a = array{a: int, b: array{c?: int}} */;
                    }',
            ],
            'deeplyNestedUnsetUpdatesEveryHoldingArray' => [
                'code' => '<?php
                    /** @param array{x: array{y: array{z: int, w: int}}} $a */
                    function f(array $a): void {
                        unset($a["x"]["y"]["z"]);
                        /** @psalm-check-type-exact $a = array{x: array{y: array{w: int}}} */;
                        /** @psalm-check-type-exact $a[\'x\'] = array{y: array{w: int}} */;
                    }',
            ],
            'nestedUnsetUnderPossiblyUndefinedKeyKeepsItPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a: int, b?: array{c: int, d: string}} $a */
                    function f(array $a): void {
                        unset($a["b"]["c"]);
                        /** @psalm-check-type-exact $a = array{a: int, b?: array{d: string}} */;
                    }',
            ],
            'nestedUnsetFromNullableArray' => [
                'code' => '<?php
                    /** @param array{b: array{c: int}}|null $a */
                    function f(?array $a): void {
                        unset($a["b"]["c"]);
                        /** @psalm-check-type-exact $a = array{b: array<never, never>}|null */;
                    }',
            ],
            'nestedUnsetUnderNonLiteralKeyOfGenericArray' => [
                'code' => '<?php
                    /** @param array<string, array{c: int, d: int}> $a */
                    function f(array $a, string $k): void {
                        unset($a[$k]["c"]);
                        /** @psalm-check-type-exact $a = array<string, array{c?: int, d: int}> */;
                    }',
            ],
            'nestedUnsetUnderOneOfSeveralLiteralKeys' => [
                'code' => '<?php
                    /**
                     * @param array{x: array{c: int, d: int}, y: array{c: int, d: int}, z: array{c: int}} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): void {
                        unset($a[$k]["c"]);
                        /** @psalm-check-type-exact $a = array{x: array{c?: int, d: int}, y: array{c?: int, d: int}, z: array{c: int}} */;
                    }',
            ],
            'unsetDisjointFromGuardedOffsetKeepsIssetFact' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string, z?: string} $a
                     * @param "y"|"z" $key
                     */
                    function printPresent(array $a, string $key): void {
                        if (isset($a[$key])) {
                            unset($a["x"]);
                            echo $a[$key];
                        }
                    }',
            ],
            'unsetKeepsGuardForLiteralSiblingOffset' => [
                'code' => '<?php
                    /** @param array{x?: string, y?: string} $a */
                    function printPresent(array $a): void {
                        if (isset($a["y"])) {
                            unset($a["x"]);
                            echo $a["y"];
                        }
                    }',
            ],
            'issetUnderANestedOffsetIsKeptWhenTheKeyDiffers' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, string> $names
                     * @param array<string, int|null> $counts
                     */
                    function f(array $names, array $counts, string $key): int {
                        if ($key !== 'removed' && isset($counts[$names[$key]])) {
                            unset($names['removed']);
                            return $counts[$names[$key]];
                        }
                        return 0;
                    }
                PHP,
            ],
            'nestedUnsetKeepsIssetFactForTheParent' => [
                'code' => '<?php
                    /**
                     * @param array{x?: array{value?: string}, y?: array{value?: string}} $a
                     * @param "x"|"y" $key
                     */
                    function countPresent(array $a, string $key): int {
                        if (isset($a[$key])) {
                            unset($a["x"]["value"]);
                            return count($a[$key]);
                        }
                        return 0;
                    }',
            ],
            'nestedUnsetUnderSeveralKeysKeepsTheShapeOfEachElement' => [
                'code' => '<?php
                    /**
                     * @param array{x: array{c: int, d: int}, y: array{c: int, e: string}} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): int {
                        unset($a[$k]["c"]);
                        /** @psalm-check-type-exact $a = array{x: array{c?: int, d: int}, y: array{c?: int, e: string}} */;
                        return $a["x"]["d"];
                    }',
            ],
            'nestedUnsetUnderNonLiteralKeyKeepsTheShapeOfEachElement' => [
                'code' => '<?php
                    /** @param array{x: array{c: int, d: int}, z: array{c: int}} $a */
                    function f(array $a, string $k): void {
                        unset($a[$k]["c"]);
                        /** @psalm-check-type-exact $a = array{x: array{c?: int, d: int}, z: array{c?: int}} */;
                    }',
            ],
            'deeplyNestedUnsetUnderSeveralKeysKeepsTheShapeOfEachElement' => [
                'code' => '<?php
                    /**
                     * @param array{x: array{m: array{c: int, d: int}}, y: array{m: array{c: int, e: string}}} $a
                     * @param "x"|"y" $k
                     */
                    function f(array $a, string $k): void {
                        unset($a[$k]["m"]["c"]);
                        /** @psalm-check-type-exact $a = array{x: array{m: array{c?: int, d: int}}, y: array{m: array{c?: int, e: string}}} */;
                    }',
            ],
            'nestedUnsetKeepsACallableArrayCallable' => [
                'code' => '<?php
                    /** @param callable-list{ArrayAccess<string, int>, "run"} $cb */
                    function f(array $cb): callable {
                        unset($cb[0]["x"]);
                        return $cb;
                    }',
            ],
            'nestedUnsetUnderUndeclaredKeyOfUnsealedArray' => [
                'code' => '<?php
                    /** @param array{a: array{c: int, d: int}, ...<string, array{c: int, d: int}>} $a */
                    function f(array $a): void {
                        unset($a["other"]["c"]);
                        /** @psalm-check-type-exact $a = array{a: array{c: int, d: int}, ...<string, array{c?: int, d: int}>} */;
                    }',
            ],
            'nestedUnsetInListKeepsItAList' => [
                'code' => '<?php
                    /** @param list{array{c: int, d: int}, array{c: int}} $a */
                    function f(array $a): void {
                        unset($a[0]["c"]);
                        /** @psalm-check-type-exact $a = list{array{d: int}, array{c: int}} */;
                    }',
            ],
            'nestedUnsetUpdatesArrayProperty' => [
                'code' => '<?php
                    final class O {
                        /** @var array{b: array{c: int, d: int}} */
                        public array $p = ["b" => ["c" => 1, "d" => 2]];

                        public function m(): void {
                            unset($this->p["b"]["c"]);
                            /** @psalm-check-type-exact $this->p = array{b: array{d: int}} */;
                            $this->p["b"]["c"] = 1;
                        }
                    }',
            ],
            'nestedUnsetOfAnOptionalKeyKeepsTheShapeOfAByRefParam' => [
                'code' => '<?php
                    /** @param array{b: array{c?: int}} $a */
                    function f(array &$a): void {
                        unset($a["b"]["c"]);
                    }',
            ],
            'nestedUnsetThroughArrayAccessKeepsTheObject' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, array{c: int}>|array{b: array{c: int}} $a */
                    function f(ArrayAccess|array $a): void {
                        unset($a["b"]["c"]);
                        /** @psalm-check-type-exact $a = ArrayAccess<string, array{c: int}>|array{b: array<never, never>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayAssertionShouldNotBeNull' => [
                'code' => '<?php
                    function foo(?array $arr, string $s) : void {
                        /**
                         * @psalm-suppress PossiblyNullArrayAccess
                         * @psalm-suppress MixedArrayAccess
                         */
                        if ($arr[$s]["b"] !== true) {
                            return;
                        }

                        /**
                         * @psalm-suppress MixedArgument
                         * @psalm-suppress MixedArrayAccess
                         * @psalm-suppress PossiblyNullArrayAccess
                         */
                        echo $arr[$s]["c"];
                    }',
            ],
            'TransformBadOffsetToGoodOnes' => [
                'code' => '<?php
                    $index = 1.1;

                    /** @psalm-suppress InvalidArrayOffset */
                    $_arr1 = [$index => 5];

                    $_arr2 = [];
                    /** @psalm-suppress InvalidArrayOffset */
                    $_arr2[$index] = 5;',
                'assertions' => [
                    '$_arr1===' => 'non-empty-array<1, 5>',
                    '$_arr2===' => 'array{1: 5}',
                ],
            ],
            'accessArrayWithSingleStringLiteralOffset' => [
                'code' => '<?php
                    /** @param non-empty-array<"name", int> $p */
                    function f($p): int {
                        return $p["name"];
                    }',
            ],
            'unsetListKeyedArrayDisableListFlag' => [
                'code' => '<?php
                $a = ["a", "b"];
                unset($a[0]);
                ',
                'assertions' => ['$a===' => "array{1: 'b'}"],
            ],
            'noCrashOnUnknownClassArrayAccess' => [
                'code' => <<<'PHP'
                <?php

                namespace Psalmtest\Psalmtest;

                use SomeMissingClass;

                class Test
                {
                    public function f(): void {
                        /** @var SomeMissingClass */
                        $result = null;

                        if ($result['errors'] === true) {}
                    }
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'canExtendArrayObjectOffsetSet' => [
                'code' => <<<'PHP'
                <?php
                // parameter names in PHP are messed up:
                // ArrayObject::offsetSet(mixed $key, mixed $value) : void;
                // ArrayAccess::offsetSet(mixed $offset, mixed $value) : void;
                // and yet ArrayObject implements ArrayAccess

                /**
                 * @psalm-purity-template TStorage(write-props) <= write-props
                 * @extends ArrayObject[TStorage]<int, int>
                 * @psalm-capabilities read-props|write-this-props
                 */
                class C extends ArrayObject {
                    /**
                     * @psalm-capabilities read-props|write-this-props
                     * @psalm-purity-from-template TStorage
                     */
                    public function offsetSet(mixed $key, mixed $value): void {
                        parent::offsetSet($key, $value);
                    }
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'coalesceOnArrayFetchWithFunctionCallKeyDropsNullFromValue' => [
                'code' => '<?php
                    function bar(string $key): string {
                        return "aa" . $key;
                    }

                    /** @param array<string, ?string> $foo */
                    function foo(array $foo, string $key, string $default): string {
                        return $foo[bar($key)] ?? $default;
                    }',
            ],
            'falseOffsetOfInternalFunctionIsIgnoredWhenConfigured' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a, string $file): string {
                        return $a[filesize($file)];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'falseOffsetInIssetIsNotReported' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a, int|false $k): string {
                        return $a[$k] ?? "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'listOffsetAfterIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        if (isset($l[0])) {}
                        return $l[0];
                    }',
            ],
            'listOffsetAfterCoalesce' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        $x = $l[0] ?? false;
                        return $l[0];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'stringArrayOffsetAfterIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $a
                     * @return mixed
                     */
                    function f(array $a) {
                        if (isset($a["x"])) {}
                        return $a["x"];
                    }',
            ],
            'intArrayOffsetAfterIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param array<int, mixed> $a
                     * @return mixed
                     */
                    function f(array $a) {
                        if (isset($a[0])) {}
                        return $a[0];
                    }',
            ],
            'listOffsetAfterIssetCheckInACondition' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l, bool $b) {
                        if (isset($l[0]) && $b) {}
                        return $l[0];
                    }',
            ],
            'listOffsetAfterIssetCheckInAnElseif' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l, bool $b) {
                        if ($b) {} elseif (isset($l[0])) {}
                        return $l[0];
                    }',
            ],
            'listOffsetAfterForBreakingOnIsset' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        for ($i = 0; $i < 3; $i++) {
                            if (isset($l[0])) {
                                break;
                            }
                        }
                        return $l[0];
                    }',
            ],
            'listOffsetAfterDoBreakingOnIsset' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        do {
                            if (isset($l[0])) {
                                break;
                            }
                        } while (rand(0, 1));
                        return $l[0];
                    }',
            ],
            'listOffsetAfterForeachBreakingOnIsset' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @param non-empty-list<int> $items
                     * @return mixed
                     */
                    function f(array $l, array $items) {
                        foreach ($items as $_) {
                            if (isset($l[0])) {
                                break;
                            }
                        }
                        return $l[0];
                    }',
            ],
            'listOffsetAfterForBreakingOnNotIsset' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        for ($i = 0; $i < 3; $i++) {
                            if (!isset($l[0])) {
                                break;
                            }
                        }
                        return $l[0];
                    }',
            ],
            'listOffsetAfterForWithABreakBeforeTheIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        for ($i = 0; $i < 3; $i++) {
                            if (rand(0, 1)) {
                                break;
                            }
                            if (isset($l[0])) {
                                break;
                            }
                        }
                        return $l[0];
                    }',
            ],
            'listOffsetAfterForWithABreakThatDoesNotCheckIt' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        for ($i = 0; $i < 3; $i++) {
                            if ($i === 1) {
                                if (isset($l[0])) {
                                    break;
                                }
                            } else {
                                if (rand(0, 1)) {
                                    break;
                                }
                            }
                            if (isset($l[0])) {
                                return null;
                            }
                        }
                        return $l[0];
                    }',
            ],
            'nestedOffsetAfterDoBreakingOnIsset' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, mixed>> $a
                     * @return mixed
                     */
                    function f(array $a) {
                        do {
                            if (isset($a["x"]["y"])) {
                                break;
                            }
                        } while (rand(0, 1));
                        return $a["x"]["y"];
                    }',
            ],
            'listOffsetAfterDoLeftByABreakOfANestedLoop' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        do {
                            foreach ([1, 2] as $_) {
                                if (isset($l[0])) {
                                    break 2;
                                }
                            }
                        } while (rand(0, 1));
                        return $l[0];
                    }',
            ],
            'listOffsetAfterWhileWithAContinueBeforeTheIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        $i = 0;
                        while ($i < 3) {
                            $i++;
                            if (rand(0, 1)) {
                                continue;
                            }
                            if (isset($l[0])) {
                                break;
                            }
                        }
                        return $l[0];
                    }',
            ],
            'listOffsetAfterForBreakingOnIssetInATryWithFinally' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        for ($i = 0; $i < 3; $i++) {
                            try {
                                if (isset($l[0])) {
                                    break;
                                }
                            } finally {
                                echo $i;
                            }
                        }
                        return $l[0];
                    }',
            ],
            'listPropertyOffsetAfterForBreakingOnIsset' => [
                'code' => '<?php
                    final class A {
                        /** @var list<mixed> */
                        public array $l = [];

                        /** @return mixed */
                        public function f() {
                            for ($i = 0; $i < 3; $i++) {
                                if (isset($this->l[0])) {
                                    break;
                                }
                            }
                            return $this->l[0];
                        }
                    }',
            ],
            'optionalOffsetSetOnEveryWayOutOfAFor' => [
                'code' => '<?php
                    /** @param array{a?: int} $a */
                    function f(array $a): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (!isset($a["a"])) {
                                return 0;
                            }
                            if (rand(0, 1)) {
                                break;
                            }
                        }
                        return $a["a"];
                    }',
            ],
            'offsetCheckedAgainAfterNotEmptyCheck' => [
                'code' => '<?php
                    /** @param array{s?: mixed} $o */
                    function f(array $o): void {
                        if (!empty($o["s"])) {
                            echo 1;
                        }
                        if (!empty($o["s"])) {
                            echo 2;
                        }
                    }',
            ],
            'offsetCheckedAgainInALoopAfterNotEmptyCheck' => [
                'code' => '<?php
                    /** @param array{s?: mixed} $o */
                    function f(array $o): void {
                        if (!empty($o["s"])) {
                            echo 1;
                        }
                        foreach ([1, 2] as $_) {
                            if (!empty($o["s"])) {
                                echo 2;
                            }
                        }
                    }',
            ],
            'nestedOffsetInACoalesceAfterIssetCheck' => [
                'code' => '<?php
                    function f(array $arr, int $bank, int $code): string {
                        if (!isset($arr[$bank])) {
                            echo 1;
                        }
                        return (string) ($arr[$bank][$code] ?? "?");
                    }',
            ],
            'listOffsetAfterIssetCheckInASwitch' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        switch (true) {
                            case isset($l[0]):
                                break;
                            default:
                                break;
                        }
                        return $l[0];
                    }',
            ],
            'listOffsetAfterIssetCheckInASwitchCaseFallingToTheEnd' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        switch (true) {
                            case isset($l[0]):
                                echo 1;
                                break;
                            default:
                                echo 2;
                        }
                        return $l[0];
                    }',
            ],
            'arrayAccessOnCoalesceAssignmentEvaluatesItOnce' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, string> */
                    final class AA implements ArrayAccess {
                        /** @param int $o */
                        public function offsetExists($o): bool { return true; }
                        /** @param int $o */
                        public function offsetGet($o): string { return ""; }
                        /**
                         * @param ?int $o
                         * @param string $v
                         */
                        public function offsetSet($o, $v): void {}
                        /** @param int $o */
                        public function offsetUnset($o): void {}
                    }

                    final class C {
                        private ?AA $a = null;

                        public function get(): string {
                            return ($this->a ??= new AA())[0];
                        }

                        public function getOrNull(): ?string {
                            return ($this->a ??= new AA())[0] ?? null;
                        }
                    }',
            ],
            'domNodeListItemOnCoalesceAssignmentEvaluatesItOnce' => [
                'code' => '<?php
                    final class C {
                        private ?DOMNodeList $l = null;

                        public function first(DOMDocument $d): ?DOMNode {
                            return ($this->l ??= $d->getElementsByTagName("a"))[0];
                        }
                    }',
            ],
            'offsetOfIterableIsItsValue' => [
                'code' => '<?php
                    /** @var iterable<int, int> $b */
                    $x = $b[0];',
                'assertions' => ['$x===' => 'int'],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'coalescedOffsetOfStringOrIterableHasTheIterableValue' => [
                'code' => '<?php
                    /** @var string|iterable<int, int> $b */
                    $x = $b[0] ?? null;',
                'assertions' => ['$x===' => 'int|null|string'],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'coalescedOffsetOfStringOrIterableMayBeAnArray' => [
                'code' => '<?php
                    function h(string|iterable $b): bool {
                        return is_array($b[0] ?? null);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
                'php_version' => '8.0',
            ],
            'coalescedOffsetOfAnArrayKeyIsACharacterOrTheDefault' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $data */
                    function f(array $data): void {
                        foreach ($data as $key => $_) {
                            $first = $key[0] ?? "";
                            /** @psalm-check-type-exact $first = string */;

                            if ($first === "_") {
                                echo "private";
                            }
                        }
                    }',
            ],
            'issetOffsetNarrowsIterableToItsArray' => [
                'code' => '<?php
                    /** @var iterable<int, int> $b */
                    if (isset($b[0])) {
                        $c = $b;
                    }',
                'assertions' => ['$c===' => 'array{0: int, ...<int, int>}'],
                'ignored_issues' => ['PossiblyInvalidArrayAccess', 'PossiblyUndefinedGlobalVariable'],
            ],
            'issetOffsetOfStringOrIterableIsValidForTheString' => [
                'code' => '<?php
                    /** @param string|iterable<string, int> $b */
                    function f($b): bool {
                        return isset($b[0]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'issetOffsetNarrowsAnArrayKeyToItsNonEmptyString' => [
                'code' => '<?php
                    /** @param array-key $k */
                    function f($k): void {
                        if (isset($k[0])) {
                            /** @psalm-check-type-exact $k = non-empty-string */;
                        }
                    }',
            ],
            'issetOfAnIntOffsetOfStringKeys' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function flipped(array $names, int $i): bool {
                        $keys = array_flip($names);
                        return isset($keys[3]) || isset($keys[$i]) || ($keys[4] ?? 0) > 1;
                    }

                    /** @param list<string> $names */
                    function written(array $names): bool {
                        $seen = [];
                        foreach ($names as $name) {
                            $seen[$name] = true;
                        }
                        return isset($seen[1]);
                    }

                    /** @param array{id: int, ...<string, int>} $shape */
                    function shape(array $shape, int $i): int {
                        return isset($shape[2]) ? 1 : ($shape[3] ?? $shape[$i] ?? 0);
                    }',
            ],
            'issetOfAnIntOffsetOfStringKeysNextToAnIntOne' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function written(array $names): bool {
                        $seen = [0 => true];
                        foreach ($names as $name) {
                            $seen[$name] = true;
                        }
                        unset($seen[9]);
                        return isset($seen[7]);
                    }',
            ],
            'issetOfATemplateOfIntOffsetOfStringKeys' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $i
                     * @param array<string, int> $array
                     */
                    function f($i, array $array): bool {
                        unset($array[$i]);
                        return isset($array[$i]);
                    }

                    /**
                     * @template K of string|0
                     * @param array<K, int> $array
                     */
                    function g(array $array): bool {
                        return isset($array[5]);
                    }',
            ],
            'unsetOfAnIntOffsetOfStringKeys' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function flipped(array $names, int $i): void {
                        $keys = array_flip($names);
                        unset($keys[3], $keys[$i]);
                    }

                    /**
                     * @param array{id: int, ...<string, int>} $shape
                     * @param array<string, array<string, int>> $nested
                     */
                    function shape(array $shape, array $nested, int $i): void {
                        unset($shape[2], $shape[$i], $nested[3]["a"]);
                    }',
            ],
            'offsetOfAStringOrANonArrayKeepsTheCharacter' => [
                'code' => '<?php
                    function orFalse(string|false $s): void {
                        $c = $s[0];
                        /** @psalm-check-type $c = non-empty-string */;
                    }

                    function orInt(string|int $s): void {
                        $c = $s[0];
                        /** @psalm-check-type $c = non-empty-string */;
                    }

                    /**
                     * @template T of list<int>|string
                     * @param T|false $s
                     */
                    function template($s): void {
                        $c = $s[0];
                        /** @psalm-check-type $c = int|non-empty-string */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
                'php_version' => '8.0',
            ],
            'offsetOfAnArrayKeyIsACharacterOfItsString' => [
                'code' => '<?php
                    /** @param array<string> $headers */
                    function fromForeach(array $headers): void {
                        foreach ($headers as $name => $_) {
                            $c = $name[0];
                            /** @psalm-check-type $c = non-empty-string */;
                        }
                    }

                    /** @param array-key|null $k */
                    function nullable($k): void {
                        $c = $k[0];
                        /** @psalm-check-type $c = non-empty-string|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess', 'PossiblyNullArrayAccess'],
            ],
            'offsetOfATemplateOfArrayKeyIsACharacterOfItsString' => [
                'code' => '<?php
                    /**
                     * @template T of array-key
                     * @param T $k
                     */
                    function template($k): void {
                        $c = $k[0];
                        /** @psalm-check-type $c = non-empty-string */;
                    }

                    /**
                     * @template T of array
                     * @param T $a
                     * @param key-of<T> $k
                     */
                    function keyOf(array $a, $k): void {
                        $c = $k[0];
                        /** @psalm-check-type $c = non-empty-string */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'offsetOfATemplateOfArrayKeyNextToAnArrayIsOneOfTheArray' => [
                'code' => '<?php
                    /**
                     * @template T of array-key
                     * @param T|array{foo?: int} $v
                     */
                    function inIsset($v): bool {
                        return isset($v["foo"]);
                    }

                    /**
                     * @template T of array-key
                     * @param T|array{foo: int} $v
                     */
                    function read($v): void {
                        echo $v["foo"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess', 'PossiblyInvalidArrayOffset'],
            ],
            'offsetOfTheFallbackOfAShapeOrAScalarIsNotInvalid' => [
                'code' => '<?php
                    /** @param array|bool|string|int|float|null $t */
                    function writeTwice($t): void {
                        if (!isset($t["uuid"])) {
                            $t["uuid"] = ["class" => "A"];
                        }
                        if (!isset($t["ulid"])) {
                            $t["ulid"] = ["class" => "B"];
                        }
                    }

                    /** @param array{uuid: string, ...<array-key, mixed>}|string $t */
                    function inIsset($t): bool {
                        return isset($t["ulid"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment', 'PossiblyInvalidArrayOffset'],
            ],
            'offsetOfANumericOrAScalarIsACharacterOfItsString' => [
                'code' => '<?php
                    /** @param numeric $n */
                    function numeric($n): void {
                        $c = $n[0];
                        /** @psalm-check-type $c = non-empty-string */;
                    }

                    /** @param scalar $s */
                    function scalar($s): void {
                        $c = $s[0];
                        /** @psalm-check-type $c = non-empty-string */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'offsetOfAnObjectShapeThatIsAnArrayAccess' => [
                'code' => '<?php
                    /** @param object{a: int}&ArrayAccess<int, string> $s */
                    function read($s): void {
                        $c = $s[0];
                        /** @psalm-check-type-exact $c = string|null */;
                    }

                    /** @param object{a: int}&ArrayAccess<int, string> $s */
                    function write($s): void {
                        $s[0] = "a";
                    }

                    /** @param array<int, string>|(object{a: int}&ArrayAccess<int, string>) $s */
                    function inIsset($s): bool {
                        return isset($s[0]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetStringOffsetOfIterableIsItsValue' => [
                'code' => '<?php
                    /** @var iterable<string, int> $b */
                    if (isset($b["a"])) {
                        $c = $b["a"];
                    }',
                'assertions' => ['$c===' => 'int'],
                'ignored_issues' => ['PossiblyInvalidArrayAccess', 'PossiblyUndefinedGlobalVariable'],
            ],
            'offsetOfTemplateOfIterableIsItsValue' => [
                'code' => '<?php
                    /**
                     * @template T of iterable<int, int>
                     * @param T $b
                     */
                    function f($b): int {
                        return $b[0];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'coalescedOffsetOfTemplateOfIterableIsItsValue' => [
                'code' => '<?php
                    /**
                     * @template T of iterable<int, int>
                     * @param T $b
                     */
                    function f($b): ?int {
                        return $b[0] ?? null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'issetOffsetOfTemplateOfIterableIsItsValue' => [
                'code' => '<?php
                    /**
                     * @template T of iterable<int, int>
                     * @param T $b
                     */
                    function f($b): int {
                        if (isset($b[0])) {
                            return $b[0];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'offsetOfTemplateOfIterableOrStringIsItsValue' => [
                'code' => '<?php
                    /**
                     * @template T of iterable<int, int>|string
                     * @param T $b
                     * @return int|string
                     */
                    function f($b) {
                        return $b[0];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'offsetWrittenIntoIterableMakesItsArrayAShape' => [
                'code' => '<?php
                    /** @var iterable<int, int> $b */
                    $b[0] = 1;',
                'assertions' => ['$b===' => 'Traversable<int, int>|array{0: 1, ...<int, int>}'],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'characterWrittenIntoAnArrayKeyKeepsItAnArrayKey' => [
                'code' => '<?php
                    /** @param array-key $k */
                    function f($k, int $i): void {
                        $k[0] = "a";
                        /** @psalm-check-type-exact $k = array-key */;
                        $k[$i] = "a";
                        /** @psalm-check-type-exact $k = array-key */;
                    }

                    /**
                     * @template T of array-key
                     * @param T $k
                     */
                    function template($k, int $i): void {
                        $k[0] = "a";
                        /** @psalm-check-type-exact $k = T */;
                        $k[$i] = "a";
                        /** @psalm-check-type-exact $k = T */;
                    }

                    /** @param array-key|null $k */
                    function nullable($k, int $i): void {
                        $k[$i] = "a";
                        /** @psalm-check-type-exact $k = array-key|non-empty-array<int, "a"> */;
                    }

                    /** @param scalar $s */
                    function scalar($s, int $i): void {
                        $s[$i] = 1;
                        /** @psalm-check-type-exact $s = non-empty-array<int, 1>|scalar */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'offsetWrittenIntoAnArrayNextToAnArrayKeyOrAScalarKeepsThemWhole' => [
                'code' => '<?php
                    /** @param array-key|array<string, int> $k */
                    function arrayKey($k): void {
                        $k[0] = 1;
                        /** @psalm-check-type-exact $k = array-key|array{0: 1, ...<string, int>} */;
                    }

                    /** @param scalar|array{a: int} $s */
                    function scalar($s): void {
                        $s[0] = 1;
                        /** @psalm-check-type-exact $s = scalar|array{0: 1, a: int} */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'destructuredIterableGivesItsValue' => [
                'code' => '<?php
                    /** @var iterable<int, int> $b */
                    [$a] = $b;

                    foreach ([$b] as [$c]) {}',
                'assertions' => ['$a===' => 'int', '$c===' => 'int'],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'offsetOfCallableIsThatOfItsArrayOrString' => [
                'code' => '<?php
                    /**
                     * @param callable $callable
                     * @param callable(int): string $signature
                     * @param ?callable $nullable
                     * @param callable|false $falsable
                     * @return array{object|string, string, object|string, object|string|null, string}
                     */
                    function f($callable, $signature, $nullable, $falsable): array {
                        return [$callable[0], $callable[1], $signature[0], $nullable[0], $falsable[1]];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess', 'PossiblyNullArrayAccess'],
            ],
            'offsetOfTemplateOfCallableIsThatOfItsArrayOrString' => [
                'code' => '<?php
                    /**
                     * @template T of callable
                     * @param T $callable
                     */
                    function f($callable): string {
                        return $callable[1];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'offsetOfCallableOrArrayIsThatOfTheArray' => [
                'code' => '<?php
                    /** @param callable|array{a: int} $action */
                    function f($action): int {
                        return $action["a"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'offsetWrittenIntoCallable' => [
                'code' => '<?php
                    /** @var callable $callable */
                    $callable[1] = "foo";',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAssignment'],
            ],
            'destructuredCallableGivesItsClassAndMethod' => [
                'code' => '<?php
                    /** @var callable $callable */
                    [$class, $method] = $callable;',
                'assertions' => ['$class===' => 'class-string|object', '$method===' => 'non-empty-string'],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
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
            'destructureAnObjectIntersectedWithAnObjectShape' => [
                'code' => '<?php
                    final class Plain { public int $a = 1; }

                    /** @param Plain&object{b: int} $p */
                    function withProperties($p): void {
                        [$a] = $p;
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'destructureFalseNextToADomCollectionIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param DOMNodeList<DOMNode>|false $list */
                    function f(DOMNodeList|false $list): void {
                        [$node] = $list;
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'destructureAnIntNextToAnArrayAccessIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param ArrayAccess<int, string>|int $list */
                    function f(ArrayAccess|int $list): void {
                        [$item] = $list;
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOfSeveralLiteralKeysOnAShapeOrArrayAccessIsPossiblyUndefinedWhereIssetIsFalse' => [
                'code' => '<?php
                    /**
                     * @param array{num?: int, track?: int}|ArrayAccess<string, int> $tags
                     * @param "num"|"track" $key
                     */
                    function f(array|ArrayAccess $tags, string $key): void {
                        if (!isset($tags[$key])) {
                            $a = $tags[$key];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'offsetOfSeveralLiteralKeysOnAShapeOrArrayAccessIsPossiblyUndefinedOutsideIsset' => [
                'code' => '<?php
                    /**
                     * @param array{num?: int, track?: int}|ArrayAccess<string, int> $tags
                     * @param "num"|"track" $key
                     */
                    function f(array|ArrayAccess $tags, string $key): void {
                        if (isset($tags[$key])) {
                            echo "set";
                        }

                        $a = $tags[$key];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:30',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'offsetOfSeveralLiteralKeysOnAShapeOrAnUntypedArrayAccessIsPossiblyUndefinedWhereIssetIsFalse' => [
                'code' => '<?php
                    /**
                     * @param array{num?: int, track?: int}|ArrayAccess $tags
                     * @param "num"|"track" $key
                     */
                    function f(array|ArrayAccess $tags, string $key): mixed {
                        if (!isset($tags[$key])) {
                            return $tags[$key];
                        }

                        return null;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'offsetOfAnItemOfAMixedValueCheckedWithIssetIsStillAMixedAccess' => [
                'code' => '<?php
                    function f(mixed $group): mixed {
                        if (isset($group["child"]) && isset($group["child"]["ns"]["content"])) {
                            return $group["child"]["ns"];
                        }

                        return null;
                    }',
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36 - Cannot access array value on mixed variable $group',
                'error_levels' => ['MixedReturnStatement'],
                'php_version' => '8.1',
            ],
            'offsetOfAnArrayAccessWhoseOffsetGetMayReturnNullIsPossiblyNullAfterIsset' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, mixed> */
                    final class Request implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        /** @return mixed|null */
                        public function offsetGet(mixed $offset): mixed { return null; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function takesString(string $s): void {}

                    /** @param array{x?: string}|Request $r */
                    function f(array|Request $r): void {
                        if (isset($r["x"])) {
                            takesString($r["x"]);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:41',
                'error_levels' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'offsetOfAnObjectOrAnEmptyArrayIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param ArrayObject<int, string>|array{} $a */
                    function f(ArrayObject|array $a, int $i): string {
                        return $a[$i];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAStringOrAnEmptyArrayIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param non-empty-string|array{} $a */
                    function f(array|string $a): string {
                        return $a[0];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOfATemplateOfAnObjectOrAnEmptyArrayIsPossiblyUndefined' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayObject<int, string>
                     * @param T|array{} $a
                     */
                    function f($a, int $i): string {
                        return $a[$i];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetOfNullOrAnEmptyArrayIsStillAnEmptyArrayAccess' => [
                'code' => '<?php
                    /** @param array{}|null $a */
                    function f(?array $a): void {
                        echo $a[0];
                    }',
                'error_message' => 'EmptyArrayAccess',
                'error_levels' => ['PossiblyNullArrayAccess'],
            ],
            'offsetOfAnEmptyArrayOrAnObjectWithoutOffsetsIsStillAnEmptyArrayAccess' => [
                'code' => '<?php
                    /** @param array{}|DateTime $a */
                    function f(array|DateTime $a): void {
                        echo $a[0];
                    }',
                'error_message' => 'EmptyArrayAccess',
                'error_levels' => ['InvalidArrayAccess', 'PossiblyInvalidArrayAccess'],
                'php_version' => '8.0',
            ],
            'unsetOfAnElementOfAnArrayAccessItemThatIsNotAnArrayIsStillReported' => [
                'code' => '<?php
                    /** @param ArrayObject<string, int> $collection */
                    function remove(ArrayObject $collection, string $name): void
                    {
                        unset($collection["x"][$name]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:31',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'keyOfAShapeOrANonEmptyArrayOfLiteralKeysMayBeMissing' => [
                'code' => '<?php
                    /**
                     * @param array{a: string} $shape
                     * @param non-empty-array<"a"|"b", int> $map
                     */
                    function f(array $shape, array $map, bool $c): int {
                        $z = $c ? $shape : $map;

                        return $z["b"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'templateWithoutABoundAsAnArrayOffset' => [ // #11477
                'code' => '<?php
                    /**
                     * @template Tk
                     * @template Tv
                     * @param iterable<Tk, Tv> $iterable
                     * @return array<Tk, Tv>
                     */
                    function my_to_array(iterable $iterable): array
                    {
                        $result = [];
                        foreach ($iterable as $k => $v) {
                            $result[$k] = $v;
                        }

                        return $result;
                    }',
                'error_message' => 'MixedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29'
                    . ' - Cannot access value on variable $result using an offset $k of type Tk:fn-my_to_array as'
                    . ' mixed, which may be anything',
            ],
            'keyOfAnotherArrayKeyedByATemplateAsAnArrayOffset' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @param array<K, int> $b
                     */
                    function f(array $b): array
                    {
                        $r = [];
                        $first = array_key_first($b);
                        if ($first !== null) {
                            $r[$first] = 1;
                        }

                        return $r;
                    }',
                'error_message' => 'MixedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29'
                    . ' - Cannot access value on variable $r using an offset $first of type K:fn-f as mixed,'
                    . ' which may be anything',
                'error_levels' => ['MixedArgumentTypeCoercion'],
                'php_version' => '8.0',
            ],
            'keyOfAnotherArrayAsAnOffsetItIsWrittenAt' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template L
                     * @param array<K, int> $a
                     * @param array<L, int> $b
                     * @return array<K, int>
                     */
                    function f(array $a, array $b): array
                    {
                        foreach (array_keys($b) as $k) {
                            $a[$k] = 0;
                        }

                        return $a;
                    }',
                'error_message' => 'MixedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29'
                    . ' - Cannot access value on variable $a using an offset $k of type L:fn-f as mixed,'
                    . ' which may be anything',
                'error_levels' => ['MixedArgumentTypeCoercion'],
                'php_version' => '8.0',
            ],
            'templateWithoutABoundAsAnOffsetWrittenInNestedLoops' => [
                'code' => '<?php
                    /**
                     * @template Tk
                     * @template Tv
                     * @param iterable<iterable<Tk, Tv>> $rows
                     * @return array<Tk, Tv>
                     */
                    function merge(iterable $rows): array
                    {
                        $result = [];
                        foreach ($rows as $row) {
                            foreach ($row as $k => $v) {
                                $result[$k] = $v;
                            }
                        }

                        return $result;
                    }',
                'error_message' => 'MixedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:33'
                    . ' - Cannot access value on variable $result using an offset $k of type Tk:fn-merge as'
                    . ' mixed, which may be anything',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAnOffsetOfADomNamedNodeMapIsInvalid' => [
                'code' => '<?php
                    function a(DOMNamedNodeMap $m, DOMAttr $a): void { $m["x"] = $a; }',
                'error_message' => 'InvalidArrayAssignment',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'issetAloneKeepsDomNamedNodeMapInArrayUnion' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array<string, int|string> $a */
                    function keysOfSetOffset(DOMNamedNodeMap|array $a): void {
                        if (isset($a["x"])) {
                            array_keys($a);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetAloneKeepsDomNamedNodeMapInDisjointShapes' => [
                'code' => '<?php
                    /** @param DOMNamedNodeMap|array{x?: string, s: int}|array{x?: int, n: int} $a */
                    function keysOfSetShapeOffset(DOMNamedNodeMap|array $a): void {
                        if (isset($a["x"])) {
                            array_keys($a);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:40',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'appendToADomNodeListIsInvalid' => [
                'code' => '<?php
                    function b(DOMNodeList $l, DOMNode $n): void { $l[] = $n; }',
                'error_message' => 'InvalidArrayAssignment',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'writeToAnOffsetOfAResourceBundleIsInvalid' => [
                'code' => '<?php
                    function b(ResourceBundle $bundle): void { $bundle["a"] = "b"; }',
                'error_message' => 'InvalidArrayAssignment',
            ],
            'issetOfAnOffsetOfAResourceBundleIsInvalid' => [
                'code' => '<?php
                    function b(ResourceBundle $bundle): bool { return isset($bundle["a"]); }',
                'error_message' => 'InvalidArrayAccess',
            ],
            'issetOfAReadOffsetOfAResourceBundleIsInvalid' => [
                'code' => '<?php
                    function b(ResourceBundle $bundle): bool {
                        $a = $bundle["a"];
                        return $a === 1 || isset($bundle["a"]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:50',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'issetOfAnOffsetOfAResourceBundleOrArrayIsPossiblyInvalid' => [
                'code' => '<?php
                    function b(ResourceBundle|array $bundle): bool { return isset($bundle["a"]); }',
                'error_message' => 'PossiblyInvalidArrayAccess',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'issetOfAnOffsetOfATemplateOfResourceBundleOrArrayIsPossiblyInvalid' => [
                'code' => '<?php
                    /**
                     * @template T of ResourceBundle|array<string, int>
                     * @param T $bundle
                     */
                    function b($bundle): bool { return isset($bundle["a"]); }',
                'error_message' => 'PossiblyInvalidArrayAccess',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'emptyOfAnOffsetOfAResourceBundleIsInvalid' => [
                'code' => '<?php
                    function b(ResourceBundle $bundle): bool { return empty($bundle["a"]); }',
                'error_message' => 'InvalidArrayAccess',
            ],
            'readAFloatOffsetOfAResourceBundleIsInvalid' => [
                'code' => '<?php
                    function b(ResourceBundle $bundle): void { $bundle[1.5]; }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'unsetAnOffsetOfADomNamedNodeMapIsInvalid' => [
                'code' => '<?php
                    function c(DOMNamedNodeMap $m): void { unset($m[0]); }',
                'error_message' => 'InvalidArrayAccess',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'readingAnOffsetOfAnArrayObjectOrFalseReportsOnlyTheArrayAccess' => [
                'code' => '<?php
                    function ao(ArrayObject|false $s): mixed { return $s[0]; }',
                'error_message' => 'PossiblyInvalidArrayAccess',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'readingAnOffsetOfADomNodeListOrFalseReportsOnlyTheArrayAccess' => [
                'code' => '<?php
                    function dom(DOMNodeList|false $s): mixed { return $s[0]; }',
                'error_message' => 'PossiblyInvalidArrayAccess',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'checkOfAnArrayAccessOffsetIsComparedWithTheSignatureTypeOfOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, string> */
                    final class Names implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): string { return ""; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(Names $names): void {
                        if (is_int($names["a"])) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'otherOffsetOfATemplateBoundedByAnObjectAndAShapeIsStillReportedAfterIsset' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<string, int>|array{a?: int, b?: int}
                     * @param T $p
                     */
                    function tplOther($p): ?int {
                        if (isset($p["a"])) {
                            return $p["b"];
                        }

                        return null;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOfATemplateBoundedByLiteralsOutsideIssetIsStillReported' => [
                'code' => '<?php
                    /**
                     * @template T of \'x\'|\'y\'
                     * @param array{a: int, b: int} $array
                     * @param T $o
                     */
                    function outside(array $array, $o): int {
                        return $array[$o];
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOfANonDecimalIntStringOffsetOfIntKeys' => [
                'code' => '<?php
                    /**
                     * @param array<int, string> $names
                     * @param non-decimal-int-string $id
                     */
                    function has(array $names, string $id): bool {
                        return isset($names[$id]);
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOfAnIntOffsetOfKeysThatAreNoInt' => [
                'code' => '<?php
                    /** @param array<non-decimal-int-string, string> $names */
                    function has(array $names): bool {
                        return isset($names[3]);
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'issetOfAnIntOffsetOfKeysThatAreOtherInts' => [
                'code' => '<?php
                    /** @param array<1|2|non-decimal-int-string, string> $names */
                    function has(array $names): bool {
                        return isset($names[3]);
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'unsetOfAnIntOffsetOfKeysThatAreNoInt' => [
                'code' => '<?php
                    /** @param array<non-decimal-int-string, string> $names */
                    function remove(array $names): void {
                        unset($names[3]);
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'intOffsetOfStringKeysReadInAnUnset' => [
                'code' => '<?php
                    function find(string $name): stdClass {
                        return (object) ["entry" => $name];
                    }

                    /** @param array<string, string> $names */
                    function remove(array $names): void {
                        unset(find($names[3])->entry);
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'intOffsetOfStringKeysOutsideIsset' => [
                'code' => '<?php
                    /** @param array<string, string> $names */
                    function get(array $names): string {
                        return $names[3];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'issetOfASealedArrayWithATemplateOffsetBoundedByATypeOfNoKey' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param array{a: true, b: true} $array
                     * @param T $offset
                     */
                    function has(array $array, $offset): bool {
                        return isset($array[$offset]);
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'issetOfAMixedOrStringOffsetIsStillACoercion' => [
                'code' => '<?php
                    /** @param array<array-key, string> $names */
                    function has(array $names, mixed $id, string $default, bool $useId): bool {
                        $key = $useId ? $id : $default;

                        return isset($names[$key]);
                    }',
                'error_message' => 'MixedArrayTypeCoercion',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'plainWriteOfAWrongValueIntoAnArrayAccessItemIsStillChecked' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, list<int>> */
                    final class Bag implements ArrayAccess {
                        #[Override]
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        /** @return list<int> */
                        #[Override]
                        public function offsetGet(mixed $offset): array {
                            return [];
                        }

                        /** @param list<int> $value */
                        #[Override]
                        public function offsetSet(mixed $offset, mixed $value): void {}

                        #[Override]
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function fill(Bag $bag): void {
                        $bag["a"] = "x";
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'destructuringAWronglyTypedItemIntoAnArrayAccessItemIsChecked' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, list<int>> */
                    final class Bag implements ArrayAccess {
                        #[Override]
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        /** @return list<int> */
                        #[Override]
                        public function offsetGet(mixed $offset): array {
                            return [];
                        }

                        /** @param list<int> $value */
                        #[Override]
                        public function offsetSet(mixed $offset, mixed $value): void {}

                        #[Override]
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function fill(Bag $bag): void {
                        [$bag["a"]] = [["x"]];
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'foreachWithAWronglyTypedValueIntoAnArrayAccessItemIsChecked' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, list<int>> */
                    final class Bag implements ArrayAccess {
                        #[Override]
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        /** @return list<int> */
                        #[Override]
                        public function offsetGet(mixed $offset): array {
                            return [];
                        }

                        /** @param list<int> $value */
                        #[Override]
                        public function offsetSet(mixed $offset, mixed $value): void {}

                        #[Override]
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function fill(Bag $bag): void {
                        foreach ([["x"]] as $bag["a"]) {
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'stringOffsetOfAnIntKeyedArrayObject' => [
                'code' => '<?php
                    /** @var ArrayObject<int, int> */
                    $typed = new ArrayObject();
                    $typed["x"] = 1;',
                'error_message' => 'InvalidArgument',
            ],
            'offsetSetOfAnItemOfAnArrayChecksTheValue' => [
                'code' => '<?php
                    final class Dog {}
                    final class Cat {}

                    /** @implements ArrayAccess<int, Dog> */
                    final class Dogs implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return false; }
                        public function offsetGet(mixed $offset): Dog { return new Dog(); }
                        public function offsetSet(mixed $offset, mixed $value): void { echo "set"; }
                        public function offsetUnset(mixed $offset): void { echo "unset"; }
                    }

                    /** @param array<string, Dogs> $packs */
                    function addCat(array $packs): void {
                        $packs["k"][] = new Cat();
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'isArrayClauseOfAVariableTheLoopChangesIsDroppedAfterTheLoop' => [
                'code' => '<?php
                    /** @param array<int, mixed> $items */
                    function f(array $items, mixed $m): void {
                        $isArray = is_array($m);

                        foreach ($items as $item) {
                            $m = $item;
                        }

                        if ($isArray) {
                            $m[] = 1;
                        }
                    }',
                'error_message' => 'MixedArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'nullOffsetOfAnObjectThatRejectsItInArrayAccess' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class Bag implements ArrayAccess {
                        #[Override]
                        public function offsetExists(string $offset): bool {
                            return true;
                        }

                        #[Override]
                        public function offsetGet(string $offset): int {
                            return strlen($offset);
                        }

                        #[Override]
                        public function offsetSet(?string $offset, mixed $value): void {}

                        #[Override]
                        public function offsetUnset(string $offset): void {}
                    }

                    function f(Bag $bag): int {
                        return $bag[null];
                    }',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'nullOffsetOfAnArrayIsStillReported' => [
                'code' => '<?php
                    /** @param array<string, int> $values */
                    function f(array $values): void {
                        echo $values[null];
                    }',
                'error_message' => 'NullArrayOffset',
            ],
            'destructureNullableShapeAndGenericArrayByKey' => [
                'code' => '<?php
                    /** @return array{x: int}|array<string, string>|null */
                    function f(): ?array {
                        return null;
                    }

                    ["x" => $a] = f();',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'destructureNullableUnionOfShapesWhereOneLacksTheKey' => [
                'code' => '<?php
                    /** @return array{x: int}|array{y: int}|null */
                    function f(): ?array {
                        return null;
                    }

                    ["x" => $a] = f();',
                'error_message' => 'PossiblyNullArrayAccess',
                'error_levels' => ['PossiblyUndefinedArrayOffset'],
            ],
            'destructureNullableShapeByAMissingKey' => [
                'code' => '<?php
                    /** @return array{x: int}|null */
                    function f(): ?array {
                        return null;
                    }

                    ["y" => $a] = f();',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'destructureNullableShapeWithAnEmptyStringKeyByADynamicKey' => [
                'code' => '<?php
                    /** @param array{"": int}|null $l */
                    function f(?array $l, string $k): void {
                        [$k => $a] = $l;
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'mixedOffsetOfAReadIsNamed' => [
                'code' => '<?php
                    /** @param mixed $index */
                    function f(array $data, $index): void {
                        echo $data[$index];
                    }',
                'error_message' => 'MixedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30'
                    . ' - Cannot access value on variable $data using mixed offset $index',
            ],
            'arrayUnderAComputedOffsetOfANestedReadIsNamedByItsOffsets' => [
                'code' => '<?php
                    final class S {
                        /** @var array<int, array<string, int>> */
                        public array $slots = [];
                        public function current(): int { return 1; }
                        /** @param mixed $name */
                        public function get($name): int {
                            return $this->slots[$this->current()][$name];
                        }
                    }',
                'error_message' => 'Cannot access value on variable $this->slots[int] using mixed offset $name',
            ],
            'possiblyFalseOffsetOfAnArrayVariableNamesTheVariable' => [
                'code' => '<?php
                    function read(array $items): void {
                        $key = array_search("a", $items, false);

                        echo $items[$key];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Cannot access value on variable $items using possibly false offset $key of type array-key|false, which is 0',
            ],
            'offsetOfAnArrayUnionCombinedWithAShapeLackingItIsOptional' => [
                'code' => '<?php
                    function f(array $a, bool $c): int {
                        $x = $c ? $a + ["red" => 1, "alpha" => 0] : ["alpha" => 2];
                        return (int) $x["red"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetOfAnArrayUnionCombinedWithAShapeDeclaringItOptionalIsOptional' => [
                'code' => '<?php
                    function f(array $a, bool $c, bool $d): int {
                        $x = $c ? $a + ["alpha" => 0] : ($d ? ["red" => 1, "alpha" => 2] : ["alpha" => 3]);
                        return (int) $x["red"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'declaredOptionalOffsetOfUnsealedArrayNarrowedInIfWithoutElseStaysOptional' => [
                'code' => '<?php
                    /** @param array{c: null, k?: string, ...<array-key, mixed>} $a */
                    function f(array $a): string {
                        if (is_string($a["k"] ?? null)) {
                            echo "x";
                        }
                        return $a["k"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetOfUnsealedArrayAssignedOutsideItsFallbackInIfWithoutElseIsOptional' => [
                'code' => '<?php
                    /** @param array{c: null, ...<string, int>} $a */
                    function f(array $a, bool $b): void {
                        if ($b) {
                            $a["k"] = "str";
                        }
                        echo $a["k"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'nestedUnsetBreaksTheShapeOfAByRefParam' => [
                'code' => '<?php
                    /** @param array{b: array{c: int}} $a */
                    function f(array &$a): void {
                        unset($a["b"]["c"]);
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'offsetOfANullableArrayAfterAnIssetGuardIsPossiblyNull' => [
                'code' => '<?php
                    /** @param array<string, list<string>>|null $lists */
                    function unguarded(?array $lists): int {
                        if (isset($lists["codes"]) && is_array($lists["codes"])) {
                            echo count($lists["codes"]);
                        }

                        if (is_array($lists["codes"])) {
                            return 1;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
                'php_version' => '8.1',
            ],
            'intRangeOffsetPartlyInsideTheKeysOfAList' => [
                'code' => '<?php
                    function f(int $i): void {
                        $list = [1, 21, 22];

                        if ($i > 0) {
                            echo $list[$i];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'intRangeOffsetPartlyInsideTheKeysOfSeveralLists' => [
                'code' => '<?php
                    /**
                     * @param list{1, 21, 22}|list{3, 33} $links
                     */
                    function f(array $links, int $i): void {
                        if ($i > 0) {
                            echo $links[$i];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'intRangeOffsetPartlyInsideTheLiteralKeysOfAnArray' => [
                'code' => '<?php
                    function f(int $i): void {
                        $array = [0 => 1, 2 => 3];

                        if ($i > 1 && $i < 4) {
                            echo $array[$i];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'offsetOfATemplateWithSeveralTypesWithoutOffsetsAndAStringIsPossiblyInvalid' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T|string $s
                     */
                    function f($s): string {
                        return $s[0];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess',
            ],
            'offsetWrittenToATemplateWithSeveralTypesWithoutOffsetsAndAnArrayIsPossiblyInvalid' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T|array<string, int> $s
                     */
                    function f($s): void {
                        $s[\'k\'] = 1;
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment',
            ],
            'offsetOfATemplateBoundedByNullAndAStringKeepsTheNull' => [
                'code' => '<?php
                    /**
                     * @template T of int|null
                     * @param T|string $s
                     */
                    function f($s): string {
                        return $s[0];
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['PossiblyInvalidArrayAccess', 'PossiblyNullArrayAccess'],
            ],
            'offsetOfATemplateWithSeveralTypesWithoutOffsetsIsInvalid' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T $s
                     */
                    function f($s): void {
                        echo $s[0];
                    }',
                'error_message' => 'InvalidArrayAccess',
            ],
            'offsetOfALiteralAndARangePartlyInsideTheKeysOfAShape' => [
                'code' => '<?php
                    /**
                     * @param array{0: int, 1?: int} $a
                     * @param 0|int<2, 3> $l
                     */
                    function f(array $a, int $l): int {
                        return $a[$l];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'intRangeOffsetOutsideTheKeysOfAList' => [
                'code' => '<?php
                    function f(int $i): void {
                        $list = [1, 21, 22];

                        if ($i > 5) {
                            echo $list[$i];
                        }
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'literalKeyThatIsNoKeyOfTheRestOfAShape' => [
                'code' => '<?php
                    /** @param array{id: string, ...<int, string>} $a */
                    function f(array $a): string {
                        return $a["id"] . $a[5] . $a["name"];
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:51 - Cannot access value on variable $a using offset value of \'name\', expecting \'id\'|int',
            ],
            'literalKeysOfWhichOneIsNoKeyOfTheRestOfAShape' => [
                'code' => '<?php
                    /**
                     * @param array{id: string, ...<int, string>} $a
                     * @param 5|"name" $k
                     */
                    function f(array $a, int|string $k): string {
                        return $a[$k];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'negativeOffsetAfterAnOffsetOfTheList' => [
                'code' => '<?php
                    /**
                     * @param list{string, string} $a
                     * @param 0|-1 $k
                     */
                    function f(array $a, int $k): string {
                        return $a[$k];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'invalidOffsetOfConstantNamesTheConstant' => [
                'code' => '<?php
                    const ARR = [11 => "foo"];
                    echo ARR["a"];',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Cannot access value on variable ARR using',
            ],
            'invalidOffsetOfClassConstantNamesTheConstant' => [
                'code' => '<?php
                    class A {
                        const ARR = [11 => "foo"];
                    }
                    echo A::ARR["a"];',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:26 - Cannot access value on variable A::ARR using',
            ],
            'invalidOffsetOfCallResultNamesNoVariable' => [
                'code' => '<?php
                    /** @return array{11: string} */
                    function f(): array { return [11 => "foo"]; }
                    echo f()["a"];',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Cannot access value on variable (expression) using',
            ],
            'missingOffsetPassedByReferenceToANonNullableParam' => [
                'code' => '<?php
                    /** @param list<int> $dst */
                    function sortIt(array &$dst): void {}

                    $shape = ["present" => [1]];
                    sortIt($shape["missing"]);',
                'error_message' => 'NullArgument',
            ],
            'issetArrayAccessOffsetOfFalsyValueType' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, int> $a */
                    function f(ArrayAccess $a): bool {
                        return !empty($a["x"]);
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33 - Operand of type int|null contains type int',
            ],
            'arrayAccessOffsetOfFalsyValueTypeInAVariable' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, int> $a */
                    function f(ArrayAccess $a): bool {
                        $x = $a["x"];
                        if ($x) {
                            return true;
                        }
                        return false;
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29 - Operand of type int|null contains type int',
            ],
            'arrayAccessOffsetOfFalsyValueTypeInAReferenceToAVariable' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, int> $a */
                    function f(ArrayAccess $a): bool {
                        $x = $a["x"];
                        $r = &$x;
                        if ($r) {
                            return true;
                        }
                        return false;
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29 - Operand of type int|null contains type int',
            ],
            'issetArrayAccessOffsetOfFalsyValueTypeOfParentTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @implements ArrayAccess<int, T>
                     */
                    abstract class Coll implements ArrayAccess {
                        /** @return T|null */
                        abstract public function offsetGet(mixed $offset): mixed;
                    }

                    /** @extends Coll<int> */
                    abstract class IntColl extends Coll {}

                    function f(IntColl $c): bool {
                        return !empty($c[0]);
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:33 - Operand of type int|null contains type int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'invalidArrayAccess' => [
                'code' => '<?php
                    $a = 5;
                    echo $a[0];',
                'error_message' => 'InvalidArrayAccess',
            ],
            'invalidArrayOffset' => [
                'code' => '<?php
                    $x = ["a"];
                    $y = $x["b"];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'numericOffsetOfAnArrayIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param array<int, string> $items */
                    function item(array $items, mixed $key): string {
                        if (!is_numeric($key)) {
                            return "";
                        }

                        return $items[$key];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'possiblyInvalidArrayOffsetWithTernaryKeyOutsideIsset' => [
                'code' => '<?php
                    $a = [1 => "Hello"];
                    $s = $a[rand(0, 1) ? 1 : 0];',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'missingKeyOfAShapeOrArrayAccessIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param ArrayObject<string, int>|array{a: 1} $values */
                    function f(ArrayObject|array $values): int {
                        return $values["b"];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectOffsetOfAShapeOrArrayAccessIsInvalid' => [
                'code' => '<?php
                    /** @param SplObjectStorage<stdClass, int>|array{a: 1} $values */
                    function f(SplObjectStorage|array $values, stdClass $key): bool {
                        return isset($values[$key]);
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAShapeOrArrayAccessThatMayBeAnObjectIsInvalid' => [
                'code' => '<?php
                    /** @param ArrayAccess<mixed, int>|array{a: 1} $values */
                    function f(ArrayAccess|array $values, int|stdClass $key): bool {
                        return isset($values[$key]);
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAShapeOrArrayAccessWhoseBoundMayBeAnObjectIsInvalid' => [
                'code' => '<?php
                    /**
                     * @template T of int|stdClass
                     * @param ArrayAccess<mixed, int>|array{a: 1} $values
                     * @param T $key
                     */
                    function f(ArrayAccess|array $values, int|stdClass $key): bool {
                        return isset($values[$key]);
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyInvalidArrayOffsetWithInt' => [
                'code' => '<?php
                    $x = rand(0, 5) > 2 ? ["a" => 5] : "hello";
                    $y = $x[0];',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'possiblyInvalidArrayOffsetWithString' => [
                'code' => '<?php
                    $x = rand(0, 5) > 2 ? ["a" => 5] : "hello";
                    $y = $x["a"];',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'offsetOfTheFallbackOfAShapeOrAStringIsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param array{uuid: string, ...<array-key, mixed>}|string $t */
                    function read($t): void {
                        echo (string) $t["ulid"];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'offsetOutsideTheFallbackOfAShapeOrAStringIsInvalid' => [
                'code' => '<?php
                    /** @param array{a: int, ...<int, string>}|string $t */
                    function read($t): void {
                        echo $t["foo"];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'possiblyInvalidArrayAccessWithNestedArray' => [
                'code' => '<?php
                    /**
                     * @return array<int,array<string,float>>|string
                     */
                    function return_array() {
                        return rand() % 5 > 3 ? [["key" => 3.5]] : "key:3.5";
                    }
                    $result = return_array();
                    $v = $result[0]["key"];',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'arrayAccessOnAnObjectNotImplementingArrayAccess' => [
                'code' => '<?php
                    final class Markup {}

                    function f(Markup $m): void {
                        echo $m["k"];
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Cannot access array value on non-array variable $m of type Markup',
            ],
            'arrayAssignmentOnAnObjectNotImplementingArrayAccess' => [
                'code' => '<?php
                    final class Markup {}

                    function f(Markup $m): void {
                        $m["k"] = 1;
                    }',
                'error_message' => 'InvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - Cannot access array value on non-array variable $m of type Markup',
            ],
            'arrayAppendOnAnObjectNotImplementingArrayAccess' => [
                'code' => '<?php
                    final class Markup {}

                    function f(Markup $m): void {
                        $m[] = 1;
                    }',
                'error_message' => 'InvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - Cannot access array value on non-array variable $m of type Markup',
            ],
            'issetOnAnObjectNotImplementingArrayAccess' => [
                'code' => '<?php
                    final class Markup {}

                    function f(Markup $m): bool {
                        return isset($m["k"]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:38 - Cannot access array value on non-array variable $m of type Markup',
            ],
            'unsetOnAnObjectNotImplementingArrayAccess' => [
                'code' => '<?php
                    final class Markup {}

                    function f(Markup $m): void {
                        unset($m["k"]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:31 - Cannot access array value on non-array variable $m of type Markup',
            ],
            'arrayAccessOnAnInterfaceNotExtendingArrayAccess' => [
                'code' => '<?php
                    interface I {}

                    function f(I $i): void {
                        echo $i["k"];
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Cannot access array value on non-array variable $i of type I',
            ],
            'arrayAccessOnAnObjectWhoseParentIsKnown' => [
                'code' => '<?php
                    class Container {}
                    final class Child extends Container {}

                    function f(Child $child): void {
                        echo $child["k"];
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:30 - Cannot access array value on non-array variable $child of type Child',
            ],
            'arrayAccessOnAnObjectWithAMissingTrait' => [
                'code' => '<?php
                    final class Container {
                        /** @psalm-suppress UndefinedTrait */
                        use Vendor\ContainerTrait;
                    }

                    function f(Container $container): void {
                        echo $container["k"];
                    }',
                'error_message' => 'InvalidArrayAccess',
                'error_levels' => ['UndefinedTrait'],
            ],
            'offsetOfAnObjectWithAMissingParentReportsTheParent' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    final class Container extends Vendor\Container {}

                    function f(): void {
                        /** @psalm-suppress MissingDependency */
                        $container = new Container();
                        echo $container["k"];
                    }',
                'error_message' => 'MissingDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:30',
            ],
            'arrayAccessOnAnObjectWithMagicCall' => [
                'code' => '<?php
                    final class Magic {
                        public function __call(string $name, array $args): mixed {
                            return 1;
                        }
                    }

                    function f(Magic $m): void {
                        echo $m["k"];
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:30 - Cannot access array value on non-array variable $m of type Magic',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayAccessOnATemplatedObjectNotImplementingArrayAccess' => [
                'code' => '<?php
                    final class Markup {}

                    /**
                     * @template T of Markup
                     * @param T $t
                     */
                    function f($t): void {
                        echo $t["k"];
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:30 - Cannot access array value on non-array variable $t of type Markup',
            ],
            'arrayAccessOnAnArrayOrAnObjectNotImplementingArrayAccess' => [
                'code' => '<?php
                    final class Markup {}

                    /** @param Markup|array<string, int> $u */
                    function f($u): void {
                        echo $u["k"];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:30 - Cannot access array value on non-array variable $u of type Markup',
            ],
            'arrayAssignmentOnAnArrayOrAnObjectNotImplementingArrayAccess' => [
                'code' => '<?php
                    final class Markup {}

                    /** @param Markup|array<string, int> $u */
                    function f($u): void {
                        $u["k"] = 1;
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - Cannot access array value on non-array variable $u of type Markup',
            ],
            'arrayAccessOnAStringOrFalse' => [
                'code' => '<?php
                    function f(string|false $bytes): string {
                        return $bytes[0];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Cannot access array value on non-array variable $bytes of type false',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayAssignmentOnAStringOrFalse' => [
                'code' => '<?php
                    function f(string|false $bytes): void {
                        $bytes[0] = "a";
                        echo $bytes;
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Cannot access array value on non-array variable $bytes of type false',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayAccessOnAnArrayAccessObjectOrAnObjectNotImplementingIt' => [
                'code' => '<?php
                    final class Markup {}

                    /** @param ArrayObject<string, int>|Markup $u */
                    function f($u): void {
                        echo $u["k"];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:30 - Cannot access array value on non-array variable $u of type Markup',
            ],
            'arrayAssignmentOnAnArrayAccessObjectOrAnObjectNotImplementingIt' => [
                'code' => '<?php
                    final class Markup {}

                    /** @param ArrayObject<string, int>|Markup $u */
                    function f($u): void {
                        $u["k"] = 1;
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - Cannot access array value on non-array variable $u of type Markup',
            ],
            'issetOnAnArrayAccessObjectOrAnObjectNotImplementingIt' => [
                'code' => '<?php
                    final class Markup {}

                    /** @param ArrayObject<string, int>|Markup $u */
                    function f($u): bool {
                        return isset($u["k"]);
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:38 - Cannot access array value on non-array variable $u of type Markup',
            ],
            'compoundWriteToAnArrayAccessObjectCallsOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class Box implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        /** @deprecated */
                        public function offsetGet(mixed $offset): int { return 1; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(Box $b): void {
                        $b["k"] += 1;
                    }',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - The method Box::offsetGet has been marked as deprecated',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unsetAfterIssetOfAnOffsetOfAShapeOrAnUntypedArrayAccessCallsOffsetUnset' => [
                'code' => '<?php
                    /** @implements ArrayAccess<array-key, mixed> */
                    final class Box implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): mixed { return 1; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        /** @deprecated */
                        public function offsetUnset(mixed $offset): void {}
                    }

                    /** @param array{k?: int}|Box $b */
                    function f(array|Box $b): void {
                        if (isset($b["k"])) {
                            unset($b["k"]);
                        }
                    }',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:35 - The method Box::offsetUnset has been marked as deprecated',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsetAfterIssetOfAnOffsetOfAShapeOrATypedArrayAccessCallsOffsetUnset' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class Box implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): int { return 1; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        /** @deprecated */
                        public function offsetUnset(mixed $offset): void {}
                    }

                    /** @param array{k?: int}|Box $b */
                    function f(array|Box $b): void {
                        if (isset($b["k"])) {
                            unset($b["k"]);
                        }
                    }',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:35 - The method Box::offsetUnset has been marked as deprecated',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'issetAfterIssetOfAnOffsetOfAnUntypedArrayAccessCallsOffsetExists' => [
                'code' => '<?php
                    /** @implements ArrayAccess<array-key, mixed> */
                    final class Box implements ArrayAccess {
                        /** @deprecated */
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): mixed { return 1; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(Box $b): bool {
                        /** @psalm-suppress DeprecatedMethod */
                        $exists = isset($b["k"]);

                        return $exists && isset($b["k"]);
                    }',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:49 - The method Box::offsetExists has been marked as deprecated',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'itemOfAnArrayAccessObjectPassedByReferenceResolvesOffsetSet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, list<int>> */
                    final class Box implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): array { return [2, 1]; }
                        /** @deprecated */
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(Box $b): void {
                        sort($b[0]);
                    }',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:30 - The method Box::offsetSet has been marked as deprecated',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyInvalidArrayAccess' => [
                'code' => '<?php
                    $a = rand(0, 10) > 5 ? 5 : ["hello"];
                    echo $a[0];',
                'error_message' => 'PossiblyInvalidArrayAccess',
            ],
            'possiblyInvalidArrayAccessOnAnArrayKey' => [
                'code' => '<?php
                    /** @param array<string> $headers */
                    function f(array $headers): void {
                        foreach ($headers as $name => $_) {
                            echo $name[0];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:34 - Cannot access array value on non-array variable $name of type int',
            ],
            'possiblyInvalidArrayAccessOnATemplateOfArrayKey' => [
                'code' => '<?php
                    /**
                     * @template T of array-key
                     * @param T $k
                     */
                    function f($k): string {
                        return $k[0];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Cannot access array value on non-array variable $k of type int',
            ],
            'possiblyInvalidArrayAccessOnAScalar' => [
                'code' => '<?php
                    /** @param scalar $s */
                    function f($s): string {
                        return $s[0];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Cannot access array value on non-array variable $s of type int',
            ],
            'possiblyInvalidArrayAssignmentOnAnArrayKey' => [
                'code' => '<?php
                    /** @param array-key $k */
                    function f($k): void {
                        $k[0] = "a";
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - Cannot access array value on non-array variable $k of type int',
            ],
            'insideIssetDisabledForDim' => [
                'code' => '<?php
                    isset($a[$b]);',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'mixedArrayAccess' => [
                'code' => '<?php
                    /** @var mixed */
                    $a = [];
                    echo $a[0];',
                'error_message' => 'MixedArrayAccess',
            ],
            'mixedArrayOffset' => [
                'code' => '<?php
                    /** @var mixed */
                    $a = 5;
                    echo [1, 2, 3, 4][$a];',
                'error_message' => 'MixedArrayOffset',
            ],
            'nullArrayAccess' => [
                'code' => '<?php
                    $a = null;
                    echo $a[0];',
                'error_message' => 'NullArrayAccess',
            ],
            'possiblyNullArrayAccess' => [
                'code' => '<?php
                    $a = rand(0, 1) ? [1, 2] : null;
                    echo $a[0];',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'nullableArrayReadAsUnsetOffset' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $data
                     * @param array{key: string}|null $keys
                     */
                    function removeByKey(array $data, ?array $keys): void {
                        unset($data[$keys["key"]]);
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'nullableArrayReadInUnsetCallArgument' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function fetch(?string $key): array {
                        return ["entry" => 1];
                    }
                    /** @param array{key: string}|null $keys */
                    function remove(?array $keys): void {
                        unset(fetch($keys["key"])["entry"]);
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'nullArrayReadInUnsetCallArgument' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function fetch(?string $key): array {
                        return ["entry" => 1];
                    }
                    function remove(): void {
                        $keys = null;
                        unset(fetch($keys["key"])["entry"]);
                    }',
                'error_message' => 'NullArrayAccess',
            ],
            'cannotUnsetOffsetOfInt' => [
                'code' => '<?php
                    function invalidUnset(int $data): void {
                        unset($data["key"]);
                    }',
                'error_message' => 'InvalidArrayAccess',
            ],
            'nullableArrayReadAsUnsetMethodReceiver' => [
                'code' => '<?php
                    final class Box {
                        /** @return array<string, int> */
                        public function items(): array {
                            return [];
                        }
                    }
                    /** @param array{box: Box}|null $boxes */
                    function remove(?array $boxes): void {
                        unset($boxes["box"]->items()["x"]);
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'nullableArrayReadAsUnsetPropertyName' => [
                'code' => '<?php
                    final class Bag {
                        /** @var array<string, int> */
                        public array $items = [];
                    }
                    /** @param array{name: "items"}|null $names */
                    function remove(Bag $bag, ?array $names): void {
                        unset($bag->{$names["name"]}["x"]);
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'nullArrayReadAsUnsetStaticPropertyClass' => [
                'code' => '<?php
                    final class Registry {
                        /** @var array<string, int> */
                        public static array $items = [];
                    }
                    function remove(): void {
                        $classes = null;
                        unset($classes["registry"]::$items["x"]);
                    }',
                'error_message' => 'NullArrayAccess',
            ],
            'specificErrorMessage' => [
                'code' => '<?php
                    $params = ["key" => "value"];
                    echo $params["fieldName"];',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Cannot access '
                    . 'value on variable $params using offset value of',
            ],
            'missingArrayOffsetAfterUnset' => [
                'code' => '<?php
                    $x = ["a" => "value", "b" => "value"];
                    unset($x["a"]);
                    echo $x["a"];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'noImpossibleStringAccess' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        echo $s[0][1];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'mixedKeyStdClassOffset' => [
                'code' => '<?php
                    function example(array $y) : void {
                        echo $y[new stdClass()];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'toStringOffset' => [
                'code' => '<?php
                    class Foo {
                        public function __toString() {
                            return "Foo";
                        }
                    }

                    $a = ["Foo" => "bar"];
                    echo $a[new Foo];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'possiblyUndefinedIntArrayOffset' => [
                'code' => '<?php
                    /** @var array{0?:string} */
                    $entry = ["a"];

                    [$elt] = $entry;',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'possiblyUndefinedStringArrayOffset' => [
                'code' => '<?php
                    /** @var array{a?:string} */
                    $entry = ["a"];

                    ["a" => $elt] = $entry;',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'possiblyInvalidMixedArrayOffset' => [
                'code' => '<?php
                    /**
                     * @param string|array $key
                     */
                    function foo(array $a, $key) : void {
                        echo $a[$key];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'arrayAccessOnIterable' => [
                'code' => '<?php
                    function foo(iterable $i) {
                        echo $i[0];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:30 - Cannot access array value on non-array variable $i of type Traversable',
            ],
            'arrayAssignmentOnIterable' => [
                'code' => '<?php
                    function foo(iterable $i): void {
                        $i[0] = 1;
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Cannot access array value on non-array variable $i of type Traversable',
            ],
            'arrayAccessOnCallable' => [
                'code' => '<?php
                    /** @param callable $handler a [class, method] pair */
                    function label($handler): string {
                        return "method " . $handler[1];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:44 - Cannot access array value on non-array variable $handler of type callable-object',
            ],
            'issetOfAnOffsetOfACallable' => [
                'code' => '<?php
                    function f(callable $handler): bool {
                        return isset($handler[0]);
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:38 - Cannot access array value on non-array variable $handler of type callable-object',
            ],
            'arrayAccessOnCallableWithAnOffsetItsArrayLacks' => [
                'code' => '<?php
                    function f(callable $handler): void {
                        $handler["x"];
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => ['PossiblyInvalidArrayAccess'],
            ],
            'arrayAssignmentOnCallable' => [
                'code' => '<?php
                    function f(callable $handler): void {
                        $handler[0] = "Foo";
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Cannot access array value on non-array variable $handler of type callable-object',
            ],
            'destructuredCallable' => [
                'code' => '<?php
                    function f(callable $handler): void {
                        [$class, $method] = $handler;
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess',
            ],
            'arrayKeyCannotBeBool' => [
                'code' => '<?php
                    /**
                     * @param string[] $arr
                     */
                    function foo(array $arr) : void {
                        if (!$arr) {
                            return;
                        }

                        foreach ($arr as $i => $_) {}

                        if ($i === false) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'arrayKeyCannotBeFloat' => [
                'code' => '<?php
                    /**
                     * @param string[] $arr
                     */
                    function foo(array $arr) : void {
                        if (!$arr) {
                            return;
                        }

                        foreach ($arr as $i => $_) {}

                        if ($i === 4.0) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'arrayKeyCannotBeObject' => [
                'code' => '<?php
                    /**
                     * @param string[] $arr
                     */
                    function foo(array $arr) : void {
                        if (!$arr) {
                            return;
                        }

                        foreach ($arr as $i => $_) {}

                        if ($i === new stdClass) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'forbidNegativeStringOffsetOutOfRange' => [
                'code' => '<?php
                    $a = "hello";
                    echo $a[-6];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'numericStringMayNotBeAnOffsetOfAString' => [
                'code' => '<?php
                    /** @param numeric-string $n */
                    function f(string $s, string $n): string {
                        return $s[$n];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'templateOfNumericStringMayNotBeAnOffsetOfAString' => [
                'code' => '<?php
                    /**
                     * @template T of numeric-string
                     * @param T $n
                     */
                    function f(string $s, string $n): string {
                        return $s[$n];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'oneOfTheStringsHoldsNoInt' => [
                'code' => '<?php
                    /** @param "1"|"x" $offset */
                    function f(string $s, string $offset): string {
                        return $s[$offset];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'stringHoldingAnIntReadFromAnEmptyArrayOrAString' => [
                'code' => '<?php
                    /** @param array{}|string $s */
                    function f($s): string {
                        return $s["1"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'floatStringIsNotAnOffsetOfAString' => [
                'code' => '<?php
                    $a = "hello";
                    echo $a["1.5"];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'stringHoldingAnIntOutOfTheRangeOfAString' => [
                'code' => '<?php
                    $a = "hello";
                    echo $a["6"];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'writeBeforeTheStartOfALiteralString' => [
                'code' => '<?php
                    function pad(): string {
                        $s = "abc";
                        $s[-4] = "x";
                        return $s;
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'emptyStringAccess' => [
                'code' => '<?php
                    $a = "";
                    echo $a[0];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'recogniseBadVar' => [
                'code' => '<?php
                    $array = $_GET["foo"] ?? [];

                    $array[$a] = "b";',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'unsetListElementShouldChangeToArray' => [
                'code' => '<?php
                    /**
                     * @param list<string> $arr
                     * @return list<string>
                     */
                    function takesList(array $arr) : array {
                        unset($arr[0]);

                        return $arr;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'unsetPossibleKeyInvalidatesIssetFact' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $key
                     */
                    function printPresent(array $a, string $key): void {
                        if (isset($a[$key])) {
                            unset($a["x"]);
                            echo $a[$key];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'unsetStillInvalidatesAnOffsetWhenAnOrGuardAllowsTheKey' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $key
                     */
                    function printPresent(array $a, string $key, bool $force): void {
                        if (($key !== "x" || $force) && isset($a[$key])) {
                            unset($a["x"]);
                            echo $a[$key];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'unsetStillInvalidatesAnOffsetWhenANumericStringIsNotIdenticalToItsKey' => [
                'code' => '<?php
                    /**
                     * @param array{0?: string, 1?: string} $a
                     * @param 0|"0"|1 $key
                     */
                    function printPresent(array $a, $key): void {
                        if ($key !== "0" && isset($a[$key])) {
                            unset($a[0]);
                            echo $a[$key];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'nestedUnsetPossibleKeyInvalidatesIssetFact' => [
                'code' => '<?php
                    /**
                     * @param array{x: array{value?: string}, y: array{value?: string}} $a
                     * @param "x"|"y" $key
                     */
                    function printPresent(array $a, string $key): void {
                        if (isset($a[$key]["value"])) {
                            unset($a["x"]["value"]);
                            echo $a[$key]["value"];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'unsetPossibleKeyInvalidatesIssetFactThroughReference' => [
                'code' => '<?php
                    /**
                     * @param array{x?: string, y?: string} $a
                     * @param "x"|"y" $key
                     */
                    function printPresent(array $a, string $key): void {
                        $alias =& $a;
                        if (isset($alias[$key])) {
                            unset($a["x"]);
                            echo $alias[$key];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34',
            ],
            'simpleXmlArrayFetchResultCannotEqualString' => [
                'code' => '<?php
                    function foo(SimpleXMLElement $s) : void {
                        $b = $s["a"];

                        if ($b === "hello" || $b === "1") {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'undefinedTKeyedArrayOffset' => [
                'code' => '<?php
                    class Example {
                        /**
                         * @param array{a: string, b: int} $context
                         */
                        function foo(array $context): void {
                            $context["c"];
                        }
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'destructureArrayAccessOfMixedIsNotWhatItIterates' => [
                'code' => '<?php
                    /** @param Traversable<int, string>&ArrayAccess<int, mixed> $x */
                    function f($x): void {
                        [$v] = $x;
                        echo $v;
                    }',
                'error_message' => 'MixedAssignment',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'destructureNullable' => [
                'code' => '<?php
                    /**
                     * @return null|array
                     */
                    function maybeReturnArray(): ?array {
                        return rand(0, 1) ? null : ["key" => 1];
                    }

                    ["key" => $a] = maybeReturnArray();',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
            'destructureTuple' => [
                'code' => '<?php
                    /**
                     * @return array{int, int}
                     */
                    function size(): array {
                        return [10, 20];
                    }

                    [$width, $height, $depth] = size();',
                'error_message' => 'InvalidArrayOffset',
            ],
            'negativeListAccess' => [
                'code' => '<?php
                    class HelloWorld
                    {
                        public function sayHello(): void
                        {
                            $a = explode("/", "a/b/c");
                            $x = $a[-3];
                            echo $x;
                        }
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'arrayOpenByDefault' => [
                'code' => '<?php
                    /**
                     * @param array{a: float, b: float} $params
                     */
                    function avg(array $params): void {
                      takesArrayOfFloats($params);
                    }

                    /**
                     * @param array<array-key, float> $arr
                     */
                    function takesArrayOfFloats(array $arr): void {
                        foreach ($arr as $a) {
                            echo $a;
                        }
                    }

                    avg(["a" => 0.5, "b" => 1.5, "c" => new Exception()]);',
                'error_message' => 'InvalidArgument',
            ],
            'possiblyUndefinedArrayOffsetKeyedArray' => [
                'code' => '<?php
                    $d = [];
                    if (!rand(0,1)) {
                        $d[0] = "a";
                    }

                    $x = $d[0];

                    //  should not report TypeDoesNotContainNull
                    if ($x === null) {}',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'cannotUseNamedArgumentsForArrayAccess' => [
                'code' => <<<'PHP'
                <?php
                /** @param ArrayAccess<int, string> $a */
                function f(ArrayAccess $a): void {
                    echo $a->offsetGet(offset: 0);
                }
                PHP,
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'possiblyFalseOffsetOfArraySearch' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a): void {
                        $found = array_search("d", $a, false);
                        unset($a[$found]);
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyFalseOffsetRead' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a, int|false $k): string {
                        return $a[$k];
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyFalseOffsetAssignment' => [
                'code' => '<?php
                    /** @param array<int, string> $a */
                    function f(array $a, int|false $k): void {
                        $a[$k] = "x";
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyUndefinedKeyedArrayOffsetAfterIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param array{a?: mixed} $a
                     * @return mixed
                     */
                    function f(array $a) {
                        if (isset($a["a"])) {}
                        return $a["a"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'listOffsetInsideNegatedIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        if (!isset($l[0])) {
                            return $l[0];
                        }
                        return null;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'stringArrayOffsetInsideNegatedIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $a
                     * @return mixed
                     */
                    function f(array $a) {
                        if (!isset($a["x"])) {
                            return $a["x"];
                        }
                        return null;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'nestedArrayOffsetInsideNegatedIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param array<string, array> $a
                     * @return mixed
                     */
                    function f(array $a, string $k) {
                        if (!isset($a[$k]["x"])) {
                            return $a[$k]["x"];
                        }
                        return null;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'listOffsetAfterLeavingIssetCheck' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        if (isset($l[0])) {
                            return null;
                        }
                        return $l[0];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'listOffsetAfterLeavingIssetCheckInASwitch' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $l
                     * @return mixed
                     */
                    function f(array $l) {
                        switch (true) {
                            case isset($l[0]):
                                return null;
                            default:
                                break;
                        }
                        return $l[0];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'optionalOffsetAfterForBreakingOnIsset' => [
                'code' => '<?php
                    /** @param array{a?: int} $a */
                    function f(array $a): ?int {
                        for ($i = 0; $i < 3; $i++) {
                            if (isset($a["a"])) {
                                break;
                            }
                        }
                        return $a["a"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetCheckedBeforeOnlyOneBreakOfADo' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function f(array $a, string $k): int {
                        do {
                            if (rand(0, 1)) {
                                break;
                            }
                            if (!isset($a[$k]) || !is_int($a[$k])) {
                                return 0;
                            }
                            if (rand(0, 1)) {
                                break;
                            }
                        } while (rand(0, 1));
                        if (isset($a[$k])) {
                            return $a[$k];
                        }
                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
            ],
            'variableDefinedBeforeOneBreakOfAFor' => [
                'code' => '<?php
                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (rand(0, 1)) {
                                $x = 1;
                                break;
                            }
                        }
                        return $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'optionalKeyReadUnderTheIndexMayBeMissingWhenTheIndexIsNarrowed' => [
                'code' => '<?php
                    /**
                     * @param array{a?: array{days: int}, b?: int} $f
                     * @param "a"|"b" $k
                     */
                    function f(array $f, string $k): void {
                        $_ = $f[$k];

                        if ($k === "a") {
                            echo $f[$k]["days"];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'nullOfAnOptionalKeyAssertedUnderTheIndexIsKeptWhenTheIndexIsNarrowed' => [
                'code' => '<?php
                    /**
                     * @param array{a?: ?array{days: int}, b?: int} $f
                     * @param "a"|"b" $k
                     */
                    function f(array $f, string $k): void {
                        if (array_key_exists($k, $f) && $k === "a") {
                            echo $f[$k]["days"];
                        }
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
            ],
        ];
    }
}
