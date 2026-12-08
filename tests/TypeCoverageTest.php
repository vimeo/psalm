<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;

use function getcwd;

use const DIRECTORY_SEPARATOR;

final class TypeCoverageTest extends TestCase
{
    /**
     * Calls Psalm builds and analyzes to learn a return type or taints of the user's code
     * don't count in the type coverage, so it's the same whether taint analysis runs or not.
     *
     * @param int $expected_mixed the mixed expressions the code writes itself
     * @param bool $in_project_dirs whether the file is one of the project's, as the analysis of the code needs it
     */
    #[DataProvider('providerSyntheticAnalysisIsNotCounted')]
    public function testSyntheticAnalysisIsNotCounted(
        string $code,
        int $expected_mixed = 0,
        bool $in_project_dirs = false,
    ): void {
        $with_taints = $this->getMixedCounts($code, true, in_project_dirs: $in_project_dirs);
        $without_taints = $this->getMixedCounts($code, false, in_project_dirs: $in_project_dirs);

        $this->assertSame($without_taints, $with_taints);
        $this->assertSame($expected_mixed, $without_taints[0]);
    }

    /**
     * Counts don't depend on which of two equivalent ways the code is written in.
     */
    #[DataProvider('providerSameCounts')]
    #[DataProvider('providerOneVerdictPerExpression')]
    #[DataProvider('providerOneVerdictPerArgument')]
    public function testSameCounts(string $code, string $equivalent_code, string $php_version = '8.1'): void
    {
        $this->assertSame(
            $this->getMixedCounts($equivalent_code, false, $php_version),
            $this->getMixedCounts($code, false, $php_version),
        );
    }

    /**
     * @param array{int, int} $expected_counts the mixed and the non-mixed expressions
     */
    #[DataProvider('providerSpreadCounts')]
    public function testSpreadCounts(string $code, array $expected_counts): void
    {
        $this->assertSame($expected_counts, $this->getMixedCounts($code, false));
    }

    /**
     * Code with one mixed expression of its own (`$_x = $m`), so that resetting the counts wholesale doesn't pass
     *
     * @psalm-pure
     */
    private static function snippet(
        string $params,
        string $body,
        string $declarations = '',
        string $param_docs = '',
    ): string {
        return '<?php ' . $declarations . '
            /**
             * @psalm-suppress MixedAssignment
             * @psalm-suppress MixedOperand
             * @psalm-suppress MixedArgument
             * @psalm-suppress UndefinedMagicPropertyFetch
             * @psalm-suppress UndefinedMagicPropertyAssignment
             * @psalm-suppress UndefinedThisPropertyFetch
             * ' . $param_docs . '
             * @param mixed $m
             */
            function f(' . $params . '$m): void { $_x = $m; ' . $body . ' }';
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: string}>
     * @psalm-pure
     */
    public static function providerSameCounts(): array
    {
        $array_object = '@param ArrayObject<int, int> $a';
        $invokable = 'final class I { /** @param mixed $v */ public function __invoke($v): int { return 1; } }';
        $magic_get = 'final class A { public function __get(string $n): int { return 1; } }';
        $magic_set = 'final class A { public function __set(string $n, int $v): void {} }';
        $property_set = 'final class A { public int $p = 1; }';
        $property = 'final class A {
            public int $p = 1;
            public function g(string $n): int { return 1; }
        }';

