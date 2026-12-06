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
            'iterableLedByObjectShapeIsIterableFirst' => [
                'code' => '<?php
                    /** @param object{a: int}&iterable<int, string> $x */
                    function f($x): void {
                        foreach ($x as $k => $v) {
                            echo $k, $v;
                        }
                    }

                    /** @param object{a: int}&iterable<int, string> $x */
                    function g($x): void {
                        foreach ($x as $v) {
                            $value = $v;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'classLeadsIterableAfterLeadingObjectShape' => [
                'code' => '<?php
                    $o = new stdClass();
                    /** @var object{a: int}&iterable<int, string>&ArrayObject<int, string> $x */
                    $x = $o;
                    $y = $x;',
                'assertions' => [
                    '$y===' => 'ArrayObject<int, string>&iterable<int, string>&object{a:int}',
                ],
                'ignored_issues' => [],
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
            'methodOfTheClassOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    final class Card {
                        public function brand(): string {
                            return "visa";
                        }
                    }

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): string {
                        return $card->brand();
                    }',
            ],
            'methodOfTheClassAnObjectShapeIsNarrowedTo' => [
                'code' => '<?php
                    class Entity {
                        public function get(string $key): int {
                            return 1;
                        }
                    }

                    /**
                     * @property null|(object{brand: string}&Entity) $card
                     */
                    final class PaymentMethod extends Entity {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    function test(PaymentMethod $paymentMethod): int {
                        $card = $paymentMethod->card;
                        if (!$card instanceof Entity) {
                            return 0;
                        }

                        return $card->get("brand");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticReturnOfAMethodOfAnObjectShapeIntersectionKeepsTheShape' => [
                'code' => '<?php
                    class Card {
                        /** @return static */
                        public function fluent(): self {
                            return $this;
                        }
                    }

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): string {
                        return $card->fluent()->last4;
                    }

                    /**
                     * @template T of object{last4: string}&Card
                     * @param T $card
                     */
                    function viaTemplate(object $card): string {
                        return $card->fluent()->last4;
                    }',
            ],
            'methodOfTheSecondClassOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    interface Card {}

                    interface Expirable {
                        public function expiresAt(): string;
                    }

                    /** @param object{last4: string}&Card&Expirable $card */
                    function test(object $card): string {
                        return $card->expiresAt();
                    }',
            ],
            'templatedMethodOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function get(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param object{label: string}&Box<int> $box */
                    function test(object $box): int {
                        return $box->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfTheClassOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    final class Card {
                        public int $expiryYear = 2030;
                    }

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): int {
                        return $card->expiryYear;
                    }',
            ],
            'propertyOfTheClassAnObjectShapeIsNarrowedTo' => [
                'code' => '<?php
                    class Entity {
                        public int $livemode = 0;
                    }

                    /**
                     * @property null|(object{brand: string}&Entity) $card
                     */
                    final class PaymentMethod extends Entity {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    function test(PaymentMethod $paymentMethod): int {
                        $card = $paymentMethod->card;
                        if (!$card instanceof Entity) {
                            return 0;
                        }

                        return $card->livemode;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfTheShapeOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    class Card {
                        public int $expiryYear = 2030;
                    }

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): string {
                        return $card->last4;
                    }',
            ],
            'propertyAssignmentOfTheClassOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    final class Card {
                        public int $expiryYear = 2030;
                    }

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): void {
                        $card->expiryYear = 2031;
                    }',
            ],
            'staticMethodOfTheClassOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    class Card {
                        public static function network(): string {
                            return "visa";
                        }
                    }

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): string {
                        return $card::network();
                    }',
            ],
            'methodOfATemplateAnObjectShapeIsIntersectedWith' => [
                'code' => '<?php
                    class Card {
                        public function brand(): string {
                            return "visa";
                        }
                    }

                    /**
                     * @template T of Card
                     * @param object{last4: string}&T $card
                     */
                    function test(object $card): string {
                        return $card->brand();
                    }',
            ],
            'objectShapeIntersectionIsAnArgumentOfItsObjectShape' => [
                'code' => '<?php
                    class Card {}

                    /** @param object{last4: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): void {
                        takesShape($card);
                    }',
            ],
            'objectShapeIntersectionIsWrittenClassFirst' => [
                'code' => '<?php
                    interface Expirable {}
                    interface Card {}

                    /** @var object{last4: string}&Card&Expirable $card */
                    $type = $card;',
                'assertions' => [
                    '$type===' => 'Card&Expirable&object{last4:string}',
                ],
            ],
            'objectShapeIntersectionInferredFromATemplateIsWrittenClassFirst' => [
                'code' => '<?php
                    class Card {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T&Card */
                        public function get(): mixed {
                            return $this->value;
                        }
                    }

                    /** @var object{last4: string} $shape */
                    $type = (new Box($shape))->get();',
                'assertions' => [
                    '$type===' => 'Card&object{last4:string}',
                ],
                'ignored_issues' => ['MixedReturnTypeCoercion'],
                'php_version' => '8.0',
            ],
            'templateOfThePropertyOfAShapeIntersectedWithAClassIsInferred' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param object{value: T}&stdClass $o
                     * @return T
                     */
                    function value(object $o): mixed {
                        return $o->value;
                    }

                    $value = value((object) ["value" => 1]);',
                'assertions' => [
                    '$value===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedPropertyOfAShapeIntersectedWithAClassKeepsItsTemplate' => [
                'code' => '<?php
                    class Box {}

                    /**
                     * @template T
                     * @param object{value: T}&Box $box
                     * @return T
                     */
                    function value(object $box): mixed {
                        return $box->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'shapesOfATemplateAndOfItsShapeIntersectionAreMerged' => [
                'code' => '<?php
                    final class Card {}

                    /**
                     * @template T of object
                     * @param T $card
                     * @return T&Card&object{brand: string}
                     */
                    function withBrand(object $card): object {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T of object
                     * @param T $card
                     * @return T&object{last4: string}
                     */
                    function withStringLast4(object $card): object {
                        throw new RuntimeException();
                    }

                    /** @return Card&object{last4: string} */
                    function card(): object {
                        throw new RuntimeException();
                    }

                    /** @return Card&object{last4: string|int} */
                    function cardWithAnyLast4(): object {
                        throw new RuntimeException();
                    }

                    $branded = withBrand(card());
                    $narrowed = withStringLast4(cardWithAnyLast4());',
                'assertions' => [
                    '$branded===' => 'Card&object{last4:string, brand:string}',
                    '$narrowed===' => 'Card&object{last4:string}',
                ],
            ],
            'narrowedPropertyOfAShapeIntersectedWithAClassNarrowsTheObject' => [
                'code' => '<?php
                    class Card {}

                    /** @param object{last4: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Card&object{last4: string|int} $card */
                    function test(object $card): void {
                        if (is_string($card->last4)) {
                            takesShape($card);
                        }
                    }',
            ],
            'propertyMissingFromTheShapeOfAnIntersectionIsDeclaredByItsClass' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{brand: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Card&object{last4: string} $card */
                    function test(object $card): void {
                        takesShape($card);
                    }',
            ],
            'issetOfOptionalPropertiesKeepsASingleShapeIntersection' => [
                'code' => '<?php
                    /** @return object{a?: int, b?: int, c?: int}&stdClass */
                    function card(): object {
                        throw new RuntimeException();
                    }

                    $card = card();
                    if (isset($card->a)) {}
                    if (isset($card->b)) {}
                    if (isset($card->c)) {}',
                'assertions' => [
                    '$card===' => 'stdClass&object{a?:int, b?:int, c?:int}',
                ],
            ],
            'objectCastsOfATernaryAreMerged' => [
                'code' => '<?php
                    $card = rand(0, 1) ? (object) ["a" => 1] : (object) ["a" => 2, "b" => 3];
                    $vars = get_object_vars($card);',
                'assertions' => [
                    '$card===' => 'stdClass&object{a:1|2}',
                    '$vars===' => 'array{a: 1|2}',
                ],
            ],
            'propertyOfAShapeIntersectedWithATemplate' => [
                'code' => '<?php
                    class Card {}

                    /**
                     * @template T of Card
                     * @param object{last4: int}&T $card
                     */
                    function last4OfCard(object $card): int {
                        return $card->last4;
                    }

                    /**
                     * @template T of object
                     * @param object{last4: int}&T $card
                     */
                    function last4OfObject(object $card): int {
                        return $card->last4;
                    }

                    /**
                     * @template T of Card
                     * @param object{last4: int}&T $card
                     */
                    function setLast4(object $card): void {
                        $card->last4 = 4242;
                    }',
            ],
            'arrayCastOfAnObjectCastKeepsItsShape' => [
                'code' => '<?php
                    $array = (array) (object) ["a" => 1];',
                'assertions' => [
                    '$array===' => 'array{a: 1, ...<array-key, mixed>}',
                ],
            ],
            'assertedShapeOfAnObjectCastIsMergedWithItsShape' => [
                'code' => '<?php
                    /** @psalm-assert object{b: string} $card */
                    function assertB(object $card): void {}

                    $card = (object) ["a" => 1];
                    assertB($card);
                    $a = $card->a;',
                'assertions' => [
                    '$card===' => 'stdClass&object{a:1, b:string}',
                    '$a===' => '1',
                ],
            ],
            'assertedPropertyOfAnObjectCastIsNarrowed' => [
                'code' => '<?php
                    /** @psalm-assert !null $card->a */
                    function assertA(object $card): void {}

                    $card = (object) ["a" => rand(0, 1) ? 1 : null];
                    assertA($card);',
                'assertions' => [
                    '$card===' => 'stdClass&object{a:1}',
                ],
            ],
            'otherPropertyOfAnObjectCastIsMixed' => [
                'code' => '<?php
                    $card = (object) ["a" => 1];
                    $b = $card->b;',
                'assertions' => [
                    '$b===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'templateIntersectedWithAShapeRequiresItsProperty' => [
                'code' => '<?php
                    final class Card {}

                    /**
                     * @template T of object
                     * @param T $card
                     * @return T&object{last4: string}
                     */
                    function withLast4(object $card): object {
                        throw new RuntimeException();
                    }

                    /** @return Card&object{last4?: string} */
                    function card(): object {
                        throw new RuntimeException();
                    }

                    /** @return Card&object{last4: int|float} */
                    function numericCard(): object {
                        throw new RuntimeException();
                    }

                    /** @return Card&object{last4: non-empty-string} */
                    function nonEmptyCard(): object {
                        throw new RuntimeException();
                    }

                    $required = withLast4(card());
                    $declaredWins = withLast4(numericCard());
                    $narrowerKept = withLast4(nonEmptyCard());',
                'assertions' => [
                    '$required===' => 'Card&object{last4:string}',
                    '$declaredWins===' => 'Card&object{last4:string}',
                    '$narrowerKept===' => 'Card&object{last4:non-empty-string}',
                ],
            ],
            'methodOfAShapeIntersectionAsACallable' => [
                'code' => '<?php
                    final class Card {
                        public function brand(int $i): string {
                            return "visa" . $i;
                        }
                    }

                    /**
                     * @param Card&object{last4: string} $card
                     * @return list<string>
                     */
                    function brands(object $card): array {
                        return array_map([$card, "brand"], [1, 2]);
                    }',
            ],
            'iterationOfATraversableShapeIntersection' => [
                'code' => '<?php
                    /**
                     * @param object{last4: string}&ArrayIterator<int, string> $iterator
                     * @return list<string>
                     */
                    function shapeFirst(object $iterator): array {
                        $values = [];
                        foreach ($iterator as $value) {
                            $values[] = $value;
                        }
                        return $values;
                    }

                    /**
                     * @param ArrayIterator<int, string>&object{last4: string} $iterator
                     * @return list<string>
                     */
                    function classFirst(object $iterator): array {
                        $values = [];
                        foreach ($iterator as $value) {
                            $values[] = $value;
                        }
                        return $values;
                    }',
            ],
            'valueOfIntersectedIterables' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    /** @param iterable<mixed, A>&iterable<mixed, B> $items */
                    function first(iterable $items): A&B {
                        foreach ($items as $item) {
                            return $item;
                        }

                        throw new RuntimeException();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectAndAShapeIntersectionCombineToObjectInEitherOrder' => [
                'code' => '<?php
                    class Card {}

                    /** @return Card&object{last4: string} */
                    function card(): object {
                        throw new RuntimeException();
                    }

                    function anyObject(): object {
                        throw new RuntimeException();
                    }

                    $cardFirst = rand(0, 1) ? card() : anyObject();
                    $objectFirst = rand(0, 1) ? anyObject() : card();',
                'assertions' => [
                    '$cardFirst===' => 'object',
                    '$objectFirst===' => 'object',
                ],
            ],
            'shapeIntersectionsOfATemplateCombine' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T&object{a: int} $required
                     * @param T&object{a?: int} $optional
                     * @return T&object{a?: int}
                     */
                    function either(object $required, object $optional): object {
                        return rand(0, 1) ? $required : $optional;
                    }',
            ],
            'propertyOfAShapeIntersectedWithATemplateOfAUnionBound' => [
                'code' => '<?php
                    class Card {}
                    class Wallet {}

                    /**
                     * @template T of Card|Wallet
                     * @param object{id: int}&T $item
                     */
                    function id(object $item): int {
                        return $item->id;
                    }',
            ],
            'shapePropertyOfANonFinalClassIsAssigned' => [
                'code' => '<?php
                    class Card {}

                    /** @param Card&object{last4: int} $card */
                    function setLast4(object $card): void {
                        $card->last4 = 4242;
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
            'objectShapesOfAnIntersectionGivingAPropertyIncompatibleTypes' => [
                'code' => '<?php
                    /** @param object{id: int}&object{id: string} $o */
                    function id(object $o): void {}',
                'error_message' => 'InvalidDocblock',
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
                'error_message' => 'but (T:fn-f as object)&object{a:int} provided',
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
            'objectShapeIntersectionOfATemplateParamIsWrittenClassFirst' => [
                'code' => '<?php
                    class Card {}
                    interface Other {}

                    /**
                     * @template T of object{last4: string}
                     * @param T&Card $card
                     * @return T
                     */
                    function identity(object $card): object {
                        return $card;
                    }

                    function test(Other $other): void {
                        identity($other);
                    }',
                'error_message' => 'Argument 1 of identity expects Card&object{last4:string}, but Other',
            ],
            'objectShapeIntersectionIsNotAnArgumentOfAnotherObjectShape' => [
                'code' => '<?php
                    class Card {}

                    /** @param object{expiry: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): void {
                        takesShape($card);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'undefinedPropertyOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    final class Card {
                        public int $expiryYear = 2030;
                    }

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): int {
                        return $card->missing;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'invalidPropertyAssignmentOfAnObjectShapeIntersection' => [
                'code' => '<?php
                    final class Card {
                        public int $expiryYear = 2030;
                    }

                    /** @param object{last4: string}&Card $card */
                    function test(object $card): void {
                        $card->expiryYear = "2031";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'shapeIntersectionMatchedByNeitherItsShapeNorItsClassIsInvalid' => [
                'code' => '<?php
                    class Card {
                        public string $brand = "visa";
                    }

                    /** @param object{brand: string, last4: string} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Card&object{brand: mixed} $card */
                    function test(object $card): void {
                        takesShape($card);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'objectCastIsNotAnArgumentOfAShapeWithAnotherPropertyType' => [
                'code' => '<?php
                    /** @param object{a: string} $shape */
                    function takesShape(object $shape): void {}

                    takesShape((object) ["a" => 1]);',
                'error_message' => 'InvalidArgument',
            ],
            'propertyOfAShapeIntersectionIsWidenedAgainOnAssignment' => [
                'code' => '<?php
                    /** @param object{a: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param object{a: int|null}&stdClass $card */
                    function test(object $card): void {
                        if ($card->a !== null) {
                            $card->a = null;
                            takesShape($card);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'propertyOfAShapeIntersectionIsWidenedAgainOnUnset' => [
                'code' => '<?php
                    /** @param object{a: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param stdClass&object{a: int|null} $card */
                    function test(object $card): void {
                        if ($card->a !== null) {
                            unset($card->a);
                            takesShape($card);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'issetOfAnOptionalPropertyOfAGenericShapeIntersectionKeepsItOptional' => [
                'code' => '<?php
                    /** @param object{a: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param ArrayObject<int, int>&object{a?: int} $items */
                    function test(object $items): void {
                        if (isset($items->a)) {
                            echo $items->a;
                        }
                        takesShape($items);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'valueOfAUnionOfTraversableShapeIntersectionsIsOfEither' => [
                'code' => '<?php
                    /**
                     * @param Traversable<int, int>&object{a: int} $ints
                     * @param Traversable<int, string>&object{a: int} $strings
                     */
                    function first(object $ints, object $strings): int {
                        foreach (rand(0, 1) ? $ints : $strings as $value) {
                            return $value;
                        }
                        return 0;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'issetOfAnOptionalPropertyOfATraversableShapeIntersectionKeepsItOptional' => [
                'code' => '<?php
                    /** @param object{a: int} $shape */
                    function takesShape(object $shape): void {}

                    /** @param Traversable<int, int>&object{a?: int} $items */
                    function test(object $items): void {
                        if (isset($items->a)) {
                            echo $items->a;
                        }
                        takesShape($items);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'shapeIntersectionOfStaticCombinedWithItsClassIsNotStatic' => [
                'code' => '<?php
                    /** @psalm-assert object{a: int} $x */
                    function assertA(object $x): void {}

                    class Card {
                        public function self(): static {
                            return $this;
                        }

                        public function pick(Card $card): static {
                            $self = $this->self();
                            assertA($self);
                            assertA($card);
                            return rand(0, 1) ? $self : $card;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'assertedShapeContradictingTheShapeOfAnIntersectionIsNever' => [
                'code' => '<?php
                    /** @psalm-assert object{a: string} $card */
                    function assertStringA(object $card): void {}

                    /** @return stdClass&object{a: int} */
                    function card(): object {
                        throw new RuntimeException();
                    }

                    $card = card();
                    assertStringA($card);',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'shapePropertyOfAFinalClassIsNotAssigned' => [
                'code' => '<?php
                    final class Card {}

                    /** @param Card&object{last4: int} $card */
                    function setLast4(object $card): void {
                        $card->last4 = 4242;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'pseudoPropertyOfAShapeIntersectionIsAssignedThroughItsClass' => [
                'code' => '<?php
                    /** @property-write int $count */
                    class Model {
                        public function __set(string $key, mixed $value): void {}
                    }

                    /** @param Model&object{name: string} $model */
                    function test(object $model): void {
                        $model->count = "many";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAnInterfaceGivenByAShapeIsNotAssigned' => [
                'code' => '<?php
                    interface Card {}

                    /** @param Card&object{last4: int} $card */
                    function setLast4(object $card): void {
                        $card->last4 = 4242;
                    }',
                'error_message' => 'NoInterfaceProperties',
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
