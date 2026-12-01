<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use const DIRECTORY_SEPARATOR;

/**
 * Callable types declaring their own templates: `callable<T>(T): T`, `Closure<T of int = int>(T): T`
 */
final class CallableTemplateTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * The id of a generic callable parses back to the same type, and names the templates as written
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
            'namesAsWritten' => ['Closure<TValue>(TValue $value): TValue', 'Closure[impure]<TValue>(TValue):TValue'],
            'boundAndDefault' => ['callable<T of int = 5>(T): T', 'callable[impure]<T of int = 5>(T):T'],
            'superReadAsBound' => ['callable<T super int>(T): T', 'callable[impure]<T of int>(T):T'],
            'pure' => ['pure-Closure<T>(T): T', 'Closure[pure]<T>(T):T'],
            'twoTemplates' => ['callable<A, B,>(A, B): B', 'callable[impure]<A, B>(A, B):B'],
            'nested' => [
                'Closure<A>(A): Closure<B>(B): (A|B)',
                'Closure[impure]<A>(A):Closure[impure]<B>(B):(A|B)',
            ],
            'nestedShadowing' => [
                'Closure<A>(A): Closure<A>(A): A',
                'Closure[impure]<A>(A):Closure[impure]<A>(A):A',
            ],
            'insideList' => ['list<Closure<T>(T): T>', 'list<Closure[impure]<T>(T):T>'],
            'classNextToATemplate' => ['Closure<A>(A): T', 'Closure[impure]<A>(A):T'],
            'classNamedLikeATemplate' => ['Closure<T>(T): \\T', 'Closure[impure]<T2>(T2):T'],
            'literal' => ["Closure<A>(A): 'A'", "Closure[impure]<A>(A):'A'"],
            'classStringOfATemplate' => [
                'Closure<A of object>(class-string<A>): A',
                'Closure[impure]<A of object>(class-string<A>):A',
            ],
            'keyOfATemplate' => [
                'Closure<A of array>(A): key-of<A>',
                'Closure[impure]<A of array<array-key, mixed>>(A):key-of<A>',
            ],
        ];
    }

    public function testAlphaEquivalentTypesAreTheSame(): void
    {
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

        $this->assertSame('Closure[impure]<A>(A):list{A, T}', $type->toNamespacedString(null, [], null, false));

        // a template the signature gets by substitution is none of those the callable declares
        $type = Type::parseString('Closure<T>(T): list{T, U}', null, ['U' => ['fn-foo' => Type::getMixed()]]);
        $template_result = new TemplateResult([], []);
        $template_result->lower_bounds['U']['fn-foo'] = [new TemplateBound(
            new Union([new TTemplateParam('T', Type::getMixed(), 'fn-bar')]),
        )];
        $replaced = TemplateInferredTypeReplacer::replace($type, $template_result, null);

        $this->assertSame(
            'Closure[impure]<T2>(T2):list{T2, T}',
            $replaced->toNamespacedString(null, [], null, false),
        );
    }

    /**
     * A type substituted into the bound of a template of a callable reaches the template where the signature uses it:
     * no template of the scope is left in the type
     */
    public function testSubstitutedBoundReachesTheTemplate(): void
    {
        $type = Type::parseString('Closure<U of T>(U): U', null, ['T' => ['fn-foo' => Type::getMixed()]]);
        $template_result = new TemplateResult([], []);
        $template_result->lower_bounds['T']['fn-foo'] = [new TemplateBound(Type::getInt())];
        $replaced = TemplateInferredTypeReplacer::replace($type, $template_result, null);

        $this->assertSame('Closure[impure]<U of int>(U):U', $replaced->getId());
        $this->assertSame([], $replaced->getTemplateTypes());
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
                    '$d===' => 'Closure[impure]<U = int>(U=):U',
                    '$e===' => 'int',
                    '$g===' => 'Closure[impure]<B of 1 = 1>(B=):B',
                    '$omitted===' => '1',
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
            'unionOfCallablesDifferingInTheirReturns' => [
                'code' => '<?php
                    /** @var Closure<T>(T): list<T>|Closure<T>(T): list<string> */
                    $f = null;
                    $g = $f;
                    $out = $f(42);',
                'assertions' => [
                    '$g===' => 'Closure[impure]<T>(T):list<T>|Closure[impure]<T>(T):list<string>',
                    '$out===' => 'list<mixed|string>',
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
                    '$f===' => 'Closure[impure]<A>(A):list{A, 1}',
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
            'unionOfGenericCallablesAtTheirBounds' => [
                'code' => '<?php
                    /** @var Closure<T>(T): T|Closure<U of int>(U): list<U> */
                    $f = null;
                    $r = $f(1);

                    /** @var Closure<T of int>(T): T|null */
                    $g = null;
                    $s = $g ? $g(5) : null;',
                'assertions' => [
                    '$r===' => 'mixed',
                    '$s===' => '5|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'unionOfGenericCallablesOfOtherReturnsAtTheirBounds' => [
                'code' => '<?php
                    /** @var Closure<T>(T): T|Closure<U>(U): mixed */
                    $f = null;
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'classNamedClosureOfANamespaceTakesTypeParameters' => [
                'code' => '<?php
                    namespace NS;

                    /** @template TValue */
                    final class Closure {}

                    /** @param Closure<int> $f */
                    function takes(Closure $f): void {}

                    /** @param \\Closure<T>(T): T $f */
                    function takesGeneric(\\Closure $f): void {}',
            ],
            'arrayFunctionsCallAGenericCallbackAtItsBounds' => [
                'code' => '<?php
                    /**
                     * @param Closure<T>(T): T $id
                     * @param Closure<T of int>(T, int): T $sum
                     * @param list<int> $ints
                     */
                    function f(Closure $id, Closure $sum, array $ints): void {
                        $mapped = array_map($id, $ints);
                        $reduced = array_reduce($ints, $sum, 0);
                        $filtered = array_filter($ints, $id);
                        /** @psalm-check-type-exact $mapped = list<mixed> */
                        /** @psalm-check-type-exact $reduced = int */
                        /** @psalm-check-type-exact $filtered = array<int<0, max>, int> */
                    }',
            ],
            'substitutedTemplateNamedLikeACallableTemplate' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @param A $a
                     * @return Closure<T>(T): array{A, T}
                     */
                    function wrap($a): Closure {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param T $t
                     * @return list{T, 1}
                     */
                    function g($t): array {
                        $w = wrap($t);
                        /** @psalm-check-type-exact $w = Closure<T2>(T2): list{T, T2} */
                        return $w(1);
                    }

                    /** @var Closure<A>(A): Closure<B>(B): (A|B) */
                    $n = null;
                    /** @var Closure<B>(B): B */
                    $id = null;
                    $captured = $n($id);
                    $r = $captured(5);',
                'assertions' => [
                    '$captured===' => 'Closure[impure]<B2>(B2):(B2|Closure[impure]<B>(B):B)',
                    '$r===' => '5|Closure[impure]<B>(B):B',
                ],
            ],
            'nestedTemplatedClosureLiterals' => [
                'code' => '<?php
                    $f =
                        /**
                         * @template A
                         * @param A $x
                         * @return Closure<B>(B): array{A, B}
                         */
                        function ($x) {
                            return
                                /**
                                 * @template B
                                 * @param B $y
                                 * @return array{A, B}
                                 */
                                function ($y) use ($x) {
                                    return [$x, $y];
                                };
                        };
                    $r = $f(1)("a");',
                'assertions' => [
                    '$f===' => 'Closure[pure]<A>(A):Closure[impure]<B>(B):list{A, B}',
                    '$r===' => 'list{1, \'a\'}',
                ],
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
                    '$b===' => 'callable[impure]<T, U>(T):U',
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
                    '$f===' => 'Closure[impure]<TClosureRet>(TClosureRet):(1|TClosureRet)',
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
                    '$f===' => 'Closure[impure]<A>(A):Closure[impure]<B>(B):(A|B)',
                    '$g===' => 'Closure[impure]<B>(B):(1|B)',
                    '$r===' => '\'x\'|1',
                ],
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
                    $either = rand(0, 1) ? $f : $g;
                    $r = $either(1);',
                'assertions' => [
                    '$either===' => 'Closure[impure]<T>(T):T|Closure[impure]<V>(V):V',
                    '$r===' => '1',
                ],
            ],
            'rankTwoGenericCallableFitsItselfAndItsRenaming' => [
                'code' => '<?php
                    /** @param Closure<A of int>(Closure<B>(B): A): A $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<X of int>(Closure<Y>(Y): X): X $f */
                    function renamed(Closure $f): void {
                        takes($f);
                    }

                    /** @param Closure<T of object>(T, callable<V>(V): V): list<T> $f */
                    function takesObjects(Closure $f): void {}

                    /** @param Closure<T of object>(T, callable<V>(V): V): list<T> $f */
                    function same(Closure $f): void {
                        takesObjects($f);
                    }',
            ],
            'templateOnlyUnderKeyOfFitsItsRenaming' => [
                'code' => '<?php
                    /** @param Closure<T of array>(key-of<T>): key-of<T> $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<U of array>(key-of<U>): key-of<U> $f */
                    function renamed(Closure $f): void {
                        takes($f);
                    }',
            ],
            'propertyOfReorderedAlphaEquivalentCallablesIsInvariant' => [
                'code' => '<?php
                    class A {
                        /** @var (Closure<A>(A): A)|(Closure<B of int>(B): B)|null */
                        public ?Closure $f = null;
                    }

                    final class B extends A {
                        /** @var (Closure<Y of int>(Y): Y)|(Closure<Z>(Z): Z)|null */
                        public ?Closure $f = null;
                    }',
            ],
            'unionOfCallablesWithDefaultsDifferingAfterALongLiteralAtTheirBounds' => [
                'code' => '<?php
                    /**
                     * @param (Closure<T = \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1\'>(): T)|(Closure<U = \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2\'>(): U) $f
                     */
                    function f(Closure $f): bool {
                        return $f() === \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2\';
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'genericCallableOfManyGroupsOfOptionalParametersFitsItsRenaming' => [
                'code' => '<?php
                    /** @param Closure<T>(T $p0=, list<T> $p1=, array<int, T> $p2=, iterable<T> $p3=, ?T $p4=, T|int $p5=, T|string $p6=, T|float $p7=, T|bool $p8=): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<U>(U $p0=, list<U> $p1=, array<int, U> $p2=, iterable<U> $p3=, ?U $p4=, U|int $p5=, U|string $p6=, U|float $p7=, U|bool $p8=): U $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
            ],
            'firstClassCallableFitsAGenericCallableOfManyGroupsOfOptionalParameters' => [
                'code' => '<?php
                    /**
                     * @template X
                     * @param X $p0
                     * @return X
                     */
                    function id(mixed $p0 = null, mixed $p1 = null, mixed $p2 = null, mixed $p3 = null, mixed $p4 = null, mixed $p5 = null, mixed $p6 = null, mixed $p7 = null, mixed $p8 = null): mixed {
                        return $p0;
                    }

                    /** @param Closure<T>(array{v0: T} $p0=, array{v1: T} $p1=, array{v2: T} $p2=, array{v3: T} $p3=, array{v4: T} $p4=, array{v5: T} $p5=, array{v6: T} $p6=, array{v7: T} $p7=, array{v8: T} $p8=): T $f */
                    function takes(Closure $f): void {}

                    takes(id(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyOfAnAlphaEquivalentGenericCallableIsInvariant' => [
                'code' => '<?php
                    class A {
                        /** @var list<Closure<T>(T): T> */
                        public array $ids = [];
                    }

                    final class B extends A {
                        /** @var list<Closure<U>(U): U> */
                        public array $ids = [];
                    }',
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
            'closureIsNoTemplateThatNoParameterNames' => [
                'code' => '<?php
                    /** @param Closure<T>(): T $f */
                    function takes(Closure $f): void {}

                    takes(fn(): int => 1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:27 - Argument 1 of takes expects Closure[impure]<T>():T, but Closure[pure]():1 provided',
            ],
            'closureIsNoReturnTemplateThatNoParameterNames' => [
                'code' => '<?php
                    /** @param Closure<T, U>(T): U $f */
                    function takes(Closure $f): void {}

                    takes(fn(mixed $x): int => 1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:27 - Argument 1 of takes expects Closure[impure]<T, U>(T):U, but Closure[pure](mixed):1 provided',
                'error_levels' => [],
                'php_version' => '8.0',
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
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - Argument 1 of takesSecond expects Closure[impure]<A, B>(A, B):B, but Closure[impure]<A, B>(A, B):A provided',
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
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:30 - Argument 1 of expectId expects Closure[impure]<Local>(Local):Local, but Closure[impure]<Local>(Local):T provided',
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
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:28 - Argument 1 expects string, but 1 provided',
            ],
            'callableTemplateNamedLikeAFunctionTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @param Closure<T>(T): T $f
                     */
                    function shadow($t, Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:31 - The template T of a callable type has the name of a template of the function or method',
            ],
            'callableTemplateNamedLikeAClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param Closure<T>(T): T $f */
                        public function apply(Closure $f): void {}
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36 - The template T of a callable type has the name of a template of Box',
            ],
            'callableTemplateNamedLikeAnAlias' => [
                'code' => '<?php
                    /** @psalm-type T = int */
                    final class AliasOwner {
                        /** @return Closure<T>(T): T */
                        public static function id(): Closure {
                            throw new RuntimeException();
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - The template T of a callable type has the name of a type alias',
            ],
            'closureLiteralTemplateNamedLikeAnOuterTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     */
                    function f($t): void {
                        $_f =
                            /**
                             * @template T
                             * @param T $x
                             * @return T
                             */
                            fn($x) => $x;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29 - Duplicate template param T in docblock for',
            ],
            'unionOfCallablesChecksTheArgumentsAsOfOne' => [
                'code' => '<?php
                    /** @param Closure<T of int>(T): T|Closure<U of string>(U): U $f */
                    function f(Closure $f): void {
                        $f(false);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:28 - Argument 1 cannot be false, false value provided to parameter with type string',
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
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36 - The inferred type \'Closure[impure](T:Box as mixed):1\' does not match the declared return type \'Closure[impure]<U>(U):int\' for Box::adder',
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
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<R of int>():R, but Closure[impure]<R of int|string>():R provided',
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
                'error_message' => 'TooManyTemplateParams - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Foo<A, int> has too many template params, expecting 1',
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
            'callLeavingOutOneOfTwoOptionalArgumentsInfersDifferently' => [
                'code' => '<?php
                    /** @param Closure<T = int>(T=, T=): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<A = int, B = int>(A=, B=): B $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T = int>(T=, T=):T, but Closure[impure]<A = int, B = int>(A=, B=):B provided',
            ],
            'namedArgumentLeavesOutAnEarlierOptionalArgument' => [
                'code' => '<?php
                    /** @param Closure<T = int>(T $a=, T $b=): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<A = int, B = A>(A $a=, B $b=): A $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T = int>(T=, T=):T, but Closure[impure]<A = int, B = A>(A=, B=):A provided',
            ],
            'optionalParametersOfLongLiteralTypesDifferingAfterTheirIdsAreNoGroup' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box {}

                    /** @param Closure<T>(\'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1\' $a=, \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2\' $b=): Box<\'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1\'|\'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2\'> $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<U = (\'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1\'|\'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2\')>(U $a=, U $b=): Box<U> $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:31 - Argument 1 of takes expects',
            ],
            'namedCallOfTooManyGroupsOfOptionalParametersIsNotCompared' => [
                'code' => '<?php
                    /** @param Closure<T>(T $p0=, list<T> $p1=, array<string, T> $p2=, ?T $p3=, T|int $p4=, T|string $p5=, T|bool $p6=, T|float $p7=, non-empty-list<T> $p8=): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<U, V = int>(U $p0=, list<U> $p1=, array<string, U> $p2=, ?U $p3=, U|int $p4=, U|string $p5=, U|bool $p6=, U|float $p7=, non-empty-list<U> $p8=): U $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects',
            ],
            'variadicParameterTakesTheArgumentsANamedCallLeavesOut' => [
                'code' => '<?php
                    /** @param Closure<T>(int $a=, int $b=): int $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<U = string>(U ...$a): U $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T>(int=, int=):int, but Closure[impure]<U = string>(U...):U provided',
            ],
            'variadicParameterMayTakeNoArgument' => [
                'code' => '<?php
                    /** @param Closure<T = int>(T...): T $f */
                    function takes(Closure $f): void {}

                    /** @param Closure<U = int>(U): U $f */
                    function f(Closure $f): void {
                        takes($f);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - Argument 1 of takes expects Closure[impure]<T = int>(T...):T, but Closure[impure]<U = int>(U):U provided',
            ],
            'propertyOfAGenericCallableOfAnotherReturnIsNotInvariant' => [
                'code' => '<?php
                    class A {
                        /** @var list<Closure<T>(T): T> */
                        public array $fs = [];
                    }

                    final class B extends A {
                        /** @var list<Closure<T>(T): mixed> */
                        public array $fs = [];
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:38',
            ],
            'propertyOfACallableWithADefaultDifferingAfterALongLiteralIsNotInvariant' => [
                'code' => '<?php
                    class A {
                        /** @var Closure<T = \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1\'>(): T|null */
                        public ?Closure $f = null;
                    }

                    final class B extends A {
                        /** @var Closure<U = \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2\'>(): U|null */
                        public ?Closure $f = null;
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:41',
            ],
            'templateOfAFunctionNamedLikeAnOwnerKeepsItsOwner' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $x
                     */
                    function callableFactory(int $x): string {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - The inferred type \'T:fn-callablefactory as int\' does not match the declared return type \'string\' for callableFactory',
            ],
            'headerUsesAHiddenTemplate' => [
                'code' => '<?php
                    /** @param Closure<T>(T): Closure<U of T, T>(U, T): U $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The header of a callable type that declares the template T cannot use the template T of a callable type around it',
            ],
            'headerUsesAHiddenTemplateUnderKeyOf' => [
                'code' => '<?php
                    /** @param Closure<T of array>(T): Closure<T of key-of<T>>(T): T $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The header of a callable type that declares the template T cannot use the template T of a callable type around it',
            ],
            'callableTemplateNamedLikeAnImportedAlias' => [
                'code' => '<?php
                    /** @psalm-type Id = int */
                    final class Source {}

                    /** @psalm-import-type Id from Source */
                    final class Uses {
                        /** @param Closure<Id>(Id): Id $f */
                        public function apply(Closure $f): void {}
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - The template Id of a callable type has the name of a type alias',
            ],
            'headerUsesAHiddenTemplateNamedLikeAClass' => [
                'code' => '<?php
                    final class T {}

                    /** @param Closure<T of int>(T): Closure<T of T>(T): T $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The header of a callable type that declares the template T cannot use the template T of a callable type around it',
            ],
        ];
    }
}
