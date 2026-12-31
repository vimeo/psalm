<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\EventDispatcher;
use Psalm\Internal\TypeReport\CanonicalNames;
use Psalm\Internal\TypeReport\Text;
use Psalm\Internal\TypeReport\TypeReport;
use Psalm\Plugin\TypeReporter;
use Psalm\Type;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_diff_assoc;
use function array_fill;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_reverse;
use function count;
use function getcwd;
use function implode;
use function is_array;
use function iterator_to_array;
use function json_decode;
use function mb_check_encoding;
use function str_contains;
use function str_pad;
use function str_repeat;
use function str_replace;
use function strlen;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

/**
 * @psalm-type Types = string|null|array<string, list<string>> the type, or the classes by type, with the empty type for
 *     those without one
 */
final class TypeReportTest extends TestCase
{
    protected const ANALYSIS_PHP_VERSION = '8.6';

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->testConfig->throw_exception = false;
        $this->testConfig->skip_checks_on_unresolvable_includes = true;
    }

    /**
     * @param array<string, Types> $expected the type by symbol, kind and code
     */
    #[DataProvider('provideTypes')]
    public function testTypesOf(string $code, array $expected): void
    {
        $this->assertSame($expected, $this->getTypes(['a.php' => "<?php\n" . $code]));
    }

    /**
     * @return iterable<string, array{string, array<string, Types>}>
     * @psalm-pure
     */
    public static function provideTypes(): iterable
    {
        yield 'callsAndFetches' => [
            'final class A {
                public int $p = 1;
                public static string $s = "";
                public function m(): int { return $this->p; }
                public static function sm(): self { return new self(); }
            }
            function f(A $a, ?A $n): void {
                strlen("abc");
                $a->m();
                $n?->m();
                A::sm();
                echo $a->p, $n?->p, A::$s;
                unset($a->p);
            }',
            [
                'A::m return ' => 'int',
                'A::m property $this->p' => 'int',
                'A::sm return ' => 'A',
                'A::sm new new self()' => 'A',
                'f return ' => 'void',
                "f call strlen('abc')" => '3',
                'f method $a->m()' => 'int',
                'f method $n?->m()' => 'int|null',
                'f static-method A::sm()' => 'A',
                'f property $a->p' => 'int',
                'f property $n?->p' => 'int|null',
                'f static-property A::$s' => 'string',
            ],
        ];

        yield 'assignments' => [
            'function f(int $i, ?string $s): void {
                $x = $y = 5;
                $i++;
                --$x;
                $x += 2;
                $s ??= "d";
                $r = &$y;
                [$a, "k" => [, $b]] = [1, "k" => [2, "z"]];
            }',
            [
                'f return ' => 'void',
                'f assign $x = $y = 5' => '5',
                'f assign $y = 5' => '5',
                'f assign $i++' => 'int',
                'f assign --$x' => '4',
                'f assign $x += 2' => '6',
                "f assign \$s ??= 'd'" => 'string',
                'f assign $r =& $y' => '5',
                "f assign [\$a, 'k' => [, \$b]] = [1, 'k' => [2, 'z']] → \$a" => '1',
                "f assign [\$a, 'k' => [, \$b]] = [1, 'k' => [2, 'z']] → \$b" => "'z'",
            ],
        ];

        yield 'foreachTargets' => [
            '/** @param array<string, array{int, float}> $xs */
            function f(array $xs): void {
                foreach ($xs as $k => $v) {}
                foreach ($xs as [$i, $j]) {}
                foreach ($xs as &$ref) {}
            }',
            [
                'f return ' => 'void',
                'f assign foreach ($xs as $k => $v) → $k' => 'string',
                'f assign foreach ($xs as $k => $v) → $v' => 'list{int, float}',
                'f assign foreach ($xs as [$i, $j]) → $i' => 'int',
                'f assign foreach ($xs as [$i, $j]) → $j' => 'float',
                'f assign foreach ($xs as &$ref) → $ref' => 'list{int, float}',
            ],
        ];

        yield 'anAssignmentToAnOffsetHasTheTypeOfTheArray' => [
            'final class A { /** @var array<string, int> */ public array $p = []; }
            function f(A $o): void {
                $a["k"] = 1;
                $a["l"]["m"] = 2;
                $l[] = 3;
                $o->p["k"] = 4;
                $b[strlen("b")] = 5;
            }',
            [
                'f return ' => 'void',
                "f assign \$a['k'] = 1" => 'array{k: 1}',
                "f assign \$a['l']['m'] = 2" => 'array{k: 1, l: array{m: 2}}',
                'f assign $l[] = 3' => 'list{3}',
                "f assign \$o->p['k'] = 4" => 'array{k: 4, ...<string, int>}',
                'f property $o->p' => 'array{k: 4, ...<string, int>}',
                "f assign \$b[strlen('b')] = 5" => 'array{1: 5}',
                "f call strlen('b')" => '1',
            ],
        ];

        yield 'aLoopHasTheTypesOfItsLastPass' => [
            'function f(int $n): void {
                $list = [];
                for ($i = 0; $i < $n; $i++) {
                    $before = $list;
                    $list[] = $i;
                }
            }',
            [
                'f return ' => 'void',
                'f assign $list = []' => 'array<never, never>',
                'f assign $i = 0' => '0',
                'f assign $i++' => 'int<1, max>',
                'f assign $before = $list' => 'list<int<0, max>>',
                'f assign $list[] = $i' => 'non-empty-list<int<0, max>>',
            ],
        ];

        // the finally is analysed again for the code after the try, where $x is not null
        yield 'aTrialAnalysisIsNotReported' => [
            'function f(): void {
                $x = null;
                try { $x = strlen("a"); } finally { $y = $x; }
            }',
            [
                'f return ' => 'void',
                'f assign $x = null' => 'null',
                "f assign \$x = strlen('a')" => '1',
                "f call strlen('a')" => '1',
                'f assign $y = $x' => '1|null',
            ],
        ];

        // init() is analysed for the constructor too, where $this->v is 7
        yield 'anInitializationCheckIsNotReported' => [
            'final class A {
                private int $v;
                private int $w;
                public function __construct() { $this->v = 7; $this->init(); }
                private function init(): void { $x = $this->v; $this->w = $x; }
            }',
            [
                'A::__construct return ' => 'void',
                'A::__construct assign $this->v = 7' => '7',
                'A::__construct method $this->init()' => 'void',
                'A::init return ' => 'void',
                'A::init assign $x = $this->v' => 'int',
                'A::init property $this->v' => 'int',
                'A::init assign $this->w = $x' => 'int',
            ],
        ];

        yield 'returnTypes' => [
            'class P {}
            final class C extends P {
                public function same(): static { return $this; }
            }
            function none(): void {}
            function some(bool $b) { if ($b) { return 1; } }
            function leaves(): never { throw new Exception(); }
            function gen() { yield "k" => 1; return 2.5; }
            /** @return P */
            function either(P $p, C $c) { return rand(0, 1) ? $p : $c; }
            function closures(): void {
                $f = function (int $i) { return $i; };
                $g = fn(int $i) => (string) $i;
            }',
            [
                'C::same return ' => 'C',
                'none return ' => 'void',
                'some return ' => '1|null',
                'leaves return ' => 'never',
                'leaves new new Exception()' => 'Exception',
                'gen return ' => "Generator<'k', 1, mixed, float(2.5)>",
                'either return ' => 'P',
                'either call rand(0, 1)' => 'int<0, 1>',
                'closures return ' => 'void',
                'closures assign $f = function (int $i) {…}' => 'Closure[pure](int):int',
                'closures return function (int $i) {…}' => 'int',
                'closures assign $g = fn(int $i) => …' => 'Closure[pure](int):decimal-int-string',
                'closures return fn(int $i) => …' => 'decimal-int-string',
            ],
        ];

        yield 'unreachableCodeHasNoType' => [
            'function f(): int {
                return 1;
                $x = strlen("a");
            }
            trait Unused { public function m(): int { return 1; } }',
            [
                'f return ' => '1',
                "f assign \$x = strlen('a')" => null,
                "f call strlen('a')" => null,
                'Unused::m return ' => null,
            ],
        ];

        // the class that doesn't exist stops the analysis
        yield 'aBodyTheAnalysisStoppedInHasTheReturnTypePsalmPrints' => [
            'function f(bool $b) {
                if ($b) { return 1; }
                new class extends Missing {};
                echo strlen("a");
                return "a";
            }',
            [
                'f return ' => '1|string',
                'f new new class extends Missing {…}' => null,
                "f call strlen('a')" => null,
            ],
        ];

        // the links after the first `?->` are analysed on a copy of the chain
        yield 'nullsafeChains' => [
            'final class A {
                public ?A $n = null;
                public function m(int $i): self { return $this; }
            }
            function f(?A $a, int $i): void {
                echo $a?->n->m($i)->n->m(2);
            }
            function g(int $i): void {
                $b = null;
                while (rand(0, 1)) {
                    $b?->m(1)->m($i + 1);
                    $b = new A();
                }
            }
            // the first case is analysed again where it holds, on the chain itself: $a is not null there
            function h(?A $a, int $i): void {
                switch (true) {
                    case $a?->m(1)->m($i + 1) instanceof A: echo 1;
                    case $a !== null: break;
                }
            }',
            [
                'A::m return ' => 'A',
                'f return ' => 'void',
                'f method $a?->n->m($i)->n->m(2)' => 'A|null',
                'f property $a?->n->m($i)->n' => 'A|null',
                'f method $a?->n->m($i)' => 'A|null',
                'f property $a?->n' => 'A|null',
                'g return ' => 'void',
                'g assign $b = null' => 'null',
                'g call rand(0, 1)' => 'int<0, 1>',
                'g method $b?->m(1)->m($i + 1)' => 'A|null',
                'g method $b?->m(1)' => 'A|null',
                'g assign $b = new A()' => 'A',
                'g new new A()' => 'A',
                'h return ' => 'void',
                'h method $a?->m(1)->m($i + 1)' => 'A',
                'h method $a?->m(1)' => 'A',
            ],
        ];

        yield 'pipesAndPartialApplications' => [
            'function f(string $s): void {
                $x = $s |> strtolower(...) |> str_repeat(?, 2);
                $y = strlen(?);
                $z = strlen(...);
            }',
            [
                'f return ' => 'void',
                'f assign $x = $s |> strtolower(...) |> str_repeat(?, 2)' => 'string',
                'f call strtolower(...)' => 'lowercase-string',
                'f call str_repeat(?, 2)' => 'string',
                'f assign $y = strlen(?)' => 'Closure[pure](string):int<0, max>',
                'f call strlen(?)' => 'Closure[pure](string):int<0, max>',
                'f assign $z = strlen(...)' => 'Closure[pure](string):int<0, max>',
                'f call strlen(...)' => 'Closure[pure](string):int<0, max>',
            ],
        ];

        yield 'propertyHooks' => [
            'final class A {
                public int $a { get => strlen("a"); set => $value + 1; }
                public string $b { set(string $v) { $this->b = $v; } }
                public function __construct(public int $c { get { return 5; } }) {}
            }',
            [
                'A::$a::get return ' => '1',
                "A::\$a::get call strlen('a')" => '1',
                'A::$a::set return ' => 'void',
                'A::$b::set return ' => 'void',
                'A::$b::set assign $this->b = $v' => 'string',
                'A::__construct return ' => 'void',
                'A::__construct/$c::get return ' => '5',
            ],
        ];

        yield 'anonymousClasses' => [
            'namespace N;
            interface I {}
            class P {}
            function f(): void {
                $a = new class { public function m(): int { return 1; } };
                $b = new class extends P implements I {};
                $c = new class (1) implements I { public function __construct(int $i) {} };
                $d = $a::class;
            }',
            [
                'N\f return ' => 'void',
                'N\f assign $a = new class {…}' => 'class@anonymous',
                'N\f new new class {…}' => 'class@anonymous',
                'N\f/class@anonymous::m return ' => '1',
                'N\f assign $b = new class extends P implements I {…}' => 'N\P@anonymous',
                'N\f new new class extends P implements I {…}' => 'N\P@anonymous',
                'N\f assign $c = new class(1) implements I {…}' => 'N\I@anonymous',
                'N\f new new class(1) implements I {…}' => 'N\I@anonymous',
                'N\f/N\I@anonymous::__construct return ' => 'void',
                'N\f assign $d = $a::class' => 'class-string<class@anonymous>',
            ],
        ];

        yield 'typeVariablesAndTemplates' => [
            '/** @template T */
            final class Box {
                /** @param T $v */
                public function __construct(private mixed $v) {}
                /** @return T */
                public function get(): mixed { return $this->v; }
                /** @param T $v */
                public function set(mixed $v): void { $this->v = $v; }
            }
            function f(): void {
                $box = new Box(5);
                $box->set("a");
                $same =
                    /**
                     * @template T
                     * @param T $t
                     * @return T
                     */
                    fn(mixed $t): mixed => $t;
                $class =
                    /**
                     * @template T of object
                     * @param class-string<T> $c
                     */
                    fn(string $c): string => $c;
            }',
            [
                'Box::__construct return ' => 'void',
                'Box::get return ' => 'T:Box as mixed',
                'Box::get property $this->v' => 'T:Box as mixed',
                'Box::set return ' => 'void',
                'Box::set assign $this->v = $v' => 'T:Box as mixed',
                'f return ' => 'void',
                'f assign $box = new Box(5)' => "Box<'a'|5>",
                'f new new Box(5)' => "Box<'a'|5>",
                "f method \$box->set('a')" => 'void',
                'f assign $same = fn(mixed $t): mixed => …' => 'Closure[pure]<T>(T):T',
                'f return fn(mixed $t): mixed => …' => 'T:fn-{closure} as mixed',
                'f assign $class = fn(string $c): string => …' => 'Closure[pure]<T of object>(class-string<T>):class-string<T>',
                'f return fn(string $c): string => …' => 'class-string<T:fn-{closure} as object>',
            ],
        ];

        yield 'aTypeVariableThatHoldsItself' => [
            '/** @template T */
            final class Box {
                /** @param T $v */
                public function __construct(private mixed $v) {}
                /** @param T $v */
                public function set(mixed $v): void { echo gettype($this->v); }
            }
            $box = new Box(5);
            $box->set($box);',
            [
                'Box::__construct return ' => 'void',
                'Box::set return ' => 'void',
                'Box::set call gettype($this->v)' => 'string',
                'Box::set property $this->v' => 'T:Box as mixed',
                ' assign $box = new Box(5)' => 'Box<5|Box<mixed>>',
                ' new new Box(5)' => 'Box<5|Box<mixed>>',
                ' method $box->set($box)' => 'void',
            ],
        ];

        yield 'typesOfTemplates' => [
            '$f =
                /**
                 * @template A of array<string, int>
                 * @template T of object
                 * @param A $a
                 * @param key-of<A> $k
                 * @param properties-of<T> $p
                 */
                function (array $a, string $k, array $p): void {
                    $x = $k;
                    $y = $a[$k];
                    $z = $p;
                };',
            [
                ' assign $f = function (array $a, string $k, array $p): void {…}'
                    => 'Closure[pure]<A of array<string, int>, T of object>(A, key-of<A>, properties-of<T>):void',
                ' return function (array $a, string $k, array $p): void {…}' => 'void',
                ' assign $x = $k' => 'key-of<A:fn-{closure} as array<string, int>>',
                ' assign $y = $a[$k]' => 'value-of<A:fn-{closure} as array<string, int>>',
                ' assign $z = $p' => 'properties-of<T:fn-{closure} as object>',
            ],
        ];

        yield 'shapesAndIntersections' => [
            'interface I {}
            $x = rand(0, 1) ? [__DIR__ => 1, "b" => 2] : ["a" => "x", "c" => __DIR__];
            /** @param I&Closure(int): int $c */
            function f($c): void { $d = $c; }',
            [
                " assign \$x = rand(0, 1) ? [__DIR__ => 1, 'b' => 2] : ['a' => 'x', 'c' => __DIR__]"
                    => "array{'{root}/src': 1, b: 2}|array{a: 'x', c: '{root}/src'}",
                ' call rand(0, 1)' => 'int<0, 1>',
                'f return ' => 'void',
                'f assign $d = $c' => 'I&Closure[impure](int):int',
            ],
        ];

        yield 'theNameOfAnAnonymousClassInOtherText' => [
            'interface I {}
            $o = new class implements I {
                public function m(): void {
                    $a = __METHOD__;
                    $b = __CLASS__ . "x";
                    $c = [self::class => 1, __METHOD__ => 2];
                    $d = self::class;
                    $f = "cache_" . __CLASS__;
                    $g = [__CLASS__ . "_1" => 1, __CLASS__ . "5" => 2];
                }
                /**
                 * @param self::NOPE $x
                 * @param key-of<self::NOPE> $y
                 */
                public function unknown($x, $y): void { $u = $x; $v = $y; }
                /**
                 * @template T
                 * @param T $t
                 * @return T
                 */
                public function t(mixed $t): mixed { return $t; }
            };
            $e = get_class($o);',
            [
                ' assign $o = new class implements I {…}' => 'I@anonymous',
                ' new new class implements I {…}' => 'I@anonymous',
                'I@anonymous::m return ' => 'void',
                'I@anonymous::m assign $a = __METHOD__' => "'I@anonymous::m'",
                "I@anonymous::m assign \$b = __CLASS__ . 'x'" => "'I@anonymousx'",
                'I@anonymous::m assign $c = [self::class => 1, __METHOD__ => 2]'
                    => "array{'I@anonymous'::class: 1, 'I@anonymous::m': 2}",
                'I@anonymous::m assign $d = self::class' => 'I@anonymous::class',
                "I@anonymous::m assign \$f = 'cache_' . __CLASS__" => "'cache_I@anonymous'",
                "I@anonymous::m assign \$g = [__CLASS__ . '_1' => 1, __CLASS__ . '5' => 2]"
                    => "array{'I@anonymous5': 2, 'I@anonymous_1': 1}",
                'I@anonymous::unknown return ' => 'void',
                'I@anonymous::unknown assign $u = $x' => 'I@anonymous::NOPE',
                'I@anonymous::unknown assign $v = $y' => 'key-of<I@anonymous::NOPE>',
                'I@anonymous::t return ' => 'T:fn-I@anonymous::t as mixed',
                ' assign $e = get_class($o)' => 'class-string<I@anonymous>',
                ' call get_class($o)' => 'class-string<I@anonymous>',
            ],
        ];

        yield 'aGeneratorClosureHasThePurityOfItsCalls' => [
            '$g = function (): Generator { yield 1; };
            $i = $g();',
            [
                ' assign $g = function (): Generator {…}' => 'Closure[pure]():Generator[pure]<int, 1, mixed, null>',
                ' return function (): Generator {…}' => 'Generator[pure]<int, 1, mixed, null>',
                ' assign $i = $g()' => 'Generator[pure]<int, 1, mixed, null>',
                ' call $g()' => 'Generator[pure]<int, 1, mixed, null>',
            ],
        ];

        yield 'bytesThatAreNotUtf8' => [
            "class Caf\xe9 {}
            strlen(\"\\xff\"); strlen(\"\\xfe\"); strlen(\"\\xff\");
            \$a = \"\\xff\"; \$b = \"\\xfe\"; \$c = '%FF'; \$d = new Caf\xe9();",
            [
                " call strlen('%FF') ~74a2cfe0" => '1',
                " call strlen('%FE') ~44ec50b8" => '1',
                " call strlen('%FF') ~74a2cfe0 #2" => '1',
                " assign \$a = '%FF' ~0ab6cea6" => "'%FF ~96bcd8cc'",
                " assign \$b = '%FE' ~6df49cbc" => "'%FE ~d3d761ef'",
                " assign \$c = '%FF'" => "'%FF'",
                ' assign $d = new Caf%E9() ~c0f162e8' => 'Caf%E9 ~c26a613c',
                ' new new Caf%E9() ~6310e46e' => 'Caf%E9 ~c26a613c',
            ],
        ];

        // the initialization check of the constructor doesn't know the constant
        yield 'anInitializationCheckDoesNotReportAnAnonymousClass' => [
            'define("MODE", getenv("X") ?: "a");
            final class A {
                public int $i;
                public function __construct() { $this->init(); $this->i = 1; }
                private function init(): object {
                    return new class { public function m() { return MODE; } };
                }
            }',
            [
                " call define('MODE', getenv('X') ?: 'a')" => 'bool',
                " call getenv('X')" => 'false|string',
                'A::__construct return ' => 'void',
                'A::__construct method $this->init()' => 'object',
                'A::__construct assign $this->i = 1' => '1',
                'A::init return ' => 'class@anonymous',
                'A::init new new class {…}' => 'class@anonymous',
                'A::init/class@anonymous::m return ' => 'non-falsy-string',
            ],
        ];

        yield 'constantExpressionsAreLeftOut' => [
            '#[Attribute]
            final class A { public function __construct(public ?A $a = null) {} }
            const X = new A();
            #[A(new A())]
            final class B { public const C = 1; }
            $a = new A();',
            ['A::__construct return ' => 'void', ' assign $a = new A()' => 'A', ' new new A()' => 'A'],
        ];
    }

    public function testAnalysesOfATraitAreJoinedWhateverTheirOrder(): void
    {
        $files = [
            't.php' => '<?php
                trait T {
                    public function agree(): int { return strlen("a"); }
                    public function differ(): static { return $this; }
                    public function overridden(): int { return 1; }
                }',
            'b.php' => '<?php final class B { use T; public function overridden(): int { return 2; } }',
            'a.php' => '<?php final class A { use T; }
                final class C { use T { differ as private other; } }',
        ];

        $in_order = $this->getTypes($files);

        $this->assertSame(
            ['A&static' => ['A'], 'B&static' => ['B'], 'C&static' => ['C']],
            $in_order['T::differ return '],
        );
        $this->assertSame('1', $in_order['T::agree return ']);
        $this->assertSame('1', $in_order["T::agree call strlen('a')"]);
        $this->assertSame('1', $in_order['T::overridden return ']);
        $this->assertSame('2', $in_order['B::overridden return ']);

        $this->setUp();
        $this->assertSame($in_order, $this->getTypes(array_reverse($files)));
    }

    public function testAPipeIntoAnUndefinedFunctionHasNoType(): void
    {
        $types = $this->getTypes(['a.php' => '<?php $x = "a" |> undefined_function(...); $y = "a" |> strlen(...);']);

        $this->assertNull($types[' call undefined_function(...)']);
        $this->assertSame('1', $types[' call strlen(...)']);
    }

    public function testAnAnonymousClassInATraitIsReportedForEachUserOfTheTrait(): void
    {
        $files = [
            't.php' => '<?php trait T {
                public function make(): object { return new class { public function m() { return MODE; } }; }
            }',
            'a.php' => '<?php define("MODE", getenv("X") ?: "a"); final class A { use T; }',
            'b.php' => '<?php final class B { use T; }',
        ];
        $expected = ['mixed' => ['B'], 'non-falsy-string' => ['A']];

        $this->assertSame($expected, $this->getTypes($files)['T::make/class@anonymous::m return '] ?? null);

        $this->setUp();
        $this->assertSame(
            $expected,
            $this->getTypes(array_reverse($files))['T::make/class@anonymous::m return '] ?? null,
        );
    }

    public function testTheClassesOfATypeAreNamedAndSorted(): void
    {
        $code = static fn(string $before): string => '<?php
            namespace N;
            trait T { public function get(): mixed { return $this->p; } }
            ' . $before . '
            class Z { use T; public int $p = 1; }
            class A { use T; public int $p = 1; }
            class B {
                public function make(): void {
                    new class { use T; public string $p = ""; };
                    new class { use T; public int $p = 1; };
                    new class extends B { use T; public string $p = ""; };
                }
            }
            trait U { public function make(): object { return new class { use T; public float $p = 1.0; }; } }
            class C { use U; }
            class D { use U; }';
        $expected = [
            'float' => ['N\C > N\U::make/class@anonymous', 'N\D > N\U::make/class@anonymous'],
            'int' => ['N\A', 'N\B::make/class@anonymous#2', 'N\Z'],
            'string' => ['N\B::make/N\B@anonymous', 'N\B::make/class@anonymous'],
        ];

        $this->assertSame($expected, $this->getTypes(['a.php' => $code('')])['N\T::get return '] ?? null);

        // they have no offsets
        $this->setUp();
        $this->assertSame(
            $expected,
            $this->getTypes(['a.php' => $code("// a line\nnew class {};")])['N\T::get return '] ?? null,
        );
    }

    public function testTheNameOfAnAnonymousClassCanStartWithThatOfAnother(): void
    {
        $method = '{ public function m(): void { $a = __METHOD__; } }';
        $start = '<?php interface I {} new ';
        $code = $start . 'class ' . $method . ';';
        $offset = strlen($start);
        // on the same line, at ten times the offset
        $code = str_pad($code, $offset * 10 - strlen('new ')) . 'new class implements I ' . $method . ';';

        $types = $this->getTypes(['a.php' => $code]);

        $this->assertSame("'class@anonymous::m'", $types['class@anonymous::m assign $a = __METHOD__'] ?? null);
        $this->assertSame("'I@anonymous::m'", $types['I@anonymous::m assign $a = __METHOD__'] ?? null);
    }

    public function testAnonymousClassesOfDifferentFilesAreToldApart(): void
    {
        $code = static fn(string $type, string $value): string => '<?php
            return new class extends Migration {
                use Up;
                public ' . $type . ' $p = ' . $value . ';
                public function make(): void { new class { use Down; public ' . $type . ' $p = ' . $value . '; }; }
            };';
        $files = [
            'base.php' => '<?php abstract class Migration {}
                trait Up { public function up(): mixed { return $this->p; } }
                trait Down { public function down(): mixed { return $this->p; } }',
            'm1.php' => $code('int', '1'),
            'm2.php' => $code('string', '""'),
        ];
        $report = implode('', iterator_to_array(
            $this->analyze($files, array_keys($files))->getLines($this->project_analyzer->getCodebase()),
            false,
        ));

        $this->assertStringContainsString(
            '"in":"Up::up","kind":"return","expr":"","types":['
                . '{"type":"int","classes":["src/m1.php:Migration@anonymous"]},'
                . '{"type":"string","classes":["src/m2.php:Migration@anonymous"]}]}',
            $report,
        );
        $this->assertStringContainsString(
            '"in":"Down::down","kind":"return","expr":"","types":['
                . '{"type":"int","classes":["src/m1.php:Migration@anonymous::make/class@anonymous"]},'
                . '{"type":"string","classes":["src/m2.php:Migration@anonymous::make/class@anonymous"]}]}',
            $report,
        );
    }

    public function testAUserOfATraitThatDoesNotReachTheCodeIsNamed(): void
    {
        $types = $this->getTypes(['a.php' => '<?php
            trait T { public function run(): void { $this->stop(); $x = 5; } }
            final class Stops { use T; private function stop(): never { exit; } }
            final class GoesOn { use T; private function stop(): void {} }']);

        $this->assertSame(['5' => ['GoesOn'], '' => ['Stops']], $types['T::run assign $x = 5'] ?? null);
    }

    public function testAUserOfATraitThatDoesNotReachANestedClassIsNamed(): void
    {
        $types = $this->getTypes(['a.php' => '<?php
            trait T {
                public function run(): void {
                    $this->stop();
                    new class { public function m() { return 5; } };
                }
            }
            final class Stops { use T; private function stop(): never { exit; } }
            final class GoesOn { use T; private function stop(): void {} }']);

        $this->assertSame(
            ['5' => ['GoesOn'], '' => ['Stops']],
            $types['T::run/class@anonymous::m return '] ?? null,
        );
    }

    public function testLongStringsThatDifferHaveDifferentTypesAndClassNamesAreKept(): void
    {
        $start = str_repeat('x', 100);
        $types = $this->getTypes(['a.php' => '<?php
            const A = "' . $start . '1"; const B = "' . $start . '2";
            $a = A; $b = B; $c = [A => 1]; $d = [B => 1]; $e = "' . str_repeat('é', 40) . '";']);

        $this->assertNotSame($types[' assign $a = A'], $types[' assign $b = B']);
        $this->assertNotSame($types[' assign $c = [A => 1]'], $types[' assign $d = [B => 1]']);
        $this->assertSame("'" . str_repeat('é', 40) . "'", $types[" assign \$e = '" . str_repeat('é', 40) . "'"]);

        foreach ($types as $type) {
            $this->assertIsString($type);
            $this->assertLessThan(100, strlen($type));
        }

        $this->setUp();
        $class = str_repeat('C', 100);
        $types = $this->getTypes(['a.php' => '<?php
            class ' . $class . ' { public function f(): void { $a = self::class; $b = [self::class => 1]; } }']);
        $this->assertSame($class . '::class', $types[$class . '::f assign $a = self::class']);
        $this->assertSame('array{' . $class . '::class: 1}', $types[$class . '::f assign $b = [self::class => 1]']);
    }

    public function testTheReportsOfWorkersAreJoinedWhateverTheirOrder(): void
    {
        $files = [
            't.php' => '<?php trait T { public function m(): static { return $this; } }',
            'a.php' => '<?php final class A { use T; }',
            'b.php' => '<?php final class B { use T; }',
        ];
        $codebase = $this->project_analyzer->getCodebase();
        $workers = [];

        foreach (array_keys($files) as $analyzed) {
            $workers[] = $this->analyze($files, [$analyzed])->getData();
        }

        $joined = new TypeReport();
        $joined_in_reverse = new TypeReport();
        array_map($joined->addData(...), $workers);
        array_map($joined_in_reverse->addData(...), array_reverse($workers));

        $lines = iterator_to_array($joined->getLines($codebase), false);

        $this->assertSame([
            '{"format":"psalm-types","version":1}' . "\n",
            '{"file":"src/t.php","line":1,"in":"T::m","kind":"return","expr":"","types":['
                . '{"type":"A&static","classes":["A"]},{"type":"B&static","classes":["B"]}]}' . "\n",
        ], $lines);
        $this->assertSame($lines, iterator_to_array($joined_in_reverse->getLines($codebase), false));
    }

    public function testAnIncludedFileHasTheTypesOfItsOwnAnalysis(): void
    {
        $files = [
            'main.php' => '<?php const GIVEN = "a"; $given = GIVEN; include __DIR__ . "/inc.php";',
            'inc.php' => '<?php $x = $given ?? 1; final class Inc { public function m() { return GIVEN; } }',
        ];
        $expected = [
            ' assign $x = $given ?? 1' => '1|mixed',
            'Inc::m return ' => 'mixed',
            ' assign $given = GIVEN' => "'a'",
        ];

        $this->assertSame($expected, $this->getTypes($files));

        $this->setUp();
        $this->assertSame($expected, $this->getTypes(array_reverse($files)));

        // a file that is only included has no entries
        $this->setUp();
        $this->assertSame([' assign $given = GIVEN' => "'a'"], $this->getTypes($files, ['main.php']));
    }

    /**
     * @param array<string, Types> $added
     */
    #[DataProvider('provideEditsAbove')]
    public function testAKeySurvivesAnEditAboveIt(string $code_before, string $statement_before, array $added): void
    {
        $code = static fn(string $code_before, string $statement_before): string => '<?php
            ' . $code_before . '
            final class A { public function m(): int { ' . $statement_before . ' $x = strlen("a"); return $x; } }
            function f(): int {
                ' . $statement_before . '
                $o = new class { public function m(): int { return 2; } };
                $f = function (): int { $y = strlen("a"); return $y; };
                return $o->m() + $f();
            }';

        $before = $this->getTypes(['a.php' => $code('', '')]);

        $this->setUp();
        $after = $this->getTypes(['a.php' => $code($code_before, $statement_before)]);

        $this->assertSame([], array_diff_assoc($before, $after));
        $this->assertSame($added, array_diff_assoc($after, $before));
    }

    /**
     * @return iterable<string, array{string, string, array<string, Types>}>
     * @psalm-pure
     */
    public static function provideEditsAbove(): iterable
    {
        yield 'lines' => ["// a\n\n// b\n", "\n// c\n", []];
        yield 'a function' => [
            'function g(): int { $x = strlen("a"); return $x; }',
            '',
            ['g return ' => '1', "g assign \$x = strlen('a')" => '1', "g call strlen('a')" => '1'],
        ];
        yield 'a statement' => [
            '',
            '$z = 1;',
            ['A::m assign $z = 1' => '1', 'f assign $z = 1' => '1'],
        ];
        yield 'an equal expression' => [
            '',
            'strlen("a");',
            ["A::m call strlen('a') #2" => '1', "f call strlen('a') #2" => '1'],
        ];
        yield 'another anonymous class' => [
            '',
            'new class { public int $p = 1; };',
            [
                'A::m new new class {…}' => 'class@anonymous',
                'f new new class {…} #2' => 'class@anonymous',
            ],
        ];
    }

    public function testAnEditInAClosureLeavesTheKeyOfTheCallAroundIt(): void
    {
        $code = '<?php function f(): void { array_map(function (int $i): int { return $i /* a */ + 1; }, [1]); }';

        $before = array_keys($this->getTypes(['a.php' => $code]));

        $this->setUp();
        $after = array_keys($this->getTypes(['a.php' => str_replace('/* a */ + 1', '* 2', $code)]));

        $this->assertSame([
            'f return ',
            'f call array_map(function (int $i): int {…}, [1])',
            'f return function (int $i): int {…}',
        ], $before);
        $this->assertSame($before, $after);
    }

    public function testTheCodeOfAKeyIsAsWritten(): void
    {
        $code = [
            "\$o->p::make(\$o->m('x')->p)",
            "\$o->m('x')::\$p",
            'new $o->p(...$args)',
            "f('x')('y')",
            '($o->p)(2 + 3)',
            '(new A())->m(-(1 + 2) * 3)',
            "\"{\$o->p} and {\$o->m('x')}\"",
            'fn(int &...$i): int => …',
            'static function &(?A $a = null) use (&$o): ?A {…}',
            "match (\$o->m('x')) {…}",
            'new class(1) extends A implements B, C {…}',
        ];

        foreach ($code as $expr) {
            $source = str_replace(
                ['=> …', 'match ($o->m(\'x\')) {…}', '{…}'],
                ['=> 1', 'match (/* a */ $o->m("x")) { 1 => 2 }', '{ /* b */ return 1; }'],
                $expr,
            );

            if (str_contains($expr, 'class')) {
                $source = str_replace('return 1;', 'public int $p = 1;', $source);
            }

            $this->setUp();
            $this->assertArrayHasKey(
                'g assign $x = ' . $expr,
                $this->getTypes(['a.php' => '<?php function g($o, $args) { $x = ' . $source . '; }']),
            );
        }
    }

    public function testTheCodeOfAKeyIsBounded(): void
    {
        $calls = 2_000;
        $keys = array_keys($this->getTypes([
            'a.php' => '<?php final class A { public function m(string $s): self { return $this; } }
                function f(A $a): void { $x = $a' . str_repeat('->m("é")', $calls) . '; $y = $a->m(<<<EOT
                    b
                    c
                    EOT); }',
        ]));

        // A::m, f, the two assignments and the calls
        $this->assertCount($calls + 5, $keys);
        $this->assertContains("f method \$a->m('b\nc')", $keys);

        foreach ($keys as $key) {
            $this->assertLessThan(200, strlen($key));
        }
    }

    public function testTheCodeOfAnAssignmentWithSeveralTargetsIsBounded(): void
    {
        $name = str_repeat('a', 130);
        $keys = array_keys($this->getTypes(['a.php' => '<?php
            foreach ([[1, 2]] as [$' . $name . '1, $' . $name . '2]) {}
            [$' . $name . '1, $' . $name . '2] = [1, 2];']));

        $this->assertCount(4, $keys);

        foreach ($keys as $key) {
            $this->assertLessThanOrEqual(160, strlen($key) - strlen(' assign '));
        }
    }

    public function testAShortenedTextKeepsItsLengthAndItsCharacters(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $text = Text::shorten(str_repeat('a', 60) . '😀' . str_repeat('b', 28 + $i), 80);

            $this->assertLessThanOrEqual(80, strlen($text));
            $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
        }
    }

    public function testNamesWithInvalidBytesAreToldApart(): void
    {
        $files = ["\xFF.php" => '<?php $x = 1;', '%FF.php' => '<?php $x = 1;'];
        $lines = iterator_to_array(
            $this->analyze($files, array_keys($files))->getLines($this->project_analyzer->getCodebase()),
            false,
        );

        $this->assertCount(3, $lines);
        $this->assertNotSame($lines[1], $lines[2]);
        $this->assertStringContainsString('"file":"src/%FF.php"', $lines[1] . $lines[2]);
    }

    public function testTheCodeOfALongExpressionIsToldApartByItsMiddle(): void
    {
        $call = static fn(string $middle): string => 'max(' . implode(', ', array_fill(0, 60, '1')) . ", $middle, "
            . implode(', ', array_fill(0, 60, '1')) . ');';

        $keys = array_keys($this->getTypes(['a.php' => '<?php ' . $call('2') . $call('3') . $call('2')]));

        $this->assertCount(3, $keys);
        $this->assertSame($keys[0] . ' #2', $keys[2]);
        $this->assertStringStartsWith(' call max(1, 1, 1', $keys[0]);
    }

    /**
     * @param array<int, string> $types ways to write the same type
     */
    #[DataProvider('provideCanonicalTypes')]
    public function testATypeHasOneText(array $types, string $expected): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->base_dir = '/srv/app/project/';
        $names = new CanonicalNames($codebase);

        foreach ($types as $type) {
            $this->assertSame($expected, $names->print(Type::parseString($type)));
        }
    }

    public function testPathsHaveSlashesOnWindows(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->base_dir = 'C:\srv\app\project';
        $names = new CanonicalNames($codebase, '\\');

        foreach ([
            'C:\srv\app\project' => "'{root}'",
            'C:\srv\app\project\src\a.php' => "'{root}/src/a.php'",
            'C:\srv\app\project/src\a.php' => "'{root}/src/a.php'",
            'file://C:\srv\app\project\src' => "'file://{root}/src'",
            'file:///C:/srv/app/project/src' => "'file:///{root}/src'",
            'C:\srv\app\autoload.php' => "'{root}/../autoload.php'",
            'C:\srv\other' => "'C:\\\\srv\\\\other'",
            'C:\srv\app\projects' => "'{root}/../projects'",
            'App\Cart' => "'App\\\\Cart'",
        ] as $value => $expected) {
            $this->assertSame($expected, $names->print(Type::getString($value)));
            $this->assertSame(
                'array{' . $expected . ': 1}',
                $names->print(new Union([TKeyedArray::make([$value => Type::getInt(false, 1)])])),
            );
        }

        $this->assertSame('src/a.php', Text::withSlashes('src\a.php', '\\'));
    }

    public function testABackslashIsAnOrdinaryCharacterOnOtherSystems(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->base_dir = '/srv/app/project';
        $names = new CanonicalNames($codebase, '/');

        $this->assertSame("'{root}/src/a\\\\b'", $names->print(Type::getString('/srv/app/project/src/a\b')));
        $this->assertSame("'{root}/../project\\\\b'", $names->print(Type::getString('/srv/app/project\b')));
        $this->assertSame('src/a\b.php', Text::withSlashes('src/a\b.php', '/'));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function provideCanonicalTypes(): iterable
    {
        $root = '/srv/app/project';

        yield 'union' => [['string|int|A', 'A|string|int'], 'A|int|string'];
        yield 'intersection' => [['A&B&C', 'C&A&B', 'B&C&A'], 'A&B&C'];
        yield 'intersection of generics' => [['Z<X&Y>&A', 'A&Z<Y&X>'], 'A&Z<X&Y>'];
        yield 'object shape' => [
            ['object{b: int, a?: string}', 'object{a?: string, b: int}'],
            'object{a?:string, b:int}',
        ];
        yield 'intersection with an object shape' => [
            ['Foo&object{b: int, a: int}', 'object{a: int, b: int}&Foo'],
            'Foo&object{a:int, b:int}',
        ];
        yield 'array shape' => [['array{b: X&Y, a: 1}', 'array{a: 1, b: Y&X}'], 'array{a: 1, b: X&Y}'];
        yield 'paths in the project' => [
            ["'" . $root . "/src/a.php'|'" . $root . "'|'file://" . $root . "/x'"],
            "'file://{root}/x'|'{root}'|'{root}/src/a.php'",
        ];
        yield 'paths next to the project' => [
            ["'/srv/app'|'/srv/app/autoload.php'|'" . $root . "le'"],
            "'{root}/..'|'{root}/../autoload.php'|'{root}/../projectle'",
        ];
        yield 'text that is no path of the project' => [
            ["'https://example.com" . $root . "/login'|'x" . $root . "'|'/srv'|'/'"],
            "'/'|'/srv'|'https://example.com" . $root . "/login'|'x" . $root . "'",
        ];
        yield 'keys that get the same name' => [
            ["array{'" . $root . "/a': 1, '{root}/a': 2}"],
            "array{'{root}/a#2': 2, '{root}/a': 1}",
        ];
        yield 'paths in keys' => [
            ["array{'" . $root . "/a': 1, zz: 2, '-': 3, '/srv/app/b': 4}"],
            "array{'-': 3, '{root}/../b': 4, '{root}/a': 1, zz: 2}",
        ];
    }

    /**
     * @param array<string, string> $files
     * @param list<string>|null $analyzed the files to analyse, all when null
     * @return array<string, Types> the types by key
     */
    private function getTypes(array $files, ?array $analyzed = null): array
    {
        $types_by_key = [];
        $lines = iterator_to_array(
            $this->analyze($files, $analyzed ?? array_keys($files))->getLines($this->project_analyzer->getCodebase()),
            false,
        );
        $this->assertSame('{"format":"psalm-types","version":1}' . "\n", $lines[0]);

        for ($i = 1; $i < count($lines); $i++) {
            /**
             * @var array{in: string, kind: string, expr: string, n?: int, type?: ?string,
             *     types?: list<array{type: ?string, classes: list<string>}>} $entry
             */
            $entry = json_decode($lines[$i], true, 512, JSON_THROW_ON_ERROR);
            $key = $entry['in'] . ' ' . $entry['kind'] . ' ' . $entry['expr']
                . (isset($entry['n']) ? ' #' . $entry['n'] : '');
            $this->assertArrayNotHasKey($key, $types_by_key);

            $this->assertNotSame(array_key_exists('type', $entry), array_key_exists('types', $entry), $key);
            $types_by_key[$key] = $entry['type'] ?? null;

            foreach ($entry['types'] ?? [] as ['type' => $type, 'classes' => $classes]) {
                if (!is_array($types_by_key[$key])) {
                    $types_by_key[$key] = [];
                }

                $types_by_key[$key][(string) $type] = $classes;
            }
        }

        return $types_by_key;
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $analyzed
     */
    private function analyze(array $files, array $analyzed): TypeReport
    {
        $directory = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->eventDispatcher = new EventDispatcher();
        $codebase->config->eventDispatcher->registerClass(TypeReporter::class);
        $report = TypeReporter::start($codebase);

        foreach ($files as $name => $contents) {
            $this->addFile($directory . $name, $contents);
        }

        foreach ($analyzed as $name) {
            $codebase->addFilesToAnalyze([$directory . $name => $directory . $name]);
        }

        $codebase->scanFiles();
        $codebase->config->visitStubFiles($codebase);

        foreach ($analyzed as $name) {
            (new FileAnalyzer(
                $this->project_analyzer,
                $directory . $name,
                $codebase->config->shortenFileName($directory . $name),
            ))->analyze();
        }

        return $report;
    }
}
