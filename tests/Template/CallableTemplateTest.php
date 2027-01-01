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
            'interfaceStringOfATemplate' => [
                'Closure<A of object>(interface-string<A>): A',
                'Closure[impure]<A of object>(interface-string<A>):A',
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
            'genericCallbackInfersTheTemplatesOfTheCall' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param Closure<T>(T): R $cb
                     * @return R
                     */
                    function materialize(Closure $cb): mixed { return $cb(1); }
                    /**
                     * @template R
                     * @param Closure<T>(T, R): T $f
                     * @return R
                     */
                    function onlyGen(Closure $f): mixed { throw new RuntimeException(); }
                    /** @var Closure<U>(U): int */
                    $int = null;
                    /** @var Closure<U>(U): list<U> */
                    $own = null;
                    /** @var Closure<U, V = int>(U): string */
                    $more = null;
                    /** @var Closure<T>(T, string): T */
                    $g = null;
                    $fromInt = materialize($int);
                    $fromOwn = materialize($own);
                    $fromMore = materialize($more);
                    $r = onlyGen($g);',
                'assertions' => [
                    '$fromInt===' => 'int',
                    '$fromOwn===' => 'mixed',
                    '$fromMore===' => 'string',
                    '$r===' => 'string',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'unionOfGenericCallables' => [
                'code' => '<?php
                    /** @var Closure<T>(T): list<T>|Closure<T>(T): list<string> */
                    $f = null;
                    $g = $f;
                    $out = $f(42);
                    /** @var Closure<T>(T): T|Closure<U of int>(U): list<U> */
                    $h = null;
                    $r = $h(1);
                    /** @var Closure<T of int>(T): T|null */
                    $i = null;
                    $s = $i ? $i(5) : null;
                    /** @var Closure<T>(T): T|Closure<U>(U): mixed */
                    $j = null;
                    $m = $j(1);
                    /**
                     * @param (Closure<T = \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1\'>(): T)|(Closure<U = \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2\'>(): U) $f
                     */
                    function longDefaults(Closure $f): bool { return $f() === \'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2\'; }',
                'assertions' => [
                    '$g===' => 'Closure[impure]<T>(T):list<T>|Closure[impure]<T>(T):list<string>',
                    '$out===' => 'list<mixed|string>',
                    '$r===' => 'mixed',
                    '$s===' => '5|null',
                    '$m===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'genericCallbackOfGenericFunctionsAndMethodsGetsTheElements' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return list<T>
                     */
                    function wrapOne(mixed $x): array { return [$x]; }
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function identity(mixed $value): mixed { return $value; }
                    /**
                     * @template T
                     * @template R
                     * @param list<T> $values
                     * @param Closure(T): R $f
                     * @return list<R>
                     */
                    function map(array $values, Closure $f): array { return array_map($f, $values); }
                    /**
                     * @param Closure<T>(T): T $id
                     * @param Closure<T>(T): list<T> $wrap
                     * @param Closure(int): int|Closure(int): string $plain
                     * @param list<int> $ints
                     * @return list<int>
                     */
                    function f(Closure $id, Closure $wrap, Closure $plain, array $ints): array {
                        $mapped = array_map($id, $ints);
                        $wrapped = array_map($wrap, [1, 2]);
                        $filtered = array_filter($ints, $id);
                        /** @psalm-check-type-exact $mapped = list<int> */
                        /** @psalm-check-type-exact $wrapped = list{list<1|2>, list<1|2>} */
                        /** @psalm-check-type-exact $filtered = array<int<0, max>, int> */
                        return array_map($plain, $ints);
                    }
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template U
                         * @param Closure(T): U $f
                         * @return Collection<U>
                         */
                        public function map(Closure $f): Collection { return new Collection(array_map($f, $this->items)); }
                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }
                    /** @var Closure<T>(T): T */
                    $idClosure = fn(mixed $x): mixed => $x;
                    $c = (new Collection([1, 2]))->map($idClosure);
                    $all = $c->all();
                    /** @var list<int> */
                    $ints = [1, 2];
                    $wrapped = array_map(wrapOne(...), [1, 2]);
                    $mapped = map($ints, identity(...));',
                'assertions' => [
                    '$wrapped===' => 'list{list<1|2>, list<1|2>}',
                    '$mapped===' => 'list<int>',
                    '$c===' => 'Collection<`_1:1|2>',
                    '$all===' => 'list<1|2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableTemplateHidesTemplatesOfTheScope' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @param Closure<T>(T): T $f
                         * @param Closure<U of T>(U): U $i
                         */
                        public function apply(Closure $f, Closure $i): void {
                            $a = $f(true);
                            /** @psalm-check-type-exact $a = true */
                        }
                    }

                    /**
                     * @template T
                     * @param T $x
                     * @param Closure<T>(T): T $f
                     */
                    function functionTemplate(mixed $x, Closure $f): void {
                        $r = $f("s");
                        /** @psalm-check-type-exact $r = "s" */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedNamedFunctionDeclaresItsOwnTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     */
                    function outer(mixed $x): void {
                        /**
                         * @template T
                         * @param T $y
                         * @return T
                         */
                        function inner(mixed $y): mixed { return $y; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallableOfAGenericFunctionTakesItsDefaults' => [
                'code' => '<?php
                    /**
                     * @template T of int = 2
                     * @return list<T>
                     */
                    function items(): array { return []; }
                    $f = items(...);
                    $items = $f();',
                'assertions' => [
                    '$items===' => 'list<2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateOfACallableNamedLikeAClassIsTheTemplate' => [
                'code' => '<?php
                    final class Item { public function count(): int { return 1; } }
                    /** @param Closure<Item>(Item): Item $id */
                    function demo(Closure $id): int {
                        return $id(new Item())->count();
                    }',
            ],
            'referenceATemplatedClosureWritesIsOfTheType' => [
                'code' => '<?php
                    $saved = $out = 0;
                    $write =
                        /**
                         * @template T
                         * @param T $x
                         * @param-out T $out
                         */
                        function (mixed $x, mixed &$out) use (&$saved): void { $saved = $out = $x; };
                    $write(42, $out);',
                'assertions' => [
                    '$out===' => '42',
                    '$saved===' => 'mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableOfATemplateOrAnObjectIsCalledAsItsGenericCallable' => [
                'code' => '<?php
                    /**
                     * @template F of Closure<T>(T): T
                     * @param F $id
                     * @return 5
                     */
                    function fromBound(Closure $id): int { return $id(5); }
                    /**
                     * @param (callable<T>(T): T)&object $id
                     * @return 5
                     */
                    function fromObject(object $id): int { return $id(5); }
                    interface Tag {}
                    /**
                     * @param (callable<T>(T): T)&Tag $id
                     * @return 5
                     */
                    function fromTagged(Tag $id): int { return $id(5); }',
            ],
            'untypedClosureForAGenericCallableOfTemplatesNamedLikeClasses' => [
                'code' => '<?php
                    final class Value {}
                    final class Value2 {}
                    /** @param Closure<Value>(Value): Value $id */
                    function take(Closure $id): void {}
                    take(fn($x) => $x);',
            ],
            'untypedClosureForAGenericCallableOfTemplatesNamedLikeClassesOfTheNamespace' => [
                'code' => '<?php
                    namespace Space;
                    final class Value {}
                    final class Value2 {}
                    /** @param \\Closure<Value>(Value): Value $id */
                    function take(\\Closure $id): void {}
                    take(fn($x) => $x);',
            ],
            'referenceAClosureWritesIsOfTheBoundOfTheBoundOfItsTemplate' => [
                'code' => '<?php
                    function probe(): int {
                        $local = 0;
                        $f =
                            /**
                             * @template T of int
                             * @template U of T
                             * @param U $x
                             */
                            function (int $x) use (&$local): void { $local = $x; };
                        $f(5);
                        /** @psalm-check-type-exact $local = int */
                        return $local;
                    }',
            ],
            'closureLiteralDeclaringTemplatesGivenForAGenericCallable' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function accept(Closure $f): void {}
                    accept(
                        /**
                         * @template X
                         * @param X $x
                         * @return X
                         */
                        static fn(mixed $x): mixed => $x,
                    );',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateNoArgumentNamesStandsForItsDefaultOrBound' => [
                'code' => '<?php
                    /** @param Closure<T>(): T $f */
                    function takesAny(Closure $f): void {}
                    takesAny(fn(): int => 1);
                    /** @param Closure(string=): (int|string) $f */
                    function takeOptional(Closure $f): void {}
                    /** @param Closure<T = int>(T=): T $id */
                    function optional(Closure $id): void { takeOptional($id); }
                    /** @param Closure<T of int = 0>(): T $f */
                    function maker(Closure $f): void {}
                    /** @param Closure(): 0 $f */
                    function zero(Closure $f): void { maker($f); }',
            ],
            'arrayMapCallsAGenericCallbackOfAUnionOrOfSpreadArraysAtItsBounds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function keep(mixed $x): mixed { return $x; }
                    final class Label { public function __invoke(int $x): string { return "s"; } }
                    /** @param non-empty-list<non-empty-list<int>> $arrays */
                    function map(bool $flag, array $arrays): void {
                        $cb = $flag ? keep(...) : new Label();
                        $union = array_map($cb, [1]);
                        $spread = array_map(keep(...), ...$arrays);
                        /** @psalm-check-type-exact $union = list{mixed} */
                        /** @psalm-check-type-exact $spread = list<mixed> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'untypedClosureLiteralForAGenericCallableIsGeneric' => [
                'code' => '<?php
                    final class Value {}
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<T>(T, T): list<T> $f */
                    function takesPair(Closure $f): void {}
                    /** @param Closure<Value>(Value): Value $cb */
                    function takesValue(Closure $cb): void {}
                    final class IntHost {
                        /** @param Closure<T of int>(T): T $cb */
                        public function take(Closure $cb): void {}
                    }
                    final class StringHost {
                        /** @param Closure<T of string>(T): T $cb */
                        public function take(Closure $cb): void {}
                    }
                    takes(fn($x) => $x);
                    takes(function ($x) { return $x; });
                    takesPair(fn($a, $b) => [$a, $b]);
                    takesValue(fn($x) => $x);
                    /**
                     * @template T
                     * @param T $t
                     */
                    function outer(mixed $t): void {
                        takes(function ($x) use ($t) {
                            /** @psalm-check-type-exact $t = T */
                            return $x;
                        });
                    }
                    $host = new IntHost();
                    for ($i = 0; $i < 2; $i++) {
                        $host->take(static fn($x) => $x);
                        $host = new StringHost();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallablesOfGenericFunctionsFitGenericCallables' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function id($x) { return $x; }
                    /**
                     * @template T of int
                     * @param T $x
                     * @return T
                     */
                    function intId(int $x): int { return $x; }
                    /**
                     * @template T
                     * @param T $value
                     * @param-out T $output
                     */
                    function assignValue(mixed $value, mixed &$output): void { $output = $value; }
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<T of int>(T): T $f */
                    function takesBounded(Closure $f): void {}
                    /** @return Closure<T>(T): T */
                    function make(): Closure { return id(...); }
                    takes(id(...));
                    $f = id(...);
                    takes($f);
                    takesBounded(intId(...));
                    $bounded = intId(...);
                    $assign = assignValue(...);
                    $out = null;
                    $assign(42, $out);',
                'assertions' => [
                    '$f===' => 'Closure[impure]<T>(T):T',
                    '$bounded===' => 'Closure[impure]<T of int>(T):T',
                    '$out===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templatedVariadicFirstClassCallableBindsItsTemplateFromEveryParamItTakes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T ...$xs
                     * @return list<T>
                     */
                    function collect(...$xs): array { return array_values($xs); }

                    /**
                     * @template T
                     * @param T ...$xs
                     * @return list<T>
                     */
                    function tail(int $n, ...$xs): array { return array_values($xs); }

                    /** @param Closure(int, string): list<int|string> $f */
                    function takeCollect(Closure $f): void {}

                    /** @param Closure(int, int, string): list<int|string> $f */
                    function takeTail(Closure $f): void {}

                    /** @param callable(int, string): list<int|string> $f */
                    function takeCallable(callable $f): void {}

                    takeCollect(collect(...));
                    takeTail(tail(...));
                    takeCallable(collect(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateOfAFirstClassCallableBindsFromTheVariadicParamOfTheExpectedClosure' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param T $a
                     * @param U $b
                     * @return array{T, U}
                     */
                    function pair($a, $b): array { return [$a, $b]; }

                    /**
                     * @template R
                     * @param Closure(string...): R $f
                     * @return R
                     */
                    function apply(Closure $f) { return $f("a", "b"); }

                    $r = apply(pair(...));',
                'assertions' => [
                    '$r===' => 'list{string, string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classNamedClosureOfANamespaceAndAnImportedClassNamedLikeATemplate' => [
                'code' => '<?php
                    namespace NS;
                    use stdClass as T;
                    /** @template TValue */
                    final class Closure {}
                    /** @param Closure<int> $f */
                    function takes(Closure $f): void {}
                    /** @param \\Closure<T>(T): T $f */
                    function takesGeneric(\\Closure $f): void {}
                    /** @psalm-type ImportedT = T */
                    final class AliasOwner {
                        /** @var \\Closure<T>(T): ImportedT */
                        public \\Closure $f;
                        public function __construct() { $this->f = fn(mixed $_x): T => new T(); }
                    }
                    $actual = ((new AliasOwner())->f)(1);',
                'assertions' => [
                    '$actual===' => 'stdClass',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatesNamedLikeAClassAndItsAliases' => [
                'code' => '<?php
                    final class T {}
                    /**
                     * @psalm-type Id = Closure<T>(T): T
                     * @psalm-type GlobalT = T
                     */
                    final class AliasOwner {
                        /** @var Closure<T>(T): GlobalT */
                        public Closure $f;
                        public function __construct() { $this->f = fn(mixed $_x): T => new T(); }
                        /** @return Closure<T>(T): Id */
                        public static function id(): Closure { throw new RuntimeException(); }
                        /** @return Closure<T>(T): list{T, GlobalT} */
                        public static function pair(): Closure { throw new RuntimeException(); }
                    }
                    $actual = ((new AliasOwner())->f)(1);
                    $id = AliasOwner::id()(1)("s");
                    $pair = AliasOwner::pair()(1);
                    /** @var Closure<T>(T): T */
                    $a = null;
                    $b = $a(1);
                    /** @var Closure<U of T>(U): U */
                    $c = null;
                    $d = $c(new T);',
                'assertions' => [
                    '$actual===' => 'T',
                    '$id===' => '\'s\'',
                    '$pair===' => 'list{1, T}',
                    '$b===' => '1',
                    '$d===' => 'T',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedClosureLiterals' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}
                    $f =
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        function ($x) { return $x; };
                    takes($f);
                    $a = $f(1);
                    takes(
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        fn($x) => $x,
                    );
                    $nested =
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
                                function ($y) use ($x) { return [$x, $y]; };
                        };
                    $r = $nested(1)("a");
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
                            function ($val) use ($mixed) { return $val ?: $mixed; };
                    }
                    $g = testFuncClosureMixed(1);
                    $s = $g("s");',
                'assertions' => [
                    '$f===' => 'Closure[pure]<T>(T):T',
                    '$a===' => '1',
                    '$nested===' => 'Closure[pure]<A>(A):Closure[impure]<B>(B):list{A, B}',
                    '$r===' => 'list{1, \'a\'}',
                    '$g===' => 'Closure[impure]<TClosureRet>(TClosureRet):(1|TClosureRet)',
                    '$s===' => '\'s\'|1',
                ],
            ],
            'nestedGenericCallablesAndTemplatesNamedLikeThoseOfTheScope' => [
                'code' => '<?php
                    /**
                     * @param Closure<A>(A): Closure<B>(B): (A|B) $f
                     * @return list{Closure<B>(B): (1|B), 1|"x"}
                     */
                    function testNestedClosures(Closure $f): array { $g = $f(1); return [$g, $g("x")]; }
                    /**
                     * @param Closure<A>(A): Closure<B>(B): (A|B) $nested
                     * @param callable<T of object>(class-string<T>): list<T> $factory
                     */
                    function f(Closure $nested, callable $factory): void {
                        $either = $nested("s")(1);
                        $objects = $factory(DateTimeImmutable::class);
                        /** @psalm-check-type-exact $either = 1|"s" */
                        /** @psalm-check-type-exact $objects = list<DateTimeImmutable> */
                    }
                    /**
                     * @template T
                     * @param T $t
                     * @return Closure<A>(A): list{A, T}
                     */
                    function pairWith($t): Closure { throw new RuntimeException(); }
                    /**
                     * @template A
                     * @param A $a
                     * @return Closure<T>(T): array{A, T}
                     */
                    function wrap($a): Closure { throw new RuntimeException(); }
                    /**
                     * @template T
                     * @param T $t
                     * @return list{T, 1}
                     */
                    function h($t): array {
                        $w = wrap($t);
                        /** @psalm-check-type-exact $w = Closure<T2>(T2): list{T, T2} */
                        return $w(1);
                    }
                    $paired = pairWith(1);
                    /** @var Closure<A>(A): Closure<B>(B): (A|B) */
                    $f = null;
                    $g = $f(1);
                    $r = $g("x");
                    /** @var Closure<B>(B): B */
                    $id = null;
                    $captured = $f($id);
                    $s = $captured(5);',
                'assertions' => [
                    '$paired===' => 'Closure[impure]<A>(A):list{A, 1}',
                    '$f===' => 'Closure[impure]<A>(A):Closure[impure]<B>(B):(A|B)',
                    '$g===' => 'Closure[impure]<B>(B):(1|B)',
                    '$r===' => '\'x\'|1',
                    '$captured===' => 'Closure[impure]<B2>(B2):(B2|Closure[impure]<B>(B):B)',
                    '$s===' => '5|Closure[impure]<B>(B):B',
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
                     * @param callable<T of int>(T): T $g
                     * @param callable<T of \\Exception>(): void $h
                     * @param pure-callable<T>(T): T $i
                     * @param \\Closure<T>(T): T $j
                     * @param pure-Closure<T>(T): T $k
                     * @param impure-Closure<T>(T): T $l
                     * @param \\Closure[pure]<T>(T): T $m
                     * @param list<\\Closure<T>(T): T> $n
                     * @param \\Closure(\\Closure<T>(T): T): (\\Closure<T>(T): T) $o
                     */
                    function forms($a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, array $n, $o): void {
                        /** @psalm-check-type-exact $a = callable<T>(T): T */
                        /** @psalm-check-type-exact $b = callable<T, U>(T): U */
                        /** @psalm-check-type-exact $c = callable<T of int>(T): T */
                        /** @psalm-check-type-exact $d = callable<T of int>(T): T */
                        /** @psalm-check-type-exact $e = callable<T = int>(T): T */
                        /** @psalm-check-type-exact $f = callable<T of int = int>(T): T */
                        /** @psalm-check-type-exact $g = callable<T of int>(T): T */
                        /** @psalm-check-type-exact $h = callable<T of \\Exception>(): void */
                        /** @psalm-check-type-exact $i = pure-callable<T>(T): T */
                        /** @psalm-check-type-exact $j = Closure<T>(T): T */
                        /** @psalm-check-type-exact $k = pure-Closure<T>(T): T */
                        /** @psalm-check-type-exact $l = impure-Closure<T>(T): T */
                        /** @psalm-check-type-exact $m = pure-Closure<T>(T): T */
                        /** @psalm-check-type-exact $n = list<Closure<T>(T): T> */
                        /** @psalm-check-type-exact $o = Closure(Closure<T>(T): T): Closure<T>(T): T */
                    }
                    /** @var callable<T>(T): T */
                    $a = null;
                    /** @var callable<T of int>(T): T */
                    $b = null;
                    /** @var pure-Closure<T>(T): T */
                    $c = null;
                    /** @var Closure[pure]<T>(T): T */
                    $d = null;
                    /** @var \\Closure(\\Closure<T>(T): T): (\\Closure<T>(T): T) */
                    $e = null;',
                'assertions' => [
                    '$a===' => 'callable[impure]<T>(T):T',
                    '$b===' => 'callable[impure]<T of int>(T):T',
                    '$c===' => 'Closure[pure]<T>(T):T',
                    '$d===' => 'Closure[pure]<T>(T):T',
                    '$e===' => 'Closure[impure](Closure[impure]<T>(T):T):Closure[impure]<T>(T):T',
                ],
            ],
            'superInANameIsNoLowerBound' => [
                'code' => '<?php
                    namespace NS;
                    final class super {}
                    final class superset {}
                    /**
                     * @param callable<T of superset>(T): super $a
                     * @param \\Closure(int, super): super $b
                     */
                    function forms($a, $b): void {
                        /** @psalm-check-type-exact $a = callable<T of superset>(T): super */
                        /** @psalm-check-type-exact $b = \\Closure(int, super): super */
                    }',
            ],
            'classNamedLikeAKeywordBoundsATemplate' => [
                'code' => '<?php
                    namespace NS;
                    final class super {}
                    final class of {}
                    /** @var callable<T of super>(T): T */
                    $a = null;
                    /** @var callable<T = super>(T): T */
                    $b = null;
                    /** @var callable<T of super = super >(T): T */
                    $c = null;
                    /** @var callable<T of of = of>(of): of */
                    $d = null;',
                'assertions' => [
                    '$a===' => 'callable[impure]<T of NS\super>(T):T',
                    '$b===' => 'callable[impure]<T = NS\super>(T):T',
                    '$c===' => 'callable[impure]<T of NS\super = NS\super>(T):T',
                    '$d===' => 'callable[impure]<T of NS\of = NS\of>(NS\of):NS\of',
                ],
            ],
            'classNamedLikeAKeywordBoundsATemplateInTheGlobalNamespace' => [
                'code' => '<?php
                    final class super {}
                    final class of {}
                    /** @var callable<T of super>(T): T */
                    $a = null;
                    /** @var callable<T of of = of>(of): of */
                    $b = null;',
                'assertions' => [
                    '$a===' => 'callable[impure]<T of super>(T):T',
                    '$b===' => 'callable[impure]<T of of = of>(of):of',
                ],
            ],
            'genericCallableIsInstantiatedAtEachCall' => [
                'code' => '<?php
                    /** @param non-empty-list<Closure<T>(T): T> $fs */
                    function first(array $fs): Closure { return $fs[0]; }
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
                        public function __construct(Closure $id, Closure $wrap) { $this->id = $id; $this->wrap = $wrap; }
                    }
                    /** @var Closure<T>(T): T */
                    $f = null;
                    $a = $f(1);
                    $b = $f("a");
                    /** @var non-empty-list<Closure<T>(T): T> */
                    $fs = [$f];
                    $c = $fs[0](true);
                    /** @var Holder */
                    $holder = null;
                    $d = ($holder->id)(5);
                    $e = ($holder->wrap)("x");',
                'assertions' => [
                    '$a===' => '1',
                    '$b===' => '\'a\'',
                    '$c===' => 'true',
                    '$d===' => '5',
                    '$e===' => 'list<\'x\'>',
                ],
            ],
            'boundsAndDefaultsOfTheTemplatesTakeWhatTheCallInferred' => [
                'code' => '<?php
                    /**
                     * @template U
                     * @param U $u
                     * @param Closure<S of U>(S): S $f
                     * @return U
                     */
                    function viaFn(mixed $u, Closure $f): mixed { return $f($u); }
                    /**
                     * @template T
                     */
                    final class Box {
                        /** @return Closure<U = T>(U=): U */
                        public function withDefault(): Closure { throw new RuntimeException(); }
                        /** @param Closure<S of T>(S): S $f */
                        public function bounded(Closure $f): void {}
                    }
                    /** @var Box<int> */
                    $box = null;
                    $d = $box->withDefault();
                    $e = $d();
                    /** @var Closure<A>(A): Closure<B of A = A>(B=): B */
                    $f = null;
                    $g = $f(1);
                    $omitted = $g();
                    /** @var callable<T = int>(): T */
                    $h = null;
                    /** @var callable<T of string>(): T */
                    $i = null;
                    /** @var callable<T, U = T>(T): U */
                    $j = null;
                    $k = $h();
                    $l = $i();
                    $m = $j(5);
                    /** @var Closure<S of int>(S): S */
                    $ints = static fn(mixed $x): mixed => $x;
                    $r = viaFn(1, $ints);
                    $box->bounded($ints);
                    $box->bounded(function ($s) { return $s; });',
                'assertions' => [
                    '$d===' => 'Closure[impure]<U = int>(U=):U',
                    '$e===' => 'int',
                    '$g===' => 'Closure[impure]<B of 1 = 1>(B=):B',
                    '$omitted===' => '1',
                    '$k===' => 'int',
                    '$l===' => 'string',
                    '$m===' => '5',
                    '$r===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericCallableFitsItsRenamingAndItsInstances' => [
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
                    /** @param Closure<A of int>(Closure<B>(B): A): A $f */
                    function takesRankTwo(Closure $f): void {}
                    /** @param Closure<X of int>(Closure<Y>(Y): X): X $f */
                    function renamedRankTwo(Closure $f): void { takesRankTwo($f); }
                    /** @param Closure<T of object>(T, callable<V>(V): V): list<T> $f */
                    function takesObjects(Closure $f): void {}
                    /** @param Closure<T of object>(T, callable<V>(V): V): list<T> $f */
                    function sameObjects(Closure $f): void { takesObjects($f); }
                    /** @param Closure<T of array>(key-of<T>): key-of<T> $f */
                    function takesKeyOf(Closure $f): void {}
                    /** @param Closure<U of array>(key-of<U>): key-of<U> $f */
                    function renamedKeyOf(Closure $f): void { takesKeyOf($f); }
                    /** @param Closure(int): int $f */
                    function takesInt(Closure $f): void {}
                    /** @param Closure<T of int>(T): T $f */
                    function takesBounded(Closure $f): void {}
                    /** @param Closure<A, B>(A, B): A $f */
                    function takesFirst(Closure $f): void {}
                    /** @param Closure<T>(T): T $f */
                    function instances(Closure $f): void { takesInt($f); takesBounded($f); }
                    /** @param Closure<X, Y>(X, Y): X $f */
                    function renamedFirst(Closure $f): void { takesFirst($f); }',
                'assertions' => [
                    '$either===' => 'Closure[impure]<T>(T):T|Closure[impure]<V>(V):V',
                ],
            ],
            'genericCallableOfManyGroupsOfOptionalParametersFitsItsRenaming' => [
                'code' => '<?php
                    function id(mixed $p0 = null, mixed $p1 = null, mixed $p2 = null, mixed $p3 = null, mixed $p4 = null, mixed $p5 = null, mixed $p6 = null, mixed $p7 = null, mixed $p8 = null): mixed {
                        return $p0;
                    }
                    /** @param Closure<T>(T $p0=, list<T> $p1=, array<int, T> $p2=, iterable<T> $p3=, ?T $p4=, T|int $p5=, T|string $p6=, T|float $p7=, T|bool $p8=): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<U>(U $p0=, list<U> $p1=, array<int, U> $p2=, iterable<U> $p3=, ?U $p4=, U|int $p5=, U|string $p6=, U|float $p7=, U|bool $p8=): U $f */
                    function f(Closure $f): void { takes($f); }
                    /** @param Closure<T>(array{v0: T} $p0=, array{v1: T} $p1=, array{v2: T} $p2=, array{v3: T} $p3=, array{v4: T} $p4=, array{v5: T} $p5=, array{v6: T} $p6=, array{v7: T} $p7=, array{v8: T} $p8=): T $f */
                    function takesArrays(Closure $f): void {}
                    takesArrays(id(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateFitsWhatTakesItsWholeBound' => [
                'code' => '<?php
                    interface Left extends Countable {}
                    interface Right extends Countable {}
                    /** @param Closure<T of int|string>(T): int $f */
                    function unionBound(Closure $f): void {}
                    /** @param Closure<T of ?object>(T): int $f */
                    function nullableBound(Closure $f): void {}
                    /** @param Closure<T of array-key>(T): int $f */
                    function arrayKeyBound(Closure $f): void {}
                    /** @param Closure<T of Left|Right>(T&Countable): int $f */
                    function intersectedBound(Closure $f): void {}
                    /** @param Closure<T>(T&Countable): int $f */
                    function intersectedWithAClass(Closure $f): void {}
                    /** @param Closure(int|string): int $plain */
                    function f(Closure $plain): void {
                        unionBound($plain);
                        unionBound(fn(int|string $x): int => 1);
                        nullableBound(fn(?object $x): int => 1);
                        arrayKeyBound(fn(int|string $x): int => 1);
                        intersectedBound(fn(Left|Right $x): int => count($x));
                        intersectedWithAClass(fn(Countable $c): int => count($c));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAlphaEquivalentGenericCallablesIsInvariant' => [
                'code' => '<?php
                    class A {
                        /** @var (Closure<A>(A): A)|(Closure<B of int>(B): B)|null */
                        public ?Closure $f = null;
                        /** @var list<Closure<T>(T): T> */
                        public array $ids = [];
                    }
                    final class B extends A {
                        /** @var (Closure<Y of int>(Y): Y)|(Closure<Z>(Z): Z)|null */
                        public ?Closure $f = null;
                        /** @var list<Closure<U>(U): U> */
                        public array $ids = [];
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
            'unionOfCallablesChecksTheArgumentsAsOfOne' => [
                'code' => '<?php
                    /** @param Closure<T of int>(T): T|Closure<U of string>(U): U $f */
                    function f(Closure $f): void {
                        $f(false);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:28 - Argument 1 cannot be false, false value provided to parameter with type string',
            ],
            'boundCheckedAtTheCall' => [
                'code' => '<?php
                    /** @param callable<T of int>(T): T $f */
                    function f(callable $f): void { $f("a"); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:56 - Argument 1 expects int, but \'a\' provided',
            ],
            'nonGenericClosureIsNoGenericClosure' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}
                    takes(fn(int $x): int => $x);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:27 - Argument 1 of takes expects Closure[impure]<T>(T):T, but Closure[pure](int):int provided',
            ],
            'untypedClosureLiteralForAGenericCallableKnowsNothingOfItsParameter' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}
                    takes(fn($x) => 1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:27 - Argument 1 of takes expects Closure[impure]<T>(T):T, but Closure[pure]<T>(T):1 provided',
            ],
            'genericCallbackGivenAConstructionKeepsItsTypeVariables' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $x */
                        public function __construct(private mixed $x) {}
                        /** @param T $v */
                        public function put(mixed $v): void { $this->x = $v; }
                        /** @return T */
                        public function get(): mixed { return $this->x; }
                    }
                    /**
                     * @template X
                     * @template Y
                     * @param X $x
                     * @param Closure(X): Y $cb
                     * @return Y
                     */
                    function pass(mixed $x, Closure $cb): mixed { return $cb($x); }
                    function takesInt(int $i): void {}
                    /** @var Closure<U>(Box<U>): Box<U> */
                    $id = fn(mixed $x): mixed => $x;
                    $box = new Box(1);
                    $alias = pass($box, $id);
                    $box->put("bad");
                    takesInt($alias->get());',
                'error_message' => 'Argument 1 of takesInt cannot be \'bad\'|1|mixed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'untypedClosureLiteralWithADefaultIsNotGeneric' => [
                'code' => '<?php
                    /** @param Closure<T of int = 0>(T=): T $cb */
                    function take(Closure $cb): int { return $cb(); }
                    take(fn($x = null) => $x);',
                'error_message' => 'MixedArgumentTypeCoercion',
                'error_levels' => ['MissingClosureParamType', 'MissingClosureReturnType'],
            ],
            'untypedVariadicClosureLiteralIsNotGeneric' => [
                'code' => '<?php
                    /** @param Closure<T>(int, T): int $cb */
                    function take(Closure $cb): int { return $cb(7, "bad"); }
                    take(fn(...$args) => intdiv($args[1], 2));',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:49',
                'error_levels' => ['MissingClosureParamType', 'MissingClosureReturnType'],
            ],
            'firstClassCallableOfAGenericFunctionFitsNoInstanceItBreaks' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function identity(mixed $value): mixed { return $value; }
                    /** @param callable(int): string $f */
                    function takeIntToString(callable $f): void {}
                    takeIntToString(identity(...));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'templatedVariadicFirstClassCallableFitsNoInstanceItBreaks' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T ...$xs
                     * @return list<T>
                     */
                    function collect(...$xs): array { return array_values($xs); }

                    /** @param Closure(int, string): list<int> $f */
                    function takeInts(Closure $f): void {}

                    takeInts(collect(...));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'limitAfterALimitInANamespace' => [
                'code' => '<?php
                    namespace N;
                    /** @param \Closure<T of int of string>(T): T $f */
                    function f(\Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Invalid declaration of the template T',
            ],
            'limitAfterALimitInTheGlobalNamespace' => [
                'code' => '<?php
                    final class of {}
                    /** @param Closure<T of of of string>(T): T $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Invalid declaration of the template T',
            ],
            'nonGenericClosureIsNoGenericReturn' => [
                'code' => '<?php
                    /** @return Closure<T>(T): T */
                    function make(): Closure { return fn(int $x): int => $x; }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'narrowerBoundIsNoGenericClosure' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<T of int>(T): T $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T>(T):T, but Closure[impure]<T of int>(T):T provided',
            ],
            'swappedTemplatesAreDifferent' => [
                'code' => '<?php
                    /** @param Closure<A, B>(A, B): B $f */
                    function takesSecond(Closure $f): void {}
                    /** @param Closure<A, B>(A, B): A $f */
                    function f(Closure $f): void { takesSecond($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:64 - Argument 1 of takesSecond expects Closure[impure]<A, B>(A, B):B, but Closure[impure]<A, B>(A, B):A provided',
            ],
            'constantReturnIsNoIdentity' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<T>(T): int $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T>(T):T, but Closure[impure]<T>(T):int provided',
            ],
            'defaultsDiffer' => [
                'code' => '<?php
                    /** @param Closure<T = string>(): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<T = int>(): T $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T = string>():T, but Closure[impure]<T = int>():T provided',
            ],
            'instanceOutsideTheBound' => [
                'code' => '<?php
                    /** @param Closure(int): int $f */
                    function takesInt(Closure $f): void {}
                    /** @param Closure<T of string>(T): T $f */
                    function f(Closure $f): void { takesInt($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:61 - Argument 1 of takesInt expects Closure[impure](int):int, but Closure[impure]<T of string>(T):T provided',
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
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:30 - Argument 1 of expectId expects Closure[impure]<Local>(Local):Local, but Closure[impure]<Local>(Local):T provided',
            ],
            'outerTemplateBoundsAnInnerTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return Closure<U of T>(U): U */
                        public function narrower(): Closure { throw new RuntimeException(); }
                    }
                    /** @param Box<int> $box */
                    function f(Box $box): void { $box->narrower()("x"); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:67 - Argument 1 expects int, but \'x\' provided',
            ],
            'everyCallableOfAUnionTakesTheArguments' => [
                'code' => '<?php
                    /** @param Closure<A of int>(A): A|Closure(string): string $f */
                    function f(Closure $f): void { $f(1); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:55 - Argument 1 expects string, but 1 provided',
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
                    function f(Closure $step): void { fold([1, 2], $step); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:55 - Type 1|2 should be a subtype of string',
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
                    function f(Closure $g): void { seedFirst(5, $g); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:52 - Type 5 should be a subtype of string',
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
                    function f(Closure $g): void { seedLast($g, 5); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:52 - Type 5 should be a subtype of string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyIsNoTemplateBoundedByArrayKey' => [
                'code' => '<?php
                    /** @param Closure<T of array-key>(T): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure(int|string): array-key $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T of array-key>(T):T, but Closure[impure](int|string):array-key provided',
            ],
            'templateFitsNoPartOfItsBound' => [
                'code' => '<?php
                    /** @param Closure<T of int|string>(T): int $f */
                    function unionBound(Closure $f): void {}
                    /** @param Closure(int): int $f */
                    function f(Closure $f): void { unionBound($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:63 - Argument 1 of unionBound expects Closure[impure]<T of int|string>(T):int, but Closure[impure](int):int provided',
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
                            $f = function ($x): int { $this->add($x); return 1; };
                            return $f;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The inferred type \'Closure[impure](T:Box as mixed):1\' does not match the declared return type \'Closure[impure]<U>(U):int\' for Box::adder',
            ],
            'untypedClosureLiteralTakesNoClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function add($v): void {}
                        /** @return Closure<U>(U): U */
                        public function adder(): Closure {
                            return function ($x) { $this->add($x); return $x; };
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:63 - Argument 1 of Box::add expects T:Box as mixed, but U:fn',
                'error_levels' => ['MissingClosureReturnType'],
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
                                function ($x) { $this->add($x); return $x; };
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:60 - Argument 1 of Box::add expects T:Box as mixed, but X',
            ],
            'requiredParameterIsNoOptionalOne' => [
                'code' => '<?php
                    /** @param Closure<T>(T=): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<T>(T): T $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T>(T=):T, but Closure[impure]<T>(T):T provided',
            ],
            'literalsAreNoTemplates' => [
                'code' => '<?php
                    /** @param Closure<T>(T): "@00:0@" $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<T>(T): "@0:0@" $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T>(T):\'@00:0@\', but Closure[impure]<T>(T):\'@0:0@\' provided',
            ],
            'longLiteralsDifferingAfterTheirIds' => [
                'code' => '<?php
                    /** @param Closure<T>(T): "123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890a" $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<T>(T): "123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890b" $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T>(T):\'12345678901234567890123456789012345678901234567890123456789012345678901234567890...\', but Closure[impure]<T>(T):\'12345678901234567890123456789012345678901234567890123456789012345678901234567890...\' provided',
            ],
            'issueOfATypeInAGenericCallableNamesItsTemplate' => [
                'code' => '<?php
                    /** @template T of int */
                    final class Foo {}
                    /** @param Closure<A>(Foo<A, int>): A $f */
                    function f(Closure $f): void {}',
                'error_message' => 'TooManyTemplateParams - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Foo<A, int> has too many template params, expecting 1',
            ],
            'varianceOfACallableTemplate' => [
                'code' => '<?php
                    /** @param callable<covariant T>(T): T $f */
                    function f(callable $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The template of a callable type has no variance, covariant is not allowed',
            ],
            'invariantKeywordOnACallableTemplate' => [
                'code' => '<?php
                    /** @param callable<invariant T>(T): T $f */
                    function f(callable $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The template of a callable type has no variance, invariant is not allowed',
            ],
            'lowerBoundOfACallableTemplate' => [
                'code' => '<?php
                    /** @param callable<T super int>(T): T $f */
                    function f(callable $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The template T of a callable type cannot have a lower bound',
            ],
            'lowerBoundAfterTheBoundOfACallableTemplate' => [
                'code' => '<?php
                    /** @param callable<T of Exception super RuntimeException>(): void $f */
                    function f(callable $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The template T of a callable type cannot have a lower bound',
            ],
            'lowerBoundOfAClosureTemplate' => [
                'code' => '<?php
                    /** @param Closure<T super int>(T): T $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The template T of a callable type cannot have a lower bound',
            ],
            'templatesOfANonCallableType' => [
                'code' => '<?php
                    final class Foo {}
                    /** @param Foo<T>(T): T $f */
                    function f($f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Foo<...>(...) is not a type: only callable, callable-object and Closure types declare templates before their parameters',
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
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T = int>(T=, T=):T, but Closure[impure]<A = int, B = int>(A=, B=):B provided',
            ],
            'variadicParameterTakesTheArgumentsANamedCallLeavesOut' => [
                'code' => '<?php
                    /** @param Closure<T>(int $a=, int $b=): int $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<U = string>(U ...$a): U $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T>(int=, int=):int, but Closure[impure]<U = string>(U...):U provided',
            ],
            'variadicParameterMayTakeNoArgument' => [
                'code' => '<?php
                    /** @param Closure<T = int>(T...): T $f */
                    function takes(Closure $f): void {}
                    /** @param Closure<U = int>(U): U $f */
                    function f(Closure $f): void { takes($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:58 - Argument 1 of takes expects Closure[impure]<T = int>(T...):T, but Closure[impure]<U = int>(U):U provided',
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
                'error_message' => 'NonInvariantDocblockPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:38',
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
                'error_message' => 'NonInvariantDocblockPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41',
            ],
            'templateOfAFunctionNamedLikeAnOwnerKeepsItsOwner' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $x
                     */
                    function callableFactory(int $x): string { return $x; }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:71 - The inferred type \'T:fn-callablefactory as int\' does not match the declared return type \'string\' for callableFactory',
            ],
            'classStringOfARigidTemplateIsNoClassString' => [
                'code' => '<?php
                    /** @param Closure<T of object>(class-string<T>): class-string<T> $pick */
                    function demo(Closure $pick): void {}
                    demo(fn(string $name): string => stdClass::class);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Argument 1 of demo expects',
            ],
            'classStringsOfTwoRigidTemplatesOfOneBoundDiffer' => [
                'code' => '<?php
                    class Root {}
                    /** @param Closure<A of Root, B of Root>(class-string<A>, class-string<B>): class-string<A> $f */
                    function take(Closure $f): void {}
                    /** @param Closure<A of Root, B of Root>(class-string<A>, class-string<B>): class-string<B> $f */
                    function swap(Closure $f): void { take($f); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:60 - Argument 1 of take expects',
            ],
            'variadicParameterPassesEachArgumentAGenericCallableTakes' => [
                'code' => '<?php
                    /** @param Closure(int...): Closure(string): void $factory */
                    function fire(Closure $factory): void { $factory(1, 2)("x"); }
                    /** @param Closure<T = mixed>(int=, T=): Closure(T): void $factory */
                    function forward(Closure $factory): void { fire($factory); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:69 - Argument 1 of fire expects',
            ],
            'closureOfADocblockIsTypedByIt' => [
                'code' => '<?php
                    /** @param Closure<T>(T): T $id */
                    function take(Closure $id): void {}
                    take(/** @param int $x */ fn($x) => $x);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:47 - Argument 1 of take expects Closure[impure]<T>(T):T, but Closure[pure](int):int provided',
            ],
            'keyOfTheTemplateACallInfersIsItsKeys' => [
                'code' => '<?php
                    /** @param Closure(array{a: int}, "b"): int $f */
                    function consumeMissingKey(Closure $f): int { return $f(["a" => 1], "b"); }
                    /** @param Closure<T of array<array-key, int>>(T, key-of<T>): int $get */
                    function forward(Closure $get): int { return consumeMissingKey($get); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:84 - Argument 1 of consumeMissingKey expects',
            ],
            'variadicFirstClassCallableTakesNoArgumentsOutOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of int = 0
                     * @param T ...$xs
                     * @return T
                     */
                    function firstInt(int ...$xs): int { throw new RuntimeException(); }
                    /** @param Closure(0, string): 0 $f */
                    function plain(Closure $f): int { return $f(0, "wrong"); }
                    function demo(): int { $cb = firstInt(...); return plain($cb); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:78 - Argument 1 of plain expects',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableTemplateNamedLikeAnAlias' => [
                'code' => '<?php
                    /** @psalm-type T = int */
                    final class AliasOwner {
                        /** @return Closure<T>(T): T */
                        public static function id(): Closure { throw new RuntimeException(); }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - The template T of a callable type has the name of a type alias',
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
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36 - The template Id of a callable type has the name of a type alias',
            ],
            'headerUsesAHiddenTemplate' => [
                'code' => '<?php
                    /** @param Closure<T>(T): Closure<U of T, T>(U, T): U $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The header of a callable type that declares the template T cannot use the template T it hides',
            ],
            'headerUsesAHiddenTemplateUnderKeyOf' => [
                'code' => '<?php
                    /** @param Closure<T of array>(T): Closure<T of key-of<T>>(T): T $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - The header of a callable type that declares the template T cannot use the template T it hides',
            ],
            'headerUsesAHiddenTemplateNamedLikeAClass' => [
                'code' => '<?php
                    final class T {}
                    /** @param Closure<T of int>(T): Closure<T of T>(T): T $f */
                    function f(Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - The header of a callable type that declares the template T cannot use the template T it hides',
            ],
        ];
    }
}
