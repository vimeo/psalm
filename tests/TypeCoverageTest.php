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
     */
    #[DataProvider('providerSyntheticAnalysisIsNotCounted')]
    public function testSyntheticAnalysisIsNotCounted(string $code, int $expected_mixed = 0): void
    {
        $with_taints = $this->getMixedCounts($code, true);
        $without_taints = $this->getMixedCounts($code, false);

        $this->assertSame($without_taints, $with_taints);
        $this->assertSame($expected_mixed, $without_taints[0]);
    }

    /**
     * Counts don't depend on which of two equivalent ways the code is written in.
     */
    #[DataProvider('providerSameCounts')]
    public function testSameCounts(string $code, string $equivalent_code): void
    {
        $this->assertSame(
            $this->getMixedCounts($equivalent_code, false),
            $this->getMixedCounts($code, false),
        );
    }

    public function testIncludedFileIsNotCounted(): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';
        $included_file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'included.php';

        $this->addFile($file_path, '<?php
            require __DIR__ . "/included.php";
            echo strlen("a");');
        $this->addFile($included_file_path, '<?php
            function included(string $s): int { return strlen($s); }
            echo included("a");');
        $this->analyzeFile($file_path, new Context());

        $analyzer = $this->project_analyzer->getCodebase()->analyzer;
        $this->assertNotSame([0, 0], $analyzer->getMixedCountsForFile($file_path));
        $this->assertSame([0, 0], $analyzer->getMixedCountsForFile($included_file_path));
    }

    /**
     * @return array<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerSameCounts(): array
    {
        return [
            'interpolationOfSeveralPartsAsOfOne' => [
                '<?php
                    function f(string $a, int $b, string $c): string {
                        return "x $a y $b z $c";
                    }',
                '<?php
                    function f(string $a, int $b, string $c): string {
                        return "x $a";
                    }',
            ],
            'interpolationWithAMixedPartAsOfTheMixedPartOnly' => [
                '<?php
                    /**
                     * @param mixed $m
                     * @psalm-suppress MixedOperand
                     */
                    function f($m, string $a, int $b): string {
                        return "x $a y $m z $b";
                    }',
                '<?php
                    /**
                     * @param mixed $m
                     * @psalm-suppress MixedOperand
                     */
                    function f($m, string $a, int $b): string {
                        return "x $m";
                    }',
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
            // a constructor that has to initialise a property is analysed a second time, without the default value
            'closureStoredByAMethodTheConstructorCallsAsWithADefaultValue' => [
                '<?php
                    final class A {
                        /** @var array<int, Closure(int): int> */
                        private array $callbacks;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $this->callbacks = [
                                1 => function (int $i): int { return $this->next($i) + $i; },
                                2 => static function (int $i): int { return abs($i) + $i; },
                            ];
                        }

                        private function next(int $i): int { return $i + count($this->callbacks); }
                    }',
                '<?php
                    final class A {
                        /** @var array<int, Closure(int): int> */
                        private array $callbacks = [];

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $this->callbacks = [
                                1 => function (int $i): int { return $this->next($i) + $i; },
                                2 => static function (int $i): int { return abs($i) + $i; },
                            ];
                        }

                        private function next(int $i): int { return $i + count($this->callbacks); }
                    }',
            ],
            'closureStoredByAMethodTheParentConstructorCallsAsWithADefaultValue' => [
                '<?php
                    /** @psalm-suppress PropertyNotSetInConstructor */
                    abstract class Base {
                        /** @var array<int, Closure(int): int> */
                        protected array $callbacks;

                        public function __construct() {
                            $this->init();
                        }

                        abstract protected function init(): void;
                    }

                    final class A extends Base {
                        protected function init(): void {
                            $this->callbacks = [
                                1 => static function (int $i): int { return abs($i) + $i; },
                            ];
                        }
                    }',
                '<?php
                    /** @psalm-suppress PropertyNotSetInConstructor */
                    abstract class Base {
                        /** @var array<int, Closure(int): int> */
                        protected array $callbacks = [];

                        public function __construct() {
                            $this->init();
                        }

                        abstract protected function init(): void;
                    }

                    final class A extends Base {
                        protected function init(): void {
                            $this->callbacks = [
                                1 => static function (int $i): int { return abs($i) + $i; },
                            ];
                        }
                    }',
            ],
            'traitMethodAsNone' => [
                '<?php
                    trait T {
                        public function f(string $s): int { return strlen($s); }
                    }
                    final class A { use T; }
                    final class B { use T; }
                    echo strlen("a");',
                '<?php
                    trait T {
                    }
                    final class A { use T; }
                    final class B { use T; }
                    echo strlen("a");',
            ],
            'closureInTraitMethodAsNone' => [
                '<?php
                    trait T {
                        /** @return Closure(string): int */
                        public function f(): Closure {
                            return function (string $s): int { return strlen($s); };
                        }
                    }
                    final class A { use T; }
                    final class B { use T; }
                    echo strlen("a");',
                '<?php
                    trait T {
                    }
                    final class A { use T; }
                    final class B { use T; }
                    echo strlen("a");',
            ],
            'arrowFunctionInTraitMethodAsNone' => [
                '<?php
                    trait T {
                        /** @return Closure(string): int */
                        public function f(): Closure {
                            return fn(string $s): int => strlen($s);
                        }
                    }
                    final class A { use T; }
                    final class B { use T; }
                    echo strlen("a");',
                '<?php
                    trait T {
                    }
                    final class A { use T; }
                    final class B { use T; }
                    echo strlen("a");',
            ],
            'closureInAClosureInTraitMethodAsNone' => [
                '<?php
                    trait T {
                        /** @return Closure(): Closure(string): int */
                        public function f(): Closure {
                            return function (): Closure {
                                return function (string $s): int { return strlen($s); };
                            };
                        }
                    }
                    final class A { use T; }
                    final class B { use T; }
                    echo strlen("a");',
                '<?php
                    trait T {
                    }
                    final class A { use T; }
                    final class B { use T; }
                    echo strlen("a");',
            ],
            'methodInitializingPropertiesAsMethodAnalysedOnce' => [
                '<?php
                    final class A {
                        private int $length;
                        public function __construct(string $s) { $this->init($s); }
                        private function init(string $s): void { $this->length = strlen($s); }
                        public function length(): int { return $this->length; }
                    }',
                '<?php
                    final class A {
                        private int $length = 0;
                        public function __construct(string $s) { $this->init($s); }
                        private function init(string $s): void { $this->length = strlen($s); }
                        public function length(): int { return $this->length; }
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
     * @return array<string, array{0: string, 1?: int}>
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
    private function getMixedCounts(string $code, bool $taint_analysis): array
    {
        $this->setUp();
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context(), true, $taint_analysis);

        return $this->project_analyzer->getCodebase()->analyzer->getMixedCountsForFile($file_path);
    }
}
