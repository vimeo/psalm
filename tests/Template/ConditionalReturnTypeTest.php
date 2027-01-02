<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ConditionalReturnTypeTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testEveryUnknownClassOfAConditionalReturnTypeIsReported(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                /**
                 * @param int|float $n
                 * @return ($n is MissInf ? 'a' : ($n is MissNan ? 'b' : string))
                 */
                function twoCondDoc($n) { return 'a'; }

                /**
                 * @param int|float $n
                 * @return ($n is MissA ? MissBranch : string)
                 */
                function condAndBranchDoc($n) { throw new RuntimeException(); }

                /**
                 * @param int|float $n
                 * @return ($n is MissInf ? 'a' : ($n is MissNan ? 'b' : string))
                 */
                function twoCondSig($n): string { return 'a'; }
                PHP,
        );
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ':' . $issue->type . ':' . $issue->message;
        }

        $this->assertSame(
            [
                '4:UndefinedDocblockClass:Docblock-defined class, interface or enum named MissInf does not exist',
                '4:UndefinedDocblockClass:Docblock-defined class, interface or enum named MissNan does not exist',
                '10:UndefinedDocblockClass:Docblock-defined class, interface or enum named MissA does not exist',
                '10:UndefinedDocblockClass:Docblock-defined class, interface or enum named MissBranch does not exist',
                '16:UndefinedDocblockClass:Docblock-defined class, interface or enum named MissInf does not exist',
                '16:UndefinedDocblockClass:Docblock-defined class, interface or enum named MissNan does not exist',
            ],
            $issues,
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'conditionalOnAnArrayOfOtherKeysTakesTheElseBranch' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @return (T is list<int> ? "list" : "other")
                     */
                    function kind($t) {
                        throw new Exception();
                    }

                    /** @return array<string, int> */
                    function map(): array {
                        return [];
                    }

                    $k = kind(map());',
                'assertions' => [
                    '$k===' => "'other'",
                ],
            ],
            'conditionalOnAnArrayThatMayBeAListKeepsBothBranches' => [
                'code' => '<?php
                    /**
                     * @param array<array-key, mixed> $array
                     * @return ($array is list ? false : true)
                     */
                    function isAssoc(array $array): bool {
                        return !array_is_list($array);
                    }

                    /** @return array<int, stdClass> */
                    function rows(): array {
                        return [];
                    }

                    $assoc = isAssoc(rows());',
                'assertions' => [
                    '$assoc===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnAGenericArrayKeepsBothBranchesForAShapeWithAFallbackOnly' => [
                'code' => '<?php
                    /**
                     * @param array<array-key, mixed> $array
                     * @return ($array is array<int, int> ? 1 : 2)
                     */
                    function pick(array $array): int {
                        return 1;
                    }

                    /**
                     * @param list{int|string} $shape
                     * @param non-empty-list<int|string> $list
                     */
                    function check(array $shape, array $list): void {
                        $fromShape = pick($shape);
                        /** @psalm-check-type-exact $fromShape = 1|2 */;
                        $fromList = pick($list);
                        /** @psalm-check-type-exact $fromList = 2 */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnASealedShapeThatSharesOnlyTheEmptyArrayTakesTheElseBranch' => [
                'code' => '<?php
                    /**
                     * @param array<array-key, mixed> $array
                     * @return ($array is array<string, string> ? true : false)
                     */
                    function isMap(array $array): bool {
                        return true;
                    }

                    /** @param array{a?: int} $row */
                    function sealed(array $row): bool {
                        return isMap($row);
                    }

                    /** @param array{a?: int} $row */
                    function check(array $row): void {
                        $result = isMap($row);
                        /** @psalm-check-type-exact $result = false */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnAnArrayShorthandWithoutParentheses' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return (T is int[] ? "list" : "other")
                     */
                    function kind($x) {
                        throw new Exception();
                    }

                    $a = kind([1, 2]);
                    $b = kind("x");',
                'assertions' => [
                    '$a===' => "'list'",
                    '$b===' => "'other'",
                ],
            ],
            'negatedConditionalOnAnArrayShorthandWithoutParentheses' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return (T is not int[] ? "other" : "list")
                     */
                    function kind($x) {
                        throw new Exception();
                    }

                    $a = kind([1, 2]);
                    $b = kind("x");',
                'assertions' => [
                    '$a===' => "'list'",
                    '$b===' => "'other'",
                ],
            ],
            'conditionalOnAParamAndAnArrayShorthandWithoutParentheses' => [
                'code' => '<?php
                    /**
                     * @param mixed $x
                     * @return ($x is array<int>[] ? "nested" : "other")
                     */
                    function kind($x) {
                        throw new Exception();
                    }

                    $a = kind([[1], [2]]);
                    $b = kind("x");',
                'assertions' => [
                    '$a===' => "'nested'",
                    '$b===' => "'other'",
                ],
            ],
            'conditionalOnACallableWithoutParentheses' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return (T is callable(int): void ? "callable" : "other")
                     */
                    function kind($x) {
                        throw new Exception();
                    }

                    $a = kind(static function (int $i): void {});
                    $b = kind(5);',
                'assertions' => [
                    '$a===' => "'callable'",
                    '$b===' => "'other'",
                ],
            ],
            'conditionalOnAClosureWithANullableReturnTypeWithoutParentheses' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return (T is Closure(): ?int ? "closure" : "other")
                     */
                    function kind($x) {
                        throw new Exception();
                    }

                    $a = kind(static function (): ?int { return null; });
                    $b = kind(5);',
                'assertions' => [
                    '$a===' => "'closure'",
                    '$b===' => "'other'",
                ],
            ],
            'nestedConditionalsOnAnArrayShorthandAndACallableWithoutParentheses' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return (T is int[] ? "list" : (T is callable(): void ? "callable" : "other"))
                     */
                    function kind($x) {
                        throw new Exception();
                    }

                    $a = kind([1]);
                    $b = kind(static function (): void {});
                    $c = kind(5);',
                'assertions' => [
                    '$a===' => "'list'",
                    '$b===' => "'callable'",
                    '$c===' => "'other'",
                ],
            ],
            'callablesInBothBranchesOfAConditional' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return (T is int ? callable(): void : callable(): int)
                     */
                    function kind($x) {
                        throw new Exception();
                    }

                    $a = kind(5);
                    $b = kind("x");',
                'assertions' => [
                    '$a===' => 'callable[impure]():void',
                    '$b===' => 'callable[impure]():int',
                ],
            ],
            'unionOfConditionalsOnTheSameTemplateKeepsBoth' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (T is int ? string : bool)|(T is string ? int : float)
                     */
                    function f($value) {
                        throw new Exception();
                    }

                    $a = f("a");',
                'assertions' => [
                    '$a===' => 'bool|int',
                ],
            ],
            'conditionalReturnOnAnArgumentWithoutTypeTakesBothBranches' => [
                'code' => '<?php
                    /** @return ($value is object ? true : false) */
                    function isObjectValue(mixed $value): bool {
                        return is_object($value);
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return list<T>
                     */
                    function wrap($v): array {
                        return [$v];
                    }

                    function getCountable(): Countable {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param list<T> $list
                     * @return list<T>
                     */
                    function same(array $list): array {
                        return $list;
                    }

                    /**
                     * @template T
                     * @param T ...$values
                     * @return list<T>
                     */
                    function variadic(...$values): array {
                        return array_values($values);
                    }

                    $c = getCountable();
                    $inline = isObjectValue($c->missing());
                    $wrapped = wrap($c->missing());
                    $nested = same($c->missing());
                    $unpacked = variadic($c->missing());',
                'assertions' => [
                    '$inline===' => 'bool',
                    '$wrapped===' => 'list<mixed>',
                    '$nested===' => 'list<mixed>',
                    '$unpacked===' => 'list<mixed>',
                ],
                'ignored_issues' => ['MixedArgument', 'UndefinedInterfaceMethod'],
                'php_version' => '8.0',
            ],
            'argumentWithoutTypeKeepsTheClassTemplateOfTheObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /**
                         * @param T $v
                         * @return Box<T>
                         */
                        public function with(mixed $v): Box {
                            return new Box($v);
                        }

                        /**
                         * @param list<T> $v
                         * @return Box<T>
                         */
                        public function withList(array $v): Box {
                            return $this;
                        }
                    }

                    function getCountable(): Countable {
                        throw new Exception();
                    }

                    /** @var Box<int> $bi */
                    $bi = new Box(1);
                    $b = $bi->with(getCountable()->missing());
                    $l = $bi->withList(getCountable()->missing());',
                'assertions' => [
                    '$b===' => 'Box<int>',
                    '$l===' => 'Box<int>',
                ],
                'ignored_issues' => ['MixedArgument', 'UndefinedInterfaceMethod'],
                'php_version' => '8.0',
            ],
            'conditionalOnAnUnresolvedBoolClassTemplateKeepsBothBranches' => [
                'code' => <<<'PHP'
                    <?php
                    final class Lazy {}
                    final class Response {}

                    /** @template TAsync of bool */
                    final class Request {
                        /** @param TAsync $async */
                        public function __construct(public bool $async) {}

                        /**
                         * @return (TAsync is false ? Response : Lazy)
                         */
                        public function send(): Response|Lazy {
                            return $this->async ? new Lazy() : new Response();
                        }

                        public function get(): ?Response {
                            $r = $this->send();
                            if ($r instanceof Response) {
                                return $r;
                            }
                            return null;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalOnANonEmptyListReturnsTheArrayMapOfTheList' => [
                'code' => '<?php
                    /**
                     * @param list $items
                     * @return ($items is non-empty-list ? non-empty-list : list)
                     */
                    function test(array $items): array
                    {
                        return array_map(
                            static fn (mixed $item): mixed => $item,
                            $items,
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalOnClosureKeepsTheIfBranchForAnInterfaceNarrowedToClosure' => [
                'code' => <<<'PHP'
                    <?php
                    interface Factory {}

                    /**
                     * @template T of object
                     * @param T $v
                     * @return (T is Closure ? 'closure' : 'other')
                     */
                    function kind(object $v): string {
                        return 'other';
                    }

                    function f(Factory $factory): void {
                        /** @psalm-check-type-exact $plain = 'other' */
                        $plain = kind($factory);

                        if ($factory instanceof Closure) {
                            /** @psalm-check-type-exact $narrowed = 'closure' */
                            $narrowed = kind($factory);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalReturnTypeOnNonEmptyMixedTakesTheElseBranchOfAFalsyCondition' => [
                'code' => '<?php
                    /**
                     * @param mixed $arg
                     * @return ($arg is false ? string|false : int)
                     */
                    function bar($arg) {
                        /** @var string|false|int $result */
                        $result = $arg;

                        return $result;
                    }

                    /** @var mixed $foo */
                    if (empty($foo)) {
                        exit;
                    }

                    $result = bar($foo);',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
            ],
            'conditionalReturnTypeOnNonEmptyMixedKeepsBothBranchesOfATruthyCondition' => [
                'code' => '<?php
                    /**
                     * @param mixed $arg
                     * @return ($arg is string ? string : int)
                     */
                    function bar($arg) { throw new Exception(); }

                    /** @var mixed $foo */
                    if (empty($foo)) {
                        exit;
                    }

                    $result = bar($foo);',
                'assertions' => [
                    '$result===' => 'int|string',
                ],
                'ignored_issues' => [],
            ],
            'conditionalOnNeverOfAnOptionalKeyIsTheKeyTypeWhenSet' => [
                'code' => '<?php
                    /**
                     * @template TReturnOpt as "string"|"int"|"float"
                     * @param array{ret?: TReturnOpt} $opts
                     * @return (TReturnOpt is never ? "stringEmpty" : TReturnOpt)
                     */
                    function test(array $opts = []): string {
                        return "stringEmpty";
                    }

                    $unset = test();
                    $set = test(["ret" => "int"]);',
                'assertions' => [
                    '$unset===' => "'stringEmpty'",
                    '$set===' => "'int'",
                ],
            ],
            'conditionalOnAnArgumentTheDocblockTypesLeaveNoValueForTakesBothBranches' => [
                'code' => '<?php
                    /** @return ($value is array ? list<int> : string) */
                    function arrayFirst(mixed $value): array|string {
                        return is_array($value) ? [] : "";
                    }

                    /** @return ($value is string ? string : list<int>) */
                    function stringFirst(mixed $value): array|string {
                        return is_string($value) ? "" : [];
                    }

                    /** @param int $width */
                    function f($width): void {
                        if (is_string($width)) {
                            $array_first = arrayFirst($width);
                            /** @psalm-check-type-exact $array_first = list<int>|string */
                            $string_first = stringFirst($width);
                            /** @psalm-check-type-exact $string_first = list<int>|string */
                            echo gettype([$array_first, $string_first]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction', 'NoValueGivenDocblockType'],
                'php_version' => '8.0',
            ],
            'conditionalKeepingTheKeysOfAnArgumentTheDocblockTypesLeaveNoValueForTakesBothBranches' => [
                'code' => '<?php
                    /** @param int $width */
                    function f($width): void {
                        if (is_string($width)) {
                            $digits = str_replace(".", "", $width);
                            /** @psalm-check-type-exact $digits = array<never, string>|string */
                            echo gettype($digits);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction', 'NoValueGivenDocblockType'],
            ],
            'nestedConditionalsOnAnArgumentTheDocblockTypesLeaveNoValueForTakeEveryBranch' => [
                'code' => '<?php
                    /** @return ($value is string ? string : ($value is int ? int : null)) */
                    function ofParam(mixed $value): int|string|null {
                        return is_string($value) || is_int($value) ? $value : null;
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is string ? (T is numeric-string ? 1 : 2) : (T is int ? 3 : 4))
                     */
                    function ofTemplate(mixed $value): int {
                        return is_string($value) ? (is_numeric($value) ? 1 : 2) : (is_int($value) ? 3 : 4);
                    }

                    /**
                     * @template T of array
                     * @param T $value
                     * @return (key-of<T> is string ? 1 : (key-of<T> is 0 ? 2 : 3))
                     */
                    function ofKey(array $value): int {
                        $key = array_key_first($value);

                        return is_string($key) ? 1 : ($key === 0 ? 2 : 3);
                    }

                    /** @param int $width */
                    function f($width): void {
                        if (is_array($width)) {
                            $of_param = ofParam($width);
                            /** @psalm-check-type-exact $of_param = int|null|string */
                            $of_template = ofTemplate($width);
                            /** @psalm-check-type-exact $of_template = 1|2|3|4 */
                            $of_key = ofKey($width);
                            /** @psalm-check-type-exact $of_key = 1|2|3 */
                            echo gettype([$of_param, $of_template, $of_key]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction', 'NoValueGivenDocblockType'],
                'php_version' => '8.0',
            ],
            'callReturningTheTypeOfAnArgumentTheDocblockTypesLeaveNoValueForReturns' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-array
                     * @param T $value
                     * @return key-of<T>
                     */
                    function firstKey(array $value): int|string {
                        return array_key_first($value);
                    }

                    /**
                     * @template T of non-empty-array
                     * @param T $value
                     * @return value-of<T>
                     * @psalm-suppress InvalidReturnType
                     */
                    function firstValue(array $value): mixed {
                        exit;
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same(mixed $value): mixed {
                        return $value;
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is string ? T : T)
                     */
                    function sameOfBranches(mixed $value): mixed {
                        return $value;
                    }

                    /** @return int */
                    function width() {
                        return 1;
                    }

                    function fail(): never {
                        throw new Exception();
                    }

                    $width = width();
                    $after_key = $after_value = $after_same = $after_branches = $after_assignment = $after_never = "no";
                    if (is_array($width)) {
                        firstKey($width);
                        $after_key = "yes";
                    }
                    if (is_array($width)) {
                        firstValue($width);
                        $after_value = "yes";
                    }
                    if (is_array($width)) {
                        same($width);
                        $after_same = "yes";
                    }
                    if (is_array($width)) {
                        sameOfBranches($width);
                        $after_branches = "yes";
                    }
                    if (is_array($width)) {
                        $key = firstKey($width);
                        $value = firstValue($width);
                        $after_assignment = "yes";
                    }
                    if (rand(0, 1)) {
                        same(fail());
                        $after_never = "yes";
                    }',
                'assertions' => [
                    '$after_key===' => "'no'|'yes'",
                    '$after_value===' => "'no'|'yes'",
                    '$after_same===' => "'no'|'yes'",
                    '$after_branches===' => "'no'|'yes'",
                    '$after_assignment===' => "'no'|'yes'",
                    '$after_never===' => "'no'",
                ],
                'ignored_issues' => ['DocblockTypeContradiction', 'NoValueGivenDocblockType', 'UnevaluatedCode'],
                'php_version' => '8.1',
            ],
            'conditionalOnTheKeysOfAnArgumentTheDocblockTypesLeaveNoValueForHasNoKey' => [
                'code' => '<?php
                    /** @param string $value */
                    function f($value): int|string {
                        if (is_array($value)) {
                            $key = array_key_first($value);
                            /** @psalm-check-type-exact $key = null */
                            return array_key_last($value) ?? "none";
                        }

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction', 'NoValueGivenDocblockType'],
                'php_version' => '8.0',
            ],
            'conditionalOnAnArgumentWithoutValueForAnotherReasonTakesTheIfBranch' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<T> $values
                     * @return (T is string ? string : int)
                     */
                    function first(array $values): int|string {
                        return is_string(reset($values)) ? "" : 1;
                    }

                    /** @return ($value is string ? string : int) */
                    function same(mixed $value): int|string {
                        return is_string($value) ? "" : 1;
                    }

                    function fail(): never {
                        throw new Exception();
                    }

                    /** @param list<string> $names */
                    function f(array $names, int $native): void {
                        $of_literal = first([]);
                        /** @psalm-check-type-exact $of_literal = string */
                        echo $of_literal;

                        if ($names === []) {
                            $of_empty = first($names);
                            /** @psalm-check-type-exact $of_empty = string */
                            echo $of_empty;
                        }

                        if (is_string($native)) {
                            $of_native = same($native);
                            /** @psalm-check-type-exact $of_native = string */
                            echo $of_native;
                        }

                        $of_call = same(fail());
                        /** @psalm-check-type-exact $of_call = string */
                        echo $of_call;
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType', 'NoValue', 'UnevaluatedCode'],
                'php_version' => '8.1',
            ],
            'conditionalParamOutOfAnArrayStillEmptyInTheFirstPassOfALoopKeepsItsItems' => [
                'code' => '<?php
                    final class Reason
                    {
                        public string $owner = "";
                    }

                    /**
                     * @param list<Reason> $reasons
                     * @return list<Reason>
                     */
                    function sorted(array $reasons): array
                    {
                        $sorted = [];
                        $run = [];
                        foreach ($reasons as $reason) {
                            if ($run !== [] && $run[0]->owner !== $reason->owner) {
                                usort($run, static fn(Reason $a, Reason $b): int => $a->owner <=> $b->owner);
                                $sorted = [...$sorted, ...$run];
                                $run = [];
                            }

                            $run[] = $reason;
                        }

                        return [...$sorted, ...$run];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnNeverIsOnlyTrueForNever' => [
                'code' => '<?php
                    /**
                     * @template T as string|int
                     * @param T $t
                     * @return (T is never ? "e" : T)
                     */
                    function f($t) { return $t; }

                    $zero = f(0);
                    $text = f("abc");',
                'assertions' => [
                    '$zero===' => '0',
                    '$text===' => "'abc'",
                ],
            ],
            'conditionalOnNotNeverKeepsTheTypeOfAValue' => [
                'code' => '<?php
                    /**
                     * @template T as string|int
                     * @param T $t
                     * @return (T is not never ? T : "e")
                     */
                    function f($t) { return $t; }

                    $zero = f(0);
                    $text = f("abc");',
                'assertions' => [
                    '$zero===' => '0',
                    '$text===' => "'abc'",
                ],
            ],
            'arrayAccessOnAParamWithAConditionalType' => [
                'code' => '<?php
                    /**
                     * @template T of string|null
                     * @param T $str
                     * @param (T is null ? non-empty-list<string> : list<string>) $items
                     */
                    function test(array $items, ?string $str = null): string {
                        return $str ?? $items[0] ?? "";
                    }',
            ],
            'conditionalPropertyTypeWithANullBranchIsNotMadeNullableByItsNativeType' => [
                'code' => '<?php
                    /** @template I of bool */
                    final class Box {
                        /** @var (I is true ? null : string) */
                        public ?string $p = null;

                        /**
                         * @param I $i
                         * @param (I is true ? null : string) $s
                         */
                        public function __construct(public bool $i, public ?string $s) {}
                    }

                    /**
                     * @param Box<false> $f
                     * @param Box<true> $t
                     * @return list{string, null, string, null}
                     */
                    function read(Box $f, Box $t): array {
                        return [$f->p, $t->p, $f->s, $t->s];
                    }

                    $r = read(new Box(false, "a"), new Box(true, null));',
                'assertions' => [
                    '$r===' => 'list{string, null, string, null}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullBranchOfAConditionalPropertyTypeIsCheckedForInItsClass' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): string {
                            return "a";
                        }
                    }

                    /** @template I of bool */
                    class Box {
                        /** @var (I is true ? null : Foo) */
                        public ?Foo $o = null;

                        public function guarded(): string {
                            if ($this->o === null) {
                                return "";
                            }
                            return $this->o->m();
                        }

                        public function nullsafe(): ?string {
                            return $this->o?->m();
                        }

                        public function init(): void {
                            $this->o ??= new Foo();
                        }
                    }

                    /** @template I of bool */
                    final class Promoted {
                        /** @param (I is true ? null : Foo) $o */
                        public function __construct(public ?Foo $o = null) {}

                        public function guarded(): string {
                            if ($this->o === null) {
                                return "";
                            }
                            return $this->o->m();
                        }

                        public function nullsafe(): ?string {
                            return $this->o?->m();
                        }

                        public function init(): void {
                            $this->o ??= new Foo();
                        }
                    }

                    /** @extends Box<false> */
                    final class FooBox extends Box {
                        public function name(): string {
                            return $this->o->m();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullBranchOfAConditionalStaticPropertyTypeIsCheckedFor' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): string {
                            return "a";
                        }
                    }

                    /** @template I of bool */
                    final class St {
                        /** @var (I is true ? null : Foo) */
                        public static ?Foo $st = null;

                        public static function reset(): void {
                            self::$st = null;
                        }

                        public static function guardedAfterACall(): string {
                            self::reset();
                            return self::$st === null ? "" : self::$st->m();
                        }
                    }

                    function guarded(): string {
                        return St::$st === null ? "" : St::$st->m();
                    }

                    function init(): void {
                        St::$st ??= new Foo();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalParamTypeWithANullBranchTakesNull' => [
                'code' => '<?php
                    /**
                     * @template I of bool
                     * @param I $i
                     * @param (I is true ? null : string) $s
                     */
                    function takes(bool $i, mixed $s): void {}

                    takes(true, null);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalTypeWithAFalseBranchTakesFalse' => [
                'code' => '<?php
                    /**
                     * @template I of bool
                     * @param I $i
                     * @param (I is true ? false : string) $s
                     */
                    function takes(bool $i, string|false $s): void {}

                    takes(true, false);

                    /** @template I of bool */
                    final class Box {
                        /** @var (I is true ? false : string) */
                        public string|false $p = false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeSimple' => [
                'code' => '<?php

                    class A {
                        /** @var array<string, string> */
                        private array $itemAttr = [];

                        /**
                         * @template T as ?string
                         * @param T $name
                         * @return string|string[]
                         * @psalm-return (T is string ? string : array<string, string>)
                         */
                        public function getAttribute(?string $name, string $default = "")
                        {
                            if (null === $name) {
                                return $this->itemAttr;
                            }
                            return isset($this->itemAttr[$name]) ? $this->itemAttr[$name] : $default;
                        }
                    }

                    $a = (new A)->getAttribute("colour", "red"); // typed as string
                    $b = (new A)->getAttribute(null); // typed as array<string, string>
                    /** @psalm-suppress MixedArgument */
                    $c = (new A)->getAttribute($GLOBALS["foo"]); // typed as string|array<string, string>',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'array<string, string>',
                    '$c' => 'array<string, string>|string',
                ],
            ],
            'conditionalReturnTypeWithNullableBranches' => [
                'code' => '<?php
                    /**
                     * @return ($format is "U" ? ?int : ?string)
                     */
                    function formatDate(string $format) {
                        if ($format === "") {
                            return null;
                        }
                        return $format === "U" ? time() : date($format);
                    }

                    $a = formatDate("U");
                    $b = formatDate("Y-m-d");',
                'assertions' => [
                    '$a' => 'int|null',
                    '$b' => 'null|string',
                ],
            ],
            'conditionalOnATemplateBoundedByAnArrayOrNullKeepsAnArrayWhoseItemsAreNotOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template T as array<int>|null
                     * @param T $t
                     * @return (T is null ? null : array<int>)
                     */
                    function keep(?array $t): ?array {
                        return $t;
                    }

                    /**
                     * @template T as non-empty-array<string, int>|null
                     * @param T $t
                     * @return (T is null ? null : non-empty-array<string, int>)
                     */
                    function keepNonEmpty(?array $t): ?array {
                        return $t;
                    }

                    /**
                     * @template T as array<int>|null
                     * @param T|array<string> $ignored
                     * @param T $value
                     * @return T
                     */
                    function pick(?array $ignored, ?array $value): ?array {
                        return $value;
                    }

                    /**
                     * @param array<string>|null $strings
                     * @param non-empty-array<string>|null $nonEmptyStrings
                     * @param array{a?: mixed}|null $optional
                     */
                    function f(mixed $m, bool $b, ?array $strings, ?array $nonEmptyStrings, ?array $optional): void {
                        $shape = $b ? [$m] : null;
                        /** @psalm-suppress MixedArgumentTypeCoercion */
                        $kept = keep($shape);
                        /** @psalm-check-type-exact $kept = array<array-key, int>|null */;
                        /** @psalm-suppress MixedArgumentTypeCoercion */
                        $keptNonEmpty = keepNonEmpty($optional);
                        /** @psalm-check-type-exact $keptNonEmpty = non-empty-array<string, int>|null */;
                        $picked = pick(["a"], null);
                        /** @psalm-check-type-exact $picked = null */;
                        /** @psalm-suppress InvalidScalarArgument */
                        $fromStrings = keep($strings);
                        /** @psalm-check-type-exact $fromStrings = array<array-key, int>|null */;
                        /** @psalm-suppress InvalidScalarArgument */
                        $fromNonEmptyStrings = keep($nonEmptyStrings);
                        /** @psalm-check-type-exact $fromNonEmptyStrings = null */;
                        /** @psalm-suppress InvalidArgument */
                        $fromAnInt = keep(rand(0, 1) ? 1 : null);
                        /** @psalm-check-type-exact $fromAnInt = null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalOnATemplateBoundedByAListOrNullKeepsAListWhoseItemsAreNotOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template T as list<int>|null
                     * @param T $t
                     * @return (T is null ? null : list<int>)
                     */
                    function keepList(?array $t): ?array {
                        return $t;
                    }

                    /**
                     * @template T as array<int>|null
                     * @param T $t
                     * @return (T is null ? null : array<int>)
                     */
                    function keep(?array $t): ?array {
                        return $t;
                    }

                    /** @param list<string>|null $strings */
                    function f(mixed $m, bool $b, ?array $strings): void {
                        /** @psalm-suppress MixedArgumentTypeCoercion */
                        $kept = keepList($b ? [$m] : null);
                        /** @psalm-check-type-exact $kept = list<int>|null */;
                        /** @psalm-suppress InvalidScalarArgument */
                        $fromStrings = keep($strings);
                        /** @psalm-check-type-exact $fromStrings = array<array-key, int>|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeWithAMixedBranchTakesNull' => [
                'code' => '<?php
                    /**
                     * @param string|null $k
                     * @return ($k is null ? int : mixed)
                     */
                    function conditional($k = null) {
                        return $k === null ? 1 : null;
                    }',
            ],
            'conditionalReturnTypeWithAMixedBranchTakesFalse' => [
                'code' => '<?php
                    final class Config {
                        /**
                         * @param string|null $k
                         * @return ($k is null ? int : mixed)
                         */
                        public static function get($k = null) {
                            return $k === null ? 1 : false;
                        }
                    }',
            ],
            'nestedConditionalReturnTypeWithAMixedBranchTakesNull' => [
                'code' => '<?php
                    /**
                     * @param string|null $k
                     * @return ($k is null ? int : ($k is "" ? string : mixed))
                     */
                    function conditional($k = null) {
                        return $k === null ? 1 : null;
                    }',
            ],
            'conditionalReturnTypeWithAMixedBranchTakesWhatTheSignatureAllows' => [
                'code' => '<?php
                    /**
                     * @return ($k is null ? int : mixed)
                     */
                    function conditional(?string $k): ?int {
                        return $k === null ? 1 : null;
                    }',
            ],
            'conditionalReturnTypeWithAMixedBranchAndAMixedSignatureTakesNull' => [
                'code' => '<?php
                    /**
                     * @return ($k is null ? int : mixed)
                     */
                    function conditional(?string $k): mixed {
                        return $k === null ? 1 : null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeWithAMixedBranchInAGenerator' => [
                'code' => '<?php
                    /**
                     * @return ($k is null ? Generator<int, int, mixed, int> : mixed)
                     */
                    function conditional(?string $k): Generator {
                        yield 1;
                        return 1;
                    }',
            ],
            'conditionalReturnTypeWithIntersectionInIfBranch' => [
                'code' => '<?php
                    /**
                     * @return ($value is "" ? non-empty-string&lowercase-string : string)
                     */
                    function lower(string $value): string {
                        return $value === "" ? "a" : $value;
                    }

                    $a = lower("");',
                'assertions' => [
                    '$a===' => 'non-empty-lowercase-string',
                ],
            ],
            'conditionalReturnTypeOfAnArrayKeyMayBeAnInt' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @param array<K, mixed> $values
                     * @return ($values is non-empty-array ? K : null)
                     */
                    function firstKey(array $values): int|string|null {
                        return array_key_first($values);
                    }

                    /** @param non-empty-array<string, int> $values */
                    function f(array $values): void {
                        if (is_int(firstKey($values))) {
                            echo "a decimal string is an int key";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnsOfAConditionalOnAParamTakeTheBranchTheParamIsNarrowedTo' => [
                'code' => '<?php
                    /**
                     * @return ($absolute is true ? int<0, max> : int)
                     */
                    function get(int $value, bool $absolute): int {
                        if ($absolute) {
                            return abs($value);
                        }

                        return $value;
                    }

                    /**
                     * @return ($a is true ? ($b is true ? 1 : 2) : 3)
                     */
                    function nested(bool $a, bool $b): int {
                        if ($a) {
                            if ($b) {
                                return 1;
                            }

                            return 2;
                        }

                        return 3;
                    }

                    /**
                     * @return ($s is null ? null : string)
                     */
                    function trimOrNull(?string $s): ?string {
                        if ($s === null || $s === "") {
                            return $s;
                        }

                        return trim($s);
                    }',
            ],
            'returnOfAConditionalOnAParamAssignedToIsComparedWithBothBranches' => [
                'code' => '<?php
                    /**
                     * @return ($absolute is true ? int<0, max> : int)
                     */
                    function get(int $value, bool $absolute): int {
                        $negative = $absolute ? 0 : $value;

                        if ($absolute) {
                            $absolute = false;

                            return $value;
                        }

                        return $negative;
                    }',
            ],
            'returnOfAConditionalOnAParamReassignedInAnEarlierIfIsComparedWithBothBranches' => [
                'code' => '<?php
                    /** @return ($a is true ? 1 : 2) */
                    function f(bool $a): int {
                        $original = $a;
                        if (random_int(0, 1) === 1) {
                            $a = !$a;
                        }
                        if ($a === true) {
                            return $original ? 1 : 2;
                        }
                        return $original ? 1 : 2;
                    }',
            ],
            'returnOfAConditionalOnAParamReassignedInATryIsComparedWithBothBranches' => [
                'code' => '<?php
                    /** @return ($a is true ? 1 : 2) */
                    function f(bool $a): int {
                        $original = $a;
                        try {
                            $a = !$a;
                        } catch (Exception $e) {
                        }
                        if ($a === true) {
                            return $original ? 1 : 2;
                        }
                        return $original ? 1 : 2;
                    }',
            ],
            'returnOfAConditionalOnAParamReassignedLaterInALoopIsComparedWithBothBranches' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @return ($a is true ? 1 : 2)
                     */
                    function f(bool $a, array $l): int {
                        $original = $a;
                        foreach ($l as $_) {
                            if ($a === true) {
                                return $original ? 1 : 2;
                            }
                            $a = !$a;
                        }
                        return $original ? 1 : 2;
                    }',
            ],
            'returnOfAConditionalOnAParamIncrementedInAnEarlierIfIsComparedWithBothBranches' => [
                'code' => '<?php
                    /** @return ($n is 0 ? "zero" : "other") */
                    function f(int $n): string {
                        $original = $n;
                        if (random_int(0, 1) === 1) {
                            $n++;
                        }
                        if ($n === 0) {
                            return $original === 0 ? "zero" : "other";
                        }
                        return $original === 0 ? "zero" : "other";
                    }',
            ],
            'returnOfAConditionalOnAParamPassedByReferenceInAnEarlierIfIsComparedWithBothBranches' => [
                'code' => '<?php
                    /** @param-out bool $b */
                    function flip(bool &$b): void {
                        $b = !$b;
                    }

                    /** @return ($a is true ? 1 : 2) */
                    function f(bool $a): int {
                        $original = $a;
                        if (random_int(0, 1) === 1) {
                            flip($a);
                        }
                        if ($a === true) {
                            return $original ? 1 : 2;
                        }
                        return $original ? 1 : 2;
                    }',
            ],
            'returnOfAConditionalOnAParamWrittenThroughAReferenceInAnEarlierIfIsComparedWithBothBranches' => [
                'code' => '<?php
                    /** @return ($a is true ? 1 : 2) */
                    function f(bool $a): int {
                        $original = $a;
                        if (random_int(0, 1) === 1) {
                            $r = &$a;
                            $r = !$r;
                        }
                        if ($a === true) {
                            return $original ? 1 : 2;
                        }
                        return $original ? 1 : 2;
                    }',
            ],
            'returnOfAConditionalOnAParamNoCheckNarrowsIsComparedWithBothBranches' => [
                'code' => '<?php
                    final class Event {
                        /**
                         * @template T of object
                         * @param class-string<T>|"*"|null $className
                         * @return ($className is null ? array<class-string, list<object>> : ($className is "*" ? list<object> : list<T>))
                         */
                        public function getAttributes(?string $className = null): array {
                            return [];
                        }
                    }

                    final class ArgumentsEvent {
                        public function __construct(private Event $event) {}

                        /**
                         * @template T of object
                         * @param class-string<T>|"*"|null $className
                         * @return ($className is null ? array<class-string, list<object>> : ($className is "*" ? list<object> : list<T>))
                         */
                        public function getAttributes(?string $className = null): array {
                            return $this->event->getAttributes($className);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeOfTrueOrFalseOnAParamAssertsTheConditionOnIt' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @return ($value is int|string ? true : false)
                     */
                    function isIntOrString($value): bool {
                        return is_int($value) || is_string($value);
                    }

                    /**
                     * @param mixed $value
                     * @return ($value is not null ? true : false)
                     */
                    function isNotNull($value): bool {
                        return $value !== null;
                    }

                    final class Check {
                        /**
                         * @param mixed $value
                         * @return ($value is int ? true : false)
                         */
                        public function isInt($value): bool {
                            return is_int($value);
                        }

                        /**
                         * @param mixed $value
                         * @return ($value is int ? true : false)
                         */
                        public static function isIntStatic($value): bool {
                            return is_int($value);
                        }
                    }

                    /** @return int|string|float */
                    function scalar() {
                        return 1;
                    }

                    function exception(): ?Exception {
                        return null;
                    }

                    $u = scalar();
                    $e = exception();
                    $intOrString = isIntOrString($u) ? $u : null;
                    $float = isIntOrString($u) ? null : $u;
                    $exception = isNotNull($e) ? $e : false;
                    $null = isNotNull($e) ? false : $e;
                    $int = (new Check())->isInt($u) ? $u : null;
                    $intStatic = Check::isIntStatic($u) ? $u : null;',
                'assertions' => [
                    '$intOrString' => 'int|null|string',
                    '$float' => 'float|null',
                    '$exception' => 'Exception|false',
                    '$null' => 'false|null',
                    '$int' => 'int|null',
                    '$intStatic' => 'int|null',
                ],
            ],
            'conditionalReturnTypeOfVoidOrNeverOnAParamAssertsTheConditionOnIt' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @return ($value is int ? void : never)
                     */
                    function assertInt($value): void {
                        if (!is_int($value)) {
                            throw new Exception();
                        }
                    }

                    /**
                     * @param mixed $value
                     * @return ($value is string ? never : void)
                     */
                    function assertNotString($value): void {
                        if (is_string($value)) {
                            throw new Exception();
                        }
                    }

                    /** @return int|string|float */
                    function scalar() {
                        return 1;
                    }

                    $int = scalar();
                    assertInt($int);
                    $notString = scalar();
                    assertNotString($notString);',
                'assertions' => [
                    '$int' => 'int',
                    '$notString' => 'float|int',
                ],
            ],
            'conditionalReturnTypeAssertsNothingWhereTheDocblockAssertsOrTheParamIsAReference' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert-if-true string $value
                     * @return ($value is int ? true : false)
                     */
                    function explicit($value): bool {
                        return true;
                    }

                    /**
                     * @param mixed $value
                     * @param-out int $value
                     * @return ($value is string ? true : false)
                     */
                    function byRef(&$value): bool {
                        $was_string = is_string($value);
                        $value = 1;

                        return $was_string;
                    }

                    /** @return int|string|float */
                    function scalar() {
                        return 1;
                    }

                    $u = scalar();
                    $string = explicit($u) ? $u : null;
                    $v = scalar();
                    $int = byRef($v) ? $v : null;',
                'assertions' => [
                    '$string' => 'null|string',
                    '$int' => 'int|null',
                ],
            ],
            'conditionalReturnTypeOfAnOverrideKeepsTheAssertionsItInheritsOnSomethingElse' => [
                'code' => '<?php
                    abstract class Field {
                        public ?string $error = null;

                        /** @psalm-assert-if-false string $this->error */
                        abstract public function accepts(mixed $value): bool;
                    }

                    final class IntField extends Field {
                        /** @return ($value is int ? true : false) */
                        public function accepts(mixed $value): bool {
                            $this->error = "not an int";
                            return is_int($value);
                        }
                    }

                    function f(IntField $field, mixed $value): int {
                        if (!$field->accepts($value)) {
                            return strlen($field->error);
                        }

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overrideWithoutADocblockInheritsEveryAssertionOnAParamOneOfThemNamesATemplateOn' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    abstract class Base {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @psalm-assert-if-true HasName $value
                         * @psalm-assert-if-true T $value
                         */
                        abstract public function is(mixed $value, string $class): bool;

                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $value
                         * @psalm-assert-if-true HasName $value
                         */
                        abstract public function isToo(mixed $value, string $class): bool;
                    }

                    final class Impl extends Base {
                        public function is(mixed $value, string $class): bool {
                            return $value instanceof $class && $value instanceof HasName;
                        }

                        public function isToo(mixed $value, string $class): bool {
                            return $value instanceof $class && $value instanceof HasName;
                        }
                    }

                    function f(Impl $impl, mixed $x, mixed $y): string {
                        if ($impl->is($x, Exception::class) && $impl->isToo($y, Exception::class)) {
                            return $x->name() . $x->getMessage() . $y->name() . $y->getMessage();
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOfAnOverrideOnAnotherParamKeepsTheTemplatedAssertionItInherits' => [
                'code' => '<?php
                    abstract class Base {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $value
                         */
                        abstract public function is(mixed $value, string $class, mixed $other): bool;
                    }

                    final class Impl extends Base {
                        /** @psalm-assert-if-true int $other */
                        public function is(mixed $value, string $class, mixed $other): bool {
                            return $value instanceof $class && is_int($other);
                        }
                    }

                    function f(Impl $impl, mixed $value, mixed $other): int {
                        if ($impl->is($value, Exception::class, $other)) {
                            return $value->getLine() + $other;
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionsOfAnOverrideOnAParamReplaceThoseItInheritsOnIt' => [
                'code' => '<?php
                    abstract class Base {
                        /**
                         * @psalm-assert-if-true int $a
                         * @psalm-assert-if-true positive-int $a
                         */
                        abstract public function check(mixed $a): bool;
                    }

                    final class Impl extends Base {
                        /** @psalm-assert-if-true int $a */
                        public function check(mixed $a): bool {
                            return is_int($a) && $a > 0;
                        }
                    }

                    function f(Impl $i, mixed $a): void {
                        if ($i->check($a)) {
                            /** @psalm-check-type-exact $a = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnOfAConditionalWhoseConditionNamesATemplateInsideAnotherTypeIsNotDecided' => [
                'code' => '<?php
                    final class Headers {}

                    /**
                     * @template T of object
                     * @param class-string<T>|string $type
                     * @return ($type is class-string<T> ? T : mixed)
                     */
                    function denormalize(string $type): mixed {
                        if (Headers::class === $type) {
                            return new Headers();
                        }
                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionNamingATemplateNoParamNamesBindsItFromTheArgument' => [
                'code' => '<?php
                    final class Mailer {
                        public function send(): void {}
                    }

                    interface Container {
                        /**
                         * @template T
                         * @param string $id
                         * @return ($id is class-string<T> ? T : mixed)
                         */
                        public function get($id);
                    }

                    function f(Container $container, string $id, bool $b): void {
                        $mailer = $container->get(Mailer::class);
                        /** @psalm-check-type-exact $mailer = Mailer */;
                        $mailer->send();

                        $either = $container->get($b ? Mailer::class : stdClass::class);
                        /** @psalm-check-type-exact $either = Mailer|stdClass */;

                        $any = $container->get($id);
                        /** @psalm-check-type-exact $any = mixed */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'conditionNamingATemplateNoParamNamesBindsItFromAClassStringOfATemplateOfTheCaller' => [
                'code' => '<?php
                    interface Container {
                        /**
                         * @template T
                         * @param string $id
                         * @return ($id is class-string<T> ? T : mixed)
                         */
                        public function get($id);
                    }

                    final class Locator {
                        public function __construct(private Container $c) {}

                        /**
                         * @template U of object
                         * @param class-string<U> $id
                         * @return U
                         */
                        public function get(string $id): object {
                            $service = $this->c->get($id);
                            return $service;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionNamingATemplateAParamNamesBindsItFromAClassStringOfATemplateOfTheCaller' => [
                'code' => '<?php
                    interface Manager {
                        /**
                         * @template T of object
                         * @param string|class-string<T> $className
                         * @return ($className is class-string<T> ? T : object)
                         */
                        public function get(string $className): object;

                        /**
                         * @template T of object
                         * @param class-string<T>|null $className
                         * @return ($className is class-string<T> ? T : object)
                         */
                        public function getOrNull(?string $className): object;
                    }

                    final class Locator {
                        public function __construct(private Manager $m) {}

                        /**
                         * @template U of object
                         * @param class-string<U> $id
                         * @return U
                         */
                        public function get(string $id): object {
                            return $this->m->get($id);
                        }

                        /**
                         * @template U of object
                         * @param class-string<U> $id
                         * @return U
                         */
                        public function getOrNull(string $id): object {
                            return $this->m->getOrNull($id);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionNamingABoundedTemplateNoParamNamesGivesItsBoundForAnyClassName' => [
                'code' => '<?php
                    class Foo {}
                    final class Bar extends Foo {}

                    interface Container {
                        /**
                         * @template T of Foo
                         * @param string $id
                         * @return ($id is class-string<T> ? T : null)
                         */
                        public function get($id);
                    }

                    function f(Container $container, string $id): void {
                        $any = $container->get($id);
                        /** @psalm-check-type-exact $any = Foo|null */;

                        $bar = $container->get(Bar::class);
                        /** @psalm-check-type-exact $bar = Bar */;
                    }',
            ],
            'negatedConditionNamingATemplateNoParamNamesBindsItFromTheArgument' => [
                'code' => '<?php
                    final class Mailer {}

                    interface Container {
                        /**
                         * @template T
                         * @param string $id
                         * @return ($id is not class-string<T> ? null : T)
                         */
                        public function get($id);
                    }

                    function f(Container $container): void {
                        $mailer = $container->get(Mailer::class);
                        /** @psalm-check-type-exact $mailer = Mailer */;
                    }',
            ],
            'negatedConditionalReturnType' => [
                'code' => '<?php
                    /**
                     * @return ($handle is not non-empty-string ? false : true)
                     */
                    function query(string $handle): bool {
                        return $handle !== "";
                    }

                    $a = query("");
                    $b = query("jquery");',
                'assertions' => [
                    '$a===' => 'false',
                    '$b===' => 'true',
                ],
            ],
            'conditionalReturnTypeOfAnAssertFunctionAssertsAlongsideWhatItsBodyAsserts' => [
                'code' => '<?php
                    function isOpaque(mixed $v): bool { return is_int($v); }

                    /** @return ($v is int ? void : never) */
                    function assertInt(mixed $v): void {
                        if ($v === null) {
                            throw new InvalidArgumentException("null");
                        }
                        if (!isOpaque($v)) {
                            throw new InvalidArgumentException("int");
                        }
                    }

                    function g(int|string|null $v): int {
                        assertInt($v);
                        return $v;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeOnALiteralAssertsTheLiteral' => [
                'code' => '<?php
                    /** @return ($value is "yes" ? true : false) */
                    function isYes(string $value): bool {
                        return $value === "yes";
                    }

                    /** @return "yes"|null */
                    function yes(string $answer): ?string {
                        if (isYes($answer)) {
                            return $answer;
                        }

                        return null;
                    }',
            ],
            'conditionalReturnTypeOnALiteralArgumentIsDecidedAndAssertsOnIt' => [
                'code' => '<?php
                    /** @return ($value is int ? true : false) */
                    function isInt(mixed $value): bool {
                        return is_int($value);
                    }

                    $true = isInt(5);
                    $false = isInt("5");',
                'assertions' => [
                    '$true' => 'true',
                    '$false' => 'false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeInheritedByAMethodAssertsTheCondition' => [
                'code' => '<?php
                    abstract class Check {
                        /**
                         * @param mixed $value
                         * @return ($value is int ? true : false)
                         */
                        abstract public function isInt($value): bool;
                    }

                    final class IntCheck extends Check {
                        public function isInt($value): bool {
                            return is_int($value);
                        }
                    }

                    /** @return int|string */
                    function scalar() {
                        return 1;
                    }

                    $u = scalar();
                    $int = (new IntCheck())->isInt($u) ? $u : null;',
                'assertions' => [
                    '$int' => 'int|null',
                ],
            ],
            'conditionalReturnTypeOnValueOfTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $input
                     * @return array<key-of<T>, (value-of<T> is string ? non-empty-string : value-of<T>)>
                     */
                    function quote(array $input): array {
                        throw new RuntimeException();
                    }

                    /** @param array{a: "x", b: int} $x */
                    function f(array $x): array {
                        return quote($x);
                    }

                    $a = quote(["a" => "x", "b" => 1]);
                    $b = quote(["a" => 1, "b" => 2]);',
                'assertions' => [
                    '$a===' => "array<'a'|'b', 1|non-empty-string>",
                    '$b===' => "array<'a'|'b', 1|2>",
                ],
            ],
            'conditionalReturnTypeOnValueOfTemplateNarrowsEachBranch' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $input
                     * @return array<key-of<T>, (value-of<T> is string ? non-empty-string : value-of<T>)>
                     */
                    function quote(array $input): array {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T of array
                     * @param T $input
                     * @return array<key-of<T>, (value-of<T> is not string ? value-of<T> : non-empty-string)>
                     */
                    function quoteUnlessNotString(array $input): array {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T of array
                     * @param T $input
                     * @return (value-of<T> is int ? list<value-of<T>> : value-of<T>)
                     */
                    function ints(array $input) {
                        throw new RuntimeException();
                    }

                    /** @var array<string, int|string> */
                    $input = [];
                    $a = quote($input);
                    $b = quoteUnlessNotString($input);
                    $c = ints($input);',
                'assertions' => [
                    '$a===' => 'array<string, int|non-empty-string>',
                    '$b===' => 'array<string, int|non-empty-string>',
                    '$c===' => 'list<int>|string',
                ],
            ],
            'conditionalReturnTypeOnCandidateOverlappingTheCondition' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (T is non-empty-string ? "A" : "B")
                     */
                    function kind($value): string {
                        return is_string($value) && $value !== "" ? "A" : "B";
                    }

                    /**
                     * @template T of array
                     * @param T $input
                     * @return (value-of<T> is non-empty-string ? "A" : "B")
                     */
                    function valueKind(array $input): string {
                        throw new RuntimeException();
                    }

                    /** @var string|int */
                    $string_or_int = 1;
                    /** @var list<string|int> */
                    $list = [];
                    $a = kind($string_or_int);
                    $b = kind(1);
                    $c = kind("x");
                    $d = valueKind($list);',
                'assertions' => [
                    '$a===' => "'A'|'B'",
                    '$b===' => "'B'",
                    '$c===' => "'A'",
                    '$d===' => "'A'|'B'",
                ],
            ],
            'conditionalInExtendsOnConstantsOverlappingTheCandidate' => [
                'code' => '<?php
                    final class Status {
                        public const OK = 1;
                        public const KO = 2;
                    }

                    /** @template TValue */
                    abstract class Box {
                        /** @return TValue */
                        abstract public function get(): mixed;
                    }

                    /**
                     * @template T
                     * @extends Box<(T is Status::OK|null ? T : string)>
                     */
                    abstract class OkBox extends Box {}

                    /**
                     * @template T
                     * @extends Box<(T is Status::* ? T : string)>
                     */
                    abstract class StatusBox extends Box {}

                    /** @return OkBox<int> */
                    function okOfInt(): OkBox { throw new Exception; }
                    /** @return OkBox<1> */
                    function okOfOne(): OkBox { throw new Exception; }
                    /** @return OkBox<2> */
                    function okOfTwo(): OkBox { throw new Exception; }
                    /** @return StatusBox<int<0, 1>> */
                    function statusOfRange(): StatusBox { throw new Exception; }

                    /** @param 1|string $value */
                    function takesOkOrString(int|string $value): void { echo $value; }

                    $a = okOfInt()->get();
                    $b = okOfOne()->get();
                    $c = okOfTwo()->get();
                    $d = statusOfRange()->get();
                    takesOkOrString($a);',
                'assertions' => [
                    '$a===' => '1|string',
                    '$b===' => '1',
                    '$c===' => 'string',
                    '$d===' => '1|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalInExtendsOnAnEnumCaseOverlappingTheCandidate' => [
                'code' => '<?php
                    enum Level {
                        case Low;
                        case High;
                    }

                    /** @template TValue */
                    abstract class Box {
                        /** @return TValue */
                        abstract public function get(): mixed;
                    }

                    /**
                     * @template T
                     * @extends Box<(T is Level::Low|null ? T : string)>
                     */
                    abstract class LowBox extends Box {}

                    /** @return LowBox<Level> */
                    function lowOfLevel(): LowBox { throw new Exception; }
                    /** @return LowBox<Level::High> */
                    function lowOfHigh(): LowBox { throw new Exception; }

                    $a = lowOfLevel()->get();
                    $b = lowOfHigh()->get();',
                'assertions' => [
                    '$a===' => 'enum(Level::Low)|string',
                    '$b===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalInExtendsOnATypeToExpand' => [
                'code' => '<?php
                    enum Level: string {
                        case Low = "l";
                        case High = "h";
                    }

                    final class Status {
                        public const OK = 1;
                        public const KO = 2;
                    }

                    /** @template TValue */
                    interface Box {
                        /** @return TValue */
                        public function get(): mixed;
                    }

                    /**
                     * @psalm-type OkOrNull = Status::OK|null
                     * @template T
                     * @implements Box<(T is OkOrNull ? T : "other")>
                     */
                    abstract class AliasBox implements Box {}

                    /**
                     * @template T
                     * @implements Box<(T is value-of<Level> ? T : "other")>
                     */
                    abstract class ValueOfBox implements Box {}

                    /**
                     * @template T
                     * @implements Box<(T is key-of<array{a: 1, b: 2}> ? T : "other")>
                     */
                    abstract class KeyOfBox implements Box {}

                    /**
                     * @template T
                     * @implements Box<(T is int-mask-of<Status::OK|Status::KO> ? T : "other")>
                     */
                    abstract class MaskBox implements Box {}

                    /** @return AliasBox<int> */
                    function aliasOfInt(): AliasBox { throw new Exception; }
                    /** @return ValueOfBox<"l"> */
                    function valueOfLow(): ValueOfBox { throw new Exception; }
                    /** @return KeyOfBox<"z"> */
                    function keyOfOther(): KeyOfBox { throw new Exception; }
                    /** @return KeyOfBox<string> */
                    function keyOfString(): KeyOfBox { throw new Exception; }
                    /** @return MaskBox<3> */
                    function maskOfBoth(): MaskBox { throw new Exception; }

                    $alias = aliasOfInt()->get();
                    $value_of = valueOfLow()->get();
                    $key_of_other = keyOfOther()->get();
                    $key_of_string = keyOfString()->get();
                    $mask = maskOfBoth()->get();',
                'assertions' => [
                    '$alias===' => "'other'|1",
                    '$value_of===' => "'l'",
                    '$key_of_other===' => "'other'",
                    '$key_of_string===' => "'a'|'b'|'other'",
                    '$mask===' => '3',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalReturnTypeOnArrayThatMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $x
                     * @return (T is non-empty-array ? "ne" : "e")
                     */
                    function emptiness(array $x): string {
                        return $x ? "ne" : "e";
                    }

                    /**
                     * @param mixed $mixed
                     * @param array<string, int> $typed
                     */
                    function f($mixed, array $untyped, array $typed): void {
                        /** @psalm-suppress MixedArgument */
                        $a = emptiness($mixed);
                        /** @psalm-check-type-exact $a = "e"|"ne" */
                        /** @psalm-suppress MixedArgumentTypeCoercion */
                        $b = emptiness($untyped);
                        /** @psalm-check-type-exact $b = "e"|"ne" */
                        $c = emptiness($typed);
                        /** @psalm-check-type-exact $c = "e"|"ne" */
                        $d = emptiness(["a" => 1]);
                        /** @psalm-check-type-exact $d = "ne" */
                    }',
            ],
            'conditionalReturnTypeOnUnionSubjectWithNonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @return ($value is (bool|non-empty-array) ? false : ($value is array<never, never> ? true : bool))
                     */
                    function isBlank($value): bool {
                        return $value === [];
                    }

                    /** @param array<string, int> $array */
                    function f(array $array): void {
                        $empty = isBlank([]);
                        /** @psalm-check-type-exact $empty = true */
                        $nonEmpty = isBlank([1]);
                        /** @psalm-check-type-exact $nonEmpty = false */
                        $bool = isBlank(true);
                        /** @psalm-check-type-exact $bool = false */
                        $any = isBlank($array);
                        /** @psalm-check-type-exact $any = bool */
                    }',
            ],
            'conditionalReturnTypeOnIterableThatMayBeAnArray' => [
                'code' => '<?php
                    /**
                     * @template T of iterable<mixed>
                     * @param T $x
                     * @return (T is array<array-key, mixed> ? "Y" : "N")
                     */
                    function isArray(iterable $x): string {
                        return is_array($x) ? "Y" : "N";
                    }

                    /** @param mixed $mixed */
                    function f($mixed, iterable $iterable): void {
                        /** @psalm-suppress MixedArgument */
                        $a = isArray($mixed);
                        /** @psalm-check-type-exact $a = "N"|"Y" */
                        $b = isArray($iterable);
                        /** @psalm-check-type-exact $b = "N"|"Y" */
                        $c = isArray([1]);
                        /** @psalm-check-type-exact $c = "Y" */
                    }',
            ],
            'nestedConditionalOnIntReturnType' => [
                'code' => '<?php
                    /**
                     * @template T as int
                     * @param T $i
                     * @psalm-return (T is 0 ? string : (T is 1 ? int : bool))
                     */
                    function getDifferentType(int $i) {
                        if ($i === 0) {
                            return "hello";
                        }

                        if ($i === 1) {
                            return 5;
                        }

                        return true;
                    }',
            ],
            'nestedConditionalOnStringsReturnType' => [
                'code' => '<?php
                    /**
                     * @template T as string
                     * @param T $i
                     * @psalm-return (T is "0" ? string : (T is "1" ? int : bool))
                     */
                    function getDifferentType(string $i) {
                        if ($i === "0") {
                            return "hello";
                        }

                        if ($i === "1") {
                            return 5;
                        }

                        return true;
                    }',
            ],
            'nestedConditionalOnClassStringsReturnType' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @template T as string
                     * @param T $i
                     * @psalm-return (T is A::class ? string : (T is B::class ? int : bool))
                     */
                    function getDifferentType(string $i) {
                        if ($i === A::class) {
                            return "hello";
                        }

                        if ($i === B::class) {
                            return 5;
                        }

                        return true;
                    }',
            ],
            'userlandVarExport' => [
                'code' => '<?php
                    /**
                     * @template TReturnFlag as bool
                     * @param mixed $expression
                     * @param TReturnFlag $return
                     * @psalm-return (TReturnFlag is true ? string : void)
                     */
                    function my_var_export($expression, bool $return = false) {
                        if ($return) {
                            return var_export($expression, true);
                        }

                        var_export($expression);
                    }',
            ],
            'userlandAddition' => [
                'code' => '<?php
                    /**
                     * @template T as int|float
                     * @param T $a
                     * @param T $b
                     * @return int|float
                     * @psalm-return (T is int ? int : float)
                     */
                    function add($a, $b) {
                        return $a + $b;
                    }

                    $int = add(3, 5);
                    $float1 = add(2.5, 3);
                    $float2 = add(2.7, 3.1);
                    $float3 = add(3, 3.5);
                    /** @psalm-suppress PossiblyNullArgument */
                    $int = add(rand(0, 1) ? null : 1, 1);',
                'assertions' => [
                    '$int' => 'int',
                    '$float1' => 'float|int',
                    '$float2' => 'float',
                    '$float3' => 'float|int',
                ],
            ],
            'possiblyNullArgumentStillMatchesType' => [
                'code' => '<?php
                    /**
                     * @template T as int|float
                     * @param T $a
                     * @param T $b
                     * @return int|float
                     * @psalm-return (T is int ? int : float)
                     */
                    function add($a, $b) {
                        return $a + $b;
                    }

                    /** @psalm-suppress PossiblyNullArgument */
                    $int = add(rand(0, 1) ? null : 1, 4);',
                'assertions' => [
                    '$int' => 'int',
                ],
            ],
            'nestedClassConstantConditionalComparison' => [
                'code' => '<?php
                    class A {
                        const TYPE_STRING = 0;
                        const TYPE_INT = 1;

                        /**
                         * @template T as int
                         * @param T $i
                         * @psalm-return (
                         *     T is self::TYPE_STRING
                         *     ? string
                         *     : (T is self::TYPE_INT ? int : bool)
                         * )
                         */
                        public static function getDifferentType(int $i) {
                            if ($i === self::TYPE_STRING) {
                                return "hello";
                            }

                            if ($i === self::TYPE_INT) {
                                return 5;
                            }

                            return true;
                        }
                    }

                    $string = A::getDifferentType(0);
                    $int = A::getDifferentType(1);
                    $bool = A::getDifferentType(4);
                    $string2 = (new A)->getDifferentType(0);
                    $int2 = (new A)->getDifferentType(1);
                    $bool2 = (new A)->getDifferentType(4);',
                'assertions' => [
                    '$string' => 'string',
                    '$int' => 'int',
                    '$bool' => 'bool',
                    '$string2' => 'string',
                    '$int2' => 'int',
                    '$bool2' => 'bool',
                ],
            ],
            'inlineVarConditionalWithAClassTemplateInABranchIsTheReturnType' => [
                'code' => '<?php
                    /** @template TValue */
                    final class P {
                        /**
                         * @template TA
                         * @param (callable(): TA)|null $a
                         * @return ($a is null ? TValue : TA)
                         */
                        public function top(?callable $a = null): mixed {
                            /** @var ($a is null ? TValue : TA) $r */
                            $r = $this->make();

                            return $r;
                        }

                        /**
                         * @template TA
                         * @param (callable(): TA)|null $a
                         * @return array<string, ($a is null ? TValue : TA)>
                         */
                        public function nested(?callable $a = null): array {
                            /** @var array<string, ($a is null ? TValue : TA)> $r */
                            $r = $this->makeArray();

                            return $r;
                        }

                        private function make(): mixed { throw new Exception(); }

                        /** @return array<string, mixed> */
                        private function makeArray(): array { throw new Exception(); }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'inlineVarCallableTypeNamingAParamLikeTheFunctionsParamIsNotAConditional' => [
                'code' => '<?php
                    /**
                     * @param (callable(): int)|null $f
                     * @return ($f is null ? string : int)
                     */
                    function withCond(?callable $f = null): string|int {
                        /** @var callable(string $f): void $cb */
                        $cb = static function (string $f): void {};
                        $cb("a");

                        return $f === null ? "" : 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateTheConditionIsOnIsOutsideTheConditionalTypeInTheElseBranch' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template-covariant TValue
                     */
                    interface Enumerable {
                        /**
                         * @template TNewKey of array-key|\UnitEnum
                         * @param (callable(TValue, TKey): TNewKey)|array|string $keyBy
                         * @return static<($keyBy is (array|string) ? array-key : (TNewKey is \UnitEnum ? array-key : TNewKey)), TValue>
                         */
                        public function keyBy($keyBy);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intsInAListAreOutsideAnArrayOfFloatsCondition' => [
                'code' => '<?php
                    /**
                     * @template T of array<int|float>
                     * @param T $a
                     * @return (T is array<float> ? float : int)
                     */
                    function total(array $a): int|float {
                        return (int) array_sum($a);
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    $total = total($ints);',
                'assertions' => [
                    '$total===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intsInAShapeAreOutsideAShapeOfFloatsCondition' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: int|float}
                     * @param T $a
                     * @return (T is array{a: float} ? float : int)
                     */
                    function shaped(array $a): int|float {
                        return 1;
                    }

                    /** @var array{a: int} $shape */
                    $shape = ["a" => 1];
                    $total = shaped($shape);',
                'assertions' => [
                    '$total===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intsInAMapAreOutsideAShapeOfFloatsCondition' => [
                'code' => '<?php
                    /**
                     * @template T of array<"a", int|float>
                     * @param T $a
                     * @return (T is array{a?: float} ? float : int)
                     */
                    function fromMap(array $a): int|float {
                        return 1;
                    }

                    /** @var array<"a", int> $map */
                    $map = [];
                    $total = fromMap($map);',
                'assertions' => [
                    '$total===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intsAnUnsealedShapeMayHoldAreOutsideAnUnsealedShapeOfFloatsCondition' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int|float|string>
                     * @param T $a
                     * @return (T is array{a?: float, ...<string, mixed>} ? float : int)
                     */
                    function fromMap(array $a): int|float {
                        return 1;
                    }

                    /** @var array{b: string, ...<string, int>} $map */
                    $map = ["b" => "x"];
                    $total = fromMap($map);',
                'assertions' => [
                    '$total===' => 'float|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'contravariantArgumentOfIntIsNotOneOfFloat' => [
                'code' => '<?php
                    /** @template-contravariant T */
                    interface Sink {}

                    /**
                     * @template T of Sink
                     * @param T $sink
                     * @return (T is Sink<int> ? "int" : "other")
                     */
                    function kind(Sink $sink): string {
                        return $sink instanceof Countable ? "int" : "other";
                    }

                    /** @var Sink<float> $sink */
                    $sink = new class implements Sink {};
                    $kind = kind($sink);',
                'assertions' => [
                    '$kind===' => '\'other\'',
                ],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'floatsInAListAreInsideAnArrayOfFloatsCondition' => [
                'code' => '<?php
                    /**
                     * @template T of array<int|float>
                     * @param T $a
                     * @return (T is array<float> ? float : int)
                     */
                    function total(array $a): int|float {
                        return (int) array_sum($a);
                    }

                    /** @var list<float> $floats */
                    $floats = [];
                    $total = total($floats);',
                'assertions' => [
                    '$total===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intsOrFloatsInAListAreOutsideAnArrayOfFloatsCondition' => [
                'code' => '<?php
                    /**
                     * @template T of array<int|float>
                     * @param T $a
                     * @return (T is array<float> ? float : int)
                     */
                    function total(array $a): int|float {
                        return (int) array_sum($a);
                    }

                    /** @var list<int|float> $mixed */
                    $mixed = [];
                    $total = total($mixed);',
                'assertions' => [
                    '$total===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intIsOutsideAFloatConditionInTheElseBranchOfTheSplit' => [
                'code' => '<?php
                    /** @template TKey of int */
                    interface Box {}

                    interface Make {
                        /**
                         * @template T of int|float
                         * @param T $t
                         * @return Box<(T is float ? int : T)>
                         */
                        public function toKey($t);
                    }',
            ],
            'conditionalOnAParamInAnInlineVarIsTheConditionalOfTheReturnType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @param (callable(): int)|null $f
                     * @return ($f is null ? T : int)
                     */
                    function pick(mixed $value, ?callable $f = null): mixed {
                        /** @var ($f is null ? T : int) $result */
                        $result = $f !== null ? $f() : $value;

                        return $result;
                    }

                    final class Picker {
                        /**
                         * @template T
                         * @param T $value
                         * @param (callable(): int)|null $f
                         * @return ($f is null ? T : int)
                         */
                        public function pick(mixed $value, ?callable $f = null): mixed {
                            /** @var ($f is null ? T : int) $result */
                            $result = $f !== null ? $f() : $value;

                            return $result;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableConditionalSyntax' => [
                'code' => '<?php
                    /**
                     * @psalm-return ($i is 0 ? string : ($i is 1 ? int : bool))
                     */
                    function getDifferentType(int $i) {
                        if ($i === 0) {
                            return "hello";
                        }

                        if ($i === 1) {
                            return 5;
                        }

                        return true;
                    }',
            ],
            'variableConditionalSyntaxWithNewlines' => [
                'code' => '<?php
                    /**
                     * @psalm-return (
                     *      $i is 0
                     *      ? string
                     *      : (
                     *          $i is 1
                     *          ? int
                     *          : bool
                     *      )
                     *  )
                     */
                    function getDifferentType(int $i) {
                        if ($i === 0) {
                            return "hello";
                        }

                        if ($i === 1) {
                            return 5;
                        }

                        return true;
                    }',
            ],
            'nullableClassString' => [
                'code' => '<?php
                    namespace Foo;

                    class A {
                        public function test1() : void {}
                    }

                    class Application {
                        public function test2() : void {}
                    }

                    /**
                     * @template T of object
                     * @template TName as class-string<T>|null
                     *
                     * @psalm-param TName $className
                     *
                     * @psalm-return (TName is null ? Application : T)
                     */
                    function app(?string $className = null) {
                        if ($className === null) {
                            return new Application();
                        }

                        /**
                         * @psalm-suppress MixedMethodCall
                         */
                        return new $className();
                    }

                    app(A::class)->test1();
                    app()->test2();',
            ],
            'refineTypeInConditionalWithString' => [
                'code' => '<?php
                    /**
                     * @template TInput
                     *
                     * @param TInput $input
                     *
                     * @return (TInput is string ? TInput : \'hello\')
                     */
                    function foobaz($input): string {
                        if (is_string($input)) {
                            return $input;
                        }

                        return "hello";
                    }

                    $a = foobaz("boop");
                    $b = foobaz(4);',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'string',
                ],
            ],
            'refineTypeInConditionalWithClassName' => [
                'code' => '<?php
                    class A {}
                    class AChild extends A {}
                    class B {}

                    /**
                     * @template TInput as object
                     *
                     * @param TInput $input
                     *
                     * @return (TInput is A ? TInput : A)
                     */
                    function foobaz(object $input): A {
                        if ($input instanceof A) {
                            return $input;
                        }

                        return new A();
                    }

                    $a = foobaz(new AChild());
                    $b = foobaz(new B());',
                'assertions' => [
                    '$a' => 'AChild',
                    '$b' => 'A',
                ],
            ],
            'isTemplateArrayCheck' => [
                'code' => '<?php
                    /**
                     * @param string|array $pv_var
                     *
                     * @psalm-return ($pv_var is array ? array : string)
                     */
                    function test($pv_var) {
                        $return = $pv_var;
                        if(!is_array($pv_var)) {
                            $return = utf8_encode($pv_var);
                        }

                        return $return;
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'combineConditionalArray' => [
                'code' => '<?php
                    /**
                     * @psalm-return ($idOnly is true ? array<int> : array<stdClass>)
                     */
                    function test(bool $idOnly = false) {
                        if ($idOnly) {
                            return [0, 1];
                        }

                        return [new stdClass(), new stdClass()];
                    }',
            ],
            'promiseConditional' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Promise {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template T
                     * @extends Promise<T>
                     */
                    class Success extends Promise {}

                    /**
                     * @template TReturn
                     * @template TPromise
                     *
                     * @template T as Promise<TPromise>|TReturn
                     *
                     * @param callable(): T $callback
                     *
                     * @return Promise
                     * @psalm-return (T is Promise ? Promise<TPromise> : Promise<TReturn>)
                     */
                    function call(callable $callback): Promise {
                        $result = $callback();

                        if ($result instanceof Promise) {
                            return $result;
                        }

                        return new Promise($result);
                    }

                    $ret_int_promise = function (): Promise {
                        return new Success(9);
                    };

                    $c1 = call($ret_int_promise);

                    $c2 = call(function (): int {
                        return 42;
                    });',
                'assertions' => [
                    '$c1' => 'Promise<int>',
                    '$c2' => 'Promise<int>',
                ],
            ],
            'conditionalReturnShouldMatchInherited' => [
                'code' => '<?php
                    interface I {
                        public function test1(bool $idOnly): array;
                    }

                    class Test implements I
                    {
                        /**
                         * @template T1 as bool
                         * @param T1 $idOnly
                         * @psalm-return (T1 is true ? array : array)
                         */
                        public function test1(bool $idOnly): array {
                            return [];
                        }
                    }',
            ],
            'conditionalOnArgCount' => [
                'code' => '<?php
                    /**
                     * @return (func_num_args() is 0 ? false : string)
                     */
                    function zeroArgsFalseOneArgString(string $s = "") {
                        if (func_num_args() === 0) {
                            return false;
                        }

                        return $s;
                    }

                    $a = zeroArgsFalseOneArgString();
                    $b = zeroArgsFalseOneArgString("");
                    $c = zeroArgsFalseOneArgString("hello");',
                'assertions' => [
                    '$a' => 'false',
                    '$b' => 'string',
                    '$c' => 'string',
                ],
            ],
            'InheritFuncNumArgs' => [
                'code' => '<?php
                    abstract class A
                    {
                        /**
                         * @psalm-return (func_num_args() is 1 ? string : int)
                         */
                        public static function get(bool $a, ?bool $b = null)
                        {
                            if ($b) {
                                return 1;
                            }
                            return "";
                        }
                    }

                    class B extends A
                    {

                        public static function getB(bool $a): int
                        {
                            return self::get($a, true);
                        }
                    }',
            ],
            'namespaceFuncNumArgs' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @return (func_num_args() is 0 ? false : string)
                     */
                    function zeroArgsFalseOneArgString(string $s = "") {
                        if (func_num_args() === 0) {
                            return false;
                        }

                        return $s;
                    }

                    $a = zeroArgsFalseOneArgString("hello");',
            ],
            'nullableReturnType' => [
                'code' => '<?php
                    /**
                     * @psalm-return ($name is "foo" ? string : null)
                     */
                    function get(string $name) : ?string {
                        if ($name === "foo") {
                            return "hello";
                        }
                        return null;
                    }',
            ],
            'conditionalOrDefault' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface C {
                        /**
                         * @template TDefault
                         * @param TKey $key
                         * @param TDefault $default
                         * @return (
                         *     func_num_args() is 1
                         *     ? TValue
                         *     : TValue|TDefault
                         * )
                         */
                        public function get($key, $default = null);
                    }

                    /** @param C<string, DateTime> $c */
                    function getDateTime(C $c) : DateTime {
                        return $c->get("t");
                    }

                    /** @param C<string, DateTime> $c */
                    function getNullableDateTime(C $c) : ?DateTime {
                        return $c->get("t", null);
                    }',
            ],
            'literalStringIsNotAClassString' => [
                'code' => '<?php
                    interface SerializerInterface
                    {
                        /**
                         * Deserializes the given data to the specified type.
                         *
                         * @psalm-template TClass
                         * @psalm-template TType as \'array\'|class-string<TClass>
                         * @psalm-param TType $type
                         * @psalm-return (
                         *     TType is \'array\'
                         *     ? array
                         *     : TClass
                         * )
                         *
                         * @return mixed
                         */
                        public function deserialize(string $data, string $type);
                    }

                    function foo(SerializerInterface $i, string $data): Exception {
                        return $i->deserialize($data, Exception::class);
                    }

                    function bar(SerializerInterface $i, string $data): array {
                        return $i->deserialize($data, \'array\');
                    }',
            ],
            'implementationWideningAParamReturnsTheGuidesTypeForTheGuidesValues' => [
                'code' => '<?php
                    interface Manager {
                        /**
                         * @template T of object
                         * @param class-string<T> $className
                         * @return T
                         */
                        public function get(string $className): object;
                    }

                    interface WideManager extends Manager {
                        /**
                         * @template T of object
                         * @param string|class-string<T> $className
                         * @return ($className is class-string<T> ? T : object)
                         */
                        #[Override]
                        public function get(string $className): object;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'implementedMethodWithTheConditionalReturnTypeOfTheInterface' => [
                'code' => '<?php
                    /** @template T = mixed */
                    interface Box {
                        /**
                         * @template U = never
                         * @param (callable(T): U)|null $f
                         * @return Box<($f is null ? T : U)>
                         */
                        public function map(?callable $f = null): Box;
                    }

                    /**
                     * @template T = mixed
                     * @implements Box<T>
                     */
                    final class Just implements Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /**
                         * @template U = never
                         * @param (callable(T): U)|null $f
                         * @return Box<($f is null ? T : U)>
                         */
                        public function map(?callable $f = null): Box {
                            return $f === null ? $this : new Just($f($this->value));
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeOfAnInterfaceIsBoundByTheArgumentOfAnUndocumentedImplementation' => [
                'code' => '<?php
                    interface Dispatcher {
                        /** @return ($name is null ? array<string, int> : int) */
                        public function listeners(?string $name = null): array|int;
                    }

                    final class SomeDispatcher implements Dispatcher {
                        #[\\Override]
                        public function listeners(?string $name = null): array|int {
                            return $name === null ? [] : 1;
                        }
                    }

                    $dispatcher = new SomeDispatcher();
                    $named = $dispatcher->listeners("x");
                    $all = $dispatcher->listeners();',
                'assertions' => [
                    '$named===' => 'int',
                    '$all===' => 'array<string, int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'conditionalReturnTypeOfAParentClassIsBoundByTheArgumentOfAnUndocumentedOverride' => [
                'code' => '<?php
                    class Base {
                        /** @return ($name is null ? list<string> : string) */
                        public function get(?string $name = null): array|string {
                            return $name === null ? [] : "";
                        }
                    }

                    final class Child extends Base {
                        #[\\Override]
                        public function get(?string $name = null): array|string {
                            return $name === null ? [] : "x";
                        }
                    }

                    final class Wider extends Base {
                        #[\\Override]
                        public function get(string|int|null $name = null): array|string {
                            return [];
                        }
                    }

                    $child = new Child();
                    $wider = new Wider();
                    $a = $child->get("x");
                    $b = $child->get();
                    $c = $wider->get("x");',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'list<string>',
                    '$c===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'conditionalReturnTypeWithATemplateOfTheInterfaceInABranch' => [
                'code' => '<?php
                    /** @template T */
                    interface I {
                        /** @return ($x is int ? T : null) */
                        public function get(mixed $x);

                        /** @return ($x is int ? T : ($x is string ? list<T> : false)) */
                        public function find(mixed $x);

                        /** @return array{a: ($x is int ? T : null)}|null */
                        public function shape(mixed $x);

                        /** @return list<($x is int ? T : null)> */
                        public function all(mixed $x);
                    }

                    /** @implements I<DateTime> */
                    final class A implements I {
                        public function get(mixed $x) {
                            return is_int($x) ? new DateTime() : null;
                        }

                        public function find(mixed $x) {
                            if (is_int($x)) {
                                return new DateTime();
                            }

                            return is_string($x) ? [new DateTime()] : false;
                        }

                        public function shape(mixed $x) {
                            return is_int($x) ? ["a" => new DateTime()] : null;
                        }

                        public function all(mixed $x) {
                            return [is_int($x) ? new DateTime() : null];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeWithATemplateOfTheParentClassInABranch' => [
                'code' => '<?php
                    /** @template T */
                    abstract class P {
                        /** @return ($x is int ? T : null) */
                        abstract public function get(mixed $x);
                    }

                    /** @extends P<DateTime> */
                    final class A extends P {
                        public function get(mixed $x) {
                            return is_int($x) ? new DateTime() : null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeWithATemplateOfTheTraitInABranch' => [
                'code' => '<?php
                    /** @template T */
                    trait Box {
                        /** @var T */
                        private $value;

                        /** @return ($b is true ? T : false) */
                        public function get(bool $b) {
                            return $b ? $this->value : false;
                        }

                        /** @return ($b is true ? T : null) */
                        public function find(bool $b) {
                            return $b ? $this->value : null;
                        }
                    }

                    final class A {
                        /** @use Box<int> */
                        use Box;

                        public function __construct() {
                            $this->value = 1;
                        }
                    }',
            ],
            'conditionalReturnTypeOnATemplateOfTheInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface I {
                        /** @return (T is string ? T : false) */
                        public function get();
                    }

                    /** @implements I<string> */
                    final class A implements I {
                        public function get() {
                            return "a";
                        }
                    }

                    /** @implements I<int> */
                    final class B implements I {
                        public function get() {
                            return false;
                        }
                    }',
            ],
            'nullableConditionalReturnTypeOnATemplateOfTheTrait' => [
                'code' => '<?php
                    /** @template T */
                    trait Box {
                        /** @return (T is string ? T : null) */
                        public function get() {
                            return $this->find();
                        }

                        private function find(): ?string {
                            return rand(0, 1) ? "a" : null;
                        }
                    }

                    final class A {
                        /** @use Box<string> */
                        use Box;
                    }',
            ],
            'inheritedConditionalReturnTypeWithANullBranchIsKeptOverANullableNativeReturnType' => [
                'code' => '<?php
                    interface Container {
                        /**
                         * @template B of 1|2
                         * @param B $b
                         * @return (B is 2 ? object|null : object)
                         */
                        public function get(int $b = 1): ?object;
                    }

                    final class C implements Container {
                        public function get(int $b = 1): ?object {
                            return $b === 2 ? null : new stdClass();
                        }
                    }

                    $o = (new C())->get();',
                'assertions' => [
                    '$o===' => 'object',
                ],
            ],
            'inheritConditional' => [
                'code' => '<?php
                    /**
                     * @template E
                     */
                    interface AInterface {
                        /**
                         * @template T
                         * @template T2 as "int"|class-string<T>
                         * @param T2 $type
                         * @return (T2 is "int" ? static<int> : static<T>)
                         */
                        public static function ofType(string $type);
                    }


                    /**
                     * @template E
                     * @implements AInterface<E>
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class BClass implements AInterface {
                        protected string $type;

                        protected function __construct(string $type)
                        {
                            $this->type   = $type;
                        }

                        /**
                         * @template T
                         * @template T2 as "int"|class-string<T>
                         * @param T2 $type
                         * @return (T2 is "int" ? static<int> : static<T>)
                         */
                        public static function ofType(string $type) {
                            return new static($type);
                        }
                    }',
            ],
            'checkNullOrFalse' => [
                'code' => '<?php
                    /**
                     * @template T of mixed|false|null
                     * @param T $i
                     * @return (T is false ? no-return : T is null ? no-return : T)
                     */
                    function orThrow($i) {
                        if ($i === false || $i === null) {
                            throw new RuntimeException("Example");
                        }
                        return $i;
                    }',
            ],
            'identicalToTrue' => [
                'code' => '<?php
                    class A{
                        /**
                         * @psalm-return ($id_only is true ? int[] : string[])
                         */
                        public function get_liste_tdm_by_cod_s(bool $id_only = false): array {
                            if ($id_only === true) {
                                return [0];
                            }

                            return [""];
                        }
                    }',
            ],
            'stringOrClassStringT' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T
                     * @param literal-string|class-string<T> $name
                     * @return ($name is class-string ? T : mixed)
                     */
                    function get(string $name) {
                        return;
                    }

                    $lowercase_a = "a";

                    /** @var class-string $class_string */
                    $class_string = "b";

                    /** @psalm-suppress MixedAssignment */
                    $expect_mixed = get($lowercase_a);
                    $expect_object = get($class_string);

                    $expect_a_object = get(A::class);

                    /** @psalm-suppress MixedAssignment */
                    $expect_mixed_from_literal = get("LiteralDirect");',
                'assertions' => [
                    '$expect_mixed' => 'mixed',
                    '$expect_object' => 'object',
                    '$expect_a_object' => 'A',
                    '$expect_mixed_from_literal' => 'mixed',
                ],
            ],
            'isArrayCheckOnTemplate' => [
                'code' => '<?php
                    /**
                     * @template TResult as string|list<string>
                     * @param TResult $result
                     * @return (TResult is array ? list<string> : string)
                     */
                    function recursion($result) {
                        if (\is_array($result)) {
                            return $result;
                        }

                        return strtoupper($result);
                    }',
            ],
            'optional' => [
                'code' => '<?php
                    class User {
                        public string $name = "Dave";
                    }

                    /** @return User|NullObject */
                    function takesNullableUser(?User $user) {
                        return optional($user);
                    }

                    class NullObject {
                        /**
                         * @return null
                         */
                        public function __call(string $_name, array $args) {
                            return null;
                        }

                        /**
                         * @return null
                         */
                        public function __get(string $s) {
                            return null;
                        }

                        public function __set(string $_name, string $_value) : void {
                        }
                    }

                    /**
                     * @template TVar as object|null
                     * @param TVar $var
                     * @return (TVar is object ? TVar : NullObject)
                     */
                    function optional($var) {
                        if ($var) {
                            return $var;
                        }

                        return new NullObject();
                    }',
            ],
            'reconcileCallableFunctionTemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template TOptionalClosure as (callable():T)|null
                     * @param TOptionalClosure $cb
                     * @return (TOptionalClosure is null ? int : T)
                     */
                    function f($cb) {
                        if (is_callable($cb)) {
                            return $cb();
                        }

                        return 1;
                    }',
            ],
            'reconcileCallableClassTemplateParam' => [
                'code' => '<?php
                    class C {
                        /**
                         * @template T
                         * @template TOptionalClosure as (callable():T)|null
                         * @param TOptionalClosure $cb
                         * @return (TOptionalClosure is null ? int : T)
                         */
                        public static function f($cb) {
                            if (is_callable($cb)) {
                                return $cb();
                            }

                            return 1;
                        }
                    }',
            ],
            'classConstantDefault' => [
                'code' => '<?php
                    class Request {
                        const SOURCE_GET = "GET";
                        const SOURCE_POST = "POST";
                        const SOURCE_BODY = "BODY";

                        private function getBody() : string {
                            return "";
                        }

                        /**
                         * @template TSource as self::SOURCE_*
                         * @param TSource $source
                         * @return (TSource is "BODY" ? object|list : array)
                         * @psalm-taint-source input
                         */
                        public function getParams(
                            string $source = self::SOURCE_GET
                        ) {
                            if ($source === "GET") {
                                return $_GET;
                            }

                            if ($source === "POST") {
                                throw new \UnexpectedValueException("bad");
                            }

                            /** @psalm-suppress MixedAssignment */
                            $decoded = json_decode($this->getBody(), false);

                            if (!is_object($decoded) && !is_array($decoded)) {
                                throw new \UnexpectedValueException("bad");
                            }

                            return $decoded;
                        }
                    }

                    /** @psalm-suppress MixedArgument */
                    echo (new Request)->getParams()["a"];

                    /** @psalm-suppress MixedArgument */
                    echo (new Request)->getParams(Request::SOURCE_GET)["a"];',
            ],
            'conditionalArrayValues' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TIterable of ?iterable<TValue>
                     * @param TIterable $iterable
                     * @return (TIterable is null ? null : list<TValue>)
                     */
                    function toList(?iterable $iterable): ?array {
                        if (null === $iterable) {
                            return null;
                        }

                        if (is_array($iterable)) {
                            return array_values($iterable);
                        }

                        return iterator_to_array($iterable, false);
                    }',
            ],
            'dontChokeOnFalsyAssertionsWithTemplatesInLoop' => [
                'code' => '<?php
                    /**
                     * @psalm-return ($list_output is true ? list : array)
                     */
                    function scope(bool $list_output = true): array
                    {
                        for ($i = 0; $i < 5; $i++) {
                            $list_output ? [] : [];
                        }

                        return [];
                    }
                    ',
            ],
            'dontChokeOnFalsyAssertionsWithTemplatesOutsideLoop' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @psalm-return ($a is true ? list<A> : list<B>)
                     */
                    function get_liste_designation_client(bool $a = false) {
                        (!$a ? "a" : "b");
                        (!$a ? "a" : "b");
                        return [];
                    }
                    ',
            ],
            'strlenReturnsIntForLowercaseString' => [
                'code' => '<?php
                    /**
                     * @psalm-return (
                     *     $string is non-empty-string
                     *     ? positive-int
                     *     : int
                     * )
                     */
                    function strlen2(string $string) : int { return 1;}

                    function test(string $s): void {
                        if (strlen2(strtolower($s))) {
                            echo 1;
                        }
                    }
                    ',
            ],
            'returnTypeBasedOnPhpVersionId' => [
                'code' => '<?php
                    /**
                     * @psalm-return (PHP_VERSION_ID is int<70300, max> ? string : int)
                     */
                    function getSomething()
                    {
                        return mt_rand(1, 10) > 5 ? "a value" : 42;
                    }

                    /**
                     * @psalm-return (PHP_VERSION_ID is int<70100, max> ? string : int)
                     */
                    function getSomethingElse()
                    {
                        return mt_rand(1, 10) > 5 ? "a value" : 42;
                    }

                    $something = getSomething();
                    $somethingElse = getSomethingElse();
                ',
                'assertions' => [
                    '$something' => 'int',
                    '$somethingElse' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.2',
            ],
            'ineritedreturnTypeBasedOnPhpVersionId' => [
                'code' => '<?php
                    class A {
                    /**
                     * @psalm-return (PHP_VERSION_ID is int<70300, max> ? string : int)
                     */
                    function getSomething()
                    {
                        return mt_rand(1, 10) > 5 ? "a value" : 42;
                    }

                    /**
                     * @psalm-return (PHP_VERSION_ID is int<70100, max> ? string : int)
                     */
                    function getSomethingElse()
                    {
                        return mt_rand(1, 10) > 5 ? "a value" : 42;
                    }
                    }

                    class B extends A {}

                    $class = new B();
                    $something = $class->getSomething();
                    $somethingElse = $class->getSomethingElse();
                ',
                'assertions' => [
                    '$something' => 'int',
                    '$somethingElse' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.2',
            ],
            'nonEmptyLiteralString' => [
                'code' => '<?php
                    /**
                     * @param literal-string $string
                     * @psalm-return ($string is non-empty-literal-string ? string : int)
                     */
                    function getSomething(string $string)
                    {
                        if (!$string) {
                            return 1;
                        }

                        return "";
                    }

                    /** @var literal-string $literalString */
                    $literalString;
                    $something = getSomething($literalString);
                    /** @var non-empty-literal-string $nonEmptyliteralString */
                    $nonEmptyliteralString;
                    $something2 = getSomething($nonEmptyliteralString);
                ',
                'assertions' => [
                    '$something' => 'int|string',
                    '$something2' => 'string',
                ],
                'ignored_issues' => [],
            ],
            'lowercaseStringIsNotNonEmptyWithUnion' => [
                'code' => '<?php
                    /**
                     * @param string|int $stringOrInt
                     * @psalm-return ($stringOrInt is (non-empty-string)|int ? string : int)
                     */
                    function getSomething($stringOrInt)
                    {
                        if (!$stringOrInt) {
                            return 1;
                        }
                        return "";
                    }
                    /** @var string $string */
                    $string;
                    $something = getSomething($string);
                    /** @var non-empty-string $nonEmptyString */
                    $nonEmptyString;
                    $something2 = getSomething($nonEmptyString);
                ',
                'assertions' => [
                    '$something' => 'int|string',
                    '$something2' => 'string',
                ],
                'ignored_issues' => [],
            ],
            'literalStringIsNotNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param literal-string $literalString
                     * @psalm-return ($literalString is non-empty-string ? string : int)
                     */
                    function getSomething(string $literalString)
                    {
                        if (!$literalString) {
                            return 1;
                        }
                        return "";
                    }
                    /** @var literal-string $literalString */
                    $literalString;
                    $something = getSomething($literalString);
                    /** @var non-empty-literal-string $nonEmptyliteralString */
                    $nonEmptyliteralString;
                    $something2 = getSomething($nonEmptyliteralString);
                ',
                'assertions' => [
                    '$something' => 'int|string',
                    '$something2' => 'string',
                ],
                'ignored_issues' => [],
            ],
            'literalStringIsNotNonEmptyWithUnion' => [
                'code' => '<?php
                    /**
                     * @param literal-string|int $literalStringOrInt
                     * @psalm-return ($literalStringOrInt is non-empty-string|int ? string : int)
                     */
                    function getSomething($literalStringOrInt)
                    {
                        if (!$literalStringOrInt) {
                            return 1;
                        }
                        return "";
                    }
                    /** @var literal-string $literalString */
                    $literalString;
                    $something = getSomething($literalString);
                    /** @var non-empty-literal-string $nonEmptyliteralString */
                    $nonEmptyliteralString;
                    $something2 = getSomething($nonEmptyliteralString);
                ',
                'assertions' => [
                    '$something' => 'int|string',
                    '$something2' => 'string',
                ],
                'ignored_issues' => [],
            ],
            'lowercaseStringAndNotEmpty' => [
                'code' => '<?php
                    /**
                     * @param lowercase-string $string
                     * @psalm-return ($string is non-empty-string ? string : int)
                     */
                    function lowercaseIsNonEmpty($string)
                    {
                        if (!$string) {
                            return 1;
                        }
                        return "";
                    }
                    /**
                     * @param lowercase-string $string
                     * @psalm-return ($string is non-empty-lowercase-string ? string : int)
                     */
                    function lowercaseIsNonEmptyLowercase($string)
                    {
                        if (!$string) {
                            return 1;
                        }
                        return "";
                    }

                    /** @var lowercase-string $lowercaseString */
                    $lowercaseString;
                    /** @var non-empty-lowercase-string $nonEmptyLowercaseString */
                    $nonEmptyLowercaseString;

                    $lowercaseString1 = lowercaseIsNonEmpty($lowercaseString);
                    $lowercaseString2 = lowercaseIsNonEmptyLowercase($lowercaseString);

                    $nonEmptyLowercaseString1 = lowercaseIsNonEmpty($nonEmptyLowercaseString);
                    $nonEmptyLowercaseString2 = lowercaseIsNonEmptyLowercase($nonEmptyLowercaseString);
                ',
                'assertions' => [
                    '$lowercaseString1' => 'int|string',
                    '$lowercaseString2' => 'int|string',
                    '$nonEmptyLowercaseString1' => 'string',
                    '$nonEmptyLowercaseString2' => 'string',
                ],
                'ignored_issues' => [],
            ],
            'nestedConditionalReturnResolution' => [
                'code' => '<?php
                    /**
                     * @template T as int
                     * @param T $i
                     * @return (T is 1 ? string : (T is 2 ? int : (T is 3 ? float : bool)))
                     */
                    function h(int $i) {
                        if ($i === 1) { return "x"; }
                        if ($i === 2) { return 5; }
                        if ($i === 3) { return 1.5; }
                        return true;
                    }

                    /** @return float */
                    function t3() { return h(3); }
                    /** @return int */
                    function t2() { return h(2); }
                    /** @return string */
                    function t1() { return h(1); }

                    $one = t1();
                    $two = t2();
                    $three = t3();',
                'assertions' => [
                    '$one' => 'string',
                    '$two' => 'int',
                    '$three' => 'float',
                ],
            ],
            'conditionalReturnNeverOnListWithIterableArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param iterable<mixed, T> $iterable
                     * @return ($iterable is list ? never : list<T>)
                     */
                    function iterableToList(iterable $iterable): array
                    {
                        return array_values(iterator_to_array($iterable));
                    }

                    /** @param iterable<int, string> $iterable */
                    function f(iterable $iterable): void {
                        $list = iterableToList($iterable);
                        /** @psalm-check-type-exact $list = list<string> */
                        echo count($list);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'conditionalWithTheSameVoidOrNeverInBothBranches' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @return (T is int ? void : void)
                     */
                    function note($t) {
                        if ($t) {
                            return;
                        }

                        echo "empty";
                    }

                    /**
                     * @template T
                     * @param T $t
                     * @return (T is int ? never : never)
                     */
                    function stop($t) {
                        exit;
                    }

                    function fail(int|string $t): never {
                        note($t);
                        stop($t);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'emptyConditionalSubjectMatchesFalsyValues' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (T is empty ? "falsy" : "truthy")
                     */
                    function check(mixed $value): string {
                        return $value ? "truthy" : "falsy";
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is empty ? T : never)
                     */
                    function onlyFalsy(mixed $value): mixed {
                        return $value;
                    }

                    function getBool(): bool { return (bool) rand(0, 1); }
                    function getString(): string { return (string) rand(0, 1); }
                    function getInt(): int { return rand(0, 1); }
                    function getFloat(): float { return rand(0, 1) / 2; }
                    function getMixed(): mixed { return rand(0, 1); }
                    function getNullableObject(): ?object { return null; }
                    function getObject(): object { return new stdClass(); }
                    function getArray(): array { return []; }
                    /** @return non-falsy-string */
                    function getNonFalsyString(): string { return "a"; }

                    $bool = check(getBool());
                    $false = check(false);
                    $true = check(true);
                    $null = check(null);
                    $zero = check(0);
                    $one = check(1);
                    $emptyString = check("");
                    $zeroString = check("0");
                    $string = check(getString());
                    $int = check(getInt());
                    $float = check(getFloat());
                    $mixed = check(getMixed());
                    $nullableObject = check(getNullableObject());
                    $object = check(getObject());
                    $emptyArray = check([]);
                    $array = check(getArray());
                    $nonFalsyString = check(getNonFalsyString());

                    // the else branch is never, so the code after the call is reachable only for falsy arguments
                    $onlyFalsyBool = onlyFalsy(getBool());
                    $onlyFalsyNull = onlyFalsy(null);
                    $onlyFalsyNullableObject = onlyFalsy(getNullableObject());',
                'assertions' => [
                    '$bool===' => "'falsy'|'truthy'",
                    '$false===' => "'falsy'",
                    '$true===' => "'truthy'",
                    '$null===' => "'falsy'",
                    '$zero===' => "'falsy'",
                    '$one===' => "'truthy'",
                    '$emptyString===' => "'falsy'",
                    '$zeroString===' => "'falsy'",
                    '$string===' => "'falsy'|'truthy'",
                    '$int===' => "'falsy'|'truthy'",
                    '$float===' => "'falsy'|'truthy'",
                    '$mixed===' => "'falsy'|'truthy'",
                    '$nullableObject===' => "'falsy'|'truthy'",
                    '$object===' => "'truthy'",
                    '$emptyArray===' => "'falsy'",
                    '$array===' => "'falsy'|'truthy'",
                    '$nonFalsyString===' => "'truthy'",
                    '$onlyFalsyBool===' => 'false',
                    '$onlyFalsyNull===' => 'null',
                    '$onlyFalsyNullableObject===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'nonEmptyMixedConditionalKeepsTheElseBranchOfATypeThatMayBeFalsy' => [
                'code' => '<?php
                    /** @return ($value is non-empty-mixed ? "truthy" : "falsy") */
                    function check(mixed $value): string {
                        return $value ? "truthy" : "falsy";
                    }

                    /** @return ($value is not non-empty-mixed ? "falsy" : "truthy") */
                    function checkNegated(mixed $value): string {
                        return $value ? "truthy" : "falsy";
                    }

                    /** @return ($value is non-empty-mixed|null ? "truthy or null" : "other") */
                    function checkOrNull(mixed $value): string {
                        return $value || $value === null ? "truthy or null" : "other";
                    }

                    /** @return ($value is non-empty-mixed|false ? "truthy or false" : "other") */
                    function checkOrFalse(mixed $value): string {
                        return $value || $value === false ? "truthy or false" : "other";
                    }

                    /** @return ($value is non-empty-mixed|0|0.0|""|"0"|array{} ? "not null or false" : "other") */
                    function checkOrEmpty(mixed $value): string {
                        return $value !== null && $value !== false ? "not null or false" : "other";
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is non-empty-mixed ? "truthy" : "falsy")
                     */
                    function checkTemplate(mixed $value): string {
                        return $value ? "truthy" : "falsy";
                    }

                    /**
                     * @template T of bool
                     * @param T $value
                     */
                    function forwardBool(bool $value): string {
                        $forwardedBool = checkOrFalse($value);
                        /** @psalm-check-type-exact $forwardedBool = "truthy or false" */

                        return $forwardedBool;
                    }

                    /**
                     * @template T
                     * @param T&Countable $value
                     */
                    function forwardObject(mixed $value): string {
                        $forwardedObject = check($value);
                        /** @psalm-check-type-exact $forwardedObject = "truthy" */

                        return $forwardedObject;
                    }

                    function forwardType(mixed $value): string {
                        $forwardedType = check(gettype($value));
                        /** @psalm-check-type-exact $forwardedType = "truthy" */
                        $forwardedDebugType = check(get_debug_type($value));
                        /** @psalm-check-type-exact $forwardedDebugType = "truthy" */

                        return $forwardedType . $forwardedDebugType;
                    }

                    /** @param iterable<int>&Countable $value */
                    function forwardIterableObject(iterable $value): string {
                        $forwardedIterable = check($value);
                        /** @psalm-check-type-exact $forwardedIterable = "truthy" */

                        return $forwardedIterable;
                    }

                    /**
                     * @template T
                     * @param T $value
                     */
                    function forward(mixed $value): string {
                        $forwarded = check($value);
                        /** @psalm-check-type-exact $forwarded = "falsy"|"truthy" */

                        return $forwarded;
                    }

                    function getBool(): bool { return (bool) rand(0, 1); }
                    function getString(): string { return (string) rand(0, 1); }
                    /** @return non-empty-string */
                    function getNonEmptyString(): string { return "0"; }
                    function getInt(): int { return rand(0, 1); }
                    /** @return int<0, 5> */
                    function getRange(): int { return rand(0, 5); }
                    function getFloat(): float { return rand(0, 1) / 2; }
                    function getArray(): array { return []; }
                    /** @return iterable<int> */
                    function getIterable(): iterable { return []; }
                    function getMixed(): mixed { return rand(0, 1); }
                    function getNullableObject(): ?object { return null; }

                    $bool = check(getBool());
                    $string = check(getString());
                    $nonEmptyString = check(getNonEmptyString());
                    $int = check(getInt());
                    $range = check(getRange());
                    $float = check(getFloat());
                    $array = check(getArray());
                    $iterable = check(getIterable());
                    $mixed = check(getMixed());
                    $nullableObject = check(getNullableObject());

                    /** @return non-falsy-string */
                    function getNonFalsyString(): string { return "a"; }
                    /** @return int<1, 5> */
                    function getPositiveRange(): int { return rand(1, 5); }
                    /** @return non-empty-list<int> */
                    function getNonEmptyList(): array { return [0]; }
                    function getCallable(): callable { return "strlen"; }

                    $true = check(true);
                    $nonFalsyString = check(getNonFalsyString());
                    $positiveRange = check(getPositiveRange());
                    $nonEmptyList = check(getNonEmptyList());
                    $callable = check(getCallable());
                    $object = check(new stdClass());

                    $false = check(false);
                    $null = check(null);
                    $emptyString = check("");
                    $emptyArray = check([]);

                    $negatedBool = checkNegated(getBool());
                    $templateBool = checkTemplate(getBool());
                    $stringOrNull = checkOrNull(getString());
                    $trueOrNull = checkOrNull(true);
                    $nullOrNull = checkOrNull(null);
                    $boolOrFalse = checkOrFalse(getBool());
                    $stringOrFalse = checkOrFalse(getString());
                    $boolOrEmpty = checkOrEmpty(getBool());
                    $stringOrEmpty = checkOrEmpty(getString());
                    $intOrEmpty = checkOrEmpty(getInt());
                    $floatOrEmpty = checkOrEmpty(getFloat());
                    $arrayOrEmpty = checkOrEmpty(getArray());
                    $iterableOrEmpty = checkOrEmpty(getIterable());',
                'assertions' => [
                    '$bool===' => "'falsy'|'truthy'",
                    '$string===' => "'falsy'|'truthy'",
                    '$nonEmptyString===' => "'falsy'|'truthy'",
                    '$int===' => "'falsy'|'truthy'",
                    '$range===' => "'falsy'|'truthy'",
                    '$float===' => "'falsy'|'truthy'",
                    '$array===' => "'falsy'|'truthy'",
                    '$iterable===' => "'falsy'|'truthy'",
                    '$mixed===' => "'falsy'|'truthy'",
                    '$nullableObject===' => "'falsy'|'truthy'",
                    '$true===' => "'truthy'",
                    '$nonFalsyString===' => "'truthy'",
                    '$positiveRange===' => "'truthy'",
                    '$nonEmptyList===' => "'truthy'",
                    '$callable===' => "'truthy'",
                    '$object===' => "'truthy'",
                    '$false===' => "'falsy'",
                    '$null===' => "'falsy'",
                    '$emptyString===' => "'falsy'",
                    '$emptyArray===' => "'falsy'",
                    '$negatedBool===' => "'falsy'|'truthy'",
                    '$templateBool===' => "'falsy'|'truthy'",
                    '$stringOrNull===' => "'other'|'truthy or null'",
                    '$trueOrNull===' => "'truthy or null'",
                    '$nullOrNull===' => "'truthy or null'",
                    '$boolOrFalse===' => "'truthy or false'",
                    '$stringOrFalse===' => "'other'|'truthy or false'",
                    '$boolOrEmpty===' => "'not null or false'|'other'",
                    '$stringOrEmpty===' => "'not null or false'",
                    '$intOrEmpty===' => "'not null or false'",
                    '$floatOrEmpty===' => "'not null or false'",
                    '$arrayOrEmpty===' => "'not null or false'",
                    '$iterableOrEmpty===' => "'not null or false'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'codeAfterACallThatNeverReturnsForANonEmptyMixedIsReachable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $condition
                     * @return ($condition is non-empty-mixed ? never : T)
                     */
                    function throw_if(mixed $condition): mixed {
                        if ($condition) {
                            throw new RuntimeException();
                        }

                        return $condition;
                    }

                    function half(int $n): int {
                        throw_if($n % 2 === 1);

                        return intdiv($n, 2);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'falsyConditionalInNamespaceAndNegated' => [
                'code' => '<?php
                    namespace App;

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is falsy ? "falsy" : "truthy")
                     */
                    function check(mixed $value): string {
                        return $value ? "truthy" : "falsy";
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is not empty ? "truthy" : "falsy")
                     */
                    function checkNegated(mixed $value): string {
                        return $value ? "truthy" : "falsy";
                    }

                    $zero = check(0);
                    $one = check(1);
                    $zeroNegated = checkNegated(0);
                    $oneNegated = checkNegated(1);',
                'assertions' => [
                    '$zero===' => "'falsy'",
                    '$one===' => "'truthy'",
                    '$zeroNegated===' => "'falsy'",
                    '$oneNegated===' => "'truthy'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'conditionalOnAClassNamedFalsyIsNotTheFalsyKeyword' => [
                'code' => '<?php
                    final class falsy {}

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is \\falsy ? "class" : "other")
                     */
                    function check(mixed $value): string {
                        return $value instanceof falsy ? "class" : "other";
                    }

                    $object = check(new falsy());
                    $zero = check(0);',
                'assertions' => [
                    '$object===' => "'class'",
                    '$zero===' => "'other'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'conditionalOnAClassNamedLikeAKeyword' => [
                'code' => '<?php
                    namespace NS;

                    final class super {}
                    final class of {}

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is super ? "super" : (T is not of ? "other" : "of"))
                     */
                    function check(mixed $value): string {
                        return $value instanceof super ? "super" : ($value instanceof of ? "of" : "other");
                    }

                    $super = check(new super());
                    $of = check(new of());
                    $zero = check(0);',
                'assertions' => [
                    '$super===' => "'super'",
                    '$of===' => "'of'",
                    '$zero===' => "'other'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'conditionalOnAClassNamedLikeAKeywordInTheGlobalNamespace' => [
                'code' => '<?php
                    final class super {}
                    final class of {}

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is super ? "super" : (T is of ? "of" : "other"))
                     */
                    function check(mixed $value): string {
                        return $value instanceof super ? "super" : ($value instanceof of ? "of" : "other");
                    }

                    $super = check(new super());
                    $of = check(new of());
                    $zero = check(0);',
                'assertions' => [
                    '$super===' => "'super'",
                    '$of===' => "'of'",
                    '$zero===' => "'other'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'conditionalOnAConstantOfAClassNamedFalsy' => [
                'code' => '<?php
                    final class falsy {
                        public const VALUE = 1;
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is falsy::VALUE ? "match" : "other")
                     */
                    function check(mixed $value): string {
                        return $value === falsy::VALUE ? "match" : "other";
                    }

                    $one = check(1);
                    $zero = check(0);',
                'assertions' => [
                    '$one===' => "'match'",
                    '$zero===' => "'other'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'falsyConditionalSubjectMatchesFalsyValues' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (T is falsy ? "falsy" : "truthy")
                     */
                    function check(mixed $value): string {
                        return $value ? "truthy" : "falsy";
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return (T is falsy ? T : never)
                     */
                    function onlyFalsy(mixed $value): mixed {
                        return $value;
                    }

                    function getBool(): bool { return (bool) rand(0, 1); }
                    function getString(): string { return (string) rand(0, 1); }
                    function getInt(): int { return rand(0, 1); }
                    function getFloat(): float { return rand(0, 1) / 2; }
                    function getMixed(): mixed { return rand(0, 1); }
                    function getNullableObject(): ?object { return null; }
                    function getObject(): object { return new stdClass(); }
                    function getArray(): array { return []; }
                    /** @return non-falsy-string */
                    function getNonFalsyString(): string { return "a"; }

                    $bool = check(getBool());
                    $false = check(false);
                    $true = check(true);
                    $null = check(null);
                    $zero = check(0);
                    $one = check(1);
                    $emptyString = check("");
                    $zeroString = check("0");
                    $string = check(getString());
                    $int = check(getInt());
                    $float = check(getFloat());
                    $mixed = check(getMixed());
                    $nullableObject = check(getNullableObject());
                    $object = check(getObject());
                    $emptyArray = check([]);
                    $array = check(getArray());
                    $nonFalsyString = check(getNonFalsyString());

                    // the else branch is never, so the code after the call is reachable only for falsy arguments
                    $onlyFalsyBool = onlyFalsy(getBool());
                    $onlyFalsyNull = onlyFalsy(null);
                    $onlyFalsyNullableObject = onlyFalsy(getNullableObject());',
                'assertions' => [
                    '$bool===' => "'falsy'|'truthy'",
                    '$false===' => "'falsy'",
                    '$true===' => "'truthy'",
                    '$null===' => "'falsy'",
                    '$zero===' => "'falsy'",
                    '$one===' => "'truthy'",
                    '$emptyString===' => "'falsy'",
                    '$zeroString===' => "'falsy'",
                    '$string===' => "'falsy'|'truthy'",
                    '$int===' => "'falsy'|'truthy'",
                    '$float===' => "'falsy'|'truthy'",
                    '$mixed===' => "'falsy'|'truthy'",
                    '$nullableObject===' => "'falsy'|'truthy'",
                    '$object===' => "'truthy'",
                    '$emptyArray===' => "'falsy'",
                    '$array===' => "'falsy'|'truthy'",
                    '$nonFalsyString===' => "'truthy'",
                    '$onlyFalsyBool===' => 'false',
                    '$onlyFalsyNull===' => 'null',
                    '$onlyFalsyNullableObject===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'paramConditionalOnTypedCallableOfThisOrStatic' => [
                'code' => '<?php
                    final class Box {
                        /**
                         * @param (callable($this): mixed)|null $callback
                         * @return ($callback is null ? int : $this)
                         */
                        public function tapThis(?callable $callback = null) {
                            throw new RuntimeException();
                        }

                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? int : static)
                         */
                        public static function tapStatic(?callable $callback = null) {
                            throw new RuntimeException();
                        }
                    }

                    $box = new Box();
                    $this_ = $box->tapThis(fn (Box $_b): int => 1);
                    $null = $box->tapThis(null);
                    $none = $box->tapThis();
                    $instance = $box->tapStatic(fn (Box $_b): int => 1);
                    $static = Box::tapStatic(fn (Box $_b): int => 1);
                    $staticNone = Box::tapStatic();',
                'assertions' => [
                    '$this_===' => 'Box',
                    '$null===' => 'int',
                    '$none===' => 'int',
                    '$instance===' => 'Box',
                    '$static===' => 'Box',
                    '$staticNone===' => 'int',
                ],
            ],
            'staticAfterIsInAConditionalReturnTypeIsAllowed' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return (T is static ? string : bool) */
                        public function get(): string|bool {
                            return true;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramConditionalOnTypedCallableOfStaticOnSubclassReceiver' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @param (callable($this): mixed)|null $callback
                         * @return ($callback is null ? int : $this)
                         */
                        public function tap(?callable $callback = null) {
                            throw new RuntimeException();
                        }

                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? int : static)
                         */
                        public static function stap(?callable $callback = null) {
                            throw new RuntimeException();
                        }
                    }

                    final class FinalChild extends Base {}

                    class OpenChild extends Base {}

                    function openChild(): OpenChild {
                        return new OpenChild();
                    }

                    $final = (new FinalChild())->tap(fn (FinalChild $_x): int => 1);
                    $finalByBase = (new FinalChild())->tap(fn (Base $_x): int => 1);
                    $open = openChild()->tap(fn (OpenChild $_x): int => 1);
                    $finalStatic = FinalChild::stap(fn (FinalChild $_x): int => 1);
                    $openStatic = OpenChild::stap(fn (OpenChild $_x): int => 1);',
                'assertions' => [
                    '$final===' => 'FinalChild',
                    '$finalByBase===' => 'FinalChild',
                    '$open===' => 'OpenChild',
                    '$finalStatic===' => 'FinalChild',
                    '$openStatic===' => 'OpenChild',
                ],
            ],
            'paramConditionalOnTypedCallableOfThisKeepsTheTypeArgumentsOfTheReceiver' => [
                'code' => '<?php
                    /** @template T */
                    class Coll {
                        /**
                         * @param (callable($this): mixed)|null $callback
                         * @return ($callback is null ? int : $this)
                         */
                        public function tap(?callable $callback = null) {
                            throw new RuntimeException();
                        }
                    }

                    /** @var Coll<int> */
                    $coll = new Coll();
                    $tapped = $coll->tap(fn (Coll $_c): int => 1);',
                'assertions' => [
                    '$tapped===' => 'Coll<int>',
                ],
            ],
            'paramConditionalOnStaticParam' => [
                'code' => '<?php
                    class Node {
                        /**
                         * @param static|null $other
                         * @return ($other is null ? int : string)
                         */
                        public function cmp(?self $other = null) {
                            throw new RuntimeException();
                        }

                        /**
                         * @param array<static>|null $others
                         * @return ($others is null ? int : string)
                         */
                        public function cmpAll(?array $others = null) {
                            throw new RuntimeException();
                        }
                    }

                    final class Leaf extends Node {}

                    $leaf = new Leaf();
                    $one = $leaf->cmp($leaf);
                    $all = $leaf->cmpAll([$leaf]);
                    $none = $leaf->cmp();
                    $allNone = $leaf->cmpAll(null);',
                'assertions' => [
                    '$one===' => 'string',
                    '$all===' => 'string',
                    '$none===' => 'int',
                    '$allNone===' => 'int',
                ],
            ],
            'paramConditionalOnCallableOfStaticInConstructorAndSelfOut' => [
                'code' => '<?php
                    /** @template T */
                    final class Gen {
                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? Gen<int> : Gen<string>)
                         */
                        public function __construct(?callable $callback = null) {}
                    }

                    /** @template T */
                    final class Mut {
                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @psalm-self-out ($callback is null ? Mut<int> : Mut<string>)
                         */
                        public function set(?callable $callback = null): void {}
                    }

                    $gen = new Gen(fn (Gen $_g): int => 1);
                    $genNone = new Gen();

                    /** @var Mut<bool> */
                    $mut = new Mut();
                    $mut->set(fn (Mut $_m): int => 1);

                    /** @var Mut<bool> */
                    $mutNone = new Mut();
                    $mutNone->set();',
                'assertions' => [
                    '$gen===' => 'Gen<string>',
                    '$genNone===' => 'Gen<int>',
                    '$mut===' => 'Mut<string>',
                    '$mutNone===' => 'Mut<int>',
                ],
            ],
            'untypedClosureParamOfCallableOfStaticIsTheCalledClass' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @param (callable($this): mixed)|null $callback
                         * @return ($callback is null ? int : $this)
                         */
                        public function tap(?callable $callback = null) {
                            throw new RuntimeException();
                        }

                        /** @param callable(static): mixed $callback */
                        public function each(callable $callback): void {}
                    }

                    final class Items extends Base {}

                    final class Consumer {
                        public function run(Items $items): void {
                            $items->each(function ($item): void {
                                /** @psalm-check-type-exact $item = Items */
                            });
                        }
                    }

                    function run(Items $items): void {
                        $items->each(function ($item): void {
                            /** @psalm-check-type-exact $item = Items */
                        });
                    }

                    $tapped = (new Items())->tap(fn ($_i): int => 1);',
                'assertions' => [
                    '$tapped===' => 'Items',
                ],
            ],
            'closureParamOfAConditionalOnAClassTemplateIsTheBranchOfTheReturnType' => [
                'code' => '<?php
                    class Model {}
                    final class Pivot {}

                    /** @template TAccessor of string */
                    final class Relation {
                        /** @return (TAccessor is "pivot" ? Model&object{pivot: Pivot} : Model&object{pivot: null}) */
                        public function first(): object {
                            throw new RuntimeException();
                        }

                        /**
                         * @param callable((TAccessor is "pivot" ? Model&object{pivot: Pivot} : Model&object{pivot: null})): void $callback
                         */
                        public function each(callable $callback): void {}
                    }

                    function takesPivot(Pivot $_p): void {}

                    function takesModel(Model $_m): void {}

                    /** @param Relation<"pivot"> $r */
                    function run(Relation $r): void {
                        takesPivot($r->first()->pivot);

                        $r->each(function (object $m): void {
                            takesModel($m);
                            takesPivot($m->pivot);
                        });
                        $r->each(function ($m): void {
                            takesModel($m);
                            takesPivot($m->pivot);
                        });
                    }',
            ],
            'closureParamOfAConditionalOnAClassTemplateTakesTheBranchOfTheReceiver' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /** @template TAccessor of string */
                    final class Relation {
                        /** @param callable((TAccessor is "pivot" ? Pivot : Model)): void $callback */
                        public function each(callable $callback): void {}
                    }

                    function takesPivot(Pivot $_p): void {}

                    /**
                     * @param Relation<"pivot"> $pivots
                     * @param Relation<"membership"> $members
                     */
                    function run(Relation $pivots, Relation $members): void {
                        $pivots->each(function ($p): void {
                            /** @psalm-check-type-exact $p = Pivot */
                        });
                        $pivots->each(fn(object $p) => takesPivot($p));
                        $pivots->each(function (Pivot $_p): void {});
                        $pivots->each(takesPivot(...));
                        $members->each(function ($m): void {
                            /** @psalm-check-type-exact $m = Model */
                        });
                        $members->each(function (Model $_m): void {});
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureParamHoldingAConditionalOnAClassTemplateTakesTheBranchOfTheReceiver' => [
                'code' => '<?php
                    class Model {}
                    final class Pivot {
                        public function save(): void {}
                    }

                    /** @template-covariant T */
                    final class Coll {
                        /** @return T */
                        public function first(): object {
                            throw new RuntimeException();
                        }
                    }

                    /** @template TAccessor of string */
                    final class Relation {
                        /**
                         * @param callable(Coll<(TAccessor is "pivot" ? Model&object{pivot: Pivot} : Model&object{pivot: null})>): void $callback
                         */
                        public function chunk(callable $callback): void {}

                        /** @param callable(list<(TAccessor is "pivot" ? Pivot : null)>): void $callback */
                        public function inList(callable $callback): void {}

                        /** @param callable(callable((TAccessor is "pivot" ? Pivot : null)): void): void $callback */
                        public function nested(callable $callback): void {}
                    }

                    /**
                     * @param Relation<"pivot"> $pivots
                     * @param Relation<"membership"> $members
                     * @param Relation<string> $any
                     */
                    function run(Relation $pivots, Relation $members, Relation $any): void {
                        $pivots->chunk(function (Coll $c): void {
                            $p = $c->first()->pivot;
                            /** @psalm-check-type-exact $p = Pivot */
                        });
                        $pivots->inList(function (array $l): void {
                            /** @psalm-check-type-exact $l = list<Pivot> */
                        });
                        $pivots->nested(function (callable $f): void {
                            $f(new Pivot());
                        });
                        $members->chunk(function (Coll $c): void {
                            $m = $c->first()->pivot;
                            /** @psalm-check-type-exact $m = null */
                        });
                        $any->chunk(function (Coll $c): void {
                            $a = $c->first()->pivot;
                            /** @psalm-check-type-exact $a = Pivot|null */
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureParamOfAConditionalInAnInheritedDocblockTakesTheBranchOfTheReceiver' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /** @template TAccessor of string */
                    class Relation {
                        /** @param callable((TAccessor is "pivot" ? Pivot : Model)): void $callback */
                        public function each(callable $callback): void {}
                    }

                    /** @extends Relation<"pivot"> */
                    final class PivotRelation extends Relation {
                        #[Override]
                        public function each(callable $callback): void {}
                    }

                    function run(PivotRelation $r): void {
                        $r->each(function ($p): void {
                            /** @psalm-check-type-exact $p = Pivot */
                        });
                        $r->each(function (Pivot $_p): void {});
                    }',
            ],
            'closureParamOfAConditionalOnATemplateAnEarlierArgumentBindsTakesItsBranch' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    final class Relation {
                        /**
                         * @template T of string
                         * @param T $t
                         * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                         */
                        public function each(string $t, callable $callback): void {}
                    }

                    /**
                     * @template T of string
                     * @param T $t
                     * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                     */
                    function eachOf(string $t, callable $callback): void {}

                    function run(Relation $r): void {
                        $r->each("pivot", function ($p): void {
                            /** @psalm-check-type-exact $p = Pivot */
                        });
                        $r->each("membership", function (Model $_m): void {});
                        eachOf("pivot", function ($p): void {
                            /** @psalm-check-type-exact $p = Pivot */
                        });
                        eachOf("pivot", function (Pivot $_p): void {});
                    }',
            ],
            'closureParamOfAConditionalWithStaticOrOnATemplateBoundedByAClassTemplateTakesItsBranch' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /** @template TAccessor of string */
                    class Relation {
                        /** @param callable((TAccessor is "pivot" ? static : Model)): void $callback */
                        public function eachStatic(callable $callback): void {}

                        /**
                         * @template T of TAccessor
                         * @param T $t
                         * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                         */
                        public function eachBounded(string $t, callable $callback): void {}
                    }

                    final class TaggedRelation {
                        const TAG = "pivot";

                        /**
                         * @template T of string
                         * @param T $t
                         * @param callable((T is static::TAG ? Pivot : Model)): void $callback
                         */
                        public function eachTagged(string $t, callable $callback): void {}
                    }

                    /** @param Relation<"pivot"> $r */
                    function run(Relation $r, TaggedRelation $tagged): void {
                        $tagged->eachTagged("pivot", function ($t): void {
                            /** @psalm-check-type-exact $t = Pivot */
                        });
                        $r->eachStatic(function (Relation $_r): void {});
                        $r->eachBounded("pivot", function ($p): void {
                            /** @psalm-check-type-exact $p = Pivot */
                        });
                        $r->eachBounded("pivot", function (Pivot $_p): void {});
                    }',
            ],
            'closureParamOfAConditionalTakesTheBranchWithItsTemplatesReplacedOnce' => [
                'code' => '<?php
                    final class Model {}

                    /**
                     * @template TAccessor of string
                     * @template TOther
                     */
                    final class Relation {
                        /** @param callable((TAccessor is "pivot" ? list<TOther> : Model)): void $callback */
                        public function each(callable $callback): void {}
                    }

                    /**
                     * @template T of string
                     * @template TOther
                     * @param T $t
                     * @param callable((T is "pivot" ? list<TOther> : Model)): void $callback
                     * @param TOther $other
                     */
                    function eachWith(string $t, callable $callback, $other): void {}

                    /** @template T */
                    final class Coll {
                        /** @param callable((T is null ? Model : T)): void $callback */
                        public function each(callable $callback): void {}

                        /** @param Coll<list<T>> $nested */
                        public function nested(Coll $nested): void {
                            $nested->each(function ($l): void {
                                /** @psalm-check-type-exact $l = list<T> */
                            });
                        }
                    }

                    /**
                     * @param Relation<"pivot", int> $r
                     * @param Coll<int|null> $c
                     */
                    function run(Relation $r, Coll $c): void {
                        $r->each(function ($l): void {
                            /** @psalm-check-type-exact $l = list<int> */
                        });
                        $c->each(function ($i): void {
                            /** @psalm-check-type-exact $i = Model|int */
                        });
                        eachWith("pivot", function ($o): void {
                            /** @psalm-check-type-exact $o = list<5> */
                        }, 5);
                    }',
            ],
            'closureParamOfAConditionalOnATemplateNotBoundForGoodKeepsBothBranches' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /** @template TAccessor of string */
                    final class Relation {
                        /** @param callable((TAccessor is "pivot" ? Pivot : Model)): void $callback */
                        public function each(callable $callback): void {}

                        /**
                         * @template T of string
                         * @param T $t
                         * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                         * @param T $t2
                         */
                        public function both(string $t, callable $callback, string $t2): void {}

                        public function inside(): void {
                            $this->each(function ($x): void {
                                /** @psalm-check-type-exact $x = Model|Pivot */
                            });
                        }
                    }

                    /** @template T */
                    final class Box {
                        /** @param callable((T is int ? Pivot : Model)): void $callback */
                        public function each(callable $callback): void {}
                    }

                    /**
                     * @template T of string
                     * @param T $t
                     * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                     */
                    function recursive(string $t, callable $callback): void {
                        recursive($t, function ($r): void {
                            /** @psalm-check-type-exact $r = Model|Pivot */
                        });
                    }

                    /**
                     * @template T of string
                     * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                     * @param T $t
                     */
                    function closureFirst(callable $callback, string $t): void {}

                    /**
                     * @template T of string
                     * @param T $t
                     * @param callable((T is "pivot" ? Pivot : Model)): T $callback
                     */
                    function returnBinds(string $t, callable $callback): void {}

                    /**
                     * @param Relation<string> $any
                     * @param Relation<*> $star
                     * @param Relation<covariant "pivot"> $co
                     * @param Relation<contravariant "pivot"> $contra
                     */
                    function run(Relation $any, Relation $star, Relation $co, Relation $contra, Relation $r): void {
                        $any->each(function ($a): void {
                            /** @psalm-check-type-exact $a = Model|Pivot */
                        });
                        $star->each(function ($s): void {
                            /** @psalm-check-type-exact $s = Model|Pivot */
                        });
                        $co->each(function ($co): void {
                            /** @psalm-check-type-exact $co = Model|Pivot */
                        });
                        $contra->each(function ($contra): void {
                            /** @psalm-check-type-exact $contra = Model|Pivot */
                        });
                        $r->both("pivot", function ($b): void {
                            /** @psalm-check-type-exact $b = Model|Pivot */
                        }, "other");
                        closureFirst(function ($c): void {
                            /** @psalm-check-type-exact $c = Model|Pivot */
                        }, "pivot");
                        returnBinds("pivot", function ($d): string {
                            /** @psalm-check-type-exact $d = Model|Pivot */
                            return "other";
                        });
                        $box = new Box();
                        $box->each(function ($e): void {
                            /** @psalm-check-type-exact $e = Model|Pivot */
                        });
                    }',
            ],
            'closureParamOfAConditionalOnATemplateADefaultOrAnotherArgumentMayBindKeepsBothBranches' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /**
                     * @template T of string
                     * @param T $t
                     * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                     * @param T $other
                     */
                    function defaulted(string $t, callable $callback, string $other = "pivot"): void {}

                    /**
                     * @template T of string
                     * @param T $t
                     * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                     * @param T $last
                     */
                    function unpacked(string $t, callable $callback, int $n, string $last): void {}

                    /**
                     * @template T of "pivot"
                     * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                     */
                    function uninferred(callable $callback): void {}

                    /**
                     * @template T of string
                     * @template U
                     * @template V
                     * @param T $t
                     * @param callable(U): T $make
                     * @param callable(V, (T is "pivot" ? Pivot : Model)): void $callback
                     * @param V $v
                     * @param U $u
                     */
                    function reordered(string $t, callable $make, callable $callback, $v, $u): void {}

                    /** @template T of string */
                    class Relation {
                        const TAG = "pivot";

                        /**
                         * @param T $t
                         * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                         * @param T $other
                         */
                        public function __construct(string $t, callable $callback, string $other = "pivot") {}

                        /**
                         * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                         * @param T|null $t
                         */
                        public function each(callable $callback, ?string $t = null): void {}

                        /**
                         * @template U of string
                         * @param U $u
                         * @param callable((U is static::TAG ? Pivot : Model)): void $callback
                         */
                        public function eachTagged(string $u, callable $callback): void {}
                    }

                    /** @extends Relation<"pivot"> */
                    final class PivotRelation extends Relation {}

                    /** @param Relation<"pivot"> $r */
                    function run(Relation $r, PivotRelation $p): void {
                        defaulted("other", function ($a): void {
                            /** @psalm-check-type-exact $a = Model|Pivot */
                        });
                        new Relation("other", function ($b): void {
                            /** @psalm-check-type-exact $b = Model|Pivot */
                        });
                        $r->each(function ($c): void {
                            /** @psalm-check-type-exact $c = Model|Pivot */
                        }, "pivot");
                        $p->each(function ($d): void {
                            /** @psalm-check-type-exact $d = Model|Pivot */
                        }, "pivot");
                        unpacked("pivot", function ($e): void {
                            /** @psalm-check-type-exact $e = Model|Pivot */
                        }, ...[0, "other"]);
                        $r->eachTagged("pivot", function ($f): void {
                            /** @psalm-check-type-exact $f = Model|Pivot */
                        });
                        uninferred(function ($g): void {
                            /** @psalm-check-type-exact $g = Model|Pivot */
                        });
                        reordered("pivot", fn($_u) => "other", function ($_v, $h): void {
                            /** @psalm-check-type-exact $h = Model|Pivot */
                        }, 1, 2);
                    }',
            ],
            'returnTypeOfATemplateOnlyTheBranchAConditionalDropsNamesIsItsConstraint' => [
                'code' => '<?php
                    final class Model {}

                    /**
                     * @template T of string
                     * @template TOther
                     * @param T $t
                     * @param callable((T is "pivot" ? TOther : Model)): void $callback
                     * @return TOther
                     */
                    function eachOther(string $t, callable $callback) {
                        throw new RuntimeException();
                    }

                    $other = eachOther("other", function ($m): void {});',
                'assertions' => [
                    '$other===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'typedClosureParamOfCallableOfListOfStaticIsTheCalledClass' => [
                'code' => '<?php
                    class Source {
                        /** @param callable(list<static>): mixed $callback */
                        public function visit(callable $callback): void {}

                        public function sourceOnly(): void {}
                    }

                    class Child extends Source {
                        public function childOnly(): void {}
                    }

                    final class Caller {
                        public function run(Source $source, Child $child): void {
                            $source->visit(function (array $items): void {
                                foreach ($items as $item) {
                                    /** @psalm-check-type-exact $item = Source */
                                    $item->sourceOnly();
                                }
                            });

                            $child->visit(function (iterable $items): void {
                                foreach ($items as $item) {
                                    /** @psalm-check-type-exact $item = Child */
                                    $item->childOnly();
                                }
                            });
                        }
                    }',
            ],
            'typedClosureParamOfCallableOfShapeOfStaticIsTheCalledClass' => [
                'code' => '<?php
                    class Source {
                        /** @param callable(array{item: static}): mixed $callback */
                        public function visit(callable $callback): void {}
                    }

                    final class Caller {
                        public function run(Source $source): void {
                            $source->visit(function (array $shape): void {
                                /** @psalm-check-type-exact $shape = array{item: Source} */
                            });
                        }
                    }',
            ],
            'typedClosureParamOfCallableOfCallableOfStaticIsTheCalledClass' => [
                'code' => '<?php
                    class Source {
                        /** @param callable(callable(static): void): mixed $callback */
                        public function visit(callable $callback): void {}
                    }

                    final class Leaf extends Source {}

                    final class Caller {
                        public function run(Leaf $leaf): void {
                            $leaf->visit(function (callable $visit) use ($leaf): void {
                                /** @psalm-check-type-exact $visit = callable(Leaf):void */
                                $visit($leaf);
                            });
                        }
                    }',
            ],
            'typedClosureParamOfCallableOfListOfStaticInStaticCallAndNewIsTheCalledClass' => [
                'code' => '<?php
                    class Source {
                        /** @param callable(list<static>): mixed $callback */
                        public function __construct(?callable $callback = null) {}

                        /** @param callable(list<static>): mixed $callback */
                        public static function visitAll(callable $callback): void {}
                    }

                    final class Leaf extends Source {}

                    final class Caller {
                        public function run(): void {
                            Leaf::visitAll(function (array $items): void {
                                /** @psalm-check-type-exact $items = list<Leaf> */
                            });

                            new Leaf(function (array $items): void {
                                /** @psalm-check-type-exact $items = list<Leaf> */
                            });
                        }
                    }',
            ],
            'typedClosureParamOfCallableOfListOfStaticOnGenericReceiverIsTheCalledClass' => [
                'code' => '<?php
                    /** @template T */
                    class Coll {
                        /** @param callable(list<static>): mixed $callback */
                        public function visit(callable $callback): void {}

                        public function collOnly(): void {}
                    }

                    /** @param Coll<int> $coll */
                    function run(Coll $coll): void {
                        $coll->visit(function (array $items): void {
                            foreach ($items as $item) {
                                /** @psalm-check-type-exact $item = Coll */
                                $item->collOnly();
                            }
                        });
                    }',
            ],
            'typedClosureParamOfCallableOfStaticOnThisOfBoundedGenericClassIsAccepted' => [
                'code' => '<?php
                    class Model {}

                    /** @template TModel of Model */
                    class Builder {
                        /**
                         * @param (Closure(static): mixed)|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }

                        /** @return $this */
                        public function whereKey(int $id) {
                            return $this;
                        }

                        /** @return $this */
                        public function orWhereKey(int $id) {
                            return $this->where(fn (self $query) => $query->whereKey($id));
                        }
                    }',
            ],
            'typedClosureParamOfCallableOfListOfStaticOnThisKeepsTheStaticOfTheClosure' => [
                'code' => '<?php
                    class Base {
                        /** @param callable(list<static>): mixed $callback */
                        public function each(callable $callback): void {}

                        /** @return static */
                        public static function make() {
                            throw new RuntimeException();
                        }

                        public function run(): void {
                            $this->each(function (array $items): static {
                                /** @psalm-check-type-exact $items = list<Base&static> */
                                return $items[0];
                            });

                            static::make()->each(function (array $items): static {
                                return $items[0];
                            });
                        }
                    }

                    final class Leaf extends Base {
                        public function runLeaf(): void {
                            $this->each(function (array $items): void {
                                /** @psalm-check-type-exact $items = list<Leaf> */
                            });
                        }
                    }',
            ],
            'paramConditionalKeepsTheStaticOfTheCallerInTheBound' => [
                'code' => '<?php
                    class Base {
                        public function run(Child $child): void {
                            $templated = $child->choose($this);
                            /** @psalm-check-type-exact $templated = int|string */
                        }
                    }

                    class Child extends Base {
                        /**
                         * @template T
                         * @param T $value
                         * @return ($value is Child ? int : string)
                         */
                        public function choose($value) {
                            throw new RuntimeException();
                        }
                    }',
            ],
            'paramConditionalOnStaticParamWithNonFinalReceiver' => [
                'code' => '<?php
                    class Node {
                        /**
                         * @param static|null $other
                         * @return ($other is null ? int : string)
                         */
                        public function cmp(?self $other = null) {
                            throw new RuntimeException();
                        }
                    }

                    $node = new Node();
                    $result = $node->cmp($node);',
                'assertions' => [
                    '$result===' => 'string',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion'],
            ],
            'untypedClosureParamOfCallableOfStaticKeepsTheTypeArgumentsOfTheReceiver' => [
                'code' => '<?php
                    /** @template TValue */
                    final class FinalColl {
                        /**
                         * @template U
                         * @param callable(static): U $callback
                         * @return U
                         */
                        public function pipe(callable $callback) {
                            throw new RuntimeException();
                        }
                    }

                    /** @template TValue */
                    class Coll {
                        /**
                         * @template U
                         * @param callable(static): U $callback
                         * @return U
                         */
                        public function pipe(callable $callback) {
                            throw new RuntimeException();
                        }
                    }

                    /** @var FinalColl<int> */
                    $final = new FinalColl();
                    /** @var Coll<int> */
                    $open = new Coll();
                    $finalResult = $final->pipe(fn ($x) => $x);
                    $openResult = $open->pipe(fn ($x) => $x);',
                'assertions' => [
                    '$finalResult===' => 'FinalColl<int>',
                    '$openResult===' => 'Coll<int>&static',
                ],
                'ignored_issues' => ['MixedArgumentTypeCoercion'],
            ],
            'untypedClosureParamOfCallableOfStaticOnTemplateReceiverKeepsTheTemplate' => [
                'code' => '<?php
                    class Box {
                        /**
                         * @template U
                         * @param callable(static): U $callback
                         * @return U
                         */
                        public function pipe(callable $callback) {
                            throw new RuntimeException();
                        }

                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? int : static)
                         */
                        public function tap(?callable $callback = null) {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T of Box
                     * @param T $box
                     * @return T
                     */
                    function identity(Box $box): Box {
                        $result = $box->pipe(fn ($value) => $value);
                        /** @psalm-check-type-exact $result = T */;

                        return $box->tap(fn ($_value): int => 1);
                    }',
                'ignored_issues' => ['InvalidArgument'],
            ],
            'untypedClosureParamOfCallableOfStaticOnStaticCallOfTemplateClassKeepsTheTemplate' => [
                'code' => '<?php
                    class Box {
                        /**
                         * @template U
                         * @param callable(static): U $callback
                         * @return U
                         */
                        public static function pipe(callable $callback) {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T of Box
                     * @param class-string<T> $class
                     * @return T
                     */
                    function identity(string $class): Box {
                        $result = $class::pipe(fn ($value) => $value);
                        /** @psalm-check-type-exact $result = T */;

                        return $result;
                    }',
                'ignored_issues' => ['InvalidArgument'],
            ],
            'untypedClosureParamOfCallableOfStaticInForwardingCallKeepsMastersHint' => [
                'code' => '<?php
                    class Base {
                        /** @param callable(static): mixed $callback */
                        public function each(callable $callback): void {}
                    }

                    class Child extends Base {
                        public function onlyChild(): void {}

                        public function run(): void {
                            parent::each(function ($item): void {
                                /** @psalm-check-type-exact $item = Child&static */;
                                $item->onlyChild();
                            });
                        }
                    }',
                'ignored_issues' => ['InvalidArgument'],
            ],
            'paramConditionalOnStaticParamOfNamedStaticCallFromAnotherClass' => [
                'code' => '<?php
                    class Node {
                        /**
                         * @param static|null $other
                         * @return ($other is null ? int : string)
                         */
                        public static function cmp(?self $other = null) {
                            throw new RuntimeException();
                        }
                    }

                    class Leaf extends Node {}

                    final class Other {
                        public static function run(Leaf $leaf): void {
                            $result = Leaf::cmp($leaf);
                            /** @psalm-check-type-exact $result = string */;
                        }
                    }',
            ],
            'paramConditionalOnUntypedCallableOfStaticOnIntersectionReceiver' => [
                'code' => '<?php
                    interface HasName {}

                    class IBox {
                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? int : static)
                         */
                        public function tap(?callable $callback = null) {
                            throw new RuntimeException();
                        }
                    }

                    /** @return IBox&HasName */
                    function named(): IBox {
                        throw new RuntimeException();
                    }

                    $tapped = named()->tap(fn ($_x): int => 1);',
                'assertions' => [
                    '$tapped===' => 'IBox&HasName',
                ],
                'ignored_issues' => ['InvalidArgument', 'MissingClosureParamType'],
            ],
            'paramConditionalOnUntypedCallableOfStaticThroughMixinKeepsMastersResult' => [
                'code' => '<?php
                    class MixTarget {
                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? int : static)
                         */
                        public function tap(?callable $callback = null) {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin MixTarget */
                    class MixUser {
                        /**
                         * @param list<mixed> $args
                         * @return mixed
                         */
                        public function __call(string $name, array $args) {
                            throw new RuntimeException();
                        }
                    }

                    $tapped = (new MixUser())->tap(fn ($_t): int => 1);',
                'assertions' => [
                    '$tapped===' => 'MixUser',
                ],
                'ignored_issues' => ['InvalidArgument', 'MissingClosureParamType'],
            ],
            'typedClosureParamOfCallableOfStaticInTraitKeepsItsDeclaredType' => [
                'code' => '<?php
                    class Model {}

                    trait BuildsQueries {
                        public function paginate(): void {
                            $add = function (self $builder, int $i) use (&$add): void {
                                $builder->where(function (self $second) use ($add, $i): void {
                                    $add($second, $i + 1);
                                });
                            };

                            $add($this, 0);
                        }
                    }

                    /** @template TModel of Model */
                    class EloquentBuilder {
                        use BuildsQueries;

                        /**
                         * @param (Closure(static): mixed)|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }
                    }

                    class QueryBuilder {
                        use BuildsQueries;

                        /**
                         * @param Closure|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }
                    }',
                'ignored_issues' => ['InvalidArgument'],
            ],
            'paramConditionalOnClosureOfSupertypeParamKeepsMastersResult' => [
                'code' => '<?php
                    final class Box {
                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? int : static)
                         */
                        public function tap(?callable $callback = null) {
                            throw new RuntimeException();
                        }
                    }

                    $box = new Box();
                    $object = $box->tap(fn (object $_x): int => 1);
                    $mixed = $box->tap(fn (mixed $_x): int => 1);',
                'assertions' => [
                    '$object===' => 'Box',
                    '$mixed===' => 'Box',
                ],
                'ignored_issues' => ['InvalidArgument'],
                'php_version' => '8.0',
            ],
            'paramConditionalOnClosureWrittenInATraitIsDecided' => [
                'code' => '<?php
                    final class Proxy {}

                    trait Tappable {
                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? Proxy : static)
                         */
                        public function tap($callback = null) {
                            return $callback === null ? new Proxy() : $this;
                        }

                        public function run(): void {
                            $inline = $this->tap(function (self $_x): void {});
                            /** @psalm-check-type-exact $inline = Json */;
                            $f = function (self $_x): void {};
                            $variable = $this->tap($f);
                            /** @psalm-check-type-exact $variable = Json */;
                            $proxy = $this->tap();
                            /** @psalm-check-type-exact $proxy = Proxy */;
                        }
                    }

                    final class Json {
                        use Tappable;
                    }',
            ],
            'paramConditionalOnClosureOfSupertypeParamInLoopKeepsMastersResult' => [
                'code' => '<?php
                    final class Box {
                        /**
                         * @param (callable(static): mixed)|null $callback
                         * @return ($callback is null ? int : static)
                         */
                        public function tap(?callable $callback = null) {
                            throw new RuntimeException();
                        }
                    }

                    /** @param list<Box> $boxes */
                    function tapAll(array $boxes): void {
                        foreach ($boxes as $box) {
                            $tapped = $box->tap(fn (object $x): object => $x);
                            /** @psalm-check-type-exact $tapped = Box */;
                        }
                    }',
                'ignored_issues' => ['InvalidArgument'],
            ],
            'conditionalElseBranchTemplateIsTheRestOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @template T as array<TKey, TValue>|Iterator<TKey, TValue>
                     * @param T $in
                     * @return (T is array<TKey, TValue> ? array<TKey, TValue> : LimitIterator<TKey, TValue, T>)
                     */
                    function limit(iterable $in): array|LimitIterator {
                        return is_array($in) ? $in : new LimitIterator($in);
                    }

                    $array = limit(["a", "b"]);
                    $iterator = limit(new ArrayIterator([1, 2]));',
                'assertions' => [
                    '$array' => 'array<int<0, 1>, string>',
                    '$iterator' => 'LimitIterator<int<0, 1>, int, ArrayIterator[pure]<int<0, 1>, int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalElseBranchTemplateIsNarrowedWithoutANativeReturnType' => [
                'code' => '<?php
                    /** @template T of int */
                    final class Foo {}

                    /**
                     * @template T of int|string
                     * @param T $in
                     * @return (T is string ? T : Foo<T>)
                     */
                    function bar($in) {
                        throw new RuntimeException();
                    }',
            ],
            'conditionalTrueBranchTemplateIsNarrowedWithoutANativeReturnType' => [
                'code' => '<?php
                    /** @template T of string */
                    final class Foo {}

                    /**
                     * @template T of int|string
                     * @param T $in
                     * @return (T is string ? Foo<T> : T)
                     */
                    function bar($in) {
                        throw new RuntimeException();
                    }',
            ],
            'conditionalTrueBranchTemplateTakesTheBoundOfItsCondition' => [
                'code' => '<?php
                    interface Animal {}

                    /** @template TModel of Animal */
                    final class Zoo
                    {
                        /**
                         * @template TVal
                         * @param callable(): TVal $cb
                         * @return (TVal is Animal ? self<TVal> : string)
                         */
                        public function map(callable $cb): mixed {
                            throw new RuntimeException();
                        }

                        /**
                         * @template TVal of Countable
                         * @param callable(): TVal $cb
                         * @return (TVal is Animal ? self<TVal> : string)
                         */
                        public function mapCountable(callable $cb): mixed {
                            throw new RuntimeException();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramConditionalOnStringKeepsStringableObjectInElseBranch' => [
                'code' => '<?php
                    final class H {
                        public function __toString(): string {
                            return "";
                        }
                    }

                    /**
                     * @param string|H $str
                     * @psalm-return ($str is string ? string : H)
                     */
                    function strip($str) {
                        return $str;
                    }

                    /** @param string|H $x */
                    function f($x): ?string {
                        $y = strip($x);
                        if (!($y instanceof H)) {
                            return $y;
                        }

                        return null;
                    }

                    $obj = strip(new H());
                    $str = strip("a");',
                'assertions' => [
                    '$obj===' => 'H',
                    '$str===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateConditionalOnStringTreatsStringableObjectAsNotString' => [
                'code' => '<?php
                    class Model implements Stringable {
                        public function __toString(): string {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is string ? string : int)
                     */
                    function isString(mixed $v): string|int {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is \'\'|\'0\' ? never : T)
                     */
                    function unlessFalsyString(mixed $v): mixed {
                        return $v;
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is scalar ? "scalar" : "other")
                     */
                    function isScalar(mixed $v): string {
                        throw new RuntimeException();
                    }

                    $model = new Model();
                    $a = isString($model);
                    $b = isString("x");
                    $c = unlessFalsyString($model);
                    $d = isScalar($model);
                    $e = isScalar("x");',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'Model',
                    '$d===' => '\'other\'',
                    '$e===' => '\'scalar\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateConditionalOnStringableStillMatchesObjects' => [
                'code' => '<?php
                    class Model implements Stringable {
                        public function __toString(): string {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is Stringable ? "yes" : "no")
                     */
                    function isStringable(mixed $v): string {
                        throw new RuntimeException();
                    }

                    $a = isStringable(new Model());
                    $b = isStringable("x");',
                'assertions' => [
                    '$a===' => '\'yes\'',
                    '$b===' => '\'no\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalOnAnInterfaceTakesBothBranchesForAClassWhoseChildMayImplementIt' => [
                'code' => '<?php
                    interface HasId {}
                    interface HasName {}
                    interface HasSlug extends HasId {}
                    class User {}
                    class Post {}
                    final class Tag {}
                    enum Status implements HasName { case Open; case Closed; }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is HasId ? int : string)
                     */
                    function idOf(mixed $v): int|string {
                        return $v instanceof HasId ? 1 : "a";
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is User ? int : string)
                     */
                    function isUser(mixed $v): int|string {
                        return $v instanceof User ? 1 : "a";
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is DateTimeInterface ? int : string)
                     */
                    function isDate(mixed $v): int|string {
                        return $v instanceof DateTimeInterface ? 1 : "a";
                    }

                    /** @var User $user */
                    $user = new User();
                    /** @var HasName $named */
                    $named = Status::Open;
                    /** @var User|Tag $userOrTag */
                    $userOrTag = new Tag();
                    /** @var User&HasName $namedUser */
                    $namedUser = new User();

                    $ofClass = idOf($user);
                    $ofInterface = idOf($named);
                    $ofUnion = idOf($userOrTag);
                    $ofIntersection = idOf($namedUser);
                    $classOfInterface = isUser($named);
                    $dateOfInterface = isDate($named);',
                'assertions' => [
                    '$ofClass===' => 'int|string',
                    '$ofInterface===' => 'int|string',
                    '$ofUnion===' => 'int|string',
                    '$ofIntersection===' => 'int|string',
                    '$classOfInterface===' => 'int|string',
                    '$dateOfInterface===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnAnInterfaceTakesTheElseBranchForAClassWithoutAChildImplementingIt' => [
                'code' => '<?php
                    interface HasId {}
                    interface HasName {}
                    interface HasSlug extends HasId {}
                    class User {}
                    class Post {}
                    final class Tag {}
                    enum Status implements HasName { case Open; case Closed; }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is HasId ? int : string)
                     */
                    function idOf(mixed $v): int|string {
                        return $v instanceof HasId ? 1 : "a";
                    }

                    /** @var Tag $tag */
                    $tag = new Tag();
                    /** @var Status $status */
                    $status = Status::Open;
                    /** @var User|Post $userOrPost */
                    $userOrPost = new User();

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is UnitEnum ? int : string)
                     */
                    function enumKey(mixed $v): int|string {
                        return $v instanceof UnitEnum ? 1 : "a";
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is User ? int : string)
                     */
                    function userKey(mixed $v): int|string {
                        return $v instanceof User ? 1 : "a";
                    }

                    interface HasDate extends DateTimeInterface {}

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is HasDate|Throwable ? int : string)
                     */
                    function closedKey(mixed $v): int|string {
                        return $v instanceof HasDate || $v instanceof Throwable ? 1 : "a";
                    }

                    /** @var DateTime $date */
                    $date = new DateTime();
                    /** @var Post $post */
                    $post = new Post();

                    $ofFinal = idOf($tag);
                    $ofEnum = idOf($status);
                    $ofCase = idOf(Status::Open);
                    $ofNew = idOf(new User());
                    $ofAnonymous = idOf(new class extends User {});
                    $enumOfClass = enumKey($userOrPost);
                    $classOfClass = userKey($post);
                    $closedOfClass = closedKey($post);
                    $closedOfDate = closedKey($date);',
                'assertions' => [
                    '$ofFinal===' => 'string',
                    '$ofEnum===' => 'string',
                    '$ofCase===' => 'string',
                    '$ofNew===' => 'string',
                    '$ofAnonymous===' => 'string',
                    '$enumOfClass===' => 'string',
                    '$classOfClass===' => 'string',
                    '$closedOfClass===' => 'string',
                    '$closedOfDate===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnAnInterfaceNarrowsTheTemplateInTheBranchOfAChildImplementingIt' => [
                'code' => '<?php
                    interface HasId {}
                    interface HasName {}
                    interface HasSlug extends HasId {}
                    class User {}
                    class Post {}
                    final class Tag {}
                    enum Status implements HasName { case Open; case Closed; }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is HasId ? int : string)
                     */
                    function idOf(mixed $v): int|string {
                        return $v instanceof HasId ? 1 : "a";
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is HasId ? T : null)
                     */
                    function withId(mixed $v): mixed {
                        return $v instanceof HasId ? $v : null;
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is not HasId ? T : null)
                     */
                    function withoutId(mixed $v): mixed {
                        return $v instanceof HasId ? null : $v;
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is HasId&HasName ? int : string)
                     */
                    function both(mixed $v): int|string {
                        return $v instanceof HasId && $v instanceof HasName ? 1 : "a";
                    }

                    /** @var User $user */
                    $user = new User();
                    /** @var Tag $tag */
                    $tag = new Tag();
                    /** @var User&HasName $namedUser */
                    $namedUser = new User();

                    $with = withId($user);
                    $without = withoutId($user);
                    $withoutOfFinal = withoutId($tag);
                    $bothOfClass = both($namedUser);
                    $bothOfFinal = both($tag);',
                'assertions' => [
                    '$with===' => 'User&HasId|null',
                    '$without===' => 'User|null',
                    '$withoutOfFinal===' => 'Tag',
                    '$bothOfClass===' => 'int|string',
                    '$bothOfFinal===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnAClassStringOfAnInterfaceTakesBothBranchesForAClassWhoseChildMayImplementIt' => [
                'code' => '<?php
                    interface HasId {}
                    interface HasName {}
                    interface HasSlug extends HasId {}
                    class User {}
                    class Post {}
                    final class Tag {}
                    enum Status implements HasName { case Open; case Closed; }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is HasId ? int : string)
                     */
                    function idOf(mixed $v): int|string {
                        return $v instanceof HasId ? 1 : "a";
                    }

                    /**
                     * @template T of class-string
                     * @param T $v
                     * @return (T is class-string<HasId> ? int : string)
                     */
                    function classKey(string $v): int|string {
                        return is_a($v, HasId::class, true) ? 1 : "a";
                    }

                    /**
                     * @template T of class-string|int
                     * @param T $v
                     * @return (T is class-string<HasId> ? T : null)
                     */
                    function withId(string|int $v): mixed {
                        return is_string($v) && is_a($v, HasId::class, true) ? $v : null;
                    }

                    /**
                     * @template T of class-string
                     * @param T $v
                     * @return (T is interface-string<HasId> ? int : string)
                     */
                    function interfaceKey(string $v): int|string {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T of class-string
                     * @param T $v
                     * @return (T is class-string<User> ? int : string)
                     */
                    function userClassKey(string $v): int|string {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T of class-string
                     * @param T $v
                     * @return (T is enum-string<HasName> ? T : null)
                     */
                    function withNamedEnum(string $v): mixed {
                        return is_a($v, HasName::class, true) && enum_exists($v) ? $v : null;
                    }

                    /** @return interface-string<HasName> */
                    function namedInterface(): string {
                        return HasName::class;
                    }

                    /** @return interface-string<HasSlug> */
                    function slugInterface(): string {
                        return HasSlug::class;
                    }

                    /** @return class-string<HasId> */
                    function idClass(): string {
                        return HasId::class;
                    }

                    /** @var class-string<User>|int $userClassOrInt */
                    $userClassOrInt = User::class;
                    /** @var class-string<User> $userClass */
                    $userClass = User::class;
                    /** @var class-string<Tag> $tagClass */
                    $tagClass = Tag::class;

                    $ofClass = classKey($userClass);
                    $ofFinal = classKey($tagClass);
                    $ofLiteral = classKey(User::class);
                    $with = withId($userClassOrInt);
                    $interfaceOfClass = interfaceKey($userClass);
                    $classOfInterfaceString = userClassKey(namedInterface());
                    $enumOfInterfaceString = withNamedEnum(slugInterface());
                    $enumOfClassString = withNamedEnum(idClass());',
                'assertions' => [
                    '$ofClass===' => 'int|string',
                    '$ofFinal===' => 'string',
                    '$ofLiteral===' => 'string',
                    '$with===' => 'class-string<User&HasId>|null',
                    '$interfaceOfClass===' => 'string',
                    '$classOfInterfaceString===' => 'string',
                    '$enumOfInterfaceString===' => 'null',
                    '$enumOfClassString===' => 'enum-string<HasId&HasName>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnAnInterfaceTakesBothBranchesForStaticAndATemplateBound' => [
                'code' => '<?php
                    interface HasId {}
                    interface HasName {}
                    interface HasSlug extends HasId {}
                    class User {}
                    class Post {}
                    final class Tag {}
                    enum Status implements HasName { case Open; case Closed; }

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is HasId ? int : string)
                     */
                    function idOf(mixed $v): int|string {
                        return $v instanceof HasId ? 1 : "a";
                    }

                    class Model {
                        /** @return int|string */
                        public function id() {
                            $id = idOf($this);
                            /** @psalm-check-type-exact $id = int|string */
                            return $id;
                        }
                    }

                    final class Row {
                        public function id(): string {
                            return idOf($this);
                        }
                    }

                    /**
                     * @template TUser of User
                     * @param TUser $user
                     */
                    function ofBound(User $user): int|string {
                        $id = idOf($user);
                        /** @psalm-check-type-exact $id = int|string */
                        return $id;
                    }

                    /**
                     * @template TTag of Tag
                     * @param TTag $tag
                     */
                    function ofFinalBound(Tag $tag): string {
                        return idOf($tag);
                    }

                    final class Admin extends User {}

                    /**
                     * @template TUser of User
                     * @param TUser&Admin $admin
                     */
                    function ofBoundAndFinal(User $admin): string {
                        return idOf($admin);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnAGenericInterfaceTakesTheElseBranchForOtherTypeArguments' => [
                'code' => '<?php
                    /** @template-covariant TValue */
                    interface Producer {}
                    /** @extends Producer<int> */
                    interface IntProducer extends Producer {}
                    class User {}

                    /**
                     * @template T
                     * @param T $v
                     * @return (T is Producer<string> ? int : string)
                     */
                    function idOf(mixed $v): int|string {
                        throw new RuntimeException();
                    }

                    /**
                     * @param Producer<int> $ints
                     * @param User&Producer<int> $userOfInts
                     */
                    function f(Producer $ints, IntProducer $intProducer, User $userOfInts, User $user): void {
                        $ofInts = idOf($ints);
                        /** @psalm-check-type-exact $ofInts = string */
                        $ofIntProducer = idOf($intProducer);
                        /** @psalm-check-type-exact $ofIntProducer = string */
                        $ofUserOfInts = idOf($userOfInts);
                        /** @psalm-check-type-exact $ofUserOfInts = string */
                        $ofUser = idOf($user);
                        /** @psalm-check-type-exact $ofUser = int|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalReturnTypeMakesATemplateArrayNonEmpty' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @param A $a
                     * @return (A is array ? non-empty-array<key-of<A>, value-of<A>> : (A is string ? non-empty-string : A))
                     */
                    function notEmpty($a) {
                        if ($a === [] || $a === "") {
                            throw new InvalidArgumentException("empty");
                        }

                        return $a;
                    }

                    /** @var array<string, bool> $map */
                    $map = [];
                    /** @var array{a: int, b?: string} $shape */
                    $shape = ["a" => 1];
                    /** @var string $string */
                    $string = "";
                    /** @var int $int */
                    $int = 0;

                    $fromMap = notEmpty($map);
                    $fromShape = notEmpty($shape);
                    $fromString = notEmpty($string);
                    $fromInt = notEmpty($int);',
                'assertions' => [
                    '$fromMap===' => 'non-empty-array<string, bool>',
                    '$fromShape===' => "non-empty-array<'a'|'b', int|string>",
                    '$fromString===' => 'non-empty-string',
                    '$fromInt===' => 'int',
                ],
            ],
            'conditionalReturnTypeOnClosureNeverTakesInterfacesIterablesOrBoundedTemplates' => [
                'code' => '<?php
                    interface Factory {
                        /** @psalm-impure */
                        public function __invoke(): int;
                    }

                    /**
                     * @template A
                     * @template B
                     * @param A|(Closure(): B) $v
                     * @return ($v is Closure ? B : A)
                     * @psalm-pure
                     */
                    function pick($v) {
                        return $v;
                    }

                    /**
                     * @template T of string
                     * @param T $t
                     * @return T
                     */
                    function bounded(string $t): string {
                        return pick($t);
                    }

                    /**
                     * @template T of Countable
                     * @param T $t
                     * @return T
                     */
                    function boundedObject(Countable $t): Countable {
                        return pick($t);
                    }

                    /** @param iterable<int, int> $iterable */
                    function f(Factory $factory, iterable $iterable): void {
                        $a = pick($factory);
                        /** @psalm-check-type-exact $a = Factory */
                        $b = pick($iterable);
                        /** @psalm-check-type-exact $b = iterable<int, int> */
                        $d = pick(static fn(): int => 1);
                        /** @psalm-check-type-exact $d = 1 */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionOnAParamIsAboutAnArgumentThatDoesNotFitIt' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string {
                            return "n";
                        }
                    }

                    /** @var list<Name> $names */
                    $names = [new Name()];

                    $r = preg_replace("/a/", "b", $names);
                    $s = str_replace("a", "b", $names);
                    $t = str_replace("a", "b", "abc");',
                'assertions' => [
                    '$r===' => 'array<int<0, max>, string>|null',
                    '$s===' => 'array<int<0, max>, string>',
                    '$t===' => "'bbc'",
                ],
                'ignored_issues' => ['ImplicitToStringCast'],
            ],
            'conditionalReturnOfAMixedTemplateArgumentKeepsBothBranches' => [
                'code' => '<?php
                    /**
                     * @param mixed $arg
                     * @return ($arg is (Countable|array<mixed>) ? string : int)
                     */
                    function inner($arg) {
                        return 1;
                    }

                    /**
                     * @param mixed $arg
                     * @return ($arg is (Countable|array<mixed>) ? string : int)
                     */
                    function outer($arg) {
                        $r = inner($arg);
                        /** @psalm-check-type-exact $r = int|string */

                        return $r;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'wrapPreservesUnknownArrayValues' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (T is null ? array{} : (T is array ? T : array{T}))
                     */
                    function wrap($value): array {
                        if ($value === null) {
                            return [];
                        }
                        return is_array($value) ? $value : [$value];
                    }
                    /** @param array|callable|null $value */
                    function test($value): void {
                        $result = wrap($value);
                        /** @psalm-check-type-exact $result = array<array-key, mixed> */
                    }
                    PHP,
            ],
            'partiallyMatchingTemplateKeepsBothBranches' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param string|array<string> $value
                     * @return ($value is array ? array<string> : string)
                     */
                    function conditional($value) { return $value; }
                    /**
                     * @template T of string|array<string>
                     * @param T $value
                     */
                    function test($value): void {
                        $result = conditional($value);
                        /** @psalm-check-type-exact $result = array<array-key, string>|string */
                    }
                    PHP,
            ],
            'possiblyEmptyArrayConditionKeepsBool' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<mixed> $needles
                     * @return ($needles is array{} ? false : bool)
                     */
                    function contains(array $needles): bool { return (bool) $needles; }
                    /** @param array<mixed> $needles */
                    function test(array $needles): void {
                        $result = contains($needles);
                        /** @psalm-check-type-exact $result = bool */
                    }
                    PHP,
            ],
            'overlappingIterableConditional' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param iterable<mixed, mixed> $i
                     * @return ($i is list ? 'list' : 'iter')
                     */
                    function describe(iterable $i) {
                        return is_array($i) && array_is_list($i) ? 'list' : 'iter';
                    }
                    /** @return list<int>|iterable<mixed, mixed> */
                    function source(): iterable { return []; }
                    $value = describe(source());
                    PHP,
                'assertions' => ['$value===' => "'iter'|'list'"],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'incompatibleIterableConditional' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param iterable<string, string> $i
                     * @return ($i is list<int>|Traversable<int, int> ? 'yes' : 'no')
                     */
                    function describe(iterable $i) { return 'no'; }
                    /** @return iterable<string, string> */
                    function source(): iterable { return []; }
                    $value = describe(source());
                    PHP,
                'assertions' => ['$value===' => "'no'"],
            ],
            'iterableArgumentResolvesThroughTheArrayAndTraversableBranches' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param array<TKey, TValue>|Traversable<TKey, TValue>|scalar $input
                     * @return ($input is array<TKey, TValue> ? array<TKey, TValue> : ($input is Traversable<TKey, TValue> ? array<TKey, TValue> : array<int, mixed>))
                     */
                    function to_array(mixed $input): array { return []; }

                    /**
                     * @template K of array-key
                     * @template V
                     * @param iterable<K, V> $it
                     * @return array<K, V>
                     */
                    function f(iterable $it): array {
                        return to_array($it);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'iterableArgumentWhoseKeysCantBeArrayKeysIsOnlyTheEmptyArray' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $x
                     * @return (T is non-empty-array ? "ne" : "other")
                     */
                    function nonEmptyOr(mixed $x): string { throw new Exception(); }
                    /** @return iterable<object, string> */
                    function source(): iterable { return []; }
                    $value = nonEmptyOr(source());
                    PHP,
                'assertions' => ['$value===' => "'other'"],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'iterableArgumentOfAnArrayConditionalIsATraversableInTheElseBranch' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $x
                     * @return (T is array ? "array" : T)
                     */
                    function arrayOr(mixed $x): mixed { throw new Exception(); }
                    /** @return iterable<int, string> */
                    function source(): iterable { return []; }
                    $value = arrayOr(source());
                    PHP,
                'assertions' => ['$value===' => "'array'|Traversable<int, string>"],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overlapAlongsideFalseCandidate' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $i
                     * @return (T is list ? 'list' : 'iter')
                     */
                    function describe($i) { return is_array($i) && array_is_list($i) ? 'list' : 'iter'; }
                    /** @return string|iterable<mixed, mixed> */
                    function source() { return []; }
                    $value = describe(source());
                    PHP,
                'assertions' => ['$value===' => "'iter'|'list'"],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'overlapRefinesTemplateBranch' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $i
                     * @return (T is list ? T : null)
                     */
                    function describe($i) { return is_array($i) && array_is_list($i) ? $i : null; }
                    /** @return list<int>|iterable<mixed, mixed> */
                    function source() { return []; }
                    $value = describe(source());
                    PHP,
                'assertions' => ['$value===' => "list<int|mixed>|null"],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'templateElseBranchExcludesTheConditionFromItsBound' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of string|null
                     * @param T $s
                     * @return (T is null ? never : T)
                     */
                    function example(?string $s): string {
                        if ($s === null) {
                            throw new Exception();
                        }
                        return $s;
                    }
                    PHP,
            ],
            'paramConditionExcludesFalseFromTheTemplateOfTheParam' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is false ? never : T)
                     */
                    function orFail(mixed $value): mixed
                    {
                        if ($value === false) {
                            throw new RuntimeException('Failed');
                        }

                        return $value;
                    }

                    function firstLine(string $path): string
                    {
                        $file = orFail(fopen($path, 'r'));

                        return (string) fgets($file);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramConditionNarrowsTheTemplateOfTheParamInBothBranches' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is null ? never : T)
                     */
                    function notNull(mixed $value): mixed { throw new Exception(); }
                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is not null ? list<T> : null)
                     */
                    function wrap(mixed $value): ?array { throw new Exception(); }
                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is string ? array{T} : T)
                     */
                    function wrapString(mixed $value): mixed { throw new Exception(); }
                    /** @return int|string|false|null */
                    function source(): mixed { return 1; }

                    $not_null = notNull(source());
                    $wrap = wrap(source());
                    $wrap_string = wrapString(source());
                    PHP,
                'assertions' => [
                    '$not_null===' => 'false|int|string',
                    '$wrap===' => 'list<false|int|string>|null',
                    '$wrap_string===' => 'false|int|list{string}|null',
                ],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'paramConditionNarrowsAnArgumentWithTypeVariables' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is null ? never : T)
                     */
                    function notNull(mixed $value): mixed { throw new Exception(); }

                    /** @param list<ArrayObject<int, int>> $list */
                    function takesInts(array $list): void { echo count($list); }
                    takesInts(notNull(rand(0, 1) ? [new ArrayObject()] : null));
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedParamConditionsNarrowTheTemplateOfTheParam' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is null ? 1.5 : ($value is false ? never : T))
                     */
                    function f(mixed $value): mixed { throw new Exception(); }
                    /** @return int|string|false|null */
                    function source(): mixed { return 1; }

                    $result = f(source());
                    PHP,
                'assertions' => [
                    '$result===' => 'float(1.5)|int|string',
                ],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'paramConditionOnMethodNarrowsTheMethodTemplateOnly' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template TClass */
                    final class Box
                    {
                        /** @param TClass $held */
                        public function __construct(public mixed $held) {}

                        /**
                         * @template T
                         * @param T $value
                         * @return ($value is null ? never : T)
                         */
                        public function notNull(mixed $value): mixed { throw new Exception(); }

                        /**
                         * @template T
                         * @param T $value
                         * @return ($value is null ? never : T)
                         */
                        public static function staticNotNull(mixed $value): mixed { throw new Exception(); }

                        /**
                         * @param TClass $value
                         * @return ($value is null ? never : TClass)
                         */
                        public function held(mixed $value): mixed { throw new Exception(); }
                    }
                    /** @return int|string|false|null */
                    function source(): mixed { return 1; }

                    /** @var Box<int|string|false|null> $box */
                    $box = new Box(null);
                    $method = $box->notNull(source());
                    $static = Box::staticNotNull(source());
                    $held = $box->held(source());
                    PHP,
                'assertions' => [
                    '$method===' => 'false|int|string',
                    '$static===' => 'false|int|string',
                    '$held===' => 'false|int|null|string',
                ],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'conditionOnAClassTemplateKeepsAnotherTemplateOfTheClass' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @template U of T
                     */
                    abstract class Pair
                    {
                        /**
                         * @param T $first
                         * @param U $second
                         */
                        public function __construct(protected mixed $first, protected mixed $second) {}

                        /** @return (U is null ? never : T) */
                        abstract public function getFirst(): mixed;
                    }

                    /** @var Pair<int|null, int|null> $pair */
                    $first = $pair->getFirst();
                    PHP,
                'assertions' => ['$first===' => 'int|null'],
                'ignored_issues' => ['UndefinedGlobalVariable'],
                'php_version' => '8.0',
            ],
            'paramConditionKeepsTheTemplateTheObjectBinds' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template TItem */
                    abstract class Box
                    {
                        /** @var TItem */
                        public $item;

                        /**
                         * @template T
                         * @param T $value
                         * @psalm-if-this-is Box<T>
                         * @return ($value is null ? never : T)
                         */
                        abstract public function itemOr(mixed $value): mixed;
                    }

                    /** @param Box<int|null> $box */
                    function item(Box $box, ?int $value): mixed
                    {
                        $item = $box->itemOr($value);
                        /** @psalm-check-type-exact $item = int|null */;
                        return $item;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '8.0',
            ],
            'paramConditionKeepsTheTemplateAnotherArgumentBinds' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @param T $other
                     * @return ($value is null ? never : T)
                     */
                    function other(mixed $value, mixed $other): mixed { return $other; }
                    /**
                     * @template T
                     * @template U of T
                     * @param T $value
                     * @param U $other
                     * @return ($value is null ? never : T)
                     */
                    function bounded(mixed $value, mixed $other): mixed { return $other; }
                    /**
                     * @template T
                     * @param T $value
                     * @param array<T> $others
                     * @return ($value is null ? never : T)
                     */
                    function inArray(mixed $value, array $others = []): mixed { return $others[0] ?? $value; }
                    /** @return int|string|false|null */
                    function source(): mixed { return 1; }

                    /**
                     * @template T
                     * @param T $value
                     * @param ArrayObject<int, T> $others
                     * @return ($value is null ? never : T)
                     */
                    function inObject(mixed $value, ArrayObject $others): mixed { return $others[0] ?? $value; }
                    /**
                     * @template T
                     * @param T $value
                     * @param callable(): T $other
                     * @return ($value is null ? never : T)
                     */
                    function byCallable(mixed $value, callable $other): mixed { return $other(); }
                    /**
                     * @template T
                     * @param T $value
                     * @param T ...$rest
                     * @return ($value is null ? never : T)
                     */
                    function variadic(mixed $value, mixed ...$rest): mixed { return $rest[0] ?? $value; }
                    /**
                     * @template T
                     * @param T $value
                     * @param T $ref
                     * @return ($value is null ? never : T)
                     */
                    function byRef(mixed $value, mixed &$ref): mixed { return $ref; }
                    /**
                     * @template T
                     * @param T $value
                     * @param T $other
                     * @return ($value is null ? never : T)
                     */
                    function defaultNull(mixed $value, mixed $other = null): mixed { return $other; }
                    /**
                     * @template T
                     * @param T ...$values
                     * @return ($values is null ? never : T)
                     */
                    function oneOf(mixed ...$values): mixed { return $values[0]; }
                    /**
                     * @template T
                     * @template U of T
                     * @param T $value
                     * @param class-string<U> $class
                     * @return ($value is null ? never : T)
                     */
                    function byClass(mixed $value, string $class): mixed { throw new Exception(); }
                    class Base {}
                    final class Child extends Base {}
                    /** @var list<int|null> $list */
                    $list = [];
                    $spread = variadic(source(), ...$list);
                    $ref = source();
                    $by_ref = byRef(source(), $ref);
                    $one_of = oneOf(source(), 1.5);
                    $by_class = byClass(rand(0, 1) ? new Child() : null, Base::class);
                    $default_null = defaultNull(source());
                    /** @var callable $untyped */
                    $untyped = 'time';
                    $by_untyped_callable = byCallable(source(), $untyped);
                    $same = other(source(), source());
                    $null = other(source(), null);
                    $bounded = bounded(source(), null);
                    $in_array = inArray(source(), [source()]);
                    /** @var ArrayObject<int, int|string|false|null> $object */
                    $object = new ArrayObject();
                    $in_object = inObject(source(), $object);
                    $by_callable = byCallable(source(), static fn(): ?int => null);
                    PHP,
                'assertions' => [
                    '$same===' => 'false|int|null|string',
                    '$null===' => 'false|int|null|string',
                    '$bounded===' => 'false|int|null|string',
                    '$in_array===' => 'false|int|null|string',
                    '$in_object===' => 'false|int|null|string',
                    '$spread===' => 'false|int|null|string',
                    '$by_ref===' => 'false|int|null|string',
                    '$by_class===' => 'Base|null',
                    '$one_of===' => 'false|float(1.5)|int|null|string',
                    '$default_null===' => 'false|int|null|string',
                    '$by_untyped_callable===' => 'false|int|null|string',
                    '$by_callable===' => 'false|int|null|string',
                ],
                'ignored_issues' => ['LessSpecificReturnType', 'MixedArgumentTypeCoercion'],
                'php_version' => '8.0',
            ],
            'unknownTraversableConditionalKeepsBothBranches' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (T is iterable<int, int> ? 'yes' : 'no')
                     */
                    function describe($value) { throw new Exception(); }
                    /** @return Traversable */
                    function source(): Traversable { return new ArrayIterator([]); }
                    $value = describe(source());
                    PHP,
                'assertions' => ['$value===' => "'no'|'yes'"],
            ],
            'arrayOfIntsIsNoIterableOfFloatsInAConditional' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (T is iterable<string, float> ? 'yes' : 'no')
                     */
                    function describe($value) { throw new Exception(); }
                    /**
                     * @param array<string, int> $ints
                     * @param array<string, float> $floats
                     */
                    function f(array $ints, array $floats): void {
                        $of_ints = describe($ints);
                        /** @psalm-check-type-exact $of_ints = 'no' */;
                        $of_floats = describe($floats);
                        /** @psalm-check-type-exact $of_floats = 'yes' */;
                    }
                    PHP,
            ],
            'conditionalElsePreservesContainedIterableTemplate' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template X of iterable<int, mixed>
                     * @param X $values
                     * @return (X is array ? never : X)
                     */
                    function nonArray($values) {
                        if (is_array($values)) {
                            throw new InvalidArgumentException();
                        }
                        return $values;
                    }
                    /**
                     * @template T
                     * @param iterable<int, T> $values
                     * @return T|null
                     */
                    function firstValue(iterable $values) {
                        $result = nonArray($values);
                        foreach ($result as $value) {
                            /** @psalm-check-type-exact $value = T */
                            return $value;
                        }
                        return null;
                    }
                    PHP,
            ],
            'stringableUserConditional' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of array|string
                     * @param T $s
                     * @return (T is array<int, string> ? array<int, string> : string|false)
                     */
                    function convert(array|string $s) { return false; }
                    function test(Throwable $e): void {
                        $r = convert($e);
                        /** @psalm-check-type-exact $r = false|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.2',
            ],
            'stringableNestedUserConditional' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of array|string
                     * @param T $s
                     * @return (T is array ? (T is array<int, string> ? array<int, string> : array<array-key, mixed>) : string|false)
                     */
                    function convert(array|string $s) { return false; }
                    function test(Throwable $e): void {
                        $r = convert($e);
                        /** @psalm-check-type-exact $r = false|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.2',
            ],
            'stringableElementsDoNotConvertOuterArray' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of string|array<string>
                     * @param T $value
                     * @return (T is array ? 'array' : 'string')
                     */
                    function describe($value) { return is_array($value) ? 'array' : 'string'; }
                    $r = describe([new Exception()]);
                    /** @psalm-check-type-exact $r = 'array' */
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.2',
            ],
            'stringableElementsInGenericArray' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of string|array<string>
                     * @param T $value
                     * @return (T is array ? 'array' : 'string')
                     */
                    function describe($value) { return is_array($value) ? 'array' : 'string'; }
                    /** @param array<Throwable> $items */
                    function test(array $items): void {
                        $r = describe($items);
                        /** @psalm-check-type-exact $r = 'array' */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.2',
            ],
            'stringableObjectAndArrayKeepBothBranches' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of string|array<string>
                     * @param T $value
                     * @return (T is array ? 'array' : 'string')
                     */
                    function describe($value) { return is_array($value) ? 'array' : 'string'; }
                    /** @param Throwable|array<Throwable> $items */
                    function test($items): void {
                        $r = describe($items);
                        /** @psalm-check-type-exact $r = 'array'|'string' */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.2',
            ],
            'stringableAcceptedAsObjectKeepsObjectBranch' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of string|Throwable
                     * @param T $value
                     * @return (T is object ? 'object' : 'string')
                     */
                    function describe($value) { return is_object($value) ? 'object' : 'string'; }
                    $r = describe(new Exception());
                    /** @psalm-check-type-exact $r = 'object' */
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'owningSideAssertionPreservesManyToManyConditionalReturn' => [
                'code' => <<<'PHP'
                    <?php
                    abstract class Association {
                        /**
                         * @psalm-assert-if-true Owning $this
                         * @psalm-assert-if-false Inverse $this
                         */
                        public function isOwning(): bool {
                            return $this instanceof Owning;
                        }
                    }
                    interface Many {}
                    abstract class Owning extends Association {}
                    abstract class Inverse extends Association {}
                    final class InverseMany extends Inverse implements Many {}
                    final class OwningMany extends Owning implements Many {
                        public string $joinTable = '';
                        public string $joinTableColumns = '';
                    }
                    final class Other extends Owning {}

                    final class Factory {
                        /**
                         * @template A of Association
                         * @param A $mapping
                         * @return (A is Many ? OwningMany : Other)
                         */
                        public function getOwningSide(Association $mapping): Owning {
                            if ($mapping instanceof Many) {
                                return new OwningMany();
                            }
                            return new Other();
                        }
                    }

                    function acceptMany(Many $mapping): void {}

                    /** @param Association&Many $mapping */
                    function test(Factory $factory, Association $mapping): string {
                        if (!$mapping->isOwning()) {
                            acceptMany($mapping);
                            return '';
                        }
                        /** @psalm-check-type-exact $mapping = Owning&Many */
                        $owning = $factory->getOwningSide($mapping);
                        /** @psalm-check-type-exact $owning = OwningMany */
                        return $owning->joinTable . $owning->joinTableColumns;
                    }
                    PHP,
            ],
            'stringableMethodWithConditionalReturn' => [
                'code' => <<<'PHP'
                    <?php
                    final class Converter {
                        /**
                         * @template T of array|string
                         * @param T $value
                         * @return (T is array ? array : false|string)
                         */
                        public function convert(array|string $value): array|false|string {
                            return $value;
                        }
                    }
                    function test(Converter $converter, Throwable $error): void {
                        $value = $converter->convert($error);
                        /** @psalm-check-type-exact $value = false|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast', 'LessSpecificReturnType'],
                'php_version' => '8.2',
            ],
            'stringableOrdinaryGenericReturnKeepsExistingInference' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of array|string
                     * @param T $value
                     * @return T
                     */
                    function identity(array|string $value): array|string {
                        return $value;
                    }
                    function test(Throwable $error): void {
                        $value = identity($error);
                        /** @psalm-check-type-exact $value = array<array-key, mixed>|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.2',
            ],
            'stringableTemplateUsedOnlyInNestedConditional' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of array|string
                     * @template U of bool
                     * @param T $value
                     * @param U $keep
                     * @return (U is true ? (T is array ? array : string) : null)
                     */
                    function choose(array|string $value, bool $keep): array|string|null {
                        return $keep ? $value : null;
                    }
                    function test(Throwable $error): void {
                        $value = choose($error, true);
                        /** @psalm-check-type-exact $value = string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.2',
            ],
            'stringableUnrelatedTemplateKeepsExistingInference' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of array|string
                     * @template U of bool
                     * @param T $value
                     * @param U $keep
                     * @return (U is true ? T : null)
                     */
                    function choose(array|string $value, bool $keep): array|string|null {
                        return $keep ? $value : null;
                    }
                    function test(Throwable $error): void {
                        $value = choose($error, true);
                        /** @psalm-check-type-exact $value = array<array-key, mixed>|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.2',
            ],
            'nonEmptyConditionOnATemplatedListKeepsItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template TList of list
                     * @param TList $list
                     * @return (TList is non-empty-list ? non-empty-list<value-of<TList>> : list<value-of<TList>>)
                     */
                    function listValues(array $list): array {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param list<T> $list
                     * @return T
                     */
                    function first(array $list): mixed {
                        $values = listValues($list);

                        return $values[0] ?? throw new RuntimeException();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'listConditionOnATemplatedArrayKeepsItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template TArray of array
                     * @param TArray $array
                     * @return (TArray is list ? list<value-of<TArray>> : array<value-of<TArray>>)
                     */
                    function sameValues(array $array): array {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param array<int, T> $array
                     * @return T
                     */
                    function first(array $array): mixed {
                        foreach (sameValues($array) as $value) {
                            return $value;
                        }

                        throw new RuntimeException();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullCheckOfAnUnboundedTemplateReadByTheConditionalReturnType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is null ? never : T)
                     */
                    function notNull(mixed $value): mixed {
                        if ($value === null) {
                            throw new RuntimeException();
                        }

                        return $value;
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is null ? int : T)
                     */
                    function orZero(mixed $value): mixed {
                        if (is_null($value)) {
                            return 0;
                        }

                        return $value;
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is null ? int : T)
                     */
                    function coalesceOrZero(mixed $value): mixed {
                        return $value ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullCheckOfAnUnboundedTemplatePreservesTemplateBound' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return ($value is null ? T : int)
                     */
                    function f(mixed $value): mixed {
                        if ($value === null) {
                            return $value;
                        }

                        return 0;
                    }

                    /**
                     * @template T
                     * @template U of T
                     * @param U $value
                     * @return ($value is null ? T : int)
                     */
                    function nested(mixed $value): mixed {
                        if ($value === null) {
                            return $value;
                        }

                        return 0;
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
            'classTemplateBoundedByStringConditionalOnNonFinalStringableClass' => [
                'code' => '<?php
                    class Mdl implements Stringable {
                        public function __toString(): string {
                            return "";
                        }
                    }

                    function sink(int $_a): void {}

                    /**
                     * @template T of string
                     * @template U of object
                     */
                    class Pg {
                        /** @return (T is Mdl ? list<T> : array<T>) */
                        public function strings(): array {
                            return [];
                        }

                        /** @return (U is Mdl ? list<U> : array<U>) */
                        public function objects(): array {
                            return [];
                        }

                        public function run(): void {
                            $a = [$this->strings(), $this->objects()];
                            sink($a);
                        }
                    }',
                // only the object bound still intersects with the class
                'error_message' => 'Argument 1 of sink expects int, but list{array<array-key, T:Pg as string>,'
                    . ' array<array-key, (U:Pg as object)&Mdl|(U:Pg as object)>} provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'wrongReturnForConditionalReturnTypeOnATemplateOfTheInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface I {
                        /** @return (T is string ? T : false) */
                        public function get();
                    }

                    /** @implements I<int> */
                    final class A implements I {
                        public function get() {
                            return 5;
                        }
                    }',
                'error_message' => 'The declared return type \'false\' for A::get is incorrect, got \'5',
            ],
            'wrongReturnForNullableConditionalReturnTypeOnATemplateOfTheInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface I {
                        /** @return (T is string ? T : null) */
                        public function get();
                    }

                    /** @implements I<int> */
                    final class A implements I {
                        public function get() {
                            return 5;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'conditionalOnAParamInAnInlineVarNeedsTheReturnTypeToDependOnIt' => [
                'code' => '<?php
                    /** @param (callable(): int)|null $f */
                    function pick(?callable $f = null): void {
                        /** @var ($f is null ? string : int) $result */
                        $result = 1;
                    }',
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'implementedConditionalReturnTypeWithABranchOutsideTheInheritedOneIsReported' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /**
                         * @template TA
                         * @param (callable(): TA)|null $a
                         * @return ($a is null ? T : TA)
                         */
                        public function get(?callable $a = null): mixed;
                    }

                    /** @implements Box<int> */
                    final class IntBox implements Box {
                        /**
                         * @template TA
                         * @param (callable(): TA)|null $a
                         * @return ($a is null ? string : TA)
                         */
                        #[\Override]
                        public function get(?callable $a = null): mixed {
                            return $a === null ? "x" : $a();
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:36',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'inlineVarConditionalWithABranchOutsideTheParamTypeIsReported' => [
                'code' => '<?php
                    /**
                     * @param (callable(): int)|null $f
                     * @return ($f is null ? string : int)
                     */
                    function concrete(?callable $f = null): string|int {
                        /** @var ($f is null ? string : int) $r */
                        $r = $f === null ? "" : 1;
                        takeInt($r);
                        return $r;
                    }

                    function takeInt(int $i): void {}',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateTheConditionIsOnIsWithinTheConditionalTypeInTheIfBranch' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     */
                    interface Enumerable {
                        /**
                         * @template TNewKey of array-key|\UnitEnum
                         * @param callable(): TNewKey $keyBy
                         * @return static<(TNewKey is \UnitEnum ? TNewKey : array-key)>
                         */
                        public function keyBy(callable $keyBy);
                    }',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'thisAsTheSubjectOfAConditionalReturnTypeIsReported' => [
                'code' => '<?php
                    final class Box {
                        /** @return ($this is int ? string : bool) */
                        public function get(): string|bool {
                            return true;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - $this cannot be used in a conditional type in docblock for Box::get',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'thisAfterIsInAConditionalReturnTypeIsReported' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return (T is $this ? string : bool) */
                        public function get(): string|bool {
                            return true;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - $this cannot be used in a conditional type in docblock for Box::get',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullableThisAfterIsInAConditionalReturnTypeIsReported' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return (T is ?$this ? string : bool) */
                        public function get(): string|bool {
                            return true;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - $this cannot be used in a conditional type in docblock for Box::get',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeWithoutIsTypeIsReportedInsteadOfCrashing' => [
                'code' => '<?php
                    /**
                     * @param ?int $key
                     * @return ($key is ? int : string)
                     */
                    function f(?int $key = null) {
                        return $key === null ? "a" : $key;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'elseBranchOfANonEmptyMixedConditionalKeepsAPossiblyFalsyTypeInTheBound' => [
                'code' => '<?php
                    /** @template TValue of false */
                    interface Box {}

                    interface Make {
                        /**
                         * @template T of string|false
                         * @param T $t
                         * @return Box<(T is non-empty-mixed ? false : T)>
                         */
                        public function toBox($t);
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'nullOfABranchOfAConditionalPropertyTypeIsPossiblyNull' => [
                'code' => '<?php
                    /** @template I of bool */
                    final class Box {
                        /** @var (I is true ? null : string) */
                        public ?string $p = null;

                        public function len(): int {
                            return strlen($this->p);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'callOnTheNullBranchOfAConditionalPropertyTypeInItsClassIsPossiblyNull' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): string {
                            return "a";
                        }
                    }

                    /** @template I of bool */
                    final class Box {
                        /** @var (I is true ? null : Foo) */
                        public ?Foo $o = null;

                        public function unguarded(): string {
                            return $this->o->m();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'callOnTheNullBranchOfAConditionalStaticPropertyTypeIsPossiblyNull' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): string {
                            return "a";
                        }
                    }

                    /** @template I of bool */
                    final class St {
                        /** @var (I is true ? null : Foo) */
                        public static ?Foo $st = null;
                    }

                    function unguarded(): string {
                        return St::$st->m();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'callOnTheNullBranchOfAConditionalPromotedPropertyTypeInItsClassIsPossiblyNull' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): string {
                            return "a";
                        }
                    }

                    /** @template I of bool */
                    final class Promoted {
                        /** @param (I is true ? null : Foo) $o */
                        public function __construct(public ?Foo $o = null) {}

                        public function unguarded(): string {
                            return $this->o->m();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseOfABranchOfAConditionalPropertyTypeIsPossiblyFalse' => [
                'code' => '<?php
                    /** @template I of bool */
                    final class Box {
                        /** @var (I is true ? false : string) */
                        public string|false $p = false;

                        public function len(): int {
                            return strlen($this->p);
                        }
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnTypeWithANonEmptyMixedBranchDoesNotTakeNull' => [
                'code' => '<?php
                    /**
                     * @param string|null $k
                     * @return ($k is null ? int : non-empty-mixed)
                     */
                    function conditional($k = null) {
                        return $k === null ? 1 : null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'conditionalReturnTypeWithAMixedBranchDoesNotTakeNullForANativeInt' => [
                'code' => '<?php
                    /**
                     * @return ($k is null ? int : mixed)
                     */
                    function conditional(?string $k): int {
                        return $k === null ? 1 : null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'conditionalReturnTypeWithAMixedBranchOfATraitMethodDoesNotTakeNullForANativeInt' => [
                'code' => '<?php
                    trait T {
                        /**
                         * @return ($k is null ? int : mixed)
                         */
                        public function get(?string $k): int {
                            return $k === null ? 1 : null;
                        }
                    }

                    final class A {
                        use T;
                    }',
                'error_message' => 'InvalidNullableReturnType',
            ],
            'conditionalReturnTypeWithAMixedBranchDoesNotTakeAStringForANativeInt' => [
                'code' => '<?php
                    declare(strict_types=1);
                    final class Config {
                        /**
                         * @return ($k is null ? int : mixed)
                         */
                        public static function get(?string $k): int {
                            return $k === null ? 1 : "a";
                        }
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement',
            ],
            'returnOfTheElseBranchWhereTheParamTakesTheIfBranchIsReported' => [
                'code' => '<?php
                    /**
                     * @return ($absolute is true ? int<0, max> : int)
                     */
                    function get(int $value, bool $absolute): int {
                        if ($absolute) {
                            return $value;
                        }

                        return $value;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36',
            ],
            'returnOfTheElseBranchWhereTheParamOnlyNamesAnOffsetWrittenIntoIsReported' => [
                'code' => '<?php
                    final class Counter {
                        /** @var array<int, int> */
                        public static array $calls = [];

                        /**
                         * @return ($absolute is true ? int<0, max> : int)
                         */
                        public static function get(int $value, bool $absolute): int {
                            self::$calls[(int) $absolute] = 1;

                            if ($absolute) {
                                return $value;
                            }

                            return $value;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40',
            ],
            'returnOfTheWrongBranchOfANestedConditionalIsReported' => [
                'code' => '<?php
                    /**
                     * @return ($a is true ? ($b is true ? 1 : 2) : 3)
                     */
                    function nested(bool $a, bool $b): int {
                        if ($a) {
                            if ($b) {
                                return 2;
                            }

                            return 2;
                        }

                        return 3;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:40',
            ],
            'returnOfNullWhereACheckLeftTheParamNonNullIsReported' => [
                'code' => '<?php
                    /**
                     * @return ($s is null ? null : string)
                     */
                    function trimOrNull(?string $s): ?string {
                        if ($s === null || $s === "") {
                            return $s;
                        }

                        return null;
                    }',
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'assertionOfAConditionalReturnTypeOfVoidOrNeverThatCannotHoldIsReported' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @return ($value is int ? void : never)
                     */
                    function assertInt($value): void {
                        if (!is_int($value)) {
                            throw new Exception();
                        }
                    }

                    function f(string $s): void {
                        assertInt($s);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25 - Type string for $s is never int',
            ],
            'conditionalOfAnImplementationOnPartOfTheGuidesValuesIsComparedByBothBranches' => [
                'code' => '<?php
                    interface Narrow {
                        /** @return int */
                        public function f(string $s): int|string;
                    }

                    final class NarrowImpl implements Narrow {
                        /** @return ($s is "x" ? int : string) */
                        #[Override]
                        public function f(string $s): int|string {
                            return $s === "x" ? 1 : "a";
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'implementedMethodWithAConditionalReturnTypeOutsideTheInterfaces' => [
                'code' => '<?php
                    interface Box {
                        /**
                         * @param int|null $f
                         * @return ($f is null ? string : int)
                         */
                        public function map(?int $f = null): mixed;
                    }

                    final class Wrong implements Box {
                        /**
                         * @param int|null $f
                         * @return ($f is null ? array : int)
                         */
                        public function map(?int $f = null): mixed {
                            return $f ?? [];
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typedClosureParamOfCallableOfStaticKeepsItsDeclaredType' => [
                'code' => '<?php
                    class Base {
                        /** @param callable(static): mixed $callback */
                        public function each(callable $callback): void {
                            $callback($this);
                        }

                        public function run(Base $other): void {
                            $other->each(function (Base $x): static {
                                return $x;
                            });
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'callableTakingTheOtherBranchOfAConditionalOnAClassTemplateIsInvalid' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /** @template TAccessor of string */
                    final class Relation {
                        /** @param callable((TAccessor is "pivot" ? Pivot : Model)): void $callback */
                        public function each(callable $callback): void {}
                    }

                    function takesPivot(Pivot $_p): void {}

                    /** @param Relation<"membership"> $r */
                    function run(Relation $r): void {
                        $r->each(takesPivot(...));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureTakingOneBranchOfAConditionalOnAContravariantReceiverTemplateIsInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @template T of string */
                    final class C {
                        /**
                         * @param T $next
                         * @param callable((T is "x" ? A : B)): void $f
                         */
                        public function each(string $next, callable $f): void {}
                    }

                    /** @param C<contravariant "x"> $c */
                    function run(C $c): void {
                        $c->each("x", function (A $_a): void {});
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'closureTakingOneBranchOfAConditionalOnAReceiverTemplateAnArgumentBindsDeeperIsInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @template V */
                    class Box {}

                    /** @extends Box<"x"> */
                    final class XBox extends Box {}

                    /** @template T of string */
                    final class C {
                        /**
                         * @param Box<T> $x
                         * @param callable((T is "x" ? A : B)): void $f
                         */
                        public function each(Box $x, callable $f): void {}
                    }

                    /** @param C<string> $c */
                    function run(C $c): void {
                        $c->each(new XBox(), function (A $_a): void {});
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'callableTakingOneBranchOfAConditionalOnATemplateALaterArgumentWidensIsInvalid' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /**
                     * @template T of string
                     * @param T $t
                     * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                     * @param T $t2
                     */
                    function both(string $t, callable $callback, string $t2): void {}

                    function takesPivot(Pivot $_p): void {}

                    both("pivot", takesPivot(...), "other");',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureTakingOneBranchOfAConditionalOnATemplateTheBranchOfAnotherBindsIsInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T of string
                     * @template U of bool
                     * @param T $x
                     * @param U $yes
                     * @param callable((T is "x" ? A : B)): void $f
                     * @param callable((U is true ? (callable(T): void) : int)): void $g
                     */
                    function apply(string $x, bool $yes, callable $f, callable $g): void {}

                    /** @param callable("y"): void $_h */
                    function consume(callable $_h): void {}

                    apply("x", true, function (A $_a): void {}, consume(...));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureTakingATypeOtherThanTheTemplateOfTheBranchAConditionalTakesIsInvalid' => [
                'code' => '<?php
                    final class Model {}

                    /**
                     * @template T of string
                     * @template TOther
                     * @param T $t
                     * @param TOther $other
                     * @param callable((T is "pivot" ? TOther : Model)): void $callback
                     */
                    function eachOther(string $t, $other, callable $callback): void {}

                    eachOther("pivot", "str", function (int $_i): void {});',
                'error_message' => 'InvalidScalarArgument',
            ],
            'closureTakingOneBranchOfAConditionalWhoseConditionNamesATemplateIsInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class X {}
                    final class Y {}

                    /**
                     * @template T of class-string
                     * @template U of object
                     * @param T $x
                     * @param U $y
                     * @param callable((T is class-string<U> ? A : B)): void $cb
                     */
                    function test(string $x, object $y, callable $cb): void {}

                    test(X::class, new Y(), function (A $_a): void {});',
                'error_message' => 'InvalidArgument',
            ],
            'namedClosureForAVariadicTakingATypeOtherThanTheTemplateOfTheBranchAConditionalTakesIsInvalid' => [
                'code' => '<?php
                    final class Model {}

                    /**
                     * @template T of string
                     * @template TOther
                     * @param T $t
                     * @param TOther $other
                     * @param callable((T is "pivot" ? TOther : Model)): void ...$callbacks
                     */
                    function eachOther(string $t, $other, callable ...$callbacks): void {}

                    eachOther("pivot", "str", named: function (int $_i): void {});',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureNarrowerThanAMixedBranchOfAConditionalIsCoercedFromIt' => [
                'code' => '<?php
                    final class Pivot {}

                    /**
                     * @template T of string
                     * @param T $t
                     * @param callable((T is "pivot" ? Pivot : mixed)): void $callback
                     */
                    function eachMixed(string $t, callable $callback): void {}

                    eachMixed("other", function (Pivot $_p): void {});',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'closureTakingOneBranchOfAConditionalOnATemplateADefaultWidensIsInvalid' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    final class Relation {
                        /**
                         * @template T of string
                         * @param T $t
                         * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                         * @param T $other
                         */
                        public function each(string $t, callable $callback, string $other = "pivot"): void {}
                    }

                    function run(Relation $r): void {
                        $r->each("other", function (Model $_m): void {});
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'callableTakingOneBranchOfAConditionalOnATemplateAnUnpackedArgumentWidensIsInvalid' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /**
                     * @template T of string
                     * @param T $t
                     * @param callable((T is "pivot" ? Pivot : Model)): void $callback
                     * @param T $last
                     */
                    function unpacked(string $t, callable $callback, int $n, string $last): void {}

                    function takesPivot(Pivot $_p): void {}

                    unpacked("pivot", takesPivot(...), ...[0, "other"]);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableForAConditionalOnATemplateNoArgumentBindsIsCheckedAgainstBothBranches' => [
                'code' => '<?php
                    final class Model {}
                    final class Pivot {}

                    /** @template T of "pivot" */
                    final class Uninferred {
                        /**
                         * @param callable((T is "pivot" ? Pivot : Model)): void $first
                         * @param callable((T is "pivot" ? Pivot : Model)): void $second
                         */
                        public function __construct(callable $first, callable $second) {}
                    }

                    function takesPivot(Pivot $_p): void {}

                    new Uninferred(function ($_a): void {}, takesPivot(...));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureParamHoldingAConditionalOnAClassTemplateTakesOnlyTheBranchOfTheReceiver' => [
                'code' => '<?php
                    class Model {}
                    final class Pivot {
                        public function save(): void {}
                    }

                    /** @template-covariant T */
                    final class Coll {
                        /** @return T */
                        public function first(): object {
                            throw new RuntimeException();
                        }
                    }

                    /** @template TAccessor of string */
                    final class Relation {
                        /**
                         * @param callable(Coll<(TAccessor is "pivot" ? Model&object{pivot: Pivot} : Model&object{pivot: null})>): void $callback
                         */
                        public function chunk(callable $callback): void {}
                    }

                    /** @param Relation<"membership"> $members */
                    function run(Relation $members): void {
                        $members->chunk(function (Coll $c): void {
                            $c->first()->pivot->save();
                        });
                    }',
                'error_message' => 'NullReference - src',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureTakingOneBranchOfAConditionalOnATemplateAnInheritedConstructorFixesIsInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @template T of string */
                    abstract class C {
                        /**
                         * @param T $x
                         * @param callable((T is "x" ? A : B)): void $f
                         */
                        public function __construct(string $x, callable $f) {}
                    }

                    /** @extends C<string> */
                    final class D extends C {}

                    new D("x", function (A $_a): void {});',
                'error_message' => 'InvalidArgument',
            ],
            'typedClosureParamOfCallableOfListOfStaticKeepsTheStaticOfTheClosure' => [
                'code' => '<?php
                    class Base {
                        /** @param callable(list<static>): mixed $callback */
                        public function each(callable $callback): void {}

                        public function run(Base $other): void {
                            $other->each(function (array $items): static {
                                return $items[0];
                            });
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'typedClosureParamOfCallableOfListOfStaticReportsMethodsOfTheCalledClass' => [
                'code' => '<?php
                    class Source {
                        /** @param callable(list<static>): mixed $callback */
                        public function visit(callable $callback): void {}
                    }

                    final class Caller {
                        public function run(Source $source): void {
                            $source->visit(function (array $items): void {
                                $items[0]->missing();
                            });
                        }
                    }',
                'error_message' => 'Method Source::missing does not exist',
            ],
            'untypedClosureParamOfCallableOfStaticInTraitIsNotSharedWithOtherUsers' => [
                'code' => '<?php
                    trait Filters {
                        public function run(): void {
                            $this->where(function ($query): void {
                                $query->extra();
                            });
                        }
                    }

                    final class EloquentBuilder {
                        use Filters;

                        /**
                         * @param (Closure(static): mixed)|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }

                        public function extra(): void {}
                    }

                    final class QueryBuilder {
                        use Filters;

                        /**
                         * @param Closure|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }
                    }',
                'error_message' => 'MixedMethodCall',
                'error_levels' => ['InvalidArgument', 'MissingClosureParamType'],
            ],
            'untypedClosureParamOfCallableOfStaticInTraitResolvesStaticPerUser' => [
                'code' => '<?php
                    trait Filters {
                        public function run(): void {
                            $this->where(function ($query): void {
                                $query->extra();
                            });
                        }
                    }

                    final class EloquentBuilder {
                        use Filters;

                        /**
                         * @param (Closure(static): mixed)|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }

                        public function extra(): void {}
                    }

                    final class QueryBuilder {
                        use Filters;

                        /**
                         * @param (Closure(static): mixed)|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }
                    }',
                'error_message' => 'Method QueryBuilder::extra does not exist',
                'error_levels' => ['InvalidArgument'],
            ],
            'conditionalElseBranchTemplateIsStillCheckedAgainstTheRestOfItsBound' => [
                'code' => '<?php
                    /** @template T of int */
                    final class IntBox {}

                    /**
                     * @template T of int|string|float
                     * @param T $value
                     * @return (T is float ? string : IntBox<T>)
                     */
                    function box($value): string|IntBox {
                        throw new RuntimeException();
                    }',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionTypeOfADocblockOnlyConditionalReturnIsChecked' => [
                'code' => '<?php
                    /**
                     * @param int|float $n
                     * @return ($n is MissInf ? \'a\' : string)
                     */
                    function docOnly($n) {
                        return \'a\';
                    }',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionTypeOfAConditionalReturnWithANativeReturnTypeIsChecked' => [
                'code' => '<?php
                    /**
                     * @return ($n is MissInf ? \'a\' : string)
                     */
                    function withSig(int|float $n): string {
                        return \'a\';
                    }',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodArgumentOfAParamTheConditionalReturnTypeReadsIsChecked' => [
                'code' => '<?php
                    /** @template T */
                    final class ObjectType {}

                    final class Type {
                        /**
                         * @template T of object
                         * @param class-string<T>|null $className
                         * @return ($className is class-string ? ObjectType<T> : null)
                         */
                        public function object(?string $className = null): ?ObjectType {
                            throw new RuntimeException();
                        }
                    }

                    /** @param array-key $key */
                    function f($key, Type $t): void {
                        $t->object($key);
                    }',
                'error_message' => 'Argument 1 of Type::object expects class-string|null, but parent type array-key'
                    . ' provided',
            ],
            'staticMethodArgumentOfAParamTheConditionalReturnTypeReadsIsChecked' => [
                'code' => '<?php
                    /** @template T */
                    final class ObjectType {}

                    final class Type {
                        /**
                         * @template T of object
                         * @param class-string<T>|null $className
                         * @return ($className is class-string ? ObjectType<T> : null)
                         */
                        public static function object(?string $className = null): ?ObjectType {
                            throw new RuntimeException();
                        }
                    }

                    /** @param array-key $key */
                    function f($key): void {
                        Type::object($key);
                    }',
                'error_message' => 'Argument 1 of Type::object expects class-string|null, but parent type array-key'
                    . ' provided',
            ],
            'untemplatedMethodArgumentOfAParamTheConditionalReturnTypeReadsIsChecked' => [
                'code' => '<?php
                    final class S {
                        /**
                         * @param string $s
                         * @return ($s is "" ? "" : non-empty-string)
                         */
                        public static function ucfirst(string $s): string {
                            return ucfirst($s);
                        }
                    }

                    /** @param array-key $key */
                    function f($key): string {
                        return S::ucfirst($key);
                    }',
                'error_message' => 'Argument 1 of S::ucfirst expects string, but parent type array-key provided',
            ],
            'methodArgumentOfAParamTheConditionalReturnTypeReadsIsComparedWithTheWholeParamType' => [
                'code' => '<?php
                    /** @template T */
                    final class ObjectType {}

                    final class Type {
                        /**
                         * @template T of object
                         * @param class-string<T>|null $className
                         * @return ($className is class-string ? ObjectType<T> : null)
                         */
                        public function object(?string $className = null): ?ObjectType {
                            throw new RuntimeException();
                        }
                    }

                    function f(string $s, Type $t): void {
                        $t->object($s);
                    }',
                'error_message' => 'Argument 1 of Type::object expects class-string|null, but parent type string'
                    . ' provided',
            ],
            'conditionalElseBranchKeepsABoundMemberContainedOnlyByAStringCast' => [
                'code' => '<?php
                    /** @template T of int */
                    final class IntBox {}

                    /**
                     * @template T of Stringable|int
                     * @param T $value
                     * @return (T is string ? string : IntBox<T>)
                     */
                    function box($value): string|IntBox {
                        throw new RuntimeException();
                    }',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionalElseBranchKeepsAnIntBoundMemberOfAFloatCondition' => [
                'code' => '<?php
                    /** @template T of string */
                    final class StrBox {}

                    /**
                     * @template T of int|string
                     * @param T $value
                     * @return (T is float ? string : StrBox<T>)
                     */
                    function box2($value): string|StrBox {
                        throw new RuntimeException();
                    }',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionalElseBranchTemplateKeepsItsBound' => [
                'code' => '<?php
                    interface Animal {}

                    /** @template TModel of Animal */
                    final class Zoo
                    {
                        /**
                         * @template TVal
                         * @param callable(): TVal $cb
                         * @return (TVal is Animal ? string : self<TVal>)
                         */
                        public function map(callable $cb): mixed {
                            throw new RuntimeException();
                        }
                    }',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'subclassOfABranchDoesNotFitAnInvariantConditionalTypeArgument' => [
                'code' => '<?php
                    class Foo {}
                    class Bar extends Foo {}

                    /** @template T */
                    interface Box {}

                    /**
                     * @param Box<Bar> $box
                     * @return Box<($key is null ? Foo : int)>
                     */
                    function choose(Box $box, ?int $key = null): Box {
                        return $box;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
                'error_levels' => ['InvalidReturnType'],
            ],
            'conditionalReturnTypeOnClosureMayTakeAnObjectBoundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param A|(Closure(): B) $v
                     * @return ($v is Closure ? B : A)
                     * @psalm-pure
                     */
                    function pick($v) {
                        return $v;
                    }

                    /**
                     * @template T of object
                     * @param T $t
                     * @return T
                     */
                    function mayBeAClosure(object $t): object {
                        return pick($t);
                    }',
                'error_message' => 'MixedReturnStatement',
            ],
            'nullCheckOfAnIntTemplateReadByTheConditionalReturnType' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $value
                     * @return ($value is null ? never : T)
                     */
                    function notNull(int $value): int {
                        if ($value === null) {
                            throw new RuntimeException();
                        }

                        return $value;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
        ];
    }
}
