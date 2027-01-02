<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class IntersectionTypeTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'intersectionNarrowedByItsOwnMainTypeIsNotRepeated' => [
                'code' => '<?php
                    interface A {}
                    interface B {}
                    interface C {}
                    /** @template T */
                    interface G {}

                    /** @var A&B $ab */
                    $ab = null;
                    /** @var list<A> $a */
                    $a = [];
                    /** @var list<C> $c */
                    $c = [];
                    /** @var list<A&C> $ac */
                    $ac = [];
                    /** @var array<A&B> $y */
                    $y = [];
                    /** @var list<array<A>> $arrays */
                    $arrays = [];
                    /** @var G<int>&B $gi */
                    $gi = null;
                    /** @var list<G<int>> $listGi */
                    $listGi = [];
                    $sameMain = in_array($ab, $a, true) ? $ab : null;
                    $other = in_array($ab, $c, true) ? $ab : null;
                    $sameMainWithAnother = in_array($ab, $ac, true) ? $ab : null;
                    $shape = in_array($y, $arrays, true) ? $y : null;
                    $generic = in_array($gi, $listGi, true) ? $gi : null;',
                'assertions' => [
                    '$sameMain===' => 'A&B|null',
                    '$other===' => 'C&A&B|null',
                    '$sameMainWithAnother===' => 'A&C&B|null',
                    '$shape===' => 'array<array-key, A&B>|null',
                    '$generic===' => 'G<int>&B|null',
                ],
            ],
            'intersectionsOfTheSameTypesInAnotherOrderAreOneTypeOfAUnion' => [
                'code' => '<?php
                    interface Data {}
                    interface A {}
                    interface B {}

                    /** @return A&Data */
                    function aData(): Data {
                        throw new Exception();
                    }

                    /** @return Data&A */
                    function dataA(): Data {
                        throw new Exception();
                    }

                    /** @return Data&A&B */
                    function dataAB(): Data {
                        throw new Exception();
                    }

                    /** @return Data&B&A */
                    function dataBA(): Data {
                        throw new Exception();
                    }

                    /** @return Data&B */
                    function dataB(): Data {
                        throw new Exception();
                    }

                    $two = rand(0, 1) ? aData() : dataA();
                    $three = rand(0, 1) ? dataAB() : dataBA();
                    $other = rand(0, 1) ? dataA() : dataB();',
                'assertions' => [
                    '$two===' => 'A&Data',
                    '$three===' => 'Data&A&B',
                    '$other===' => 'Data&A|Data&B',
                ],
            ],
            'unionNarrowedToAnInterfaceHoldsTheIntersectionOnce' => [
                'code' => '<?php
                    interface Data {}
                    interface A {}

                    /** @return Data|Data&A */
                    function dataOrA(): Data {
                        throw new Exception();
                    }

                    function data(): Data {
                        throw new Exception();
                    }

                    $d = dataOrA();
                    $narrowed = $d instanceof A ? $d : null;

                    $e = data();
                    $x = (bool) rand(0, 1);
                    $inLoop = null;
                    while ($e instanceof A && $x) {
                        $inLoop = $e;
                        $x = (bool) rand(0, 1);
                    }',
                'assertions' => [
                    '$narrowed===' => 'A&Data|null',
                    '$inLoop===' => 'A&Data|null',
                ],
            ],
            'staticNarrowedToAnInterfaceInALoopIsStillStatic' => [
                'code' => '<?php
                    interface ManyToMany {}

                    abstract class Mapping {
                        final public function __construct() {}

                        /** @param array<string, string|null> $a */
                        public static function fromArray(array $a): static
                        {
                            $mapping = new static();

                            foreach ($a as $key => $value) {
                                if ($key === "joinTable") {
                                    assert($mapping instanceof ManyToMany);

                                    if ($value === null) {
                                        continue;
                                    }

                                    if (!$mapping instanceof OwningSide) {
                                        throw new Exception();
                                    }
                                }
                            }

                            return $mapping;
                        }
                    }

                    final class OwningSide extends Mapping implements ManyToMany {}',
            ],
            'objectShapesOfAnIntersectionAreMerged' => [
                'code' => '<?php
                    class Card {}

                    /** @param Card&object{last4: string}&object{brand: string} $card */
                    function describe(object $card): string {
                        return $card->last4 . $card->brand;
                    }

                    /** @param object{id: int|string}&object{id: int} $o */
                    function id(object $o): int {
                        return $o->id;
                    }',
            ],
            'objectShapesIntersectedByAnAssertionAreMerged' => [
                'code' => '<?php
                    class Card {}

                    /** @psalm-assert Card&object{brand: string} $c */
                    function assertBrand(object $c): void {}

                    /** @psalm-assert object{brand: string} $c */
                    function assertBareBrand(object $c): void {}

                    /** @param Card&object{last4: string} $card */
                    function named(object $card): string {
                        assertBrand($card);
                        return $card->last4 . $card->brand;
                    }

                    /** @param object{last4: string} $card */
                    function bare(object $card): string {
                        assertBareBrand($card);
                        return $card->last4 . $card->brand;
                    }

                    /** @param Card&object{last4: string} $card */
                    function namedThenBare(object $card): string {
                        assertBareBrand($card);
                        return $card->last4 . $card->brand;
                    }',
            ],
            'objectShapesOfAnInterfaceIntersectedByAnAssertionAreMerged' => [
                'code' => '<?php
                    interface Card {}
                    interface Paid {}

                    /** @psalm-assert Card&object{brand: string} $c */
                    function assertBrand(object $c): void {}
                    /** @psalm-assert-if-true Paid&object{brand: string} $c */
                    function isPaid(object $c): bool { return $c instanceof Paid; }

                    /** @param Card&object{last4: string} $card */
                    function sameInterface(object $card): string {
                        assertBrand($card);
                        return $card->last4 . $card->brand;
                    }

                    /** @param Card&object{last4: string} $card */
                    function otherInterface(object $card): string {
                        return isPaid($card) ? $card->last4 . $card->brand : "";
                    }

                    /**
                     * @template T of Card&object{last4: string}
                     * @param T $card
                     */
                    function boundOfATemplate(object $card): string {
                        assertBrand($card);
                        return $card->last4 . $card->brand;
                    }

                    /**
                     * @template T of Card&object{last4: string}
                     * @param T $card
                     */
                    function otherInterfaceThanTheBound(object $card): string {
                        return isPaid($card) ? $card->last4 . $card->brand : "";
                    }',
            ],
            'objectShapeAssertedOnABareShapeIsMergedIntoIt' => [
                'code' => '<?php
                    /** @psalm-assert object{id: int, b: string} $c */
                    function assertIdB(object $c): void {}

                    /** @return object{id: int|null} */
                    function o(): object {
                        return (object) ["id" => null];
                    }

                    $o = o();
                    assertIdB($o);
                    $id = $o->id;
                    $b = $o->b;',
                'assertions' => [
                    '$o===' => 'object{id:int, b:string}',
                    '$id===' => 'int',
                    '$b===' => 'string',
                ],
            ],
            'objectShapeAssertedWithAClassNameInAnotherCaseIsMerged' => [
                'code' => '<?php
                    class Card {}

                    /** @psalm-assert card&object{brand: string} $c */
                    function assertBrand(object $c): void {}

                    /** @return Card&object{last4: string} */
                    function card(): object {
                        throw new RuntimeException();
                    }

                    $card = card();
                    assertBrand($card);
                    $last4 = $card->last4;
                    $brand = $card->brand;',
                'assertions' => [
                    '$last4===' => 'string',
                    '$brand===' => 'string',
                ],
                'ignored_issues' => ['InvalidClass'],
            ],
            'iterableIntersectionAcceptsObjectsOfEachType' => [
                'code' => '<?php
                    /** @param iterable<int, string>&Countable $x */
                    function takesCountable($x): void {}

                    /**
                     * @param ArrayObject<int, string> $a
                     * @param Iterator<int, string>&Countable $i
                     */
                    function f(ArrayObject $a, Iterator&Countable $i): void {
                        takesCountable($a);
                        takesCountable($i);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyOfAnObjectIntersectedWithAShapeHasTheTypeOfBoth' => [
                'code' => '<?php
                    final class V {
                        public ?string $x = null;
                    }

                    /**
                     * @param V&object{x: string} $v
                     */
                    function narrowed(V $v): string {
                        return $v->x;
                    }

                    /**
                     * @param V&object{x: mixed} $v
                     */
                    function notWidened(V $v): ?string {
                        return $v->x;
                    }

                    /**
                     * @param V&object{x: string} $v
                     */
                    function read(V $v): void {
                        $x = $v->x;
                        echo $x;
                    }',
            ],
            'genericWithoutArgumentsInIntersectionGetsItsDefaultsLikeAlone' => [
                'code' => '<?php
                    interface I {}

                    /** @template T of object */
                    interface Coll {}

                    abstract class B {
                        /** @return Coll */
                        abstract public function alone(): Coll;

                        /** @return I&Coll */
                        abstract public function both(): I;
                    }

                    function b(): B {
                        throw new Exception();
                    }

                    $alone = b()->alone();
                    $both = b()->both();',
                'assertions' => [
                    '$alone===' => 'Coll<object>',
                    '$both===' => 'I&Coll<object>',
                ],
            ],
            'propertyFetchOfTheSecondClassOfAnIntersectionWithAnInterface' => [
                'code' => '<?php
                    interface I {}

                    abstract class A {}

                    abstract class B extends A {
                        public int $number = 1;
                    }

                    function test(I $i): int {
                        if (!$i instanceof A) {
                            return 0;
                        }

                        if (!$i instanceof B) {
                            return 0;
                        }

                        return $i->number + 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfTheSecondClassOfAnIntersectionWithAnInterface' => [
                'code' => '<?php
                    interface I {}

                    abstract class A {}

                    abstract class B extends A {
                        public int $number = 1;
                    }

                    function test(I $i): int {
                        if (!$i instanceof A) {
                            return 0;
                        }

                        if (!$i instanceof B) {
                            return 0;
                        }

                        $i->number = 2;
                        ++$i->number;

                        return $i->number;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfTheSecondPartOfAnIntersectionKeepsItsTypeAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    interface Plain {}

                    final class Box implements Plain
                    {
                        public string $value = "";
                    }

                    /** @param Plain&Box $b */
                    function interfaceFirst(Plain $b): string
                    {
                        if ($b->value === "a") {
                            return "";
                        }
                        /** @psalm-check-type-exact $b->value = string */;
                        return $b->value;
                    }',
            ],
            'readonlyPropertyOfTheSecondPartOfAnIntersectionKeepsItsNarrowedTypeAfterACall' => [
                'code' => '<?php
                    interface Plain {}

                    final class Box implements Plain
                    {
                        public function __construct(public readonly ?string $value) {}
                    }

                    function impure(): void {
                        echo "x";
                    }

                    /** @param Plain&Box $b */
                    function interfaceFirst(Plain $b): string
                    {
                        if ($b->value === null) {
                            return "";
                        }
                        impure();
                        return $b->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'hookedPropertyOfAnInterfaceInTheSecondPartOfAnIntersectionKeepsItsTypeAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    interface Plain {}

                    interface HasValue
                    {
                        public string $value { get; }
                    }

                    /** @param Plain&HasValue $b */
                    function interfaceFirst(Plain $b): string
                    {
                        if ($b->value === "a") {
                            return "";
                        }
                        /** @psalm-check-type-exact $b->value = string */;
                        return $b->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'classPropertyOfTheSecondPartOfAnIntersectionWinsOverTheHookOfTheInterfaceAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    interface HasValue
                    {
                        public ?string $value { get; }
                    }

                    final class StringBox implements HasValue
                    {
                        public string $value = "";
                    }

                    /** @param HasValue&StringBox $b */
                    function hookFirst(HasValue $b): string
                    {
                        if ($b->value === "a") {
                            return "";
                        }
                        /** @psalm-check-type-exact $b->value = string */;
                        return $b->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'classPropertyOfTheSecondPartOfAnIntersectionWinsOverTheHookAnAbstractClassInheritsAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    interface HasValue
                    {
                        public ?string $value { get; }
                    }

                    abstract class AbstractBox implements HasValue {}

                    final class StringBox extends AbstractBox
                    {
                        public string $value = "";
                    }

                    /** @param AbstractBox&StringBox $b */
                    function abstractFirst(AbstractBox $b): string
                    {
                        if ($b->value === "a") {
                            return "";
                        }
                        /** @psalm-check-type-exact $b->value = string */;
                        return $b->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'shapePropertyOfAnIntersectionWinsOverTheClassPropertyAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    interface Plain {}

                    class Box
                    {
                        public ?string $value = "";
                    }

                    /** @param Plain&Box&object{value: string} $b */
                    function shapeSecond(Plain $b): string
                    {
                        if ($b->value === "c") {
                            return "a";
                        }
                        /** @psalm-check-type-exact $b->value = string */;
                        return $b->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'pseudoPropertyOfTheSecondPartOfAnIntersectionKeepsItsTypeAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    interface Plain {}

                    /** @property string $value */
                    class Magic
                    {
                        public function __get(string $name): mixed
                        {
                            return "";
                        }
                    }

                    /** @param Plain&Magic $b */
                    function magicSecond(Plain $b): string
                    {
                        if ($b->value === "c") {
                            return "a";
                        }
                        /** @psalm-check-type-exact $b->value = string */;
                        return $b->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodOfIntersectedInterfaceIsNotRoutedThroughMagicCall' => [
                'code' => '<?php
                    interface MockObject {
                        public function expects(): string;
                    }

                    class Client {
                        /**
                         * @deprecated
                         * @param list<mixed> $arguments
                         */
                        public function __call(string $method, array $arguments): int {
                            return 1;
                        }
                    }

                    /** @param Client&MockObject $client */
                    function test($client): string {
                        $result = $client->expects();
                        return $result;
                    }',
            ],
            'methodOfTheSecondInterfaceOfAnIntersectionBoundOfATemplate' => [
                'code' => '<?php
                    interface HasName {}

                    class Base {
                        public function custom(): int {
                            return 0;
                        }
                    }

                    /**
                     * @template T of HasName&Base
                     * @param T $param
                     */
                    function test($param): int {
                        return $param->custom();
                    }

                    /** @template T of HasName&Base */
                    class Holder {
                        /** @param T $param */
                        public function call($param): int {
                            return $param->custom();
                        }
                    }',
            ],
            'staticMethodOfTheSecondTypeOfAnIntersectionBoundOfATemplate' => [
                'code' => '<?php
                    interface HasName {}

                    class Base {
                        public static function custom(): int {
                            return 0;
                        }
                    }

                    /**
                     * @template T of HasName&Base
                     * @param T $param
                     */
                    function test($param): int {
                        return $param::custom();
                    }',
            ],
            'templateInferredAsAUnionInAnIntersectionGivesAUnionOfIntersections' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {}
                    interface A {}
                    interface B {}
                    interface C {}

                    /**
                     * @template T of object
                     * @param T $t
                     * @return Foo&T
                     */
                    function f(object $t): object {
                        if ($t instanceof Foo) {
                            return $t;
                        }

                        throw new Exception();
                    }

                    /**
                     * @template T of object
                     * @template U of object
                     * @param T $t
                     * @param U $u
                     * @return Foo&T&U
                     */
                    function g(object $t, object $u): object {
                        throw new Exception();
                    }

                    /** @param A|B $x */
                    function test($x): void {
                        $r = f($x);

                        if ($r instanceof B) {}
                    }

                    /** @return A|B */
                    function ab(): object {
                        throw new Exception();
                    }

                    /** @return C|Bar */
                    function cbar(): object {
                        throw new Exception();
                    }

                    $r = f(ab());
                    $s = g(ab(), cbar());',
                'assertions' => [
                    '$r===' => 'Foo&A|Foo&B',
                    '$s===' => 'Foo&A&Bar|Foo&A&C|Foo&B&Bar|Foo&B&C',
                ],
            ],
            'templateInferredAsAUnionWithAMemberTheIntersectionHasKeepsTheIntersection' => [
                'code' => '<?php
                    interface Foo {}
                    interface A {}
                    interface B {}

                    /**
                     * @template T of object
                     * @param T $t
                     * @return Foo&A&T
                     */
                    function f(object $t): object {
                        throw new Exception();
                    }

                    /**
                     * @template T of object
                     * @template U of object
                     * @param T $t
                     * @param U $u
                     * @return Foo&T&U
                     */
                    function g(object $t, object $u): object {
                        throw new Exception();
                    }

                    /** @return A|B */
                    function ab(): object {
                        throw new Exception();
                    }

                    $r = f(ab());
                    $s = g(ab(), ab());',
                'assertions' => [
                    '$r===' => 'Foo&A',
                    '$s===' => 'Foo&A|Foo&B',
                ],
            ],
            'templatesInferredAsUnionsInAnIntersectionKeepEveryMemberSetOnce' => [
                'code' => '<?php
                    interface Foo {}
                    interface A {}
                    interface B {}
                    interface C {}

                    /**
                     * @template T of object
                     * @template U of object
                     * @template V of object
                     * @param T $t
                     * @param U $u
                     * @param V $v
                     * @return Foo&T&U&V
                     */
                    function f(object $t, object $u, object $v): object {
                        throw new Exception();
                    }

                    /** @return A|B */
                    function ab(): object {
                        throw new Exception();
                    }

                    /** @return B|C */
                    function bc(): object {
                        throw new Exception();
                    }

                    /** @return C|A */
                    function ca(): object {
                        throw new Exception();
                    }

                    $r = f(ab(), bc(), ca());

                    function test(): void {
                        $r = f(ab(), bc(), ca());

                        if ($r instanceof C) {}
                    }',
                'assertions' => [
                    '$r===' => 'Foo&A&C|Foo&B&A|Foo&B&C',
                ],
            ],
            'templatesInferredAsUnionsOfObjectShapesInAnIntersectionKeepTheIntersection' => [
                'code' => '<?php
                    interface Foo {}
                    interface A {}
                    interface B {}

                    /**
                     * @template T of object
                     * @template U of object
                     * @param T $t
                     * @param U $u
                     * @return Foo&T&U
                     */
                    function f(object $t, object $u): object {
                        throw new Exception();
                    }

                    /** @return object{a: int}|A */
                    function a(): object {
                        throw new Exception();
                    }

                    /** @return object{b: int}|B */
                    function b(): object {
                        throw new Exception();
                    }

                    $r = f(a(), b());',
                'assertions' => [
                    '$r===' => 'Foo&A&B',
                ],
            ],
            'templateInferredAsAUnionOfObjectsInAnIntersectionKeepsEachOfThem' => [
                'code' => '<?php
                    interface Foo {}
                    interface A {}
                    interface B {}

                    /**
                     * @template T of object
                     * @param T $t
                     * @return Foo&T
                     */
                    function f(object $t): object {
                        throw new Exception();
                    }

                    /**
                     * @template T of object
                     * @param T $t
                     * @return object{id: int}&T
                     */
                    function withId(object $t): object {
                        throw new Exception();
                    }

                    /** @template V */
                    abstract class Base {
                        /** @return V */
                        public function get() {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of object
                     * @extends Base<Foo&T>
                     */
                    final class Mid extends Base {}

                    /** @return A|B|object{id: int} */
                    function abShape(): object {
                        throw new Exception();
                    }

                    /** @return A|object{id: int} */
                    function aShape(): object {
                        throw new Exception();
                    }

                    /** @return A|B */
                    function ab(): object {
                        throw new Exception();
                    }

                    /** @return Mid<A|B> */
                    function mid(): Mid {
                        throw new Exception();
                    }

                    $withShapes = f(abShape());
                    $withAShape = f(aShape());
                    $shapeWithEach = withId(ab());
                    $inherited = mid()->get();',
                'assertions' => [
                    '$withShapes===' => 'Foo&A|Foo&B|Foo&object{id:int}',
                    '$withAShape===' => 'Foo&A|Foo&object{id:int}',
                    '$shapeWithEach===' => 'object{id:int}&A&B',
                    '$inherited===' => 'Foo&A|Foo&B',
                ],
            ],
            'templateOfAnIntersectionThatIsAnyObjectOrNotAnObject' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var (Countable&T)|null */
                        public $last = null;

                        /** @var (T&Countable)|null */
                        public $first = null;

                        /** @return Countable&T */
                        public function get() {
                            throw new Exception();
                        }
                    }

                    /**
                     * @param Box<object> $object
                     * @param Box<mixed> $mixed
                     * @param Box<int> $int
                     * @param Box<object{a: int}> $shape
                     * @param Box<iterable<int>> $iterable
                     */
                    function f(Box $object, Box $mixed, Box $int, Box $shape, Box $iterable): void {
                        $object->last = new ArrayObject([]);
                        $object->first = new ArrayObject([]);
                        $mixed->last = new ArrayObject([]);

                        $a = $object->get();
                        /** @psalm-check-type-exact $a = Countable */;
                        $b = $mixed->get();
                        /** @psalm-check-type-exact $b = Countable */;
                        $c = $int->get();
                        /** @psalm-check-type-exact $c = Countable */;
                        $d = $shape->get();
                        /** @psalm-check-type-exact $d = Countable&object{a: int} */;
                        $e = $iterable->get();
                        /** @psalm-check-type-exact $e = Countable&iterable<mixed, int> */;
                    }',
            ],
            'templateThatIsAnyObjectOfAnIntersectionWithAGenericTypeAClosureOrAShape' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Box {
                        /** @return Traversable<int, string>&T */
                        abstract public function generic();

                        /** @return (Closure(int): string)&T */
                        abstract public function closure();

                        /** @return object{a: int}&T */
                        abstract public function shape();
                    }

                    /** @param Box<object> $box */
                    function f(Box $box): void {
                        $a = $box->generic();
                        /** @psalm-check-type-exact $a = Traversable<int, string> */;
                        $b = $box->closure();
                        /** @psalm-check-type-exact $b = Closure(int):string */;
                        $c = $box->shape();
                        /** @psalm-check-type-exact $c = object{a: int} */;
                    }',
            ],
            'staticIntersectedWithATypeThatIsNotAClassKeepsTheMethodsOfTheClass' => [
                'code' => '<?php
                    interface Marker {
                        public function mark(): int;
                    }

                    /** @template T of Marker */
                    abstract class Base {
                        /** @return T&static */
                        abstract public function template();

                        /** @return static&T */
                        abstract public function templateLast();

                        /** @return object{x: int}&static */
                        abstract public function shape();

                        /** @return callable-object&static */
                        abstract public function callableObject();

                        public function own(): int {
                            return $this->template()->own() + $this->template()->mark();
                        }
                    }

                    /** @extends Base<Marker> */
                    abstract class Child extends Base {
                        abstract public function childOnly(): int;
                    }

                    /** @param Base<Marker> $base */
                    function base(Base $base): int {
                        return $base->template()->own()
                            + $base->template()->mark()
                            + $base->templateLast()->own()
                            + $base->shape()->own()
                            + $base->shape()->x
                            + $base->callableObject()->own();
                    }

                    function child(Child $child): int {
                        return $child->template()->childOnly()
                            + $child->template()->mark()
                            + $child->shape()->childOnly();
                    }',
            ],
            'staticIntersectedWithAnObjectShapeIsReturnedByAClassWithItsProperties' => [
                'code' => '<?php
                    class Point {
                        public int $x = 0;
                        public int $y = 0;

                        /** @return object{x: int}&static */
                        public function withX() {
                            return $this;
                        }

                        /** @return static&object{y: int} */
                        public function withY() {
                            return clone $this;
                        }

                        /** @return Point&object{x: int} */
                        public function point() {
                            return $this;
                        }
                    }

                    final class FinalPoint {
                        public int $x = 0;

                        /** @return object{x: int}&static */
                        public function withX() {
                            return $this;
                        }
                    }',
            ],
            'staticIntersectedWithAnObjectShapeKeepsTheShapeOfTheReceiver' => [
                'code' => '<?php
                    abstract class Base {
                        /** @return object{x: int}&static */
                        abstract public function withX();

                        /** @return static&object{y: int} */
                        abstract public function withY();
                    }

                    class Child extends Base {
                        /** @return object{x: int}&static */
                        public function withX() { throw new Exception(); }

                        /** @return static&object{y: int} */
                        public function withY() { throw new Exception(); }
                    }

                    function f(Base $base, Child $child): int {
                        $xy = $base->withX()->withY();
                        $yx = $child->withY()->withX();

                        return $xy->x + $xy->y + $yx->x + $yx->y;
                    }',
            ],
            'classWithToStringIsAStringableObjectOfItsClass' => [
                'code' => '<?php
                    class Name {
                        public function __toString(): string { return ""; }
                    }
                    class NotStringable {}

                    /** @param Name&stringable-object $name */
                    function takesName(object $name): void {}

                    /** @psalm-assert-if-true NotStringable&stringable-object $o */
                    function isStringable(object $o): bool { return method_exists($o, "__toString"); }

                    takesName(new Name());

                    function f(NotStringable $o): void {
                        if (isStringable($o)) {}
                    }',
            ],
            'staticIntersectedWithATemplateBoundToTheCalledClassIsTheClass' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Box {
                        /** @return T&static */
                        abstract public function get();
                    }

                    /** @extends Box<Child> */
                    abstract class Child extends Box {}

                    /** @extends Box<FinalChild> */
                    final class FinalChild extends Box {
                        /** @return FinalChild */
                        public function get() {
                            return $this;
                        }
                    }

                    function f(Child $child): void {
                        $got = $child->get();
                        /** @psalm-check-type-exact $got = Child */;
                    }',
            ],
            'intersectionOfListsIsAList' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function takesList(array $list): void {}

                    /** @param non-empty-list<int> $list */
                    function takesNonEmptyList(array $list): void {}

                    /**
                     * @param non-empty-list<int>&list<int> $lists
                     * @param list<int>&non-empty-array<int> $listAndArray
                     * @param list{int, int}&list{0: int, 1: int, 2?: int} $shapes
                     */
                    function f(array $lists, array $listAndArray, array $shapes): void {
                        takesNonEmptyList($lists);
                        takesNonEmptyList($listAndArray);
                        takesList($shapes);
                    }',
            ],
            'methodOfAnIntersectionReturnsWhatTheReturnTypesOfBothShare' => [
                'code' => '<?php
                    interface A {
                        /** @return array<array-key, int> */
                        public function getArray(): array;
                        /** @return list<mixed> */
                        public function getList(): array;
                        /** @return callable-string */
                        public function getCallable(): string;
                        /** @return class-string */
                        public function getClass(): string;
                    }
                    interface B {
                        /** @return array<int, scalar> */
                        public function getArray(): array;
                        /** @return iterable<int, string> */
                        public function getList(): iterable;
                        /** @return lowercase-string */
                        public function getCallable(): string;
                        /** @return literal-string */
                        public function getClass(): string;
                    }
                    /** @var A&B $ab */
                    $ab = $GLOBALS["ab"];
                    $array = $ab->getArray();
                    $list = $ab->getList();
                    $callable = $ab->getCallable();
                    $class = $ab->getClass();',
                'assertions' => [
                    '$array===' => 'array<int, int>',
                    '$list===' => 'list<string>',
                    '$callable===' => 'callable-string',
                    '$class===' => 'class-string',
                ],
            ],
            'shapesWithOverlappingArraysAndStringsAreIntersected' => [
                'code' => '<?php
                    /** @var array{a: list<mixed>, b: class-string}&array{a: iterable<int, string>, b: literal-string} $shape */
                    $shape = $GLOBALS["shape"];',
                'assertions' => [
                    '$shape===' => 'array{a: list<string>, b: class-string}',
                ],
            ],
            'intersectionOfShapesKeepsTheOtherKeysAndTheClassStringKeys' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param array<string, int|string> $values */
                    function takesStrings(array $values): void {}

                    /**
                     * @param array{a: int, ...<string, string>}&array{b: int} $open
                     * @param array{Foo::class: int}&array{b: int} $classes
                     */
                    function f(array $open, array $classes): void {
                        takesStrings($open);
                        foreach ($classes as $key => $_) {
                            /** @psalm-check-type-exact $key = "b"|Foo::class */;
                        }
                    }',
            ],
            'intersectionOfObjects' => [
                'code' => '<?php
                    /** @param object&object $o */
                    function f(object $o): void {
                        /** @psalm-check-type-exact $o = object */;
                    }',
            ],
            'methodOfAnIntersectionBoundOfATemplateIntersectedWithAnotherType' => [
                'code' => '<?php
                    interface HasName {}

                    class Base {
                        public function custom(): int {
                            return 0;
                        }
                    }

                    /**
                     * @template T of HasName&Base
                     * @param T&Countable $param
                     */
                    function test($param): int {
                        return $param->custom() + $param->count();
                    }',
            ],
            'intersectionElementOfAnArrayKeepsItsInterfacesInAnArrayMapClosure' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    final class Wrapper {
                        public function __construct(public B $input) {}
                    }

                    /**
                     * @param array<int, A&B> $filtered
                     * @return array<int, Wrapper>
                     */
                    function wrap(array $filtered): array {
                        return array_map(fn ($x) => new Wrapper($x), $filtered);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intersectionBoundOfATemplateKeepsItsInterfacesInAClosureParam' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    /**
                     * @template T
                     * @param T $value
                     * @param callable(T):void $callback
                     */
                    function with($value, callable $callback): void {
                        $callback($value);
                    }

                    function takesB(B $b): void {}

                    /** @param A&B $value */
                    function test($value): void {
                        with($value, function ($x) {
                            takesB($x);
                        });
                    }',
            ],
            'callableObject' => [
                'code' => '<?php
                    /**
                     * @param object&callable():void $object
                     */
                    function takesCallableObject(object $object): void {
                        $object();
                    }
                ',
            ],
            'classStringOfCallableObject' => [
                'code' => '<?php
                    /**
                     * @param class-string<object&callable():void> $className
                     */
                    function takesCallableObject(string $className): void {
                        $object = new $className();
                        $object();
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeInstantiation', 'MixedMethodCall'],
            ],
            'callableObjectWithRequiredStringArgument' => [
                'code' => '<?php
                    /**
                     * @param object&callable(string):void $object
                     */
                    function takesCallableObject(object $object): void {
                        $object("foo");
                    }
                ',
            ],
            'classStringOfCallableObjectWithRequiredStringArgument' => [
                'code' => '<?php
                    /**
                     * @param class-string<object&callable(string):void> $className
                     */
                    function takesCallableObject(string $className): void {
                        $object = new $className();
                        $object("foo");
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeInstantiation', 'MixedMethodCall'],
            ],
            'callableObjectWithReturnType' => [
                'code' => '<?php
                    /**
                     * @param object&callable():int $object
                     */
                    function takesCallableObject(object $object): int {
                        return $object();
                    }
                ',
            ],
            'classStringOfCallableObjectWithReturnType' => [
                'code' => '<?php
                    /**
                     * @param class-string<object&callable():int> $className
                     */
                    function takesCallableObject(string $className): int {
                        $object = new $className();
                        return $object();
                    }

                    class Foo
                    {
                        public function __invoke(): int
                        {
                            return 0;
                        }
                    }

                    takesCallableObject(Foo::class);
                    ',
                'assertions' => [],
                'ignored_issues' => ['UnsafeInstantiation', 'MixedMethodCall'],
            ],
            'classStringOfCallableObjectEqualsObjectWithCallableIntersection' => [
                'code' => '<?php
                    /**
                     * @param class-string<callable-object> $className
                     */
                    function takesCallableObject(string $className): void {
                        $object = new $className();
                        $object();
                    }

                    class Foo
                    {
                        public function __invoke(): void
                        {
                        }
                    }

                    takesCallableObject(Foo::class);
                    ',
                'assertions' => [],
                'ignored_issues' => ['UnsafeInstantiation', 'MixedMethodCall'],
            ],
            'classStringOfImportedCallableTypeIntersection' => [
                'code' => '<?php
                    /** @psalm-type CallableType = callable */
                    class Bar
                    {

                    }

                    /** @psalm-import-type CallableType from Bar */
                    class Foo
                    {
                        /**
                         * @param class-string<object&CallableType> $className
                         */
                        function takesCallableObject(string $className): void {}
                    }
                    ',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'objectShapePropertyOnInterfaceIntersection' => [
                'code' => '<?php
                    interface Foo {}

                    /** @var Foo&object{id: int} $x */
                    $id = $x->id;',
                'assertions' => [
                    '$id===' => 'int',
                ],
            ],
            'objectShapePropertyOnTwoInterfacesIntersection' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {}

                    /** @var Foo&Bar&object{id: int} $x */
                    $id = $x->id;',
                'assertions' => [
                    '$id===' => 'int',
                ],
            ],
            'objectShapePropertyOnFinalClassWithMagicGetter' => [
                'code' => '<?php
                    final class Row {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    /** @var Row&object{id: int} $row */
                    $id = $row->id;',
                'assertions' => [
                    '$id' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectShapePropertyIsNotHiddenByUnrelatedMixin' => [
                'code' => '<?php
                    class Helper {
                        public int $fromMixin = 1;
                    }

                    /** @mixin Helper */
                    class WithMixin {}

                    /** @var WithMixin&object{fromShape: string} $x */
                    $fromShape = $x->fromShape;
                    $fromMixin = $x->fromMixin;',
                'assertions' => [
                    '$fromShape' => 'string',
                    '$fromMixin' => 'int',
                ],
            ],
            'objectShapePropertyRefinesMixinProperty' => [
                'code' => '<?php
                    class Helper {
                        public string $name = "";
                    }

                    /** @mixin Helper */
                    class Row {}

                    /** @var Row&object{name: non-empty-string} $row */
                    $name = $row->name;',
                'assertions' => [
                    '$name===' => 'non-empty-string',
                ],
            ],
            'objectShapePropertyBeforeUnrelatedNamedIntersection' => [
                'code' => '<?php
                    class Row {}
                    class Other {}

                    /** @var Row&Other&object{id: int} $row */
                    $id = $row->id;',
                'assertions' => [
                    '$id' => 'int',
                ],
            ],
            'objectShapePropertyOnFinalClassWithInheritedMagicGetter' => [
                'code' => '<?php
                    class BaseRow {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    final class Row extends BaseRow {}

                    /** @var Row&object{id: int} $row */
                    $id = $row->id;',
                'assertions' => [
                    '$id' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectShapePropertyFromTemplatedIntersectionReturn' => [
                'code' => '<?php
                    class Builder {}

                    /** @mixin Builder */
                    class Model {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    final class Pivot {
                        public int $id = 1;
                    }

                    /**
                     * @template TRelated of object
                     * @template TPivot of object
                     */
                    final class Relation {
                        /** @return (TRelated&object{pivot: TPivot})|null */
                        public function first(): ?object {
                            return null;
                        }
                    }

                    /** @var Relation<Model, Pivot> $relation */
                    $related = $relation->first();
                    $pivotId = $related?->pivot->id;',
                'assertions' => [
                    '$pivotId' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinPropertyIsNotLookedUpOnOtherIntersectedTypes' => [
                'code' => '<?php
                    class Helper {
                        public int $fromMixin = 1;
                    }

                    /** @mixin Helper */
                    class WithMixin {}

                    interface Marker {}

                    /** @var WithMixin&Marker $x */
                    $fromMixin = $x->fromMixin;',
                'assertions' => [
                    '$fromMixin' => 'int',
                ],
            ],
            'objectShapePartIsNotAMixedReceiverNarrowsNull' => [
                'code' => '<?php
                    class Foo {
                        public function get(): int {
                            return 1;
                        }
                    }

                    /** @var null|(Foo&object{a: int}) $x */
                    $x = null;
                    $x->get();
                    $after = $x;',
                'assertions' => [
                    '$after===' => 'Foo&object{a:int}',
                ],
                'ignored_issues' => ['PossiblyNullReference'],
            ],
            'objectShapePartIsNotAMixedReceiverByRefArgument' => [
                'code' => '<?php
                    class Foo {
                        public function fill(?int &$out): void {
                            $out = 1;
                        }
                    }

                    /** @var Foo&object{a: int} $x */
                    $x->fill($filled);
                    echo $filled;',
            ],
            'callableObjectPartOfAnIntersectionWithAShapeKeepsInvoke' => [
                'code' => '<?php
                    interface Marker {}

                    /** @psalm-assert callable-object $value */
                    function requireCallable(object $value): void {
                        if (!is_callable($value)) {
                            throw new InvalidArgumentException();
                        }
                    }

                    /** @param Marker&object{a: int} $value */
                    function invoke(object $value): void {
                        requireCallable($value);
                        $value->__invoke();
                    }',
            ],
            'invokeOfACallableObjectWithOptionalOrVariadicParams' => [
                'code' => '<?php
                    /** @param callable(int, int=):void $c */
                    function f(callable $c): void {
                        if (is_object($c)) {
                            $c->__invoke(1);
                            $c(1);
                        }
                    }

                    /** @param callable(int...):void $c */
                    function g(callable $c): void {
                        if (is_object($c)) {
                            $c->__invoke(1, 2, 3);
                            $c(1, 2, 3);
                        }
                    }',
            ],
            'invokeOfACallableObjectByAVariableNameResolvesTheName' => [
                'code' => '<?php
                    /** @param callable(int):string $c */
                    function f(callable $c): string {
                        if (is_object($c)) {
                            $name = "__invoke";
                            return $c->$name(1);
                        }

                        return "";
                    }',
            ],
            'argumentsOfAnInvokeCallAreEvaluatedOnce' => [
                'code' => '<?php
                    final class Inv {
                        public function __invoke(int $x): int {
                            return $x;
                        }
                    }

                    function invokable(Inv $o): void {
                        $i = 0;
                        $o($i++);
                        /** @psalm-check-type-exact $i = 1 */
                    }

                    /** @param callable-object $c */
                    function unsigned(object $c): void {
                        $i = 0;
                        $c($i++);
                        $j = 0;
                        $c->__invoke($j++);
                        /** @psalm-check-type-exact $i = 1 */
                        /** @psalm-check-type-exact $j = 1 */
                    }

                    /** @param callable(int):string $c */
                    function signed(callable $c): void {
                        if (is_object($c)) {
                            $i = 0;
                            $c($i++);
                            /** @psalm-check-type-exact $i = 1 */
                        }
                    }',
            ],
            'methodOfAClassIntersectedWithACallableObject' => [
                'code' => '<?php
                    interface Tag {
                        public function tag(): string;
                    }

                    /** @param callable-object&Tag $c */
                    function f(object $c): string {
                        $c->__invoke();
                        return $c->tag();
                    }',
            ],
            'methodOfAnInterfaceIntersectedWithACallable' => [
                'code' => '<?php
                    interface Tag {
                        public function tag(): string;
                    }

                    /** @param (callable(int): int)&Tag $f */
                    function f(Tag $f): string {
                        $_x = $f(5);
                        return $f->tag();
                    }',
            ],
            'objectShapeAndClassOfAnIntersectionGiveThePropertiesOfAShape' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{brand: string, last4: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Card&object{last4: string} $card */
                    function pay(object $card): void {
                        takesShape($card);
                    }',
            ],
            'objectShapeWrittenFirstInAnIntersectionWithAClassGivesThePropertiesOfAShape' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{brand: string, last4: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param object{last4: string}&Card $card */
                    function pay(object $card): void {
                        takesShape($card);
                    }',
            ],
            'onePropertyTypeOfAnIntersectionFittingTheShapeIsEnough' => [
                'code' => '<?php
                    class Wide {
                        /** @var int|string */
                        public $p = 1;
                    }

                    /** @param object{p: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Wide&object{p: int} $value */
                    function pay(object $value): void {
                        takesShape($value);
                    }',
            ],
            'optionalPropertyOfAShapeIsNotNeededFromAShapeIntersectedWithAClass' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{a: int, b?: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param object{a: int}&Card $card */
                    function pay(object $card): void {
                        takesShape($card);
                    }',
            ],
            'optionalPropertyOfAShapeIsNotNeededFromAClassIntersectedWithAShape' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{a: int, b?: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Card&object{a: int} $card */
                    function pay(object $card): void {
                        takesShape($card);
                    }',
            ],
            'optionalPropertyOfAShapeDeclaredByAClassOfTheIntersectionIsThere' => [
                'code' => '<?php
                    class Card {
                        public int $a = 1;
                    }

                    /** @param object{a: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param object{a?: int}&Card $card */
                    function pay(object $card): void {
                        takesShape($card);
                    }',
            ],
            'methodOfAnObjectShapeDeclaredByMethodExistsIsCaseInsensitive' => [
                'code' => '<?php
                    final class Card {}

                    function charge(Card $card): void {
                        if (method_exists($card, "Charge")) {
                            $card->charge();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'intersectedShapeCallableObjectOrClosureFitsAnotherItContains' => [
                'code' => '<?php
                    interface Marker {}
                    class Row { public string $name = ""; }

                    /** @param Marker&object{id: int} $o */
                    function takesId(object $o): void {}
                    /** @param Row&object{id: int, name: string} $o */
                    function takesIdAndName(object $o): void {}
                    /** @param Marker&callable-object(int): scalar $o */
                    function takesCallableObject(object $o): void {}
                    /** @param Marker&callable-object $o */
                    function takesAnyCallableObject(object $o): void {}
                    /** @param Marker&Closure(int): scalar $o */
                    function takesClosure(object $o): void {}

                    /**
                     * @param Marker&object{id: 1, name: string} $shape
                     * @param Row&object{id: int} $row
                     * @param Marker&callable-object(scalar): int $callable
                     * @param Marker&Closure(scalar): int $closure
                     */
                    function pass(object $shape, object $row, object $callable, object $closure): void {
                        takesId($shape);
                        takesIdAndName($row);
                        takesCallableObject($callable);
                        takesAnyCallableObject($callable);
                        takesClosure($closure);
                    }',
            ],
            'propertiesOfAShapeAreGivenByTheBoundOfATemplateAndAnotherShape' => [
                'code' => '<?php
                    interface Marker {}
                    class Row { public string $name = ""; }
                    class OtherRow { public string $name = ""; }

                    /** @param Row&object{id: int, name: string} $o */
                    function takesRow(object $o): void {}
                    /** @param Marker&object{id: int, name: string} $o */
                    function takesMarker(object $o): void {}

                    /**
                     * @template T of Row
                     * @template S of object{id: int}
                     * @template R of Row|OtherRow
                     * @param T&object{id: int} $row
                     * @param Marker&T&object{id: int} $marked_row
                     * @param Marker&S&object{name: string} $marked_shape
                     * @param Marker&R&object{id: int} $any_row
                     * @return T&object{id: int, name: string}
                     */
                    function pass(object $row, object $marked_row, object $marked_shape, object $any_row): object {
                        takesRow($row);
                        takesMarker($marked_row);
                        takesMarker($marked_shape);
                        takesMarker($any_row);
                        return $row;
                    }',
            ],
            'staticIsTheClassOfTheObjectInWhatAShapeIsIntersectedWith' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @return T */
                        public function get();
                    }

                    class P {
                        /** @return object{x: int}&Box<static> */
                        public function shape() {
                            throw new Exception();
                        }

                        /** @return iterable<int, int>&Box<static> */
                        public function iterable() {
                            throw new Exception();
                        }
                    }

                    final class C extends P {}

                    $shape = (new C())->shape();
                    $x = $shape->x;
                    $c = $shape->get();
                    $iterable = (new C())->iterable();',
                'assertions' => [
                    '$x===' => 'int',
                    '$c===' => 'C',
                    '$iterable===' => 'iterable<int, int>&Box<C>',
                ],
            ],
            'propertyOfAnArrayWithFewerKeysThanAListKeepsItsType' => [
                'code' => '<?php
                    final class C {
                        /** @var array<0, string> */
                        public array $x = [];
                    }

                    /**
                     * @param C&object{x: list<string>} $v
                     * @return array<0, string>
                     */
                    function f(object $v): array {
                        return $v->x;
                    }',
            ],
            'argumentOfAMethodDeclaredByEveryIntersectionMemberFitsAnyDeclaration' => [
                'code' => '<?php
                    interface IntConsumer {
                        public function consume(int $value): void;
                    }
                    interface StringConsumer {
                        public function consume(string $value): void;
                    }
                    interface BoolConsumer {
                        public function consume(?bool $value): void;
                    }
                    interface AnyConsumer {
                        /** @param mixed $value */
                        public function consume($value): void;
                    }
                    class IntBase {
                        public function consume(int $value): void {}
                    }

                    /** @param IntConsumer&StringConsumer $consumer */
                    function feed($consumer, int|string $value): void {
                        $consumer->consume(1);
                        $consumer->consume("a");
                        $consumer->consume($value);
                        $consumer->consume(value: "a");
                    }

                    /** @param IntConsumer&StringConsumer&BoolConsumer $consumer */
                    function feedThree($consumer): void {
                        $consumer->consume(1);
                        $consumer->consume("a");
                        $consumer->consume(null);
                    }

                    /** @param IntConsumer&AnyConsumer $consumer */
                    function feedUntyped($consumer): void {
                        $consumer->consume([1]);
                    }

                    /** @param IntBase&StringConsumer $consumer */
                    function feedClassAndInterface($consumer): void {
                        $consumer->consume("a");
                    }

                    /**
                     * @template T of IntConsumer&StringConsumer
                     * @param T $consumer
                     */
                    function feedTemplate($consumer): void {
                        $consumer->consume("a");
                    }

                    function feedNarrowed(IntConsumer $consumer): void {
                        if ($consumer instanceof StringConsumer) {
                            $consumer->consume("a");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parameterAnotherIntersectionMemberMakesOptionalOrLacksMayBeLeftOut' => [
                'code' => '<?php
                    interface Foo {
                        public function handle(string $a): string;
                    }
                    interface Bar {
                        public function handle(string $a, string $b): string;
                    }
                    interface Baz {
                        public function handle(string $a, string $b = "", string $c = ""): string;
                    }
                    interface Qux {
                        public function handle(string $a, string $b, string $c): string;
                    }
                    interface Spread {
                        public function handle(string ...$parts): string;
                    }

                    /** @param Bar&Foo $both */
                    function lacking($both): string {
                        return $both->handle("x") . $both->handle("x", "y");
                    }

                    /** @param Qux&Baz $both */
                    function optional($both): string {
                        return $both->handle("x") . $both->handle("x", "y");
                    }

                    /** @param Qux&Spread $both */
                    function variadic($both): string {
                        return $both->handle("x");
                    }

                    function narrowed(Foo|Bar $handler): string {
                        if ($handler instanceof Foo) {
                            return $handler->handle("foo");
                        }

                        return $handler->handle("fiz", "bar");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayArgumentOfAMethodDeclaredByEveryIntersectionMemberFitsAnyDeclaration' => [
                'code' => '<?php
                    interface StringKeys {
                        /** @param array<string, int> $p */
                        public function map(array $p): void;
                        /** @param list<int> $p */
                        public function list(array $p): void;
                        /** @param array{a: int} $p */
                        public function shape(array $p): void;
                    }
                    interface IntKeys {
                        /** @param array<int, string> $p */
                        public function map(array $p): void;
                        /** @param list<string> $p */
                        public function list(array $p): void;
                        /** @param array{b: string} $p */
                        public function shape(array $p): void;
                    }

                    /** @param StringKeys&IntKeys $x */
                    function feed($x): void {
                        $x->map(["k" => 1]);
                        $x->map([1 => "v"]);
                        $x->list([1, 2]);
                        $x->list(["a"]);
                        $x->shape(["a" => 1]);
                        $x->shape(["b" => "x"]);
                    }',
            ],
            'closureArgumentOfAMethodDeclaredByEveryIntersectionMemberFitsAnyDeclaration' => [
                'code' => '<?php
                    interface IntRunner {
                        /** @param Closure(int):void $c */
                        public function run(Closure $c): void;
                        /** @param callable(int):void $c */
                        public function call(callable $c): void;
                    }
                    interface StringRunner {
                        /** @param Closure(string):void $c */
                        public function run(Closure $c): void;
                        /** @param callable(string):void $c */
                        public function call(callable $c): void;
                    }

                    /** @param IntRunner&StringRunner $x */
                    function feed($x): void {
                        $x->run(fn(int $v) => null);
                        $x->run(function (string $v): void {});
                        $x->run(function ($v): void {});
                        $x->call(function (int $v): void {});
                        $x->call(function (string $v): void {});
                    }',
            ],
            'namedArgumentOfAMethodDeclaredByEveryIntersectionMemberMatchesByName' => [
                'code' => '<?php
                    interface A {
                        public function m(int $a = 0, string $b = ""): void;
                    }
                    interface B {
                        public function m(string $b = "", int $a = 0): void;
                    }

                    /** @param A&B $x */
                    function f($x): void {
                        $x->m(b: "s");
                        $x->m(a: 1);
                        $x->m(1, 2);
                        $x->m("s");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfParamOfAMethodDeclaredByEveryIntersectionMemberIsTheirOwnClass' => [
                'code' => '<?php
                    interface First {
                        public function with(self $other): void;
                    }
                    interface Second {
                        public function with(self $other): void;
                    }

                    /** @param First&Second $both */
                    function combine($both, First $first, Second $second): void {
                        $both->with($first);
                        $both->with($second);
                    }',
            ],
            'typeParamsOfEachGenericPartOfAnIntersectionAreCompared' => [
                'code' => '<?php
                    /** @template T */
                    interface IParent {}

                    /** @psalm-suppress MissingTemplateParam */
                    interface IChild extends IParent {}

                    /** @template-covariant T */
                    interface Box {}

                    /** @extends Box<object> */
                    interface Wide extends Box {}

                    interface Other {}

                    class C {}

                    class D extends C {}

                    /** @implements IParent<C> */
                    final class GoodC implements IChild, IParent {}

                    /** @return IChild&IParent<C> */
                    function genericPartSecond(GoodC $x): IChild {
                        return $x;
                    }

                    /**
                     * @param IChild&IParent<C> $x
                     * @return IParent<C>
                     */
                    function toTheGenericPart($x): IParent {
                        return $x;
                    }

                    /**
                     * @param Other&Box<D> $x
                     * @return Box<C>&Other
                     */
                    function covariant($x): Other {
                        return $x;
                    }

                    /**
                     * @param Countable&iterable<int, string> $x
                     * @return Countable&iterable<int, string>
                     */
                    function iterableParams($x): Countable {
                        return $x;
                    }

                    /**
                     * @template T of Other&IParent<C>
                     * @param T $x
                     * @return Other&IParent<C>
                     */
                    function templateBound($x): Other {
                        return $x;
                    }

                    /**
                     * @template T of Box<stdClass>
                     * @param T&Wide $x
                     * @return Wide&Box<stdClass>
                     */
                    function templatePart($x): Wide {
                        return $x;
                    }',
            ],
            'argumentIntersectionIsWidenedToTheTypeParamsOfEachGenericPart' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @param T $v */
                        public function set(mixed $v): void;
                    }

                    interface Marker {}

                    /** @param Box<int> $b */
                    function takesBox(Box $b): void {}

                    /** @param Box<int>&Marker $b */
                    function takesBoxAndMarker(Box&Marker $b): void {}

                    /** @return Box<1>&Marker */
                    function boxFirst(): Box&Marker {
                        throw new RuntimeException();
                    }

                    /** @return Marker&Box<1> */
                    function boxSecond(): Box&Marker {
                        throw new RuntimeException();
                    }

                    $a = boxFirst();
                    takesBox($a);
                    $a->set(2);

                    $b = boxSecond();
                    takesBox($b);
                    $b->set(2);

                    $c = boxFirst();
                    takesBoxAndMarker($c);
                    $c->set(2);',
                'assertions' => [
                    '$a===' => 'Box<int>&Marker',
                    '$b===' => 'Marker&Box<int>',
                    '$c===' => 'Box<int>&Marker',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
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
            'classStringOfATemplateInferredAsAUnionInAnIntersectionIsNotOfEveryMember' => [
                'code' => '<?php
                    interface Foo {}
                    interface A {}
                    interface B {}

                    /**
                     * @template T of object
                     * @param T $t
                     * @return class-string<Foo&T>
                     */
                    function f(object $t): string {
                        throw new Exception();
                    }

                    /** @param class-string<Foo&A&B> $c */
                    function takesBoth(string $c): void {}

                    /** @param A|B $x */
                    function test($x): void {
                        takesBoth(f($x));
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:35 - Argument 1 of takesBoth expects class-string<Foo&A&B>, but class-string<Foo&A>|class-string<Foo&B> provided',
            ],
            'staticIntersectedWithAnInterfaceIsNotTheIntersectionOfAnySubclass' => [
                'code' => '<?php
                    interface HasName {}

                    class Model
                    {
                        final public function __construct() {}

                        /** @return HasName&Model */
                        public static function shared(): Model
                        {
                            throw new Exception();
                        }

                        public function orShared(bool $b): static
                        {
                            if (!$this instanceof HasName) {
                                throw new Exception();
                            }

                            return $b ? $this : self::shared();
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectShapesOfAnIntersectionGivingAPropertyIncompatibleTypes' => [
                'code' => '<?php
                    /** @param object{id: int}&object{id: string} $o */
                    function id(object $o): void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'incompatibleObjectShapeAssertedOnAnInterfaceIsReported' => [
                'code' => '<?php
                    interface Card {}

                    /** @psalm-assert Card&object{last4: int} $c */
                    function assertInt(object $c): void {}

                    /** @param Card&object{last4: string} $card */
                    function check(object $card): void {
                        assertInt($card);
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'incompatibleObjectShapeAssertedOnTheBoundOfATemplateIsReported' => [
                'code' => '<?php
                    interface Card {}

                    /** @psalm-assert Card&object{last4: int} $c */
                    function assertInt(object $c): void {}

                    /**
                     * @template T of Card&object{last4: string}
                     * @param T $card
                     */
                    function check(object $card): void {
                        assertInt($card);
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'propertyDeclaredByOneTypeOfTheBoundOfATemplateIsNotGivenByIt' => [
                'code' => '<?php
                    interface Marker {}
                    class Row { public string $name = ""; }
                    class Unnamed {}

                    /** @param Marker&object{id: int, name: string} $o */
                    function takesMarker(object $o): void {}

                    /**
                     * @template T of Row|Unnamed
                     * @param Marker&T&object{id: int} $row
                     */
                    function pass(object $row): void {
                        takesMarker($row);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'objectShapeAssertedWithAClassNameInAnotherCaseIsReported' => [
                'code' => '<?php
                    class Card {}

                    /** @psalm-assert card&object{brand: string} $c */
                    function assertBrand(object $c): void {}',
                'error_message' => 'InvalidClass',
            ],
            'iterableIntersectionDoesNotAcceptTraversable' => [
                'code' => '<?php
                    /** @param iterable&Countable $x */
                    function takesCountable($x): void {}

                    function f(Traversable $t): void {
                        takesCountable($t);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'iterableIntersectionDoesNotAcceptGenerator' => [
                'code' => '<?php
                    /** @param iterable&Countable $x */
                    function takesCountable($x): void {}

                    function f(Generator $g): void {
                        takesCountable($g);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'objectIntersectedWithTemplateShowsTemplateInParentheses' => [
                'code' => '<?php
                    interface I {}

                    /**
                     * @template T of object
                     * @param I&T $x
                     */
                    function f(object $x): int {
                        return strlen($x);
                    }',
                'error_message' => 'but I&(T:fn-f as object) provided',
            ],
            'genericObjectIntersectedWithTemplateShowsTemplateInParentheses' => [
                'code' => '<?php
                    /** @template V */
                    interface I {}

                    /**
                     * @template T of object
                     * @param I<int>&T $x
                     */
                    function f(object $x): int {
                        return strlen($x);
                    }',
                'error_message' => 'but I<int>&(T:fn-f as object) provided',
            ],
            'iterableIntersectedWithTemplateShowsTemplateInParentheses' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param iterable<int>&T $x
                     */
                    function f(object $x): int {
                        return strlen($x);
                    }',
                'error_message' => 'but iterable<mixed, int>&(T:fn-f as object) provided',
            ],
            'shapeIntersectedWithTemplateShowsTemplateInParentheses' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param object{a: int}&T $x
                     */
                    function f(object $x): int {
                        return strlen($x);
                    }',
                'error_message' => 'but object{a:int}&(T:fn-f as object) provided',
            ],
            'classWithoutToStringIsNotAStringableObjectOfItsClass' => [
                'code' => '<?php
                    class NotStringable { public ?int $n = 0; }

                    /** @param NotStringable&stringable-object $o */
                    function takesStringable(object $o): void {}

                    takesStringable(new NotStringable());',
                'error_message' => 'InvalidArgument',
            ],
            'classWithAWiderPropertyThanTheIntersectedShapeIsCoerced' => [
                'code' => '<?php
                    class Row { public ?int $n = 0; }

                    /** @param Row&object{n: int} $o */
                    function takesRow(object $o): void {}

                    takesRow(new Row());',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'anIntersectedShapeIsNotAnotherShape' => [
                'code' => '<?php
                    interface Marker {}

                    /** @param Marker&object{id: string} $o */
                    function takes(object $o): void {}

                    /** @param Marker&object{id: int} $o */
                    function pass(object $o): void {
                        takes($o);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'anIntersectedShapeWithoutAPropertyIsNotAShapeWithIt' => [
                'code' => '<?php
                    interface Marker {}

                    /** @param Marker&object{id: int, name: string} $o */
                    function takes(object $o): void {}

                    /** @param Marker&object{id: int} $o */
                    function pass(object $o): void {
                        takes($o);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'anIntersectedCallableObjectIsNotOneOfAnotherSignature' => [
                'code' => '<?php
                    interface Marker {}

                    /** @param Marker&callable-object(string): string $o */
                    function takes(object $o): void {}

                    /** @param Marker&callable-object(int): int $o */
                    function pass(object $o): void {
                        takes($o);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'anIntersectedClosureIsNotOneOfAnotherSignature' => [
                'code' => '<?php
                    interface Marker {}

                    /** @param Marker&Closure(string): string $o */
                    function takes(object $o): void {}

                    /** @param Marker&Closure(int): int $o */
                    function pass(object $o): void {
                        takes($o);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'staticIntersectedWithAnObjectShapeIsNotReturnedByAClassWithoutItsProperties' => [
                'code' => '<?php
                    class Point {
                        public string $x = "";

                        /** @return object{x: int}&static */
                        public function withX() {
                            return $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'missingPropertyOfAnIntersectionWithAnInterface' => [
                'code' => '<?php
                    interface I {}

                    abstract class A {}

                    abstract class B extends A {}

                    function test(I $i): int {
                        if (!$i instanceof A) {
                            return 0;
                        }

                        if (!$i instanceof B) {
                            return 0;
                        }

                        $i->number = 2;

                        return 1;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectShapeAndClassOfAnIntersectionLackAPropertyTypeOfAShape' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{brand: string, last4: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Card&object{last4: int} $card */
                    function pay(object $card): void {
                        takesShape($card);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'optionalPropertyOfAShapeIntersectedWithAClassIsNotARequiredOne' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{a: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param object{a?: int}&Card $card */
                    function pay(object $card): void {
                        takesShape($card);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'optionalPropertyOfAClassIntersectedWithAShapeIsNotARequiredOne' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{a: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Card&object{a?: int} $card */
                    function pay(object $card): void {
                        takesShape($card);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'memberNotFittingAPropertyThatAnotherMemberFitsIsNoCoercion' => [
                'code' => '<?php
                    class Wide {
                        /** @var int|string */
                        public $p = 1;
                        public string $q = "a";
                    }

                    /** @param object{p: int, q: bool} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Wide&object{p: int} $value */
                    function pay(object $value): void {
                        takesShape($value);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'memberThatCannotHoldThePropertyTypeIsNoCoercion' => [
                'code' => '<?php
                    class Wide {
                        /** @var int|string */
                        public $p = 1;
                    }

                    class Str {
                        public string $p = "a";
                    }

                    /** @param object{p: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Wide&Str $value */
                    function pay(object $value): void {
                        takesShape($value);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'everyMemberHoldingThePropertyTypeIsACoercion' => [
                'code' => '<?php
                    class Wide {
                        /** @var int|string */
                        public $p = 1;
                    }

                    /** @param object{p: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Wide&object{p: int|string} $value */
                    function pay(object $value): void {
                        takesShape($value);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'methodMissingInAllIntersectedTypesGoesThroughMagicCall' => [
                'code' => '<?php
                    interface MockObject {
                        public function expects(): string;
                    }

                    class Client {
                        /**
                         * @deprecated
                         * @param list<mixed> $arguments
                         */
                        public function __call(string $method, array $arguments): int {
                            return 1;
                        }
                    }

                    /** @param Client&MockObject $client */
                    function test($client): int {
                        return $client->other();
                    }',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'methodOfAnEarlierUnionArmDoesNotHideMagicCallOfAnIntersection' => [
                'code' => '<?php
                    interface HasFoo {
                        public function foo(): string;
                    }

                    interface Other {
                        public function other(): string;
                    }

                    class FirstClient {
                        /** @param list<mixed> $arguments */
                        public function __call(string $method, array $arguments): int {
                            return 1;
                        }
                    }

                    class SecondClient {
                        /** @param list<mixed> $arguments */
                        public function __call(string $method, array $arguments): int {
                            return 1;
                        }
                    }

                    /** @param (HasFoo&FirstClient)|(SecondClient&Other) $client */
                    function test($client): void {
                        echo $client->foo();
                    }',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'interfaceIntersectedWithShapeRejectsOtherProperty' => [
                'code' => '<?php
                    interface Foo {}

                    /** @var Foo&object{id: int} $x */
                    $other = $x->other;',
                'error_message' => 'NoInterfaceProperties',
            ],
            'callableObjectWithMissingStringArgument' => [
                'code' => '<?php
                    /**
                     * @param object&callable(string):void $object
                     */
                    function takesCallableObject(object $object): void {
                        $object();
                    }
                ',
                'error_message' => 'TooFewArguments',
            ],
            'otherMethodOfACallableObjectIsUnknown' => [
                'code' => '<?php
                    /** @param callable(int):string $c */
                    function f(callable $c): void {
                        if (is_object($c)) {
                            $c->notAMethod(1);
                        }
                    }',
                'error_message' => 'MixedMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33 - Cannot determine the methods of $c (callable-object(int):string) when calling method notAMethod',
            ],
            'methodOfOneSideOfAUnionOfClosureIntersectionsIsPossiblyUndefined' => [
                'code' => '<?php
                    interface A {}
                    interface B {
                        public function b(): void;
                    }
                    interface C {
                        public function c(): void;
                    }

                    /** @param ((Closure(): A)&B)|((Closure(): A)&C) $x */
                    function either($x): void {
                        $x->b();
                    }',
                'error_message' => 'PossiblyUndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29 - Method ((Closure[impure]():A)&C)::b does not exist',
            ],
            'argumentsOfTheInvokeOfACallableObjectWithoutASignatureAreAnalyzed' => [
                'code' => '<?php
                    /** @param callable-object $c */
                    function f($c): void {
                        $c->__invoke(undefined_function());
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'methodOfNeitherPartOfAnIntersectionWithACallableIsUndefined' => [
                'code' => '<?php
                    interface Tag {
                        public function tag(): string;
                    }

                    /** @param (callable(int): int)&Tag $f */
                    function f(Tag $f): void {
                        $f->nope();
                    }',
                'error_message' => 'UndefinedInterfaceMethod',
            ],
            'tooFewArgumentsForTheInvokeOfACallableObjectWithAnOptionalParam' => [
                'code' => '<?php
                    /** @param callable(int, int=):void $c */
                    function f(callable $c): void {
                        if (is_object($c)) {
                            $c->__invoke();
                        }
                    }',
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33 - Too few arguments for object::__invoke - expecting parameter #1 to be passed',
            ],
            'classStringOfCallableObjectWithMissingRequiredStringArgument' => [
                'code' => '<?php
                    /**
                     * @param class-string<object&callable(string):void> $className
                     */
                    function takesCallableObject(string $className): void {
                        $object = new $className();
                        $object();
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => ['UnsafeInstantiation', 'MixedMethodCall'],
            ],
            'callableObjectWithInvalidStringArgument' => [
                'code' => '<?php
                    /**
                     * @param object&callable(string):void $object
                     */
                    function takesCallableObject(object $object): void {
                        $object(true);
                    }
                ',
                'error_message' => 'InvalidArgument',
            ],
            'classStringOfCallableObjectWithInvalidStringArgument' => [
                'code' => '<?php
                    /**
                     * @param class-string<object&callable(string):void> $className
                     */
                    function takesCallableObject(string $className): void {
                        $object = new $className();
                        $object(0);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['UnsafeInstantiation', 'MixedMethodCall'],
            ],
            'classStringOfCallableObjectWillTriggerMixedMethodCall' => [
                'code' => '<?php
                    /**
                     * @param class-string<object&callable> $className
                     */
                    function takesCallableObject(string $className): void {
                        new $className();
                    }

                    class Foo
                    {
                        public function __invoke(): int
                        {
                            return 0;
                        }
                    }

                    takesCallableObject(Foo::class);
                    ',
                'error_message' => 'MixedMethodCall',
            ],
            'classStringOfCallableIsNotAllowed' => [
                # Ref: https://github.com/phpstan/phpstan/issues/9148
                'code' => '<?php
                    /**
                     * @param class-string<callable():int> $className
                     */
                    function takesCallableObject(string $className): int {
                        $object = new $className();
                        return $object();
                    }

                    class Foo
                    {
                        public function __invoke(): int
                        {
                            return 0;
                        }
                    }

                    takesCallableObject(Foo::class);
                    ',
                'error_message' => 'class-string param can only target',
                'error_levels' => ['UnsafeInstantiation', 'MixedMethodCall'],
            ],
            'objectShapePropertyOnFinalClassWithoutMagicGetter' => [
                'code' => '<?php
                    final class Row {}

                    /** @var Row&object{id: int} $row */
                    $id = $row->id;',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'objectShapePropertyOnFinalClassWithOnlyMixinMagicGetter' => [
                'code' => '<?php
                    class Helper {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    /** @mixin Helper */
                    final class Row {}

                    /** @var Row&object{id: int} $row */
                    $id = $row->id;',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectShapePartDoesNotMakeUndefinedMagicMethodPossible' => [
                'code' => '<?php
                    /** @psalm-seal-methods */
                    class Foo {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }

                        /** @psalm-pure */
                        public function known(): int {
                            return 1;
                        }
                    }

                    /** @var Foo&object{a: int} $x */
                    $x->notmagic();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'objectShapePartDoesNotMakeUndefinedMethodPossible' => [
                'code' => '<?php
                    final class Card {
                        public function known(): int {
                            return 1;
                        }
                    }

                    /** @var Card&object{a: int} $x */
                    $x->nope();',
                'error_message' => 'UndefinedMethod',
            ],
            'loneObjectShapeReceiverIsAMixedMethodCall' => [
                'code' => '<?php
                    /** @param object{a: int} $x */
                    function test(object $x): void {
                        $x->anything();
                    }',
                'error_message' => 'MixedMethodCall',
            ],
            'objectShapePartDeclaringMagicCallKeepsAnUndeclaredMethodPossible' => [
                'code' => '<?php
                    class Card {}

                    function charge(Card $card): void {
                        if (method_exists($card, "__call")) {
                            $card->charge();
                        }
                    }',
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'argumentFittingNoDeclarationOfAnIntersectionMethodIsReported' => [
                'code' => '<?php
                    interface IntConsumer {
                        public function consume(int $value): void;
                    }
                    interface StringConsumer {
                        public function consume(string $value): void;
                    }

                    /** @param IntConsumer&StringConsumer $consumer */
                    function feed($consumer): void {
                        $consumer->consume(1.5);
                    }',
                'error_message' => 'Argument 1 of StringConsumer::consume expects string, but float(1.5) provided',
            ],
            'parameterEveryIntersectionMemberRequiresIsReportedMissing' => [
                'code' => '<?php
                    interface Bar {
                        public function handle(string $a, string $b): string;
                    }
                    interface Qux {
                        public function handle(string $a, string $b, string $c = ""): string;
                    }

                    /** @param Bar&Qux $both */
                    function handle($both): string {
                        return $both->handle("x");
                    }',
                'error_message' => 'TooFewArguments',
            ],
            'objectFittingNoDeclarationOfAnIntersectionMethodIsReported' => [
                'code' => '<?php
                    interface First {
                        public function with(self $other): void;
                    }
                    interface Second {
                        public function with(self $other): void;
                    }

                    /** @param First&Second $both */
                    function combine($both): void {
                        $both->with(new stdClass());
                    }',
                'error_message' => 'Argument 1 of Second::with expects Second, but stdClass provided',
            ],
            'mapFittingNoDeclarationOfAnIntersectionMethodIsReported' => [
                'code' => '<?php
                    interface StringKeys {
                        /** @param array<string, int> $p */
                        public function map(array $p): void;
                        /** @param list<int> $p */
                        public function list(array $p): void;
                        /** @param array{a: int} $p */
                        public function shape(array $p): void;
                        /** @param Closure(int):void $c */
                        public function run(Closure $c): void;
                    }
                    interface IntKeys {
                        /** @param array<int, string> $p */
                        public function map(array $p): void;
                        /** @param list<string> $p */
                        public function list(array $p): void;
                        /** @param array{b: string} $p */
                        public function shape(array $p): void;
                        /** @param Closure(string):void $c */
                        public function run(Closure $c): void;
                    }

                    /** @param StringKeys&IntKeys $x */
                    function feed($x): void {
                        $x->map(["k" => "v"]);
                    }',
                'error_message' => 'Argument 1 of IntKeys::map expects array<int, string>, but array{k: \'v\'} provided',
            ],
            'listFittingNoDeclarationOfAnIntersectionMethodIsReported' => [
                'code' => '<?php
                    interface StringKeys {
                        /** @param array<string, int> $p */
                        public function map(array $p): void;
                        /** @param list<int> $p */
                        public function list(array $p): void;
                        /** @param array{a: int} $p */
                        public function shape(array $p): void;
                        /** @param Closure(int):void $c */
                        public function run(Closure $c): void;
                    }
                    interface IntKeys {
                        /** @param array<int, string> $p */
                        public function map(array $p): void;
                        /** @param list<string> $p */
                        public function list(array $p): void;
                        /** @param array{b: string} $p */
                        public function shape(array $p): void;
                        /** @param Closure(string):void $c */
                        public function run(Closure $c): void;
                    }

                    /** @param StringKeys&IntKeys $x */
                    function feed($x): void {
                        $x->list([1, "a"]);
                    }',
                'error_message' => 'Argument 1 of IntKeys::list expects list<string>, but list{1, \'a\'} provided',
            ],
            'shapeFittingNoDeclarationOfAnIntersectionMethodIsReported' => [
                'code' => '<?php
                    interface StringKeys {
                        /** @param array<string, int> $p */
                        public function map(array $p): void;
                        /** @param list<int> $p */
                        public function list(array $p): void;
                        /** @param array{a: int} $p */
                        public function shape(array $p): void;
                        /** @param Closure(int):void $c */
                        public function run(Closure $c): void;
                    }
                    interface IntKeys {
                        /** @param array<int, string> $p */
                        public function map(array $p): void;
                        /** @param list<string> $p */
                        public function list(array $p): void;
                        /** @param array{b: string} $p */
                        public function shape(array $p): void;
                        /** @param Closure(string):void $c */
                        public function run(Closure $c): void;
                    }

                    /** @param StringKeys&IntKeys $x */
                    function feed($x): void {
                        $x->shape([]);
                    }',
                'error_message' => 'Argument 1 of IntKeys::shape expects array{b: string}, but array<never, never> provided',
            ],
            'closureFittingNoDeclarationOfAnIntersectionMethodIsReported' => [
                'code' => '<?php
                    interface StringKeys {
                        /** @param array<string, int> $p */
                        public function map(array $p): void;
                        /** @param list<int> $p */
                        public function list(array $p): void;
                        /** @param array{a: int} $p */
                        public function shape(array $p): void;
                        /** @param Closure(int):void $c */
                        public function run(Closure $c): void;
                    }
                    interface IntKeys {
                        /** @param array<int, string> $p */
                        public function map(array $p): void;
                        /** @param list<string> $p */
                        public function list(array $p): void;
                        /** @param array{b: string} $p */
                        public function shape(array $p): void;
                        /** @param Closure(string):void $c */
                        public function run(Closure $c): void;
                    }

                    /** @param StringKeys&IntKeys $x */
                    function feed($x): void {
                        $x->run(function (array $v): void {});
                    }',
                'error_message' => 'Argument 1 of IntKeys::run expects Closure[impure](string):void',
            ],
            'namedArgumentFittingNoDeclarationOfAnIntersectionMethodIsReported' => [
                'code' => '<?php
                    interface A {
                        public function m(int $a = 0, string $b = ""): void;
                    }
                    interface B {
                        public function m(string $b = "", int $a = 0): void;
                    }

                    /** @param A&B $x */
                    function f($x): void {
                        $x->m(b: 1);
                    }',
                'error_message' => 'Argument 1 of B::m expects string, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'otherNamedArgumentFittingNoDeclarationOfAnIntersectionMethodIsReported' => [
                'code' => '<?php
                    interface A {
                        public function m(int $a = 0, string $b = ""): void;
                    }
                    interface B {
                        public function m(string $b = "", int $a = 0): void;
                    }

                    /** @param A&B $x */
                    function f($x): void {
                        $x->m(a: "s");
                    }',
                'error_message' => 'Argument 2 of B::m expects int, but \'s\' provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentRepeatingAPositionalOneOfAnIntersectionMethodKeepsTheDeclaredType' => [
                'code' => '<?php
                    interface A {
                        public function m(int $a = 0, string $b = ""): void;
                    }
                    interface B {
                        public function m(string $b = "", int $a = 0): void;
                    }

                    /** @param A&B $x */
                    function f($x): void {
                        $x->m(1, b: "s");
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:31 - Argument 1 of B::m expects string, but 1 provided',
                'error_levels' => ['InvalidNamedArgument'],
                'php_version' => '8.0',
            ],
            'argumentOfAMethodDeclaredByOneIntersectionMemberIsCheckedAgainstIt' => [
                'code' => '<?php
                    interface IntConsumer {
                        public function consume(int $value): void;
                    }
                    interface Other {
                        public function other(): void;
                    }

                    /** @param IntConsumer&Other $consumer */
                    function feed($consumer): void {
                        $consumer->consume("a");
                    }',
                'error_message' => 'Argument 1 of IntConsumer::consume expects int, but \'a\' provided',
            ],
            'rawObjectIsCoercedToAGenericPartWrittenSecondInAnIntersection' => [
                'code' => '<?php
                    /** @template T */
                    interface IParent {
                        /** @return T */
                        function foo();
                    }

                    /** @psalm-suppress MissingTemplateParam */
                    interface IChild extends IParent {}

                    class C {}

                    /** @return IChild&IParent<C> */
                    function second(): IChild {
                        return new class() implements IChild {
                            public function foo() {
                                return new C();
                            }
                        };
                    }',
                'error_message' => 'MixedReturnTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:32',
            ],
            'objectWithOtherTypeParamsIsNotAGenericPartWrittenSecondInAnIntersection' => [
                'code' => '<?php
                    /** @template T */
                    interface IParent {}

                    /** @psalm-suppress MissingTemplateParam */
                    interface IChild extends IParent {}

                    class C {}

                    class D {}

                    /** @implements IParent<D> */
                    final class BadD implements IChild, IParent {}

                    /** @return IChild&IParent<C> */
                    function second(BadD $x): IChild {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'intersectionWithOtherTypeParamsIsNotAnIntersectionWithTheGenericPart' => [
                'code' => '<?php
                    /** @template T */
                    interface IParent {}

                    /** @psalm-suppress MissingTemplateParam */
                    interface IChild extends IParent {}

                    class C {}

                    class D {}

                    /**
                     * @param IParent<D>&IChild $x
                     * @return IParent<C>&IChild
                     */
                    function f($x): IChild {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'intersectionWithOtherTypeParamsInItsSecondPartIsNotThatGenericType' => [
                'code' => '<?php
                    /** @template T */
                    interface IParent {}

                    /** @psalm-suppress MissingTemplateParam */
                    interface IChild extends IParent {}

                    class C {}

                    class D {}

                    /**
                     * @param IChild&IParent<D> $x
                     * @return IParent<C>
                     */
                    function f($x): IParent {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'templateBoundWithOtherTypeParamsIsNotAnIntersectionWithTheGenericPart' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    interface Other {}

                    interface Marker {}

                    class A {}

                    class B {}

                    /**
                     * @template T of Marker&Other<A>
                     * @param T $x
                     * @return Marker&Other<B>
                     */
                    function f($x): Marker {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'iterableWithOtherTypeParamsIsNotAnIntersectionWithIterable' => [
                'code' => '<?php
                    /**
                     * @param Countable&iterable<int, int> $x
                     * @return Countable&iterable<int, string>
                     */
                    function f($x): Countable {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mismatchedLaterPartIsReportedAfterACoercedOne' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    interface Other {}

                    interface Marker {}

                    class A {}

                    class B {}

                    /**
                     * @param Marker&Box<mixed>&Other<A> $x
                     * @return Marker&Box<string>&Other<B>
                     */
                    function f($x): Marker {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mismatchedPartIsReportedBeforeACoercedOne' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    interface Other {}

                    interface Marker {}

                    class A {}

                    class B {}

                    /**
                     * @param Marker&Other<A>&Box<mixed> $x
                     * @return Marker&Other<B>&Box<string>
                     */
                    function f($x): Marker {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classWithOtherTypeParamsInALaterGenericPartIsNotAnIntersection' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    interface Other {}

                    interface Marker {}

                    class A {}

                    class B {}

                    /**
                     * @implements Box<mixed>
                     * @implements Other<A>
                     */
                    final class X implements Box, Other {}

                    /** @return Box<string>&Other<B> */
                    function f(X $x): Box {
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
        ];
    }
}
