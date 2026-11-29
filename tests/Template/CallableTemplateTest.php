<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;

use const DIRECTORY_SEPARATOR;

/**
 * Callable types declaring their own templates: `callable<T>(T): T`, `Closure<T of int = int>(T): T`
 */
final class CallableTemplateTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * The id of a generic callable parses back to the same type, and names the templates by their position
     */
    #[DataProvider('providerTypeIds')]
    public function testTypeIdRoundTrip(string $type_string, string $id): void
    {
        $type = Type::parseString($type_string);

        $this->assertSame($id, $type->getId());

        $parsed = Type::parseString($type->getId());

        $this->assertSame($id, $parsed->getId());
        $this->assertTrue($parsed->equals($type));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerTypeIds(): iterable
    {
        return [
            'identity' => ['Closure<T>(T): T', 'Closure[impure]<T>(T):T'],
            'alphaEquivalent' => ['Closure<TValue>(TValue $value): TValue', 'Closure[impure]<T>(T):T'],
            'boundAndDefault' => ['callable<T of int = 5>(T): T', 'callable[impure]<T of int = 5>(T):T'],
            'superReadAsBound' => ['callable<T super int>(T): T', 'callable[impure]<T of int>(T):T'],
            'pure' => ['pure-Closure<T>(T): T', 'Closure[pure]<T>(T):T'],
            'twoTemplates' => ['callable<A, B,>(A, B): B', 'callable[impure]<T, T2>(T, T2):T2'],
            'nested' => [
                'Closure<A>(A): Closure<B>(B): (A|B)',
                'Closure[impure]<T2>(T2):Closure[impure]<T>(T):(T|T2)',
            ],
            'nestedShadowing' => [
                'Closure<A>(A): Closure<A>(A): A',
                'Closure[impure]<T2>(T2):Closure[impure]<T>(T):T',
            ],
            'boundOnAShadowedTemplate' => [
                'Closure<T of int>(T): Closure<T of string>(T): Closure<T of T>(T): T',
                'Closure[impure]<T3 of int>(T3):Closure[impure]<T2 of string>(T2):Closure[impure]<T of T2>(T):T',
            ],
            'insideList' => ['list<Closure<T>(T): T>', 'list<Closure[impure]<T>(T):T>'],
            'avoidsClassName' => ['Closure<A>(A): T', 'Closure[impure]<T2>(T2):T'],
            'literalLikeAPlaceholder' => ["Closure<A>(A): '@0:0@'", "Closure[impure]<T>(T):'@0:0@'"],
            'classStringOfATemplate' => [
                'Closure<A of object>(class-string<A>): A',
                'Closure[impure]<T of object>(class-string<T>):T',
            ],
            'keyOfATemplate' => [
                'Closure<A of array>(A): key-of<A>',
                'Closure[impure]<T of array<array-key, mixed>>(T):key-of<T>',
            ],
        ];
    }

    public function testAlphaEquivalentTypesAreTheSame(): void
    {
        $this->assertSame(
            Type::parseString('Closure<A, B>(A, B): A')->getId(),
            Type::parseString('Closure<X, Y>(X, Y): X')->getId(),
        );
        $this->assertNotSame(
            Type::parseString('Closure<A, B>(A, B): A')->getId(),
            Type::parseString('Closure<A, B>(A, B): B')->getId(),
        );
        $this->assertNotSame(
            Type::parseString('Closure<A>(A): Closure<B>(A): B')->getKey(),
            Type::parseString('Closure<A>(A): Closure<B>(B): B')->getKey(),
        );
    }

    /**
     * The names of the templates of a callable hide no template of the scope, in a docblock either
     */
    public function testNamesAvoidFreeTemplates(): void
    {
        $type = Type::parseString('Closure<A>(A): list{A, T}', null, ['T' => ['fn-foo' => Type::getMixed()]]);

        $this->assertSame('Closure[impure]<T2>(T2):list{T2, T}', $type->toNamespacedString(null, [], null, false));
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'outerTemplatesInBoundsAndDefaults' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Box {
                        /** @return Closure<U = T>(U=): U */
                        public function withDefault(): Closure {
                            throw new RuntimeException();
                        }
                    }

                    /** @var Box<int> */
                    $box = null;
                    $d = $box->withDefault();
                    $e = $d();

                    /** @var Closure<A>(A): Closure<B of A = A>(B=): B */
                    $f = null;
                    $g = $f(1);
                    $omitted = $g();',
                'assertions' => [
                    '$d===' => 'Closure[impure]<T = int>(T=):T',
                    '$e===' => 'int',
                    '$g===' => 'Closure[impure]<T of 1 = 1>(T=):T',
                    '$omitted===' => '1',
                ],
            ],
            'arrayReduceSpecializesAGenericCallback' => [
                'code' => '<?php
                    /** @var Closure<T>(T, mixed): T */
                    $keep = null;
                    /** @var Closure<T>(T, int): ("next"|T) */
                    $next = null;
                    $a = array_reduce([1, 2], $keep, "init");
                    $b = array_reduce([1, 2], $next, 0);
                    /** @var Closure<A>(A, int): array{A} */
                    $wrap = null;
                    $c = array_reduce([1, 2, 3, 4, 5, 6, 7], $wrap, 0);
                    /** @var Closure<A of int>(A, int): string */
                    $once = null;
                    $d = array_reduce([1], $once, 0);
                    /** @var Closure<A>(A, mixed): 1|Closure<B>(B, mixed): 2 */
                    $either = null;
                    $e = array_reduce([1, 2], $either, 0);',
                'assertions' => [
                    '$a===' => '\'init\'',
                    '$b===' => '\'next\'|0',
                    '$c===' => '0|list{mixed}',
                    '$d===' => '0|string',
                    '$e===' => '0|1|2',
                ],
            ],
            'arrayReduceOfAnyGenericCallback' => [
                'code' => '<?php
                    /** @var Closure<A = "fallback">(A, int): array{A} */
                    $wrap = null;
                    $widened = array_reduce([1, 2, 3, 4, 5, 6, 7], $wrap, 0);
                    /** @var (Closure(int, int): 1)|(Closure<B>(B, int): 2) */
                    $plainFirst = null;
                    $either = array_reduce([1], $plainFirst, 0);',
                'assertions' => [
                    '$widened===' => '0|list{mixed}',
                    '$either===' => '0|1|2',
                ],
            ],
            'arrayReduceFeedsEachCallbackWhatItReturns' => [
                'code' => '<?php
                    /** @var Closure<T of 0|1>(T, int): 1|Closure<U of 0|2>(U, int): 2 */
                    $either = null;
                    $out = array_reduce([10, 20], $either, 0);',
                'assertions' => [
                    '$out===' => '0|1|2',
                ],
            ],
            'genericCallbackInfersTheTemplatesOfTheCall' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param Closure<T>(T): R $cb
                     * @return R
                     */
                    function materialize(Closure $cb): mixed {
                        return $cb(1);
                    }

                    /** @var Closure<U>(U): int */
                    $int = null;
                    /** @var Closure<U>(U): list<U> */
                    $own = null;
                    $fromInt = materialize($int);
                    $fromOwn = materialize($own);',
                'assertions' => [
                    '$fromInt===' => 'int',
                    '$fromOwn===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'genericCallbackParameterInfersATemplateOfTheCall' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param Closure<T>(T, R): T $f
                     * @return R
                     */
                    function onlyGen(Closure $f): mixed {
                        throw new RuntimeException();
                    }

                    /** @var Closure<T>(T, string): T */
                    $g = null;
                    $r = onlyGen($g);',
                'assertions' => [
                    '$r===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericCallbackOfMoreTemplatesInfersTheTemplatesOfTheCall' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param Closure<T>(T): R $cb
                     * @return R
                     */
                    function materialize(Closure $cb): mixed {
                        return $cb(1);
                    }

                    /** @var Closure<U, V = int>(U): string */
                    $more = null;
                    $fromMore = materialize($more);',
                'assertions' => [
                    '$fromMore===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unionCallWithNamedAndUnpackedArguments' => [
                'code' => '<?php
                    /** @var Closure<A of int>(A $arg): A|Closure<B of int>(B $arg): list<B> */
                    $f = null;
                    $r = $f(arg: 1);
                    $s = $f(...[2]);',
                'assertions' => [
                    '$r===' => '1|list<1>',
                    '$s===' => '2|list<2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayMapPadsAndKeepsEveryCallback' => [
                'code' => '<?php
                    /** @var Closure<A, B>(A, B): array{A, B} */
                    $pair = null;
                    $pairs = array_map($pair, [1], ["x", "y"]);

                    /** @var Closure<A>(A): A|Closure<B>(B): list<B> */
                    $either = null;
                    $both = array_map($either, [1]);',
                'assertions' => [
                    '$pairs===' => 'non-empty-list<list{1|null, \'x\'|\'y\'}>',
                    '$both===' => 'list{1|list<1>}',
                ],
            ],
            'arrayMapPadsOnlyTheShorterArrays' => [
                'code' => '<?php
                    /** @var Closure<A, B of string>(A, B): array{A, B} */
                    $pair = null;
                    $keyed = array_map($pair, ["k" => 1], ["a" => "x", "b" => "y"]);
                    $empty = array_map($pair, [], ["x"]);',
                'assertions' => [
                    '$keyed===' => 'non-empty-list<list{1|null, \'x\'|\'y\'}>',
                    '$empty===' => 'list<list{null, \'x\'}>',
                ],
            ],
            'unionOfCallablesDifferingInTheirReturns' => [
                'code' => '<?php
                    /** @var Closure<T>(T): list<T>|Closure<T>(T): list<string> */
                    $f = null;
                    $g = $f;
                    $out = $f(42);',
                'assertions' => [
                    '$g===' => 'Closure[impure]<T>(T):list<T>|Closure[impure]<T>(T):list<string>',
                    '$out===' => 'list<42|string>',
                ],
            ],
            'freeTemplateNamedLikeACallableTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @return Closure<A>(A): list{A, T}
                     */
                    function pairWith($t): Closure {
                        throw new RuntimeException();
                    }

                    $f = pairWith(1);',
                'assertions' => [
                    '$f===' => 'Closure[impure]<T>(T):list{T, 1}',
                ],
            ],
            'arrayMapOfANonGenericUnionAsBefore' => [
                'code' => '<?php
                    /**
                     * @param Closure(int): int|Closure(int): string $plain
                     * @param list<int> $ints
                     * @return list<int>
                     */
                    function plainMap(Closure $plain, array $ints): array {
                        return array_map($plain, $ints);
                    }',
            ],
            'aliasOfAClassNamedLikeATemplate' => [
                'code' => '<?php
                    final class T {}

                    /** @psalm-type GlobalT = T */
                    final class AliasOwner {
                        /** @var Closure<T>(T): GlobalT */
                        public Closure $f;

                        public function __construct() {
                            $this->f = fn(mixed $_x): T => new T();
                        }
                    }

                    $actual = ((new AliasOwner())->f)(1);',
                'assertions' => [
                    '$actual===' => 'T',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aliasOfAnImportedClassNamedLikeATemplate' => [
                'code' => '<?php
                    namespace NS;

                    use stdClass as T;

                    /** @psalm-type ImportedT = T */
                    final class AliasOwner {
                        /** @var \Closure<T>(T): ImportedT */
                        public \Closure $f;

                        public function __construct() {
                            $this->f = fn(mixed $_x): T => new T();
                        }
                    }

                    $actual = ((new AliasOwner())->f)(1);',
                'assertions' => [
                    '$actual===' => 'stdClass',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aliasDeclaringATemplateOfTheSameName' => [
                'code' => '<?php
                    final class T {}

                    /**
                     * @psalm-type Id = Closure<T>(T): T
                     * @psalm-type GlobalT = T
                     */
                    final class AliasOwner {
                        /** @return Closure<T>(T): Id */
                        public static function id(): Closure {
                            throw new RuntimeException();
                        }

                        /** @return Closure<T>(T): list{T, GlobalT} */
                        public static function pair(): Closure {
                            throw new RuntimeException();
                        }
                    }

                    $id = AliasOwner::id()(1)("s");
                    $pair = AliasOwner::pair()(1);',
                'assertions' => [
                    '$id===' => '\'s\'',
                    '$pair===' => 'list{1, T}',
                ],
            ],
            'templateNamedLikeAnAlias' => [
                'code' => '<?php
                    /** @psalm-type T = int */
                    final class AliasOwner {
                        /** @return Closure<T>(T): T */
                        public static function id(): Closure {
                            throw new RuntimeException();
                        }

                        /** @return T|Closure<T>(T): list<T> */
                        public static function either(): int|Closure {
                            throw new RuntimeException();
                        }
                    }

                    $text = AliasOwner::id()("text");
                    $either = AliasOwner::either();',
                'assertions' => [
                    '$text===' => '\'text\'',
                    '$either===' => 'Closure[impure]<T>(T):list<T>|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aliasInAUnionAfterTheReturnTypeOfATemplateNamedLikeIt' => [
                'code' => '<?php
                    /** @psalm-type T = string */
                    final class AliasOwner {
                        /** @return Closure<T>(T): list<T>|T */
                        public static function either(): Closure|string {
                            throw new RuntimeException();
                        }
                    }

                    $either = AliasOwner::either();',
                'assertions' => [
                    '$either===' => 'Closure[impure]<T>(T):list<T>|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boundOfATemplateNamedLikeAnAliasIsTheAlias' => [
                'code' => '<?php
                    /** @psalm-type T = int */
                    final class AliasOwner {
                        /** @return Closure<T of T>(T): T */
                        public static function id(): Closure {
                            throw new RuntimeException();
                        }
                    }

                    $id = AliasOwner::id();',
                'assertions' => [
                    '$id===' => 'Closure[impure]<T of int>(T):T',
                ],
            ],
            'unionCallBindsArgumentsAsPhpDoes' => [
                'code' => '<?php
                    /** @var Closure<T>(T): T|Closure<U>(U): list<U> */
                    $f = null;
                    $extra = $f(1, 2);

                    /** @var Closure<A>(A $arg, A $other =): A|Closure<B>(B $arg, B $other =): list<B> */
                    $g = null;
                    $both = $g(...[1], other: "s");

                    /** @var Closure<A>(A ...$args): A|Closure<B>(B ...$args): list<B> */
                    $h = null;
                    $variadic = $h(custom: 1);',
                'assertions' => [
                    '$extra===' => '1|list<1>',
                    '$both===' => '\'s\'|1|list<\'s\'|1>',
                    '$variadic===' => '1|list<1>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unionCallUnpacksAListOfUnknownLength' => [
                'code' => '<?php
                    /** @var Closure<T>(T): T|Closure<U>(U, U): list<U> */
                    $f = null;
                    /** @var list<int> */
                    $ints = [];
                    $unpacked = $f(...$ints);',
                'assertions' => [
                    '$unpacked===' => 'int|list<int>',
                ],
                'ignored_issues' => ['PossiblyInvalidArgument'],
            ],
            'syntaxForms' => [
                'code' => '<?php
                    namespace NS;

                    final class T {}

                    /**
                     * @param callable<T>(T): T $a
                     * @param callable<T, U,>(T): U $b
                     * @param callable<T of int>(T): T $c
                     * @param callable<T as int>(T): T $d
                     * @param callable<T = int>(T): T $e
                     * @param callable<T of int = int>(T): T $f
                     * @param callable<T super int>(T): T $g
                     * @param callable<T of \Exception super \RuntimeException>(): void $h
                     * @param pure-callable<T>(T): T $i
                     * @param \Closure<T>(T): T $j
                     * @param pure-Closure<T>(T): T $k
                     * @param impure-Closure<T>(T): T $l
                     * @param \Closure[pure]<T>(T): T $m
                     * @param list<\Closure<T>(T): T> $n
                     * @param \Closure(\Closure<T>(T): T): (\Closure<T>(T): T) $o
                     * @return list<mixed>
                     */
                    function forms($a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, array $n, $o): array {
                        return [$a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, $n, $o];
                    }

                    /** @var callable<T>(T): T */
                    $a = null;
                    /** @var callable<T, U,>(T): U */
                    $b = null;
                    /** @var callable<T of int>(T): T */
                    $c = null;
                    /** @var callable<T as int>(T): T */
                    $d = null;
                    /** @var callable<T = int>(T): T */
                    $e = null;
                    /** @var callable<T of int = int>(T): T */
                    $f = null;
                    /** @var callable<T super int>(T): T */
                    $g = null;
                    /** @var callable<T of \Exception super \RuntimeException>(): void */
                    $h = null;
                    /** @var pure-callable<T>(T): T */
                    $i = null;
                    /** @var \Closure<T>(T): T */
                    $j = null;
                    /** @var pure-Closure<T>(T): T */
                    $k = null;
                    /** @var Closure[pure]<T>(T): T */
                    $m = null;
                    /** @var list<\Closure<T>(T): T> */
                    $n = [];
                    /** @var \Closure(\Closure<T>(T): T): (\Closure<T>(T): T) */
                    $o = null;',
                'assertions' => [
                    '$a===' => 'callable[impure]<T>(T):T',
                    '$b===' => 'callable[impure]<T, T2>(T):T2',
                    '$c===' => 'callable[impure]<T of int>(T):T',
                    '$d===' => 'callable[impure]<T of int>(T):T',
                    '$e===' => 'callable[impure]<T = int>(T):T',
                    '$f===' => 'callable[impure]<T of int = int>(T):T',
                    '$g===' => 'callable[impure]<T of int>(T):T',
                    '$h===' => 'callable[impure]<T of Exception>():void',
                    '$i===' => 'callable[pure]<T>(T):T',
                    '$j===' => 'Closure[impure]<T>(T):T',
                    '$k===' => 'Closure[pure]<T>(T):T',
                    '$m===' => 'Closure[pure]<T>(T):T',
                    '$n===' => 'list<Closure[impure]<T>(T):T>',
                    '$o===' => 'Closure[impure](Closure[impure]<T>(T):T):Closure[impure]<T>(T):T',
                ],
            ],
            'sameCallableCalledWithDifferentTypes' => [
                'code' => '<?php
                    /** @param non-empty-list<Closure<T>(T): T> $fs */
                    function first(array $fs): Closure {
                        return $fs[0];
                    }

                    /** @var Closure<T>(T): T */
                    $f = null;
                    $a = $f(1);
                    $b = $f("a");

                    /** @var non-empty-list<Closure<T>(T): T> */
                    $fs = [$f];
                    $c = $fs[0](true);',
                'assertions' => [
                    '$a===' => '1',
                    '$b===' => '\'a\'',
                    '$c===' => 'true',
                ],
            ],
            'callableCalledWithDefaultOrBound' => [
                'code' => '<?php
                    /** @var callable<T = int>(): T */
                    $f = null;
                    /** @var callable<T of string>(): T */
                    $g = null;
                    /** @var callable<T, U = T>(T): U */
                    $h = null;
                    $a = $f();
                    $b = $g();
                    $c = $h(5);',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => '5',
                ],
            ],
            'outerTemplateSubstitutedThrough' => [
                'code' => '<?php
                    /**
                     * @template TFuncRet
                     * @param TFuncRet $mixed
                     * @return Closure<TClosureRet>(TClosureRet $val): (TClosureRet|TFuncRet)
                     */
                    function testFuncClosureMixed($mixed): Closure {
                        return
                            /**
                             * @template TClosureRet
                             * @param TClosureRet $val
                             * @return TClosureRet|TFuncRet
                             */
                            function ($val) use ($mixed) {
                                return $val ?: $mixed;
                            };
                    }

                    $f = testFuncClosureMixed(1);
                    $r = $f("s");',
                'assertions' => [
                    '$f===' => 'Closure[impure]<T>(T):(1|T)',
                    '$r===' => '\'s\'|1',
                ],
            ],
            'nestedGenericClosures' => [
                'code' => '<?php
                    /**
                     * @param Closure<A>(A): Closure<B>(B): (A|B) $f
                     * @return list{Closure<B>(B): (1|B), 1|"x"}
                     */
                    function testNestedClosures(Closure $f): array {
                        $g = $f(1);
                        return [$g, $g("x")];
                    }

                    /** @var Closure<A>(A): Closure<B>(B): (A|B) */
                    $f = null;
                    $g = $f(1);
                    $r = $g("x");',
                'assertions' => [
                    '$f===' => 'Closure[impure]<T2>(T2):Closure[impure]<T>(T):(T|T2)',
                    '$g===' => 'Closure[impure]<T>(T):(1|T)',
                    '$r===' => '\'x\'|1',
                ],
            ],
            'callableTemplateShadowsOuterTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @param Closure<T>(T): T $f
                     * @return list{T, "s"}
                     */
                    function shadow($t, Closure $f): array {
                        return [$t, $f("s")];
                    }

                    /**
                     * @template T
                     */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public $value) {}

                        /**
                         * @param Closure<T>(T): T $f
                         * @return list{T, "s"}
                         */
                        public function apply(Closure $f): array {
                            return [$this->value, $f("s")];
                        }
                    }

                    /** @var Closure<T>(T): T */
                    $id = null;
                    /** @var Box<int> */
                    $box = null;
                    $a = shadow(5, $id);
                    $b = $box->apply($id);',
                'assertions' => [
                    '$a===' => 'list{5, \'s\'}',
                    '$b===' => 'list{int, \'s\'}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOfACallableIsNoClass' => [
                'code' => '<?php
                    namespace NS;

                    final class T {}

                    /** @var \Closure<T>(T): T */
                    $f = null;
                    $a = $f(1);

                    /** @var \Closure<U of T>(U): U */
                    $g = null;
                    $b = $g(new T);',
                'assertions' => [
                    '$a===' => '1',
                    '$b===' => 'NS\T',
                ],
            ],
            'aliasAndPropertyOfGenericCallables' => [
                'code' => '<?php
                    /**
                     * @psalm-type Wrap = Closure<T>(T): list<T>
                     */
                    final class Holder {
                        /** @var pure-Closure<T>(T): T */
                        public Closure $id;

                        /** @var Wrap */
                        public Closure $wrap;

                        /**
                         * @param pure-Closure<T>(T): T $id
                         * @param Wrap $wrap
                         */
                        public function __construct(Closure $id, Closure $wrap) {
                            $this->id = $id;
                            $this->wrap = $wrap;
                        }
                    }

                    /** @var Holder */
                    $holder = null;
                    $a = ($holder->id)(5);
                    $b = ($holder->wrap)("x");',
                'assertions' => [
                    '$a===' => '5',
                    '$b===' => 'list<\'x\'>',
                ],
            ],
            'unionOfGenericCallablesKeepsEveryReturn' => [
                'code' => '<?php
                    /** @var Closure<T>(T): T|Closure<U>(U): list<U> */
                    $f = null;
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '1|list<1>',
                ],
            ],
            'alphaEquivalentCallablesAreTheSame' => [
                'code' => '<?php
                    /** @param Closure<U>(U): U $f */
                    function takes(Closure $f): void {}

                    /** @var Closure<T>(T): T */
                    $f = null;
                    /** @var Closure<V>(V): V */
                    $g = $f;
                    takes($f);
                    $both = [$f, $g];
                    $either = rand(0, 1) ? $f : $g;',
                'assertions' => [
                    '$either===' => 'Closure[impure]<T>(T):T',
                ],
            ],
            'genericCallableFitsItsInstances' => [
                'code' => '<?php
                    /** @param Closure(int): int $f */
                    function takesInt(Closure $f): void {}
                    /** @param Closure<T of int>(T): T $f */
                    function takesBounded(Closure $f): void {}
                    /** @param Closure<A, B>(A, B): A $f */
                    function takesFirst(Closure $f): void {}

                    /** @param Closure<T>(T): T $f */
                    function f(Closure $f, Closure $g): void {
                        takesInt($f);
                        takesBounded($f);
                    }

                    /** @param Closure<X, Y>(X, Y): X $f */
                    function g(Closure $f): void {
                        takesFirst($f);
                    }',
            ],
            'genericFunctionFirstClassCallableFitsAGenericCallable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function id($x) {
                        return $x;
                    }

                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}

                    /** @return Closure<T>(T): T */
                    function make(): Closure {
                        return id(...);
                    }

                    takes(id(...));
                    $f = id(...);
                    takes($f);',
                'assertions' => [
                    '$f===' => 'Closure[impure](mixed):mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateFitsWhatTakesItsWholeBound' => [
                'code' => '<?php
                    /** @param Closure<T of int|string>(T): int $f */
                    function unionBound(Closure $f): void {}

                    /** @param Closure<T of ?object>(T): int $f */
                    function nullableBound(Closure $f): void {}

                    /** @param Closure<T of array-key>(T): int $f */
                    function arrayKeyBound(Closure $f): void {}

                    /** @param Closure(int|string): int $plain */
                    function f(Closure $plain): void {
                        unionBound($plain);
                        unionBound(fn(int|string $x): int => 1);
                        nullableBound(fn(?object $x): int => 1);
                        arrayKeyBound(fn(int|string $x): int => 1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intersectedTemplateFitsWhatTakesItsWholeBound' => [
                'code' => '<?php
                    interface Left extends Countable {}
                    interface Right extends Countable {}

                    /** @param Closure<T of Left|Right>(T&Countable): int $f */
                    function takes(Closure $f): void {}

                    takes(fn(Left|Right $x): int => count($x));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateIntersectedWithAClassFitsTheClass' => [
                'code' => '<?php
                    /** @param Closure<T>(T&Countable): int $f */
                    function takes(Closure $f): void {}

                    takes(fn(Countable $c): int => count($c));',
            ],
            'templatedClosureLiteral' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}

                    $f =
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        function ($x) {
                            return $x;
                        };
                    takes($f);
                    $a = $f(1);

                    takes(
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        fn($x) => $x,
                    );',
                'assertions' => [
                    '$f===' => 'Closure[pure]<T>(T):T',
                    '$a===' => '1',
                ],
            ],
            'arrayMapSpecializesAGenericCallback' => [
                'code' => '<?php
                    /**
                     * @param Closure<T>(T): T $id
                     * @param list<int> $ints
                     * @return list{list<int>, list<string>}
                     */
                    function map(Closure $id, array $ints): array {
                        return [array_map($id, $ints), array_map($id, ["a", "b"])];
                    }

                    /** @var Closure<T>(T): list<T> */
                    $wrap = null;
                    /** @var list<int> */
                    $ints = [];
                    $m = array_map($wrap, $ints);',
                'assertions' => [
                    '$m===' => 'list<list<int>>',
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
            'boundCheckedAtTheCall' => [
                'code' => '<?php
                    /** @param callable<T of int>(T): T $f */
                    function f(callable $f): void {
                        $f("a");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:28 - Argument 1 expects int, but \'a\' provided',
            ],
            'nonGenericClosureIsNoGenericClosure' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}

                    takes(fn(int $x): int => $x);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:27 - Argument 1 of takes expects Closure[impure]<T>(T):T, but Closure[pure](int):int provided',
            ],
            'nonGenericClosureIsNoGenericReturn' => [
                'code' => '<?php
                    /** @return Closure<T>(T): T */
                    function make(): Closure {
                        return fn(int $x): int => $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'boundedIdentityLiteralIsNoGenericClosure' => [
                'code' => '<?php
                    /** @param Closure<T of int>(T): T $f */
                    function takes(Closure $f): void {}

                    takes(fn(int $x): int => $x);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:27 - Argument 1 of takes expects Closure[impure]<T of int>(T):T, but Closure[pure](int):int provided',
            ],
            'narrowerBoundIsNoGenericClosure' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<T of int>(T): T $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T>(T):T, but Closure[impure]<T of int>(T):T provided',
            ],
            'swappedTemplatesAreDifferent' => [
                'code' => '<?php
                    /** @param Closure<A, B>(A, B): B $f */
                    function takesSecond(Closure $f): void {}

                    /** @param Closure<A, B>(A, B): A $f */
                    function f(Closure $f): void {
                        takesSecond($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - Argument 1 of takesSecond expects Closure[impure]<T, T2>(T, T2):T2, but Closure[impure]<T, T2>(T, T2):T provided',
            ],
            'constantReturnIsNoIdentity' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<T>(T): int $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T>(T):T, but Closure[impure]<T>(T):int provided',
            ],
            'defaultsDiffer' => [
                'code' => '<?php
                    /** @param Closure<T = string>(): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<T = int>(): T $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T = string>():T, but Closure[impure]<T = int>():T provided',
            ],
            'instanceOutsideTheBound' => [
                'code' => '<?php
                    /** @param Closure(int): int $f */
                    function takesInt(Closure $f): void {}

                    /** @param Closure<T of string>(T): T $f */
                    function f(Closure $f): void {
                        takesInt($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34 - Argument 1 of takesInt expects Closure[impure](int):int, but Closure[impure]<T of string>(T):T provided',
            ],
            'closureReturningAClassIsNoIdentity' => [
                'code' => '<?php
                    final class T {}

                    /**
                     * @template Outer
                     * @param Outer $outer
                     * @return Closure<Local>(Local): Outer
                     */
                    function constantOf($outer): Closure {
                        return
                            /**
                             * @template Local
                             * @param Local $_x
                             * @return Outer
                             */
                            fn($_x) => $outer;
                    }

                    /** @param Closure<Local>(Local): Local $id */
                    function expectId(Closure $id): void {}

                    expectId(constantOf(new T()));',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:30 - Argument 1 of expectId expects Closure[impure]<T>(T):T, but Closure[impure]<T2>(T2):T provided',
            ],
            'boundOnAShadowedTemplateIsTheMiddleOne' => [
                'code' => '<?php
                    /** @param Closure<T of int>(T): Closure<T of string>(T): Closure<T of T>(T): T $f */
                    function f(Closure $f): void {
                        $f(1)("middle")(42);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:41 - Argument 1 expects \'middle\', but 42 provided',
            ],
            'outerTemplateBoundsAnInnerTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Box {
                        /** @return Closure<U of T>(U): U */
                        public function narrower(): Closure {
                            throw new RuntimeException();
                        }
                    }

                    /** @param Box<int> $box */
                    function f(Box $box): void {
                        $box->narrower()("x");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:42 - Argument 1 expects int, but \'x\' provided',
            ],
            'everyCallableOfAUnionTakesTheArguments' => [
                'code' => '<?php
                    /** @param Closure<A of int>(A): A|Closure(string): string $f */
                    function f(Closure $f): void {
                        $f(1);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The arguments of the call are not accepted by Closure[impure](string):string, which it may call',
            ],
            'defaultOutsideItsBound' => [
                'code' => '<?php
                    /** @param Closure<T of int = string>(): T $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - A default of Closure[impure]<T of int = string>():T is not within the bound of its template',
            ],
            'genericCallbackParameterConstrainsATemplateOfTheCall' => [
                'code' => '<?php
                    /**
                     * @template TItem
                     * @param list<TItem> $items
                     * @param Closure<C>(C, TItem): C $step
                     */
                    function fold(array $items, Closure $step): void {}

                    /** @param Closure<C>(C, string): C $step */
                    function f(Closure $step): void {
                        fold([1, 2], $step);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25 - Type 1|2 should be a subtype of string',
            ],
            'genericCallbackParameterConstrainsASeedBeforeIt' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param R $seed
                     * @param Closure<T>(T, R): T $f
                     */
                    function seedFirst(mixed $seed, Closure $f): void {}

                    /** @param Closure<T>(T, string): T $g */
                    function f(Closure $g): void {
                        seedFirst(5, $g);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25 - Type 5 should be a subtype of string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'genericCallbackParameterConstrainsASeedAfterIt' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param Closure<T>(T, R): T $f
                     * @param R $seed
                     */
                    function seedLast(Closure $f, mixed $seed): void {}

                    /** @param Closure<T>(T, string): T $g */
                    function f(Closure $g): void {
                        seedLast($g, 5);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25 - Type 5 should be a subtype of string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyIsNoTemplateBoundedByArrayKey' => [
                'code' => '<?php
                    /** @param Closure<T of array-key>(T): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure(int|string): array-key $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T of array-key>(T):T, but Closure[impure](int|string):array-key provided',
            ],
            'templateFitsNoPartOfItsBound' => [
                'code' => '<?php
                    /** @param Closure<T of int|string>(T): int $f */
                    function unionBound(Closure $f): void {}

                    /** @param Closure(int): int $f */
                    function f(Closure $f): void {
                        unionBound($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - Argument 1 of unionBound expects Closure[impure]<T of int|string>(T):int, but Closure[impure](int):int provided',
            ],
            'callableTemplateIsNoClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function add($v): void {}

                        /** @return Closure<U>(U): int */
                        public function adder(): Closure {
                            /** @param T $x */
                            $f = function ($x): int {
                                $this->add($x);
                                return 1;
                            };
                            return $f;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36 - The inferred type \'Closure[impure](T:Box as mixed):1\' does not match the declared return type \'Closure[impure]<T>(T):int\' for Box::adder',
            ],
            'untypedClosureLiteralTakesNoClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function add($v): void {}

                        /** @return Closure<U>(U): U */
                        public function adder(): Closure {
                            return function ($x) {
                                $this->add($x);
                                return $x;
                            };
                        }
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:44 - Argument 1 of Box::add cannot be mixed, expecting T:Box as mixed',
                'error_levels' => ['MissingClosureParamType', 'MissingClosureReturnType'],
            ],
            'closureLiteralTemplateIsNoClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function add($v): void {}

                        public function declared(): void {
                            $_f =
                                /**
                                 * @template X
                                 * @param X $x
                                 * @return X
                                 */
                                function ($x) {
                                    $this->add($x);
                                    return $x;
                                };
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:48 - Argument 1 of Box::add expects T:Box as mixed, but X',
            ],
            'returnOnlyTemplateFallsBackWider' => [
                'code' => '<?php
                    /** @param Closure<R of int>(): R $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<R of string|int>(): R $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T of int>():T, but Closure[impure]<T of int|string>():T provided',
            ],
            'requiredParameterIsNoOptionalOne' => [
                'code' => '<?php
                    /** @param Closure<T>(T=): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<T>(T): T $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T>(T=):T, but Closure[impure]<T>(T):T provided',
            ],
            'arrayMapChecksABoundedCallable' => [
                'code' => '<?php
                    /**
                     * @param callable<A of int>(A): A $f
                     * @param non-empty-list<string> $xs
                     */
                    function f(callable $f, array $xs): void {
                        array_map($f, $xs);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35 - Parameter 1 of closure passed to function array_map expects int, but string provided',
            ],
            'returnsOfDifferentListsAreDifferent' => [
                'code' => '<?php
                    /** @param Closure<T>(T): list<int> $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<T>(T): list<string> $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T>(T):list<int>, but Closure[impure]<T>(T):list<string> provided',
            ],
            'optionalParameterInfersNothingWhenLeftOut' => [
                'code' => '<?php
                    /** @param Closure<T of int>(T=): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<T of int|string>(T=): T $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T of int>(T=):T, but Closure[impure]<T of int|string>(T=):T provided',
            ],
            'unionArmRequiringMoreArguments' => [
                'code' => '<?php
                    /** @param Closure<T>(T=): T|Closure<U>(U, U): list<U> $f */
                    function f(Closure $f): void {
                        $f(1);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The arguments of the call are not accepted by Closure[impure]<T>(T, T):list<T>, which it may call',
            ],
            'noUnionArmTakesTheArgument' => [
                'code' => '<?php
                    /** @param Closure<T of int>(T): T|Closure<U of string>(U): U $f */
                    function f(Closure $f): void {
                        $f(false);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The arguments of the call are not accepted by Closure[impure]<T of int>(T):T, which it may call',
            ],
            'unionCallNamedArgumentOverwritesAnother' => [
                'code' => '<?php
                    /** @param Closure<A>(A $arg): A|Closure<B>(B $arg): list<B> $f */
                    function f(Closure $f): void {
                        $f(1, arg: "s");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The arguments of the call are not accepted by Closure[impure]<T>(T):T, which it may call',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unionCallUnpacksAPositionAfterAName' => [
                'code' => '<?php
                    /** @param Closure<A>(A $left, int $right): A|Closure<B>(B $left, int $right): list<B> $f */
                    function f(Closure $f): void {
                        $f(...["right" => 2, 0 => 1]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The arguments of the call are not accepted by Closure[impure]<T>(T, int):T, which it may call',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unionCallMayLackARequiredArgument' => [
                'code' => '<?php
                    /**
                     * @param Closure<T>(T): T|Closure<U>(U, U): list<U> $f
                     * @param list<int> $ints
                     */
                    function f(Closure $f, array $ints): void {
                        $f(...$ints);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The arguments of the call are not accepted by Closure[impure]<T>(T):T, which it may call',
            ],
            'unionCallUnpacksAListOfTheWrongType' => [
                'code' => '<?php
                    /**
                     * @param Closure<T of int>(T): T|Closure<U of int>(U, U): list<U> $f
                     * @param list<string> $strings
                     */
                    function f(Closure $f, array $strings): void {
                        $f(...$strings);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The arguments of the call are not accepted by Closure[impure]<T of int>(T):T, which it may call',
            ],
            'unionCallPassesAValueByReference' => [
                'code' => '<?php
                    /** @param Closure<A of int>(A &$_): A|Closure<B>(B): list<B> $f */
                    function f(Closure $f): void {
                        $f(1);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The arguments of the call are not accepted by Closure[impure]<T of int>(T &$_):T, which it may call',
            ],
            'arrayReduceChecksTheInitialValueForOneElement' => [
                'code' => '<?php
                    /** @param Closure<A of int>(A, int): string $f */
                    function f(Closure $f): void {
                        array_reduce([1], $f, "bad");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:43 - The first param of the closure passed to array_reduce must take \'bad\' but only accepts int',
            ],
            'arrayReduceChecksEveryCallback' => [
                'code' => '<?php
                    /** @param (Closure<A of int>(A, int): int)|(Closure<B of string>(B, int): string) $f */
                    function f(Closure $f): void {
                        array_reduce([1], $f, 0);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:43 - The first param of the closure passed to array_reduce must take 0 but only accepts string',
            ],
            'arrayReduceChecksWhatACallbackReturns' => [
                'code' => '<?php
                    /** @param (Closure<A>(A, int): A)|(Closure<B of int>(B, int): string) $f */
                    function f(Closure $f): void {
                        array_reduce([1, 2], $f, 0);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:46 - The first param of the closure passed to array_reduce must take 0|string but only accepts int',
            ],
            'arrayMapPaddingBreaksABound' => [
                'code' => '<?php
                    /** @param Closure<A of int, B>(A, B): array{A, B} $f */
                    function f(Closure $f): void {
                        array_map($f, [1], ["x", "y"]);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:35 - Parameter 1 of closure passed to function array_map expects int, but possibly different type 1|null provided',
            ],
            'literalsAreNoTemplates' => [
                'code' => '<?php
                    /** @param Closure<T>(T): "@00:0@" $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<T>(T): "@0:0@" $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T>(T):\'@00:0@\', but Closure[impure]<T>(T):\'@0:0@\' provided',
            ],
            'longLiteralsDifferingAfterTheirIds' => [
                'code' => '<?php
                    /** @param Closure<T>(T): "123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890a" $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<T>(T): "123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890b" $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T>(T):\'12345678901234567890123456789012345678901234567890123456789012345678901234567890...\', but Closure[impure]<T>(T):\'12345678901234567890123456789012345678901234567890123456789012345678901234567890...\' provided',
            ],
            'issueOfATypeInAGenericCallableNamesItsTemplate' => [
                'code' => '<?php
                    /** @template T of int */
                    final class Foo {}

                    /** @param Closure<A>(Foo<A, int>): A $f */
                    function f(Closure $f): void {}',
                'error_message' => 'TooManyTemplateParams - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Foo<T, int> has too many template params, expecting 1',
            ],
            'varianceOfACallableTemplate' => [
                'code' => '<?php
                    /** @param callable<covariant T>(T): T $f */
                    function f(callable $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The template of a callable type has no variance, covariant is not allowed',
            ],
            'templatesOfANonCallableType' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param Foo<T>(T): T $f */
                    function f($f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Foo<...>(...) is not a type: only callable and Closure types declare templates before their parameters',
            ],
            'templateDeclaredTwice' => [
                'code' => '<?php
                    /** @param callable<T, T>(T): T $f */
                    function f(callable $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The template T of a callable type is declared twice',
            ],
        ];
    }
}