        return [
            'doWhileFalseAsItsBody' => [
                self::snippet('', 'do { $_y = $m + 1; } while (false);'),
                self::snippet('', '$_y = $m + 1;'),
            ],
            'byReferenceClosureUseAsByValue' => [
                self::snippet('', '$c = function () use (&$m): void { $_y = $m + 1; }; $c();'),
                self::snippet('', '$c = function () use ($m): void { $_y = $m + 1; }; $c();'),
            ],
            'arrayObjectFetchAsOffsetGetCall' => [
                self::snippet('ArrayObject $a, int $o, ', '$_v = $a[$o];', '', $array_object),
                self::snippet('ArrayObject $a, int $o, ', '$_v = $a->offsetGet($o);', '', $array_object),
            ],
            'arrayObjectAssignmentAsOffsetSetCall' => [
                self::snippet('ArrayObject $a, int $o, ', '$a[$o] = 1;', '', $array_object),
                self::snippet('ArrayObject $a, int $o, ', '$a->offsetSet($o, 1);', '', $array_object),
            ],
            'arrayObjectMixedAssignmentAsOffsetSetCall' => [
                self::snippet('ArrayObject $a, int $o, ', '$a[$o] = $m;', '', $array_object),
                self::snippet('ArrayObject $a, int $o, ', '$a->offsetSet($o, $m);', '', $array_object),
            ],
            'arrayObjectIssetAsOffsetExistsCall' => [
                self::snippet('ArrayObject $a, int $o, ', '$_b = isset($a[$o]);', '', $array_object),
                self::snippet('ArrayObject $a, int $o, ', '$_b = $a->offsetExists($o);', '', $array_object),
            ],
            'arrayObjectUnsetAsOffsetUnsetCall' => [
                self::snippet('ArrayObject $a, int $o, ', 'unset($a[$o]);', '', $array_object),
                self::snippet('ArrayObject $a, int $o, ', '$a->offsetUnset($o);', '', $array_object),
            ],
            'domNodeListFetchAsItemCall' => [
                self::snippet('DOMNodeList $l, ', '$_n = $l[0];', '', '@param DOMNodeList<DOMNode> $l'),
                self::snippet('DOMNodeList $l, ', '$_n = $l->item(0);', '', '@param DOMNodeList<DOMNode> $l'),
            ],
            'magicGetAsPropertyFetch' => [
                self::snippet('A $o, ', '$o->p;', $magic_get),
                self::snippet('A $o, ', '$o->p;', $property),
            ],
            'magicSetAsPropertyAssignment' => [
                self::snippet('A $o, ', '$o->p = 1;', $magic_set),
                self::snippet('A $o, ', '$o->p = 1;', $property_set),
            ],
            'matchAsTernary' => [
                self::snippet('bool $b, ', '$_v = match ($b) { false => 0, true => 1 };'),
                self::snippet('bool $b, ', '$_v = $b ? 1 : 0;'),
            ],
            'concatAssignmentAsConcatThenAssignment' => [
                self::snippet('string $s, ', '$s .= $m;'),
                self::snippet('string $s, ', '$s = $s . $m;'),
            ],
            'incrementAsAdditionThenAssignment' => [
                self::snippet('int $i, ', '$i++;'),
                self::snippet('int $i, ', '$i = $i + 1;'),
            ],
            'additionAssignmentAsAdditionThenAssignment' => [
                self::snippet('int $i, ', '$i += $m;'),
                self::snippet('int $i, ', '$i = $i + $m;'),
            ],
            'coalesceAssignmentAsCoalesceThenAssignment' => [
                self::snippet('?int $i, ', '$i ??= $m;'),
                self::snippet('?int $i, ', '$i = $i ?? $m;'),
            ],
            'invokedObjectAsInvokeCall' => [
                self::snippet('I $o, ', '$_r = $o($m);', $invokable),
                self::snippet('I $o, ', '$_r = $o->__invoke($m);', $invokable),
            ],
            'callUserFuncAsCall' => [
                self::snippet('Closure $c, ', '$_r = call_user_func($c, $m);'),
                self::snippet('Closure $c, ', '$_r = $c($m);'),
            ],
            'pipeAsCall' => [
                self::snippet('string $s, ', '$_r = $s |> strtolower(...);'),
                self::snippet('string $s, ', '$_r = strtolower($s);'),
                '8.5',
            ],
            'switchFallThroughToDefaultAsToCase' => [
                self::snippet('int $i, ', 'switch ($i) { default: $_y = 1; case 2: $_z = 2; }'),
                self::snippet('int $i, ', 'switch ($i) { case 3: $_y = 1; case 2: $_z = 2; }'),
            ],
            'assignmentInConditionAsAssignmentBefore' => [
                self::snippet('bool $b, ', 'if (($y = $b) === true) {}'),
                self::snippet('bool $b, ', '$y = $b; if ($y === true) {}'),
            ],
            'assignmentInOrConditionOfLeavingIfAsAssignmentBefore' => [
                self::snippet('bool $b, bool $c, ', 'if (($y = $b) || $c) { return; }'),
                self::snippet('bool $b, bool $c, ', '$y = $b; if ($y || $c) { return; }'),
            ],
            'assignmentInOrConditionWithElseAsAssignmentBefore' => [
                self::snippet('bool $b, bool $c, ', 'if (($y = $b) || $c) {} else {}'),
                self::snippet('bool $b, bool $c, ', '$y = $b; if ($y || $c) {} else {}'),
            ],
            'assignmentInOrConditionOfTernaryAsAssignmentBefore' => [
                self::snippet('bool $b, bool $c, ', '$_v = (($y = $b) || $c) ? 1 : 2;'),
                self::snippet('bool $b, bool $c, ', '$y = $b; $_v = ($y || $c) ? 1 : 2;'),
            ],
            'assignmentInOrOfOrConditionAsAssignmentBefore' => [
                self::snippet('bool $b, bool $c, bool $d, ', 'if (($y = $b) || $c || $d) { return; }'),
                self::snippet('bool $b, bool $c, bool $d, ', '$y = $b; if ($y || $c || $d) { return; }'),
            ],
            'switchFallThroughChainAsBreaks' => [
                self::snippet(
                    'int $i, ',
                    'switch ($i) { case 1: $_y = 1; case 3: $_w = 1; case 2: $_z = 2; break; }',
                ),
                self::snippet(
                    'int $i, ',
                    'switch ($i) { case 1: $_y = 1; break; case 3: $_w = 1; break; case 2: $_z = 2; break; }',
                ),
            ],
            'overloadedCallWithCallArgumentAsPlainCall' => [
                self::snippet(
                    '',
                    'o(trim("a"));',
                    '/**
                         * @psalm-overload (string $a): int
                         * @psalm-overload (int $a): string
                         */
                        function o(string|int $a): int|string { return $a; }',
                ),
                self::snippet('', 'o(trim("a"));', 'function o(string $a): int { return 1; }'),
            ],
            'finallyOfPartlyAssignedVariableAsItsBlock' => [
                self::snippet('bool $b, ', 'try { } finally { if ($b) { $_w = 1; } }'),
                self::snippet('bool $b, ', 'if ($b) { $_w = 1; }'),
            ],
            'foreachOverIteratorAsOverList' => [
                '<?php
                    /**
                     * @param ArrayIterator<int, int> $a
                     * @param mixed $m
                     */
                    function f($a, $m): void {
                        /** @psalm-suppress MixedAssignment */
                        $_x = $m;
                        foreach ($a as $_v) {}
                    }',
                '<?php
                    /**
                     * @param list<int> $a
                     * @param mixed $m
                     */
                    function f($a, $m): void {
                        /** @psalm-suppress MixedAssignment */
                        $_x = $m;
                        foreach ($a as $_v) {}
                    }',
            ],
            'invokedObjectAsItsInvokeMethod' => [
                '<?php
                    final class Price { public function cents(): int { return 100; } }
                    final class Formatter { public function __invoke(int $cents): string { return (string) $cents; } }

                    function show(Formatter $format, Price $price): string {
                        return $format($price->cents());
                    }',
                '<?php
                    final class Price { public function cents(): int { return 100; } }
                    final class Formatter { public function __invoke(int $cents): string { return (string) $cents; } }

                    function show(Formatter $format, Price $price): string {
                        return $format->__invoke($price->cents());
                    }',
            ],
            'callableObjectWithoutASignatureAsAClosure' => [
                '<?php
                    final class Price { public function cents(): int { return 100; } }

                    /** @param callable-object $f */
                    function show(object $f, Price $price): void {
                        $f($price->cents());
                    }',
                '<?php
                    final class Price { public function cents(): int { return 100; } }

                    function show(Closure $f, Price $price): void {
                        $f($price->cents());
                    }',
            ],
            'unionOfInvokedObjectsAsTheirInvokeMethod' => [
                '<?php
                    final class Price { public function cents(): int { return 100; } }
                    final class A { public function __invoke(int $cents): string { return (string) $cents; } }
                    final class B { public function __invoke(int $cents): string { return (string) $cents; } }

                    /** @param A|B $format */
                    function show($format, Price $price): string {
                        return $format($price->cents());
                    }',
                '<?php
                    final class Price { public function cents(): int { return 100; } }
                    final class A { public function __invoke(int $cents): string { return (string) $cents; } }
                    final class B { public function __invoke(int $cents): string { return (string) $cents; } }

                    /** @param A|B $format */
                    function show($format, Price $price): string {
                        return $format->__invoke($price->cents());
                    }',
            ],
        ];
    }

    /**
     * An expression counts once, whatever types its receiver may have: as mixed if one of them is
     *
     * @return array<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerOneVerdictPerExpression(): array
    {
        $two_classes = 'final class A { public function f(): int { return 1; } }
            final class B { public function f(): int { return 1; } }
            final class P { public int $p = 1; }';
        $two_interfaces = 'interface I { public function f(): int; } interface J { public function g(): int; }';
        $invokable = 'final class Inv { public function __invoke(int $x): int { return $x; } }';

        return [
            'mixedPropertyFetchAsMixedMethodCall' => [
                self::snippet('', '$m->p;', '', '@psalm-suppress MixedPropertyFetch'),
                self::snippet('', '$m->p();', '', '@psalm-suppress MixedMethodCall'),
            ],
            'rememberedPropertyOfMixedReceiverAsMixed' => [
                self::snippet('', '$m->p; $m->p;', '', '@psalm-suppress MixedPropertyFetch'),
                self::snippet('', '$m->p; $m->q;', '', '@psalm-suppress MixedPropertyFetch'),
            ],
            'scopedArrayFetchAsFetch' => [
                self::snippet('array $a, ', '$_p = $a[0]->p; $_y = $a[0];', $two_classes, '@param list<P> $a'),
                self::snippet('array $a, ', '$_p = $a[1]->p; $_y = $a[0];', $two_classes, '@param list<P> $a'),
            ],
            'unionReceiverAsSingleReceiver' => [
                self::snippet('A|B $o, ', '$o->f();', $two_classes),
                self::snippet('A $o, ', '$o->f();', $two_classes),
            ],
            'intersectionReceiverAsSingleReceiver' => [
                self::snippet('I&J $o, ', '$o->f();', $two_interfaces),
                self::snippet('I $o, ', '$o->f();', $two_interfaces),
            ],
            'partlyMixedReceiverAsMixedReceiver' => [
                self::snippet('$o, ', '$o->f();', $two_classes, '@template T
             * @param T|A $o
             * @psalm-suppress MixedMethodCall'),
                self::snippet('A $o, ', '$m->f();', $two_classes, '@psalm-suppress MixedMethodCall'),
            ],
            'partlyMixedInvokedObjectAsItsInvokeMethod' => [
                self::snippet('$f, ', '$f(1);', $invokable, '@template T
             * @param T|Inv $f
             * @psalm-suppress MixedFunctionCall'),
                self::snippet('$f, ', '$f->__invoke(1);', $invokable, '@template T
             * @param T|Inv $f
             * @psalm-suppress MixedMethodCall'),
            ],
            'methodCheckedReceiverAsMixedReceiver' => [
                self::snippet('J $o, ', 'if (method_exists($o, "run")) { $o->run(); }', $two_interfaces),
                self::snippet(
                    'J $o, ',
                    'if (method_exists($o, "run")) { $m->run(); }',
                    $two_interfaces,
                    '@psalm-suppress MixedMethodCall',
                ),
            ],
            'incrementOfAnItemAsAdditionThenAssignment' => [
                self::snippet('array $a, ', '$a[0]++;', '', '@param array{0: int} $a'),
                self::snippet('array $a, ', '$a[0] = $a[0] + 1;', '', '@param array{0: int} $a'),
            ],
            'incrementOfANestedItemAsAdditionThenAssignment' => [
                self::snippet('array $a, ', '$a[0][0]++;', '', '@param array{0: array{0: int}} $a'),
                self::snippet('array $a, ', '$a[0][0] = $a[0][0] + 1;', '', '@param array{0: array{0: int}} $a'),
            ],
        ];
    }

    /**
     * An argument of a call analysed for each of its targets counts once, as the target that analyses it first
     * counts it, and its checks against the parameters of all the targets give one verdict: mixed if one of them is.
     * The checks of the items of an unpacked argument count once per target, in any order of the targets.
     *
     * @return array<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerOneVerdictPerArgument(): array
    {
        $classes = 'final class A {
                public function h(int $x): int { return $x; }
                public static function g(int $x): int { return $x; }
                /** @param non-empty-mixed $x */
                public function k(mixed $x): void {}
                public function foo(int $i, bool $b): void {}
                public function n(int $x, int $y): void {}
                public function r(int &$x): void {}
            }
            final class B {
                public function h(int $x): int { return $x; }
                public static function g(int $x): int { return $x; }
                public function k(int $x): void {}
                public function foo(int $i, bool $b): void {}
                public function n(int $y, int $x): void {}
                public function r(int &$x): void {}
            }
            interface K { public function h(int $x): int; }
            interface L { public function h(int $x): int; }
            final class Y {
                public bool $flag = true;
                public function nested(): int { return 1; }
            }
            /** @psalm-no-seal-methods */
            final class S { public static function __callStatic(string $n, array $a): void {} }
            final class C1 { public static function foo(bool $b): void {} }
            final class C2 { public static function foo(bool $b): void {} }
            final class P { public int $i = 0; }';

        return [
            'unionReceiverWithArgumentAsSingleReceiver' => [
                self::snippet('A|B $o, int $x, ', '$o->h($x);', $classes),
                self::snippet('A $o, int $x, ', '$o->h($x);', $classes),
            ],
            'unionReceiverWithNestedCallArgumentAsSingleReceiver' => [
                self::snippet('A|B $o, Y $y, ', '$o->h($y->nested());', $classes),
                self::snippet('A $o, Y $y, ', '$o->h($y->nested());', $classes),
            ],
            // a guard: the null target skips the arguments, which A then counts
            'nullableReceiverInConditionAsReceiver' => [
                self::snippet('?A $o, int $x, ', 'if ($o->h($x + 1) && rand(0, 1)) {}', $classes, '@psalm-suppress PossiblyNullReference'),
                self::snippet('A $o, int $x, ', 'if ($o->h($x + 1) && rand(0, 1)) {}', $classes, '@psalm-suppress PossiblyNullReference'),
            ],
            'intersectionReceiverWithNestedCallArgumentAsSingleReceiver' => [
                self::snippet('K&L $o, Y $y, ', '$o->h($y->nested());', $classes),
                self::snippet('K $o, Y $y, ', '$o->h($y->nested());', $classes),
            ],
            'templateBoundReceiverWithNestedCallArgumentAsSingleReceiver' => [
                self::snippet('$o, Y $y, ', '$o->h($y->nested());', $classes, '@template T of A|B
             * @param T $o'),
                self::snippet('A $o, Y $y, ', '$o->h($y->nested());', $classes),
            ],
            'templateIntersectionBoundReceiverWithNestedCallArgumentAsSingleReceiver' => [
                self::snippet('$o, Y $y, ', '$o->h($y->nested());', $classes, '@template T of K&L
             * @param T $o'),
                self::snippet('K $o, Y $y, ', '$o->h($y->nested());', $classes),
            ],
            'templateOfTemplateBoundReceiverWithNestedCallArgumentAsSingleReceiver' => [
                self::snippet('$o, Y $y, ', '$o->h($y->nested());', $classes, '@template U of A|B
             * @template T of U
             * @param T $o'),
                self::snippet('A $o, Y $y, ', '$o->h($y->nested());', $classes),
            ],
            'partlyMixedReceiverWithNestedCallArgumentAsCallBefore' => [
                self::snippet('$x, Y $y, ', '$x->foo($y->nested(), !$y->flag);', $classes, '@template T
             * @param T|A $x
             * @psalm-suppress MixedMethodCall'),
                self::snippet('$x, Y $y, ', '$y->nested(); $x->foo(1, !$y->flag);', $classes, '@template T
             * @param T|A $x
             * @psalm-suppress MixedMethodCall'),
            ],
            'argumentMixedForTheLaterReceiverAsMixedArgument' => [
                // A, whose parameter takes the argument, is checked first
                self::snippet('B|A $o, $v, ', '$o->k($v);', $classes, '@param non-empty-mixed $v'),
                self::snippet('B $o, $v, ', '$o->k($v);', $classes, '@param non-empty-mixed $v'),
            ],
            'argumentMixedForTheFirstReceiverAsMixedArgument' => [
                // B, whose parameter doesn't take the argument, is checked first
                self::snippet('A|B $o, $v, ', '$o->k($v);', $classes, '@param non-empty-mixed $v'),
                self::snippet('B $o, $v, ', '$o->k($v);', $classes, '@param non-empty-mixed $v'),
            ],
            'namedSpreadOfUnionReceiverInEitherOrder' => [
                self::snippet('A|B $o, ', '$o->n(...[\'x\' => 1, \'y\' => 2]);', $classes),
                self::snippet('B|A $o, ', '$o->n(...[\'x\' => 1, \'y\' => 2]);', $classes),
            ],
            'mixedNamedSpreadOfUnionReceiverInEitherOrder' => [
                self::snippet('A|B $o, ', '$o->n(...[\'x\' => 1, \'y\' => $m]);', $classes),
                self::snippet('B|A $o, ', '$o->n(...[\'x\' => 1, \'y\' => $m]);', $classes),
            ],
            'byReferenceArrayItemOfUnionReceiverAsOfSingleReceiver' => [
                self::snippet('A|B $o, array $a, ', '$o->r($a[0]);', $classes, '@param non-empty-list<int> $a'),
                self::snippet('A $o, array $a, ', '$o->r($a[0]);', $classes, '@param non-empty-list<int> $a'),
            ],
            'byReferencePropertyOfUnionReceiverAsOfSingleReceiver' => [
                self::snippet('A|B $o, P $p, ', '$o->r($p->i);', $classes),
                self::snippet('A $o, P $p, ', '$o->r($p->i);', $classes),
            ],
            'classStringUnionStaticCallAsSingleClass' => [
                self::snippet('string $c, int $x, ', '$c::g($x);', $classes, '@param class-string<A|B> $c'),
                self::snippet('string $c, int $x, ', '$c::g($x);', $classes, '@param class-string<A> $c'),
            ],
            'magicStaticTargetFirstAsTypedTarget' => [
                // __callStatic() doesn't analyse the negation: the typed targets do, and count it once
                self::snippet('string $c, Y $y, ', '$c::foo(!$y->flag);', $classes, '@param class-string<S|C1|C2> $c'),
                self::snippet('string $c, Y $y, ', '$c::foo(!$y->flag);', $classes, '@param class-string<C1> $c'),
            ],
        ];
    }

    /**
     * An unpacked argument of a call analysed for each of its targets counts once, and the checks of its items once
     * per target: two targets count the two checks of each of its items
     *
     * @return array<string, array{string, array{int, int}}>
     * @psalm-pure
     */
    public static function providerSpreadCounts(): array
    {
        $classes = 'final class D1 { public function foo(int $x = 0, int ...$values): void {} }
            final class D2 { public function foo(int $x = 0, int ...$values): void {} }
            final class Y { public function nested(): int { return 1; } }';

        return [
            'itemChecksOfASpreadCountOncePerTarget' => [
                self::snippet('D1|D2 $o, int $v, ', '$o->foo(...[1, \'y\' => $v]);', $classes),
                [1, 6],
            ],
            'nestedExpressionOfASpreadCountsOnce' => [
                self::snippet('D1|D2 $o, Y $y, int $v, ', '$o->foo(...[$y->nested(), \'y\' => $v]);', $classes),
                [1, 7],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1?: int, 2?: bool}>
     * @psalm-pure
     */
    public static function providerSyntheticAnalysisIsNotCounted(): array
    {
        return [
            'arrayMapFirstClassCallable' => [
                '<?php array_map(\strtolower(...), ["A"]);',
            ],
            'arrayMapFirstClassCallableTwoArrays' => [
                '<?php array_map(\max(...), [1], [2]);',
            ],
            'arrayMapStringCallable' => [
                '<?php array_map("strtolower", ["A"]);',
            ],
            'arrayFilterStringCallable' => [
                '<?php array_filter(["A", 1], "is_string");',
            ],
            'magicGet' => [
                '<?php
                    class A {
                        public function __get(string $name): string { return $name; }
                    }
                    function f(A $o, string $n): void { $o->$n; }',
            ],
            'foreachOverIteratorAggregate' => [
                '<?php
                    /** @implements IteratorAggregate<int, int> */
                    final class Agg implements IteratorAggregate {
                        public function getIterator(): Iterator { return new ArrayIterator([1]); }
                    }
                    function f(Agg $a): void { foreach ($a as $_v) {} }',
            ],
            'flowProxyCall' => [
                '<?php
                    function identity(string $value): string { return $value; }

                    /** @psalm-flow proxy identity($value) -> return */
                    function proxy(string $value): string { return ""; }

                    function f(string $s): string { return proxy($s); }',
            ],
            'stringOffsetAssignmentToProperty' => [
                self::snippet('A $o, ', '$o->s[0] = "x";', 'final class A { public string $s = ""; }'),
                1,
            ],
            'promotedConstructorProperty' => [
                self::snippet('', 'new A("a", $m);', 'final class A {
                    /** @param mixed $n */
                    public function __construct(public string $s, public $n) {}
                }'),
                1,
            ],
            'sortOfProperty' => [
                self::snippet('A $o, ', 'sort($o->list);', 'final class A {
                    /** @var array<string> */
                    public array $list = [];
                }'),
                1,
            ],
            'arrayMultisortOfProperty' => [
                self::snippet('A $o, ', 'array_multisort($o->list);', 'final class A {
                    /** @var array<string> */
                    public array $list = [];
                }'),
                1,
            ],
            'userWrittenMixedIsKept' => [
                '<?php
                    /** @param mixed $m */
                    function f($m): void {
                        /** @psalm-suppress MixedAssignment */
                        $_x = $m;
                        array_map(\strtolower(...), ["A"]);
                    }',
                1,
            ],
            'callableStringCallNegatedArgument' => [
                '<?php
                    class C {
                        public static function take(bool $b): void {}
                    }
                    /**
                     * @param mixed $value
                     * @psalm-suppress MixedPropertyFetch
                     * @psalm-suppress MixedArgument
                     */
                    function f($value): void {
                        $cb = "C::take";
                        $cb(!$value->flag);
                    }',
                // `$value->flag`, read once
                1,
            ],
            'closureInsideProbe' => [
                '<?php
                    class C {
                        public static function m(Closure $c): int { return 1; }
                    }
                    /**
                     * @param mixed $m
                     * @psalm-suppress MixedOperand
                     * @psalm-suppress MixedReturnStatement
                     */
                    function f($m): int {
                        $cb = "C::m";
                        return $cb(function () use ($m): int { return $m + 1; });
                    }',
                2,
            ],
            'callableArrayCall' => [
                '<?php
                    class C {
                        public function m(string $s): string { return $s; }
                    }
                    function f(string $x): string {
                        $cb = [new C(), "m"];
                        return $cb($x);
                    }',
            ],
            'inheritedMethodCall' => [
                '<?php
                    class P {
                        public string $s = "";
                        public function set(string $v): void { $this->s = $v . "x"; }
                        public function get(): string { return $this->s . "y"; }
                    }
                    final class C extends P {}
                    function f(C $c, string $in): string {
                        $c->set($in);
                        return $c->get();
                    }',
                0,
                true,
            ],
            'classMethodStringCall' => [
                '<?php
                    class C {
                        public static function m(string $s): string { return $s; }
                    }
                    function f(string $x): string {
                        $cb = "C::m";
                        return $cb($x);
                    }',
            ],
        ];
    }

    /**
     * @return list{int, int}
     */
    private function getMixedCounts(
        string $code,
        bool $taint_analysis,
        string $php_version = '8.1',
        bool $in_project_dirs = false,
    ): array {
        $this->setUp();
        $this->project_analyzer->setPhpVersion($php_version, 'tests');

        $file_path = $in_project_dirs
            ? self::$src_dir_path . 'somefile.php'
            : (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context(), true, $taint_analysis);

        return $this->project_analyzer->getCodebase()->analyzer->getMixedCountsForFile($file_path);
    }
}
