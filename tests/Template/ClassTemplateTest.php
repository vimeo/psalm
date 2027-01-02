<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class ClassTemplateTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testCircularClassConstantAsATemplateDefaultIsReportedWhereItIsDeclared(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T of string = self::A */
                final class C {
                    public const A = self::A;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            [
                ['InvalidDocblock', 2],
                ['CircularReference', 4],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testPossiblyNullReturnedForATemplateBoundedByObjectIsReportedLikeForAClass(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T of object */
                final class Registry {
                    /** @param array<string, T> $services */
                    public function __construct(private array $services) {}

                    /** @return T */
                    public function get(string $name) {
                        return $this->services[$name] ?? null;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            [
                ['NullableReturnStatement', 9],
                ['InvalidNullableReturnType', 7],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testImportAliasNamedLikeClassTemplateInDocblockMethodParamDefault(): void
    {
        Config::getInstance()->add_param_default_to_docblock_type = true;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Vendor {
                    class Defaults {
                        public const NONE = null;
                    }
                }

                namespace App\Ns {
                    use Vendor\Defaults as TValue;

                    /**
                     * @template TValue
                     * @method void label(string $label = TValue::NONE)
                     * @psalm-suppress ReservedWord
                     */
                    interface Box {}

                    /** @param Box<int> $box */
                    function f(Box $box): void {
                        $box->label(null);
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'immutableObjectKeepsTheLiteralTemplateArgumentAfterACallTakingAWiderOne' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @psalm-immutable
                     */
                    final class Container {
                        /** @param A $a */
                        public function __construct(public readonly mixed $a) {}
                    }

                    /** @param Container<mixed> $c */
                    function takesWide(Container $c): void {}

                    /** @param Container<true> $c */
                    function takesTrue(Container $c): void {}

                    /** @return Container<true> */
                    function makeTrue(): Container {
                        return new Container(true);
                    }

                    $a = new Container("foo");
                    takesWide($a);

                    $t = makeTrue();
                    takesWide($t);
                    takesTrue($t);',
                'assertions' => [
                    '$a===' => 'Container<\'foo\'>',
                    '$t===' => 'Container<true>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'covariantTemplateArgumentKeepsItsLiteralAfterACallTakingAWiderOne' => [
                'code' => '<?php
                    /** @template-covariant A */
                    final class Box {
                        /** @param A $a */
                        public function __construct(public readonly mixed $a) {}
                    }

                    /** @param Box<mixed> $b */
                    function takesWide(Box $b): void {}

                    $b = new Box("foo");
                    takesWide($b);',
                'assertions' => [
                    '$b===' => 'Box<\'foo\'>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'mutableObjectIsKnownByTheWiderTemplateArgumentAfterACallTakingIt' => [
                'code' => '<?php
                    /** @template A */
                    final class Box {
                        /** @param A $a */
                        public function __construct(public mixed $a) {}
                    }

                    /** @param Box<mixed> $b */
                    function takesWide(Box $b): void {
                        $b->a = 5;
                    }

                    $b = new Box("foo");
                    takesWide($b);
                    $value = $b->a;',
                'assertions' => [
                    '$value===' => '\'foo\'|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'argumentOfATemplateTypeKeepsItWhenGivenToAParameterOfItsGenericBound' => [
                'code' => '<?php
                    /** @template TItem */
                    final class Box {
                        /** @var list<TItem> */
                        public array $items = [];
                    }

                    /** @param Box<int> $box */
                    function countItems(Box $box): int {
                        return count($box->items);
                    }

                    /** @template T of Box<int> */
                    final class Applier {
                        /**
                         * @param T $box
                         * @return T
                         */
                        public function apply(Box $box): Box {
                            countItems($box);
                            return $box;
                        }
                    }',
            ],
            'classStringOfTheTemplateGivenToAnotherInstanceOfTheSameTypeArgument' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Factory {
                        /** @param class-string<T> $class */
                        public function __construct(private string $class) {}

                        /** @param class-string<T> $class */
                        public function setClass(string $class): void { $this->class = $class; }

                        /** @param Factory<T> $other */
                        public function copyInto(Factory $other): void {
                            $other->setClass($this->class);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundByAClassTemplateOfMixed' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $t */
                        public function __construct(public readonly mixed $t) {}

                        /**
                         * @param T $value
                         * @return ($value is scalar ? int : string)
                         */
                        public function measure($value): int|string {
                            return is_scalar($value) ? 1 : "x";
                        }

                        /**
                         * @template U of T
                         * @param U $value
                         * @return U
                         */
                        public function same($value) {
                            return $value;
                        }
                    }

                    /** @param Box<mixed> $box */
                    function foo(Box $box, stdClass $object): void {
                        $measure = $box->measure(1);
                        $other = $box->measure($object);
                        $same = $box->same(1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'resourceIsAValidTemplateDefaultOfAClass' => [
                'code' => '<?php
                    /** @template T = resource */
                    class A {}

                    final class B extends A {}

                    /** @template T = array<string, resource> */
                    final class C {}',
            ],
            'resourceIsAValidTemplateBoundOfAClassInterfaceAndTrait' => [
                'code' => '<?php
                    /** @template T of resource */
                    class A {}

                    final class B extends A {}

                    /** @template T of array<string, resource> */
                    interface I {}

                    final class C implements I {}

                    /** @template T of resource */
                    trait Tr {}

                    final class D {
                        use Tr;
                    }

                    /**
                     * @template T of array<TK, resource>
                     * @template TK of array-key
                     */
                    class E {}

                    final class F extends E {}',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'literalClassStringArgumentForTheClassStringOfATemplate' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Animal {}
                    final class Cat extends Animal {}

                    /**
                     * @template T of Animal
                     * @param class-string<T> $species
                     * @return T
                     */
                    function adopt(string $species): Animal {
                        return new $species();
                    }

                    $cat = adopt(Cat::class);',
                'assertions' => [
                    '$cat' => 'Cat',
                ],
            ],
            'classStringOfAFinalBoundAsTheDefaultOfATemplateClassString' => [
                'code' => '<?php
                    final class FinalAnimal {}

                    /** @template T of FinalAnimal */
                    class Shelter {
                        /** @var class-string<T> */
                        protected string $species = FinalAnimal::class;
                    }',
            ],
            'caseOfAnEnumBoundAsTheDefaultOfATemplateClassString' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                    }

                    /** @template T of Suit */
                    class Deck {
                        /** @var class-string<T> */
                        protected string $suit = Suit::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullCoalescingATemplatePropertyBoundedByANullableStringToAString' => [
                'code' => '<?php
                    /**
                     * @template-covariant T of non-empty-string|null
                     */
                    final class X implements Stringable
                    {
                        /**
                         * @param T $value
                         */
                        public function __construct(private ?string $value)
                        {
                        }

                        public function __toString(): string
                        {
                            return $this->value ?? \'\';
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullableArrayOfAnInterfaceTemplateBoundByTheClassTemplatePassedBackInALoop' => [
                'code' => '<?php
                    /**
                     * @template T1 of array|object
                     */
                    interface ExampleInterface
                    {
                        /**
                         * @param ?T1[] $args
                         * @return ?T1[]
                         */
                        public function run(?array $args): ?array;
                    }

                    /**
                     * @template T2 of array|object
                     */
                    final class Example
                    {
                        /**
                         * @param ExampleInterface<T2> $example
                         */
                        public function run(ExampleInterface $example): void
                        {
                            $arg = null;
                            do {
                                $arg = $example->run($arg);
                            } while ($arg !== null);
                        }
                    }',
            ],
            'classTemplateBoundNamingATemplateDeclaredAfterIt' => [
                'code' => '<?php
                    /** @template-covariant TValue */
                    interface Box {
                        /** @return TValue */
                        public function get();
                    }

                    /** @implements Box<int> */
                    final class IntBox implements Box {
                        public function get(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template TBox of Box<TValue>
                     * @template TValue
                     */
                    final class Holder {
                        /** @var TBox */
                        public Box $box;

                        /** @param TBox $box */
                        public function __construct(Box $box) {
                            $this->box = $box;
                        }

                        /** @return TValue */
                        public function value() {
                            return $this->box->get();
                        }
                    }

                    $value = (new Holder(new IntBox()))->value();',
                'assertions' => [
                    '$value===' => 'int',
                ],
            ],
            'classTemplateBoundNamingALaterTemplateWithABoundOfItsOwn' => [
                'code' => '<?php
                    /** @template-covariant TValue */
                    interface Box {
                        /** @return TValue */
                        public function get();
                    }

                    /**
                     * @template TBox of Box<TValue>
                     * @template TValue of int
                     */
                    final class FwdHolder {
                        /** @param TBox $box */
                        public function __construct(public Box $box) {}

                        public function v(): int {
                            return $this->box->get();
                        }
                    }

                    /**
                     * @template TValue of int
                     * @template TBox of Box<TValue>
                     */
                    final class DeclaredHolder {
                        /** @param TBox $box */
                        public function __construct(public Box $box) {}

                        public function v(): int {
                            return $this->box->get();
                        }
                    }

                    /**
                     * @template TA of Box<TB>
                     * @template TB of Box<TC>
                     * @template TC of int
                     */
                    final class ChainHolder {
                        /** @param TA $a */
                        public function __construct(public Box $a) {}

                        public function v(): int {
                            return $this->a->get()->get();
                        }
                    }

                    /**
                     * @template TA of Box<TB>
                     * @template TB of Box<TA>
                     */
                    final class CycleHolder {
                        /** @param TA $a */
                        public function __construct(public Box $a) {}

                        public function v(): void {
                            $this->a->get();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classTemplateBoundNamingATemplateDeclaredBeforeAndAfterIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(private mixed $v) {}

                        /** @return T */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }

                    /**
                     * @template TB of Box<TC>
                     * @template TC of int
                     * @template TD of Box<TB>
                     */
                    final class DepHolder {
                        /** @param TD $d */
                        public function __construct(public Box $d) {}

                        public function v(): int {
                            return $this->d->get()->get();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'classTemplateBoundNamingAnEarlierTemplateWithAForwardBound' => [
                'code' => '<?php
                    /** @template-covariant TValue */
                    interface Box {
                        /** @return TValue */
                        public function get();
                    }

                    /**
                     * @template TB of Box<TC>
                     * @template TC of int
                     * @template TD of Box<TB>
                     */
                    final class DepHolder {
                        /** @param TD $d */
                        public function __construct(public Box $d) {}

                        public function v(): int {
                            return $this->d->get()->get();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instanceofStaticKeepsTheTypeArgumentsOfAGenericObject' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box {
                        /** @param Box<int> $b */
                        public function fromStatic(Box $b): void {
                            if ($b instanceof static) {
                                /** @psalm-check-type-exact $b = Box<int>&static */;
                            } else {
                                /** @psalm-check-type-exact $b = Box<int> */;
                            }
                        }

                        /** @param Box<mixed> $b */
                        public function ofMixed(Box $b): void {
                            if ($b instanceof static) {
                                /** @psalm-check-type-exact $b = Box<mixed>&static */;
                            }
                        }
                    }',
            ],
            'staticWithTheTypeArgumentsOfATemplateReceiverIsTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Base {
                        /**
                         * @template NewK
                         * @template NewV
                         * @param NewK $k
                         * @param NewV $v
                         * @return static<NewK, NewV>
                         */
                        public function rebuild($k, $v) {
                            throw new Exception();
                        }

                        /** @return static<K, V> */
                        public function same() {
                            return $this;
                        }
                    }

                    /**
                     * @template C of Base<int, string>
                     * @param C $c
                     * @return C
                     */
                    function keepsTheTemplate(Base $c) {
                        return $c->same();
                    }

                    /**
                     * @template C of Base<int, string>
                     * @param C $c
                     * @return Base<string, float>
                     */
                    function rebuildsTheBound(Base $c): Base {
                        return $c->rebuild("x", 1.5);
                    }',
            ],
            'staticDeclaredByAParentOfTheBoundOfATemplateReceiverIsTheTemplate' => [
                'code' => '<?php
                    /** @property-read string|null $category */
                    class Bag {
                        public function __get(string $name): ?string {
                            return null;
                        }

                        public function with(): static {
                            return clone $this;
                        }
                    }

                    abstract class Base extends Bag {}

                    final class Concrete extends Base {}

                    /**
                     * @template T of Base
                     * @param T $obj
                     * @return T
                     */
                    function fill(Base $obj): Base {
                        $obj = $obj->with();
                        if ($obj->category !== null) {
                            return $obj->with();
                        }
                        return $obj;
                    }

                    $copy = fill(new Concrete());',
                'assertions' => [
                    '$copy===' => 'Concrete',
                ],
            ],
            'staticWithOtherTypeArgumentsOfATemplateReceiverKeepsTheIntersectionOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Base {
                        /**
                         * @template NewK
                         * @template NewV
                         * @param NewK $k
                         * @param NewV $v
                         * @return static<NewK, NewV>
                         */
                        public function rebuild($k, $v) {
                            throw new Exception();
                        }
                    }

                    interface Marker {}

                    function needsMarker(Marker $m): void {}

                    /**
                     * @template C of Base<int, string>&Marker
                     * @param C $c
                     */
                    function templated(Base $c): void {
                        needsMarker($c->rebuild("x", 1.5));
                    }',
            ],
            'staticWithOtherTypeArgumentsOfAnIntersectionReceiverKeepsTheIntersection' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Base {
                        /**
                         * @template NewK
                         * @template NewV
                         * @param NewK $k
                         * @param NewV $v
                         * @return static<NewK, NewV>
                         */
                        public function rebuild($k, $v) {
                            throw new Exception();
                        }
                    }

                    interface Marker {}

                    function needsMarker(Marker $m): void {}

                    /**
                     * @param Base<int, string>&Marker $c
                     */
                    function concrete(Base $c): void {
                        needsMarker($c->rebuild("x", 1.5));
                    }',
            ],
            'staticWithOtherTypeArgumentsOfATemplateReceiverTrimsThePurityArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-purity-template P
                     */
                    abstract class XIt {
                        /**
                         * @template U
                         * @param U $u
                         * @return static[P]<U>
                         * @psalm-purity-from-template P
                         * @psalm-mutation-free
                         */
                        public function with($u): static {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T
                     * @extends XIt[pure]<T>
                     */
                    final class XItOnArray extends XIt {}

                    /**
                     * @template C of XItOnArray<int>
                     * @param C $c
                     * @return XItOnArray<"s">
                     */
                    function templated(XItOnArray $c): XItOnArray {
                        $r = $c->with("s");
                        /** @psalm-check-type-exact $r = XItOnArray<"s"> */
                        return $r;
                    }',
            ],
            'listParamInheritedFromATemplatedParentAcceptsAList' => [
                'code' => '<?php
                    /** @template T */
                    abstract class P {
                        /** @param list<string> $x */
                        abstract public function f(array $x): void;

                        /** @param non-empty-list<string> $x */
                        abstract public function g(array $x): void;
                    }

                    /** @extends P<string> */
                    final class C extends P {
                        /** @inheritDoc */
                        public function f(array $x): void {}

                        /** @inheritDoc */
                        public function g(array $x): void {}
                    }

                    $c = new C();
                    $c->f(["a", "b"]);
                    $c->g(["a", "b"]);',
            ],
            'sameTypeFromTwoConstructionsOfAGenericClassIsOneType' => [
                'code' => '<?php
                    class obj {}

                    /** @template TValue */
                    class PagerOnQuery {
                        /** @param ArrayObject<array-key, TValue> $source */
                        public function __construct(protected ArrayObject $source) {
                        }
                    }

                    if (random_int(0, 1)) {
                        $items = new ArrayObject([0 => new obj]);
                    } else {
                        $items = new ArrayObject(["test" => new obj]);
                    }

                    $pager = new PagerOnQuery($items);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureOfAMethodOfAGenericObject' => [
                'code' => '<?php
                    /**
                     * @template S
                     * @template A
                     */
                    final class Iso
                    {
                        /** @var callable(S): A */
                        private $to;

                        /** @param callable(S): A $to */
                        public function __construct(callable $to)
                        {
                            $this->to = $to;
                        }

                        /**
                         * @param S $s
                         * @return A
                         */
                        public function to($s)
                        {
                            return ($this->to)($s);
                        }
                    }

                    /** @var Iso<int, string> $iso */
                    $iso = new Iso(fn(int $i): string => (string) $i);
                    $first_class = $iso->to(...);
                    $from_callable = Closure::fromCallable([$iso, "to"]);
                    $first_class_result = $first_class(1);
                    $from_callable_result = $from_callable(1);',
                'assertions' => [
                    '$first_class' => 'Closure[impure](int):string',
                    '$from_callable' => 'Closure[impure](int):string',
                    '$first_class_result' => 'string',
                    '$from_callable_result' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureOfAMethodOfAnObjectThatIsNotGeneric' => [
                'code' => '<?php
                    final class Plain
                    {
                        public function to(int $s): string
                        {
                            return (string) $s;
                        }
                    }

                    $plain = new Plain();
                    $first_class = $plain->to(...);
                    $from_callable = Closure::fromCallable([$plain, "to"]);',
                'assertions' => [
                    '$first_class' => 'Closure[impure](int):string',
                    '$from_callable' => 'Closure[impure](int):string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'iteratorWrappersTakeTheKeyAndTheValueTypeOnly' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @implements IteratorAggregate<array-key, T>
                     */
                    final class Cached implements IteratorAggregate
                    {
                        /** @var CachingIterator<array-key, T> */
                        private CachingIterator $caching;

                        /** @var LimitIterator<array-key, T> */
                        private LimitIterator $limited;

                        /** @var NoRewindIterator<array-key, T> */
                        private NoRewindIterator $noRewind;

                        /** @param Iterator<array-key, T> $iterator */
                        public function __construct(Iterator $iterator)
                        {
                            $this->caching = new CachingIterator($iterator);
                            $this->limited = new LimitIterator($iterator, 0, 1);
                            $this->noRewind = new NoRewindIterator($iterator);
                        }

                        public function getIterator(): Iterator
                        {
                            return $this->caching;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'recursiveFilterIteratorChildrenAreAFilter' => [
                'code' => '<?php
                    class RegexFilter extends RecursiveFilterIterator
                    {
                        public function __construct(RecursiveIterator $iterator, protected string $regex = "")
                        {
                            parent::__construct($iterator);
                        }

                        public function accept(): bool
                        {
                            return true;
                        }

                        public function getChildren(): ?RecursiveFilterIterator
                        {
                            $children = parent::getChildren();
                            if ($children instanceof self && $children->regex === "") {
                                $children->regex = $this->regex;
                            }
                            return $children;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'recursiveIteratorWrapperChildrenWrapTheChildrenOfTheInnerIterator' => [
                'code' => '<?php
                    /** @var RecursiveArrayIterator<int, string> */
                    $inner = new RecursiveArrayIterator([]);
                    $cachingChildren = (new RecursiveCachingIterator($inner))->getChildren();
                    $callbackChildren = (new RecursiveCallbackFilterIterator(
                        $inner,
                        fn(string $_value, int $_key, RecursiveArrayIterator $_iterator): bool => true,
                    ))->getChildren();',
                'assertions' => [
                    '$cachingChildren' => 'RecursiveCachingIterator[write-this-props|write-props]<int, string, Iterator<int, string>>',
                    '$callbackChildren' => 'RecursiveCallbackFilterIterator[write-this-props|write-props]<int, string, RecursiveIterator<int, string>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeArgumentOfAnotherInstanceWithTheClassOwnTemplateIsReplacedOnce' => [
                'code' => '<?php
                    /** @template T */
                    final class AL {
                        /** @param T $value */
                        public function add(mixed $value): void {}

                        /**
                         * @param T $mine
                         * @param AL<list<T>> $o
                         */
                        public function nested(mixed $mine, AL $o): void {
                            $o->add([$mine]);
                        }

                        /** @param AL<AL<T>> $o */
                        public function wrapped(AL $o): void {
                            $o->add($this);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'receiverOfTheClassWithTheClassOwnTemplateAsATypeArgumentKeepsItInTheCallable' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    abstract class Collection {
                        /** @return static<int, TKey> */
                        abstract public function keys(): static;

                        /**
                         * @param TValue|callable(TValue, TKey): bool $value
                         * @return TKey|false
                         */
                        abstract public function search(mixed $value): mixed;

                        /** @param TKey $key */
                        public function before(mixed $key): void {
                            $this->keys()->search($key);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'receiverOfTheClassWithTheClassOwnTemplateAsATypeArgumentKeepsItForAMethodWithItsOwnTemplates' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    abstract class Coll {
                        /** @return static<int, TKey> */
                        abstract public function keys(): static;

                        /**
                         * @template U
                         * @param TValue $v
                         * @param U $u
                         */
                        public function put2(mixed $v, mixed $u): void {}

                        /** @param TKey $k */
                        public function p(mixed $k): void {
                            $this->keys()->put2($k, 1);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'receiverOfTheClassWithTheClassOwnTemplateAsATypeArgumentKeepsItInAClosureParam' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    abstract class Coll {
                        /** @return static<int, TKey> */
                        abstract public function keys(): static;

                        /** @return static<TKey, list<TValue>> */
                        abstract public function lists(): static;

                        /** @return static<int, Coll<TKey, TValue>> */
                        abstract public function nested(): static;

                        /**
                         * @template TNew
                         * @param callable(TValue, TKey): TNew $c
                         * @return static<TKey, TNew>
                         */
                        abstract public function map(callable $c): static;

                        /**
                         * @template T
                         * @template TArr of list<T>
                         * @param T $t
                         * @param callable(TArr, TValue): void $c
                         */
                        abstract public function withList(mixed $t, callable $c): void;

                        /**
                         * @template T1
                         * @template T2 of T1
                         * @param T1 $t
                         * @param callable(T2, TValue): void $c
                         */
                        abstract public function chain(mixed $t, callable $c): void;

                        public function test(): void {
                            $this->keys()->map(function ($key) {
                                /** @psalm-check-type-exact $key = TKey */
                                return $key;
                            });

                            $this->lists()->map(function ($list) {
                                /** @psalm-check-type-exact $list = list<TValue> */
                                return $list;
                            });

                            $this->nested()->map(function ($coll) {
                                /** @psalm-check-type-exact $coll = Coll<TKey, TValue> */
                                return $coll;
                            });

                            $this->keys()->withList(1, function ($list, $key): void {
                                /** @psalm-check-type-exact $list = list<1> */
                                /** @psalm-check-type-exact $key = TKey */
                            });

                            $this->keys()->chain(1, function ($one, $key): void {
                                /** @psalm-check-type-exact $key = TKey */
                            });
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureReturningTheCallerOwnTemplateKeepsItOnAnotherInstanceOfTheClass' => [
                'code' => '<?php
                    /**
                     * @template A
                     */
                    final class Monad {
                        /** @param A $value */
                        public function __construct(private mixed $value) {}

                        /**
                         * @template B
                         * @param callable(A): Monad<B> $f
                         * @return Monad<B>
                         */
                        public function chain(callable $f): Monad {
                            return $f($this->value);
                        }

                        /**
                         * @template B
                         * @param callable(A): Monad<B> $f
                         * @return Monad<A>
                         */
                        public function chainFirst(callable $f): Monad {
                            return $this->chain($f)->chain(fn () => $this);
                        }

                        /**
                         * @template B
                         * @param callable(A): Monad<B> $f
                         * @return (B is never ? never : Monad<B>)
                         */
                        public function chainOrNever(callable $f): Monad {
                            return $f($this->value);
                        }

                        /** @param Monad<int> $ints */
                        public function onInts(Monad $ints): void {
                            $kept = $ints->chain(fn () => $this);
                            /** @psalm-check-type-exact $kept = Monad<A> */
                            $keptByABranch = $ints->chainOrNever(fn () => $this);
                            /** @psalm-check-type-exact $keptByABranch = Monad<A> */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateBoundedByAClassTemplateTakesTheReceiverBindings' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    abstract class Coll {
                        /** @return static<int, TKey> */
                        abstract public function keys(): static;

                        /**
                         * @template TA of array<TKey, TValue>
                         * @param callable(key-of<TA>, value-of<TA>): void $c
                         */
                        abstract public function kv(callable $c): void;

                        /**
                         * @template TNew of TValue
                         * @param callable(TNew): void $c
                         */
                        abstract public function narrow(callable $c): void;

                        public function test(): void {
                            $this->keys()->narrow(function ($key): void {
                                /** @psalm-check-type-exact $key = TKey */
                            });
                        }
                    }

                    /** @param Coll<string, Exception> $c */
                    function test(Coll $c): void {
                        $c->kv(function (string $key, Exception $value): void {});
                        $c->kv(function ($key, $value): void {
                            /** @psalm-check-type-exact $key = string */
                            /** @psalm-check-type-exact $value = Exception */
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureParamOfAnInheritedMethodWithAParamConditionalTakesTheReceiverBindings' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template-covariant TValue
                     */
                    interface Enumerable {
                        /**
                         * @template TGroupKey of array-key
                         * @param (callable(TValue, TKey): TGroupKey)|string $groupBy
                         * @return static<($groupBy is string ? array-key : TGroupKey), static<TKey, TValue>>
                         */
                        public function groupBy($groupBy);
                    }

                    /**
                     * @template TKey of array-key
                     * @template-covariant TValue
                     * @implements Enumerable<TKey, TValue>
                     */
                    abstract class Coll implements Enumerable {
                        /** {@inheritDoc} */
                        #[Override]
                        abstract public function groupBy($groupBy);
                    }

                    final class Model {}

                    /** @param Coll<int, Model> $models */
                    function test(Coll $models): void {
                        $models->groupBy(function ($model): string {
                            /** @psalm-check-type-exact $model = Model */
                            return "";
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'newOfTheClassItselfInsideItsMethodAcceptsAnotherTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class ArrayList {
                        /** @var array<array-key, T> */
                        private array $list = [];

                        /** @param T $value */
                        public function add(mixed $value): void
                        {
                            $this->list[] = $value;
                        }

                        /**
                         * @template TOut
                         * @param callable(T): TOut $callback
                         * @return ArrayList<TOut>
                         */
                        public function map(callable $callback): ArrayList
                        {
                            $arr = new ArrayList();

                            foreach ($this->list as $value) {
                                $arr->add($callback($value));
                            }

                            return $arr;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'anotherInstanceOfTheClassWithAKnownTypeInsideItsMethod' => [
                'code' => '<?php
                    /** @template T */
                    class ArrayList {
                        /** @param T $value */
                        public function add(mixed $value): void {}

                        /** @param ArrayList<int> $ints */
                        public function ints(ArrayList $ints): void
                        {
                            $ints->add(5);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticReturnKeepsTheTypeArgumentsOfTheCalledClass' => [
                'code' => '<?php
                    /** @template T of object */
                    class Coll {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        public function copy(): static {
                            return clone $this;
                        }
                    }

                    /** @extends Coll<stdClass> */
                    final class StdColl extends Coll {}

                    /** @return Coll<stdClass> */
                    function getColl(): Coll {
                        return new Coll([]);
                    }

                    $copy = getColl()->copy();
                    $std_copy = (new StdColl([]))->copy();',
                'assertions' => [
                    '$copy===' => 'Coll<stdClass>',
                    '$std_copy===' => 'StdColl',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateIntersection' => [
                'code' => '<?php
                    interface EntityInterface
                    {
                        public function getId(): string;
                    }

                    /**
                     * @phpstan-template T of EntityInterface
                     */
                    interface RepositoryInterface
                    {
                        /**
                         * @return T|null
                         */
                    public function byId(string $id);
                    }

                    final class Foo implements EntityInterface
                    {
                        public function getId(): string
                        {
                            return "42";
                        }
                    }

                    /**
                     * @phpstan-implements RepositoryInterface<Foo>
                     */
                    final class FooRepository implements RepositoryInterface
                    {
                        /**
                         * @var Foo[]
                         */
                        public array $elements = [];

                        public function byId(string $id): ?Foo
                        {
                            return $this->elements[$id] ?? null;
                        }
                    }
                ',
            ],
            'psalmExtendsImplementsAndUseWinOverPhpstanOnes' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base
                    {
                        /** @return T */
                        abstract public function fromClass();
                    }

                    /** @template T */
                    interface Contract
                    {
                        /** @return T */
                        public function fromInterface();
                    }

                    /** @template T */
                    trait Helper
                    {
                        /** @return T */
                        abstract public function fromTrait();
                    }

                    /**
                     * @psalm-extends Base<int>
                     * @phpstan-extends Base<string>
                     * @psalm-implements Contract<int>
                     * @phpstan-implements Contract<string>
                     */
                    abstract class Child extends Base implements Contract
                    {
                        /**
                         * @psalm-use Helper<int>
                         * @phpstan-use Helper<string>
                         */
                        use Helper;
                    }

                    function test(Child $child): void
                    {
                        $from_class = $child->fromClass();
                        $from_interface = $child->fromInterface();
                        $from_trait = $child->fromTrait();
                        /** @psalm-check-type-exact $from_class = int */
                        /** @psalm-check-type-exact $from_interface = int */
                        /** @psalm-check-type-exact $from_trait = int */
                        echo $from_class + $from_interface + $from_trait;
                    }
                ',
            ],
            'cachingIterator' => [
                'code' => '<?php

                    $input = range("a", "z");

                    $arrayIterator = new ArrayIterator($input);
                    $decoratorIterator = new CachingIterator($arrayIterator);
                    $next = $decoratorIterator->hasNext();
                    $key = $decoratorIterator->key();
                    $value = $decoratorIterator->current();
                ',
                'assertions' => [
                    '$key' => 'int<0, max>|null',
                    '$value' => 'null|string',
                    '$next' => 'bool',
                ],
            ],
            'infiniteIterator' => [
                'code' => '<?php

                    $input = range("a", "z");

                    $arrayIterator = new ArrayIterator($input);
                    $decoratorIterator = new InfiniteIterator($arrayIterator);
                    $key = $decoratorIterator->key();
                    $value = $decoratorIterator->current();
                ',
                'assertions' => [
                    '$key' => 'int<0, max>|null',
                    '$value' => 'null|string',
                ],
            ],
            'limitIterator' => [
                'code' => '<?php

                    $input = range("a", "z");

                    $arrayIterator = new ArrayIterator($input);
                    $decoratorIterator = new LimitIterator($arrayIterator, 1, 1);
                    $key = $decoratorIterator->key();
                    $value = $decoratorIterator->current();
                ',
                'assertions' => [
                    '$key' => 'int<0, max>|null',
                    '$value' => 'null|string',
                ],
            ],
            'callbackFilterIterator' => [
                'code' => '<?php

                    $input = range("a", "z");

                    $arrayIterator = new ArrayIterator($input);
                    $decoratorIterator = new CallbackFilterIterator(
                        $arrayIterator,
                        static function (string $value): bool {return "a" === $value;}
                    );
                    $key = $decoratorIterator->key();
                    $value = $decoratorIterator->current();
                ',
                'assertions' => [
                    '$key' => 'int<0, max>|null',
                    '$value' => 'null|string',
                ],
            ],
            'noRewindIterator' => [
                'code' => '<?php

                    $input = range("a", "z");

                    $arrayIterator = new ArrayIterator($input);
                    $decoratorIterator = new NoRewindIterator($arrayIterator);
                    $key = $decoratorIterator->key();
                    $value = $decoratorIterator->current();
                ',
                'assertions' => [
                    '$key' => 'int<0, max>|null',
                    '$value' => 'null|string',
                ],
            ],
            'classTemplate' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}
                    class D {}

                    /**
                     * @template T as object
                     */
                    class Foo {
                        /** @var T::class */
                        public $T;

                        /**
                         * @param class-string<T> $T
                         */
                        public function __construct(string $T) {
                            $this->T = $T;
                        }

                        /**
                         * @return T
                         * @psalm-suppress MixedMethodCall
                         */
                        public function bar() {
                            $t = $this->T;
                            return new $t();
                        }
                    }

                    $at = "A";

                    /**
                     * @var Foo<A>
                     * @psalm-suppress ArgumentTypeCoercion
                     */
                    $afoo = new Foo($at);
                    $afoo_bar = $afoo->bar();

                    $bfoo = new Foo(B::class);
                    $bfoo_bar = $bfoo->bar();

                    // this shouldn’t cause a problem as it’s a docbblock type
                    if (!($bfoo_bar instanceof B)) {}

                    $c = C::class;
                    $cfoo = new Foo($c);
                    $cfoo_bar = $cfoo->bar();',
                'assertions' => [
                    '$afoo' => 'Foo<A>',
                    '$afoo_bar' => 'A',

                    '$bfoo' => 'Foo<B>',
                    '$bfoo_bar' => 'B',

                    '$cfoo' => 'Foo<C>',
                    '$cfoo_bar' => 'C',
                ],
                'ignored_issues' => [
                    'MixedReturnStatement',
                    'LessSpecificReturnStatement',
                    'DocblockTypeContradiction',
                ],
            ],
            'classTemplateSelf' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    class Foo {
                        /** @var class-string<T> */
                        public $T;

                        /**
                         * @param class-string<T> $T
                         */
                        public function __construct(string $T) {
                            $this->T = $T;
                        }

                        /**
                         * @return T
                         * @psalm-suppress MixedMethodCall
                         */
                        public function bar() {
                            $t = $this->T;
                            return new $t();
                        }
                    }

                    class E {
                        /**
                         * @return Foo<self>
                         */
                        public static function getFoo() {
                            return new Foo(__CLASS__);
                        }

                        /**
                         * @return Foo<self>
                         */
                        public static function getFoo2() {
                            return new Foo(self::class);
                        }

                        /**
                         * @return Foo<static>
                         */
                        public static function getFoo3() {
                            return new Foo(static::class);
                        }
                    }

                    class G extends E {}

                    $efoo = E::getFoo();
                    $efoo2 = E::getFoo2();
                    $efoo3 = E::getFoo3();

                    $gfoo = G::getFoo();
                    $gfoo2 = G::getFoo2();
                    $gfoo3 = G::getFoo3();',
                'assertions' => [
                    '$efoo' => 'Foo<E>',
                    '$efoo2' => 'Foo<E>',
                    '$efoo3' => 'Foo<E>',
                    '$gfoo' => 'Foo<E>',
                    '$gfoo2' => 'Foo<E>',
                    '$gfoo3' => 'Foo<G>',
                ],
                'ignored_issues' => [
                    'LessSpecificReturnStatement',
                    'RedundantConditionGivenDocblockType',
                ],
            ],
            'classTemplateExternalClasses' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    class Foo {
                        /** @var T::class */
                        public $T;

                        /**
                         * @param class-string<T> $T
                         */
                        public function __construct(string $T) {
                            $this->T = $T;
                        }

                        /**
                         * @return T
                         * @psalm-suppress MixedMethodCall
                         */
                        public function bar() {
                            $t = $this->T;
                            return new $t();
                        }
                    }

                    $efoo = new Foo(\Exception::class);
                    $efoo_bar = $efoo->bar();

                    $ffoo = new Foo(\LogicException::class);
                    $ffoo_bar = $ffoo->bar();',
                'assertions' => [
                    '$efoo' => 'Foo<Exception>',
                    '$efoo_bar' => 'Exception',

                    '$ffoo' => 'Foo<LogicException>',
                    '$ffoo_bar' => 'LogicException',
                ],
                'ignored_issues' => ['LessSpecificReturnStatement'],
            ],
            'classTemplateContainerSimpleCall' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T
                     */
                    class Foo {
                        /** @var T */
                        public $obj;

                        /**
                         * @param T $obj
                         */
                        public function __construct($obj) {
                            $this->obj = $obj;
                        }

                        /**
                         * @return T
                         */
                        public function bar() {
                            return $this->obj;
                        }
                    }

                    $afoo = new Foo(new A());
                    $afoo_bar = $afoo->bar();',
                'assertions' => [
                    '$afoo' => 'Foo<A>',
                    '$afoo_bar' => 'A',
                ],
            ],
            'classTemplateContainerThisCall' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Foo {
                        /** @var T */
                        public $obj;

                        /**
                         * @param T $obj
                         */
                        public function __construct($obj) {
                            $this->obj = $obj;
                        }

                        /**
                         * @return T
                         */
                        public function bar() {
                            return $this->obj;
                        }

                        /**
                         * @return T
                         */
                        public function bat() {
                            return $this->bar();
                        }

                        public function __toString(): string {
                            return "hello " . $this->obj;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedOperand'],
            ],
            'validPsalmTemplatedClassType' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @psalm-template T
                     */
                    class Foo {
                        /**
                         * @param T $x
                         */
                        public function bar($x): void { }
                    }

                    $afoo = new Foo();
                    $afoo->bar(new A());',
            ],
            'intersectionTemplatedTypes' => [
                'code' => '<?php
                    namespace NS;
                    use Countable;

                    /** @template T */
                    class Collection
                    {
                        /** @psalm-var iterable<T> */
                        private $data;

                        /** @psalm-param iterable<T> $data */
                        public function __construct(iterable $data) {
                            $this->data = $data;
                        }
                    }

                    class Item {}
                    /** @psalm-param Collection<Item> $c */
                    function takesCollectionOfItems(Collection $c): void {}

                    /** @psalm-var iterable<Item> $data2 */
                    $data2 = [];
                    takesCollectionOfItems(new Collection($data2));

                    /** @psalm-var iterable<Item>&Countable $data */
                    $data = [];
                    takesCollectionOfItems(new Collection($data));',
            ],
            'repeatedCall' => [
                'code' => '<?php
                    namespace NS;

                    use Closure;

                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class ArrayCollection {
                        /** @var array<TKey,TValue> */
                        private $data;

                        /** @param array<TKey,TValue> $data */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @template T
                         * @param Closure(TValue):T $func
                         * @return ArrayCollection<TKey,T>
                         */
                        public function map(Closure $func) {
                            return new static(array_map($func, $this->data));
                        }
                    }

                    class Item {}
                    /**
                     * @param ArrayCollection<array-key,Item> $i
                     */
                    function takesCollectionOfItems(ArrayCollection $i): void {}

                    $c = new ArrayCollection([ new Item ]);
                    takesCollectionOfItems($c);
                    takesCollectionOfItems($c->map(function(Item $i): Item { return $i;}));
                    takesCollectionOfItems($c->map(function(Item $i): Item { return $i;}));',
            ],
            'noRepeatedTypeException' => [
                'code' => '<?php
                    /** @template T as object */
                    class Foo
                    {
                        /**
                         * @psalm-var class-string<T>
                         */
                        private $type;

                        /** @var array<T> */
                        private $items;

                        /**
                         * @param class-string<T> $type
                         */
                        public function __construct(string $type)
                        {
                            if (!in_array($type, [A::class, B::class], true)) {
                                throw new \InvalidArgumentException;
                            }

                            $this->type = $type;
                            $this->items = [];
                        }

                        /** @param T $item */
                        public function add($item): void
                        {
                            $this->items[] = $item;
                        }
                    }

                    class FooFacade
                    {
                        /**
                         * @template T as object
                         * @param  T $item
                         */
                        public function add(object $item): void
                        {
                            $foo = $this->ensureFoo([$item]);
                            $foo->add($item);
                        }

                        /**
                         * @template T as object
                         * @param  array<mixed,T> $items
                         * @return Foo<T>
                         */
                        private function ensureFoo(array $items): Foo
                        {
                            /** @var class-string<T> */
                            $type = $items[0] instanceof A ? A::class : B::class;
                            return new Foo($type);
                        }
                    }

                    class A {}
                    class B {}',
            ],
            'collectionOfClosure' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    class Collection {
                        /**
                         * @param Closure(TValue):bool $p
                         * @return Collection<TKey,TValue>
                         */
                        public function filter(Closure $p) {
                            return $this;
                        }
                    }
                    class I {}

                    /** @var Collection<mixed,Collection<mixed,I>> $c */
                    $c = new Collection;

                    $c->filter(
                        /** @param Collection<mixed,I> $elt */
                        function(Collection $elt): bool { return (bool) rand(0,1); }
                    );

                    $c->filter(
                        /** @param Collection<mixed,I> $elt */
                        function(Collection $elt): bool { return true; }
                    );',
            ],
            'templatedInterfaceIteration' => [
                'code' => '<?php
                    namespace NS;

                    /**
                     * @template TKey
                     * @template TValue
                     *
                     * @extends \IteratorAggregate<TKey, TValue>
                     */
                    interface ICollection extends \IteratorAggregate {
                        /** @return \Traversable<TKey,TValue> */
                        public function getIterator();
                    }

                    /**
                     * @template TKey as array-key
                     * @template TValue
                     *
                     * @implements ICollection<TKey, TValue>
                     */
                    class Collection implements ICollection {
                        /** @var array<TKey, TValue> */
                        private $data;
                        /**
                         * @param array<TKey, TValue> $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }
                        /**
                         * @return \Traversable<TKey, TValue>
                         */
                        public function getIterator(): \Traversable {
                            return new \ArrayIterator($this->data);
                        }
                    }

                    $c = new Collection(["a" => 1]);

                    foreach ($c as $k => $v) { atan($v); strlen($k); }',
            ],
            'allowTemplatedIntersectionToExtend' => [
                'code' => '<?php
                    interface Foo {}

                    interface AlmostFoo {
                        /**
                         * @return Foo
                         */
                        public function makeFoo();
                    }

                    /**
                     * @template T
                     */
                    final class AlmostFooMap implements AlmostFoo {
                        /** @var T&Foo */
                        private $bar;

                        /**
                         * @param T&Foo $bar
                         */
                        public function __construct(Foo $bar)
                        {
                            $this->bar = $bar;
                        }

                        /**
                         * @return T&Foo
                         */
                        public function makeFoo()
                        {
                            return $this->bar;
                        }
                    }',
            ],
            'restrictTemplateInputWithTClassGoodInput' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T as object */
                    class Foo
                    {
                        /**
                         * @psalm-var T::class
                         */
                        private $type;

                        /** @var array<T> */
                        private $items;

                        /**
                         * @param T::class $type
                         */
                        public function __construct(string $type)
                        {
                            if (!in_array($type, [A::class, B::class], true)) {
                                throw new \InvalidArgumentException;
                            }
                            $this->type = $type;
                            $this->items = [];
                        }

                        /** @param T $item */
                        public function add($item): void
                        {
                            $this->items[] = $item;
                        }
                    }

                    class A {}
                    class B {}

                    $foo = new Foo(A::class);
                    $foo->add(new A);',
            ],
            'classTemplateFunctionImplementsInterface' => [
                'code' => '<?php
                    namespace A\B;

                    interface Foo {}

                    interface IFooGetter {
                        /**
                         * @return Foo
                         */
                        public function getFoo();
                    }

                    /**
                     * @template T as Foo
                     */
                    class FooGetter implements IFooGetter {
                        /** @var T */
                        private $t;

                        /**
                         * @param T $t
                         */
                        public function __construct(Foo $t)
                        {
                            $this->t = $t;
                        }

                        /**
                         * @return T
                         */
                        public function getFoo()
                        {
                            return $this->t;
                        }
                    }

                    function passFoo(Foo $f) : Foo {
                        return (new FooGetter($f))->getFoo();
                    }',
            ],
            'getPropertyOnClass' => [
                'code' => '<?php
                    class Foo {
                        /** @var int */
                        public $id = 0;
                    }

                    /**
                     * @template T as Foo
                     */
                    class Collection {
                        /**
                         * @var class-string<T>
                         */
                        private $type;

                        /**
                         * @param class-string<T> $type
                         */
                        public function __construct(string $type) {
                            $this->type = $type;
                        }

                        /**
                         * @return class-string<T>
                         */
                        public function getType()
                        {
                           return $this->type;
                        }

                        /**
                         * @param T $object
                         */
                        public function bar(Foo $object) : void
                        {
                            if ($this->getType() !== get_class($object)) {
                                return;
                            }

                            echo $object->id;
                        }
                    }

                    class FooChild extends Foo {}

                    /** @param Collection<Foo> $c */
                    function handleCollectionOfFoo(Collection $c) : void {
                        if ($c->getType() === FooChild::class) {}
                    }',
            ],
            'closurePropertyOfAGenericObjectIsLocalizedAfterACallWritingIt' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var Closure(T): void */
                        public Closure $cb;

                        /** @param T $v */
                        public function __construct(object $v) {
                            $this->cb = function (object $_x): void {};
                        }

                        /** @param Closure(T): void $cb */
                        public function setCb(Closure $cb): void {
                            $this->cb = $cb;
                        }
                    }

                    /** @param Box<DateTime> $b */
                    function check(Box $b): void {
                        $b->setCb(function (object $x): void {});
                        $r = $b->cb;
                        /** @psalm-check-type-exact $r = Closure[impure](DateTime):void */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getMagicPropertyOnClass' => [
                'code' => '<?php
                   class A {}

                   /**
                    * @template T as A
                    * @property ?T $x
                    */
                   class B {
                       /** @var ?T */
                       public $y;

                       public function __get() {}
                   }

                   $b = new B();
                   $b_x = $b->x;
                   $b_y = $b->y;
                ',
                'assertions' => [
                    '$b_x' => 'A|null',
                    '$b_y' => 'A|null',
                ],
            ],
            'getMagicPropertyOnThis' => [
                'code' => '<?php
                   abstract class A {}

                   class X extends A {}

                   /**
                    * @template T as A
                    * @property ?T $x
                    */
                   class B {
                       /** @var ?T */
                       public $y;

                       public function __get() {}

                       public function test(): void {
                           if ($this->x instanceof X) {}
                           if ($this->y instanceof X) {}
                       }
                   }
                ',
            ],
            'getEquateClass' => [
                'code' => '<?php
                    class Foo {
                        /** @var int */
                        public $id = 0;
                    }

                    /**
                     * @template T as Foo
                     */
                    class Container {
                        /**
                         * @var T
                         */
                        private $obj;

                        /**
                         * @param T $obj
                         */
                        public function __construct(Foo $obj) {
                            $this->obj = $obj;
                        }

                        /**
                         * @param T $object
                         */
                        public function bar(Foo $object) : void
                        {
                            if ($this->obj === $object) {}
                        }
                    }',
            ],
            'allowComparisonGetTypeResult' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template T as Foo
                     */
                    class Collection {
                        /**
                         * @var class-string<T>
                         */
                        private $type;

                        /**
                         * @param class-string<T> $type
                         */
                        public function __construct(string $type) {
                            $this->type = $type;
                        }

                        /**
                         * @return class-string<T>|null
                         */
                        public function getType()
                        {
                           return $this->type;
                        }
                    }

                    function foo(Collection $c) : void {
                        $val = $c->getType();
                        if (!$val) {}
                        if ($val) {}
                    }',
            ],
            'mixedTemplatedParamOutWithNoExtendedTemplate' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     */
                    class ValueContainer
                    {
                        /**
                         * @var TValue
                         */
                        private $v;
                        /**
                         * @param TValue $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }
                        /**
                         * @return TValue
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @psalm-suppress MissingTemplateParam
                     * @template TKey
                     * @template TValue
                     */
                    class KeyValueContainer extends ValueContainer
                    {
                        /**
                         * @var TKey
                         */
                        private $k;
                        /**
                         * @param TKey $k
                         * @param TValue $v
                         */
                        public function __construct($k, $v)
                        {
                            $this->k = $k;
                            parent::__construct($v);
                        }
                        /**
                         * @return TKey
                         */
                        public function getKey()
                        {
                            return $this->k;
                        }
                    }
                    $a = new KeyValueContainer("hello", 15);
                    $b = $a->getValue();',
                'assertions' => [
                    '$a' => 'KeyValueContainer<string, int>',
                    '$b' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mixedTemplatedParamOutDifferentParamName' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     */
                    class ValueContainer
                    {
                        /**
                         * @var TValue
                         */
                        private $v;
                        /**
                         * @param TValue $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }
                        /**
                         * @return TValue
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @template TKey
                     * @template Tv
                     *
                     * @psalm-suppress MissingTemplateParam
                     */
                    class KeyValueContainer extends ValueContainer
                    {
                        /**
                         * @var TKey
                         */
                        private $k;
                        /**
                         * @param TKey $k
                         * @param Tv $v
                         */
                        public function __construct($k, $v)
                        {
                            $this->k = $k;
                            parent::__construct($v);
                        }
                        /**
                         * @return TKey
                         */
                        public function getKey()
                        {
                            return $this->k;
                        }
                    }
                    $a = new KeyValueContainer("hello", 15);
                    $b = $a->getValue();',
                'assertions' => [
                    '$a' => 'KeyValueContainer<string, int>',
                    '$b' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'doesntExtendTemplateAndDoesNotOverride' => [
                'code' => '<?php
                    /**
                     * @template T as array-key
                     */
                    abstract class User
                    {
                        /**
                         * @var T
                         */
                        private $id;
                        /**
                         * @param T $id
                         */
                        public function __construct($id)
                        {
                            $this->id = $id;
                        }
                        /**
                         * @return T
                         */
                        public function getID()
                        {
                            return $this->id;
                        }
                    }

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class AppUser extends User {}

                    $au = new AppUser(-1);
                    $id = $au->getId();',
                'assertions' => [
                    '$au' => 'AppUser',
                    '$id' => 'array-key',
                ],
            ],
            'templateTKeyedArrayValues' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    class Collection {
                        /**
                         * @return array{0:Collection<TKey,TValue>,1:Collection<TKey,TValue>}
                         * @psalm-suppress InvalidReturnType
                         */
                        public function partition() {}
                    }

                    /** @var Collection<int,string> $c */
                    $c = new Collection;
                    [$partA, $partB] = $c->partition();',
                'assertions' => [
                    '$partA' => 'Collection<int, string>',
                    '$partB' => 'Collection<int, string>',
                ],
            ],
            'doublyLinkedListConstructor' => [
                'code' => '<?php
                    $list = new SplDoublyLinkedList();
                    $list->add(5, "hello");
                    $list->add(5, 1);

                    /** @var SplDoublyLinkedList<string> */
                    $templated_list = new SplDoublyLinkedList();
                    $templated_list->add(5, "hello");
                    $a = $templated_list->bottom();',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'templateDefaultSimpleString' => [
                'code' => '<?php
                    /**
                     * @template T as string
                     */
                    class C {
                        /** @var T */
                        public $t;

                        /**
                         * @param T $t
                         */
                        function __construct(string $t = "hello") {
                            $this->t = $t;
                        }
                    }

                    $c = new C();',
                'assertions' => [
                    // `$c holds an unreconciled type variable minted for T at the
                    // construction site; the exact `===` form reveals it (the plain
                    // display form still renders through the bound as C<'hello'>).
                    '$c===' => "C<`_0:'hello'>",
                ],
            ],
            'templateDefaultConstant' => [
                'code' => '<?php
                    const FOO = "bar";

                    /**
                     * @template T as string
                     */
                    class E {
                        /** @var T */
                        public $t;

                        /**
                         * @param T $t
                         */
                        function __construct(string $t = FOO) {
                            $this->t = $t;
                        }
                    }

                    $e = new E();',
                'assertions' => [
                    '$e===' => "E<`_0:'bar'>",
                ],
            ],
            'templateDefaultClassMemberConstant' => [
                'code' => '<?php
                    class D {
                        const FOO = "bar";
                    }

                    /**
                     * @template T as string
                     */
                    class E {
                        /** @var T */
                        public $t;

                        /**
                         * @param T $t
                         */
                        function __construct(string $t = D::FOO) {
                            $this->t = $t;
                        }
                    }

                    $e = new E();',
                'assertions' => [
                    '$e===' => "E<`_0:'bar'>",
                ],
            ],
            'templateDefaultClassConstant' => [
                'code' => '<?php
                    class D {}

                    /**
                     * @template T as object
                     */
                    class E {
                        /** @var class-string<T> */
                        public $t;

                        /**
                         * @param class-string<T> $t
                         */
                        function __construct(string $t = D::class) {
                            $this->t = $t;
                        }
                    }

                    $e = new E();',
                'assertions' => [
                    // exact form reveals the construction-site type variable for T
                    '$e===' => 'E<`_0:D>',
                ],
            ],
            'allowNullablePropertyAssignment' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    interface I {
                        /**
                         * @return T1
                         */
                        public function get();
                    }

                    /**
                     * @template T2
                     */
                    class C {
                        /**
                         * @var T2|null
                         */
                        private $bar;

                        /**
                         * @param I<T2> $foo
                         */
                        public function __construct(I $foo) {
                            $this->bar = $foo->get();
                        }
                    }',
            ],
            'reflectionClass' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     *
                     * @property-read class-string<T> $name
                     */
                    class CustomReflectionClass {
                        /**
                         * @var class-string<T>
                         */
                        public $name;

                        /**
                         * @param T|class-string<T> $argument
                         */
                        public function __construct($argument) {
                            if (is_object($argument)) {
                                $this->name = get_class($argument);
                            } else {
                                $this->name = $argument;
                            }
                        }
                    }

                    /**
                     * @template T as object
                     * @param class-string<T> $className
                     * @return CustomReflectionClass<T>
                     */
                    function getTypeOf(string $className) {
                        return new CustomReflectionClass($className);
                    }',
            ],
            'psalmReflectionClass' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     *
                     * @psalm-property-read class-string<T> $name
                     */
                    class CustomReflectionClass {
                        /**
                         * @var class-string<T>
                         */
                        public $name;

                        /**
                         * @param T|class-string<T> $argument
                         */
                        public function __construct($argument) {
                            if (is_object($argument)) {
                                $this->name = get_class($argument);
                            } else {
                                $this->name = $argument;
                            }
                        }
                    }

                    /**
                     * @template T as object
                     * @param class-string<T> $className
                     * @return CustomReflectionClass<T>
                     */
                    function getTypeOf(string $className) {
                        return new CustomReflectionClass($className);
                    }',
            ],
            'ignoreTooManyGenericObjectArgs' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class C {
                        /** @var T */
                        public $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /** @param C<int> $c */
                    function takesC(C $c) : void {}

                    /**
                     * @psalm-suppress TooManyTemplateParams
                     * @var C<int, int>
                     */
                    $c = new C(5);
                    takesC($c);',
            ],
            'classTemplateUnionType' => [
                'code' => '<?php
                    /**
                     * @template T0 as int|string
                     */
                    class C {
                        /**
                         * @param T0 $t
                         */
                        public function foo($t) : void {}
                    }

                    /** @param C<int> $c */
                    function foo(C $c) : void {}

                    /** @param C<string> $c */
                    function bar(C $c) : void {}',
            ],
            'unionAsTypeReturnType' => [
                'code' => '<?php
                    /**
                     * @template TKey of ?array-key
                     * @template T
                     */
                    interface Collection
                    {
                        /**
                         * @param Closure(T=):bool $p
                         * @return Collection<TKey, T>
                         */
                        public function filter(Closure $p);
                    }',
            ],
            'converterObject' => [
                'code' => '<?php
                    /**
                     * @template I as array-key
                     * @template V
                     */
                    class Converter
                    {
                        /**
                         * @var array<I, V> $records
                         */
                        public $records;

                        /**
                         * @param array<I, V> $records
                         */
                        public function __construct(array $records) {
                            $this->records = $records;
                        }

                        /**
                         * @template Q2 as object
                         *
                         * @param Q2 $obj2
                         *
                         * @return array<I, V|Q2>
                         */
                        private function appender(object $obj2): array
                        {
                            $arr = [];
                            foreach ($this->records as $key => $obj) {
                                if (rand(0, 1)) {
                                    $obj = $obj2;
                                }
                                $arr[$key] = $obj;
                            }

                            return $arr;
                        }

                        /**
                         * @template Q1 as object
                         *
                         * @param Q1 $obj
                         *
                         * @return array<I, V|Q1>
                         */
                        public function appendProperty(object $obj): array
                        {
                            return $this->appender($obj);
                        }
                    }',
            ],
            'converterClassString' => [
                'code' => '<?php
                    /**
                     * @template I as array-key
                     * @template V
                     */
                    class Converter
                    {
                       /**
                        * @var array<I, V> $records
                        */
                       public $records;

                       /**
                        * @param array<I, V> $records
                        */
                       public function __construct(array $records) {
                           $this->records = $records;
                       }

                       /**
                         * @template Q as object
                         *
                         * @param class-string<Q> $obj
                         *
                         * @return array<I, V|Q>
                         */
                        public function appendProperty(string $obj): array
                        {
                            return $this->appender($obj);
                        }

                        /**
                         * @template Q as object
                         *
                         * @param class-string<Q> $obj2
                         *
                         * @return array<I, V|Q>
                         *
                         * @psalm-suppress MixedMethodCall
                         */
                        private function appender(string $obj2): array
                        {
                            $arr = [];
                            foreach ($this->records as $key => $obj) {
                                if (rand(0, 1)) {
                                    $obj = new $obj2;
                                }
                                $arr[$key] = $obj;
                            }

                            return $arr;
                        }
                    }',
            ],
            'allowTemplateReconciliation' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    abstract class C {
                        /** @param T $t */
                        public function foo($t): void {
                            if (!$t) {}
                            if ($t) {}
                         }
                    }',
            ],
            'allowTemplateParamsToCoerceToMinimumTypes' => [
                'code' => '<?php
                    /**
                     * @psalm-template TKey of array-key
                     * @psalm-template T
                     */
                    class ArrayCollection
                    {
                        /**
                         * @var array<TKey,T>
                         */
                        private $elements;

                        /**
                         * @param array<TKey,T> $elements
                         */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }
                    }

                    /** @psalm-suppress MixedArgument */
                    $c = new ArrayCollection($GLOBALS["a"]);',
                'assertions' => [
                    '$c' => 'ArrayCollection<array-key, mixed>',
                ],
            ],
            'doNotCombineTypes' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @template T
                     */
                    class C {
                        /**
                         * @var T
                         */
                        private $t;

                        /**
                         * @param T $t
                         */
                        public function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @return T
                         */
                        public function get() {
                            return $this->t;
                        }
                    }

                    /**
                     * @param C<A> $a
                     * @param C<B> $b
                     * @return C<A>|C<B>
                     */
                    function randomCollection(C $a, C $b) : C {
                        if (rand(0, 1)) {
                            return $a;
                        }

                        return $b;
                    }

                    $random_collection = randomCollection(new C(new A), new C(new B));

                    $a_or_b = $random_collection->get();',
                'assertions' => [
                    '$random_collection' => 'C<A>|C<B>',
                    '$a_or_b' => 'A|B',
                ],
            ],
            'doNotCombineTypesWhenMemoized' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @template T
                     */
                    class C {
                        /**
                         * @var T
                         */
                        private $t;

                        /**
                         * @param T $t
                         */
                        public function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @return T
                         * @psalm-mutation-free
                         */
                        public function get() {
                            return $this->t;
                        }
                    }

                    /** @var C<A>|C<B> $random_collection **/
                    $a_or_b = $random_collection->get();',
                'assertions' => [
                    '$random_collection' => 'C<A>|C<B>',
                    '$a_or_b' => 'A|B',
                ],
            ],
            'inferClosureParamTypeFromContext' => [
                'code' => '<?php
                    /**
                     * @template E
                     */
                    interface Collection {
                        /**
                         * @template R
                         * @param callable(E):R $action
                         * @return Collection<R>
                         */
                        function map(callable $action): self;
                    }

                    /**
                     * @template T
                     */
                    interface Optional {
                        /**
                         * @return T
                         */
                        function get();
                    }

                    /**
                     * @param Collection<Optional<string>> $collection
                     * @return Collection<string>
                     */
                    function expandOptions(Collection $collection) : Collection {
                        return $collection->map(
                            function ($optional) {
                                return $optional->get();
                            }
                        );
                    }',
            ],
            'inferredClosureParamHoldsAnyInstanceOfAClassArgumentWithoutArguments' => [
                'code' => '<?php
                    interface Item {}

                    /** @template TObject as Entity */
                    abstract class Mapper {}

                    /** @template-covariant TMapper as Mapper */
                    class Entity implements Item {}

                    /** @extends Mapper<Order> */
                    final class OrderMapper extends Mapper {}

                    /** @extends Entity<OrderMapper> */
                    final class Order extends Entity {}

                    /**
                     * @param array<array-key, Entity> $entities
                     * @return array<array-key, bool>
                     */
                    function areOrders(array $entities): array {
                        return array_map(
                            static function (Item $entity): bool {
                                if ($entity instanceof Order) {
                                    return true;
                                }

                                return false;
                            },
                            $entities,
                        );
                    }',
            ],
            'templateEmptyParamCoercion' => [
                'code' => '<?php
                    namespace NS;
                    use Countable;

                    /** @template T */
                    class Collection
                    {
                        /** @psalm-var iterable<T> */
                        private $data;

                        /** @psalm-param iterable<T> $data */
                        public function __construct(iterable $data = []) {
                            $this->data = $data;
                        }
                    }

                    class Item {}
                    /** @psalm-param Collection<Item> $c */
                    function takesCollectionOfItems(Collection $c): void {}

                    takesCollectionOfItems(new Collection());
                    takesCollectionOfItems(new Collection([]));',
            ],
            'templatedGet' => [
                'code' => '<?php
                    /**
                     * @template P as string
                     * @template V as mixed
                     *
                     * @psalm-no-seal-properties
                     */
                    class PropertyBag {
                        /** @var array<P,V> */
                        protected $data = [];

                        /** @param array<P,V> $data */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /** @param P $name */
                        public function __isset(string $name): bool {
                            return isset($this->data[$name]);
                        }

                        /**
                         * @param P $name
                         * @return V
                         */
                        public function __get(string $name) {
                            return $this->data[$name];
                        }
                    }

                    $p = new PropertyBag(["a" => "data for a", "b" => "data for b"]);

                    $a = $p->a;',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'templateAsArray' => [
                'code' => '<?php
                    /**
                     * @template DATA as array<string, scalar|array|object|null>
                     */
                    abstract class Foo {
                        /**
                         * @var DATA
                         */
                        protected $data;

                        /**
                         * @param DATA $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @return scalar|array|object|null
                         */
                        public function __get(string $property) {
                            return isset($this->data[$property]) ? $this->data[$property] : null;
                        }
                    }',
            ],
            'keyOfClassTemplateAcceptingIndexedAccess' => [
                'code' => '<?php
                    /**
                     * @template TData as array
                     */
                    abstract class DataBag {
                        /**
                         * @var TData
                         */
                        protected $data;

                        /**
                         * @param TData $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @template K as key-of<TData>
                         *
                         * @param K $property
                         * @param TData[K] $value
                         */
                        public function __set(string $property, $value) {
                            $this->data[$property] = $value;
                        }
                    }',
            ],
            'keyOfClassTemplateReturningIndexedAccess' => [
                'code' => '<?php
                    /**
                     * @template TData as array
                     */
                    abstract class DataBag {
                        /**
                         * @var TData
                         */
                        protected $data;

                        /**
                         * @param TData $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @template K as key-of<TData>
                         *
                         * @param K $property
                         *
                         * @return TData[K]
                         */
                        public function __get(string $property) {
                            return $this->data[$property];
                        }
                    }',
            ],
            'templatedInterfaceIntersectionFirst' => [
                'code' => '<?php
                    /** @psalm-template T */
                    interface IParent {
                        /** @psalm-return T */
                        function foo();
                    }

                    /** @psalm-suppress MissingTemplateParam */
                    interface IChild extends IParent {}

                    class C {}

                    /** @psalm-return IParent<C>&IChild */
                    function makeConcrete() : IChild {
                        return new class() implements IChild {
                            public function foo() {
                                return new C();
                            }
                        };
                    }

                    $a = makeConcrete()->foo();',
                'assertions' => [
                    '$a' => 'C',
                ],
                'ignored_issues' => ['MixedReturnTypeCoercion'],
            ],
            'templatedInterfaceIntersectionSecond' => [
                'code' => '<?php
                    /** @psalm-template T */
                    interface IParent {
                        /** @psalm-return T */
                        function foo();
                    }

                    /** @psalm-suppress MissingTemplateParam */
                    interface IChild extends IParent {}

                    class C {}

                    /** @psalm-return IChild&IParent<C> */
                    function makeConcrete() : IChild {
                        return new class() implements IChild {
                            public function foo() {
                                return new C();
                            }
                        };
                    }

                    $a = makeConcrete()->foo();',
                'assertions' => [
                    '$a' => 'C',
                ],
                'ignored_issues' => ['MixedReturnTypeCoercion'],
            ],
            'templateOfANewObjectIntersectedFirstOrSecond' => [
                'code' => '<?php
                    class Foo {
                        public function hi(): void {}
                    }

                    /** @template T of object */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public object $value) {}

                        /** @return T&Countable */
                        public function first(): object {
                            throw new Exception();
                        }

                        /** @return Countable&T */
                        public function second(): object {
                            throw new Exception();
                        }
                    }

                    function f(): void {
                        $first = (new Box(new Foo()))->first();
                        /** @psalm-check-type-exact $first = Foo&Countable */
                        $second = (new Box(new Foo()))->second();
                        /** @psalm-check-type-exact $second = Countable&Foo */

                        $first->hi();
                        $second->hi();
                    }

                    /** @param Foo|ArrayObject<int, int> $value */
                    function g(object $value): void {
                        $second = (new Box($value))->second();
                        /** @psalm-check-type-exact $second = (Countable&Foo)|(ArrayObject<int, int>&Countable) */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOfANewObjectIntersectedFirstOrSecondInAParam' => [
                'code' => '<?php
                    class Foo {}

                    final class CountableFoo extends Foo implements Countable {
                        public function count(): int {
                            return 0;
                        }
                    }

                    /** @template T of object */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public object $value) {}

                        /** @param T&Countable $value */
                        public function first(object $value): void {}

                        /** @param Countable&T $value */
                        public function second(object $value): void {}
                    }

                    $box = new Box(new Foo());
                    $box->first(new CountableFoo());
                    $box->second(new CountableFoo());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureWiderThanAnIntersectionWithTheTemplateOfANewObject' => [
                'code' => '<?php
                    class Foo {
                        public function hi(): void {}
                    }

                    /** @template T of object */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public object $value) {}

                        /** @param callable(T&Countable): void $callback */
                        public function first(callable $callback): void {}

                        /** @param callable(Countable&T): void $callback */
                        public function second(callable $callback): void {}
                    }

                    $box = new Box(new Foo());
                    $box->first(function (Foo $value): void { $value->hi(); });
                    $box->second(function (Foo $value): void { $value->hi(); });
                    $box->first(function (object $_value): void {});
                    $box->second(function (object $_value): void {});
                    $box->second(function (Countable $value): void { echo count($value); });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnTemplateIntersectionGenericObjectAndTemplate' => [
                'code' => '<?php
                    /** @psalm-template Tp */
                    interface I {
                        /** @psalm-return Tp */
                        function getMe();
                    }

                    class C {}

                    /**
                     * @psalm-template T as object
                     *
                     * @psalm-param class-string<T> $className
                     *
                     * @psalm-return T&I<T>
                     *
                     * @psalm-suppress MissingTemplateParam
                     */
                    function makeConcrete(string $className) : object
                    {
                        /** @var T&I<T> */
                        return new class() extends C implements I {
                            public function getMe() {
                                return $this;
                            }
                        };
                    }

                    $a = makeConcrete(C::class);',
                'assertions' => [
                    '$a' => 'C&I<C>',
                ],
            ],
            'keyOfArrayGet' => [
                'code' => '<?php
                    /**
                     * @template DATA as array<string, int|bool>
                     */
                    abstract class Foo {
                        /**
                         * @var DATA
                         */
                        protected $data;

                        /**
                         * @param DATA $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @template K as key-of<DATA>
                         *
                         * @param K $property
                         *
                         * @return DATA[K]
                         */
                        public function __get(string $property) {
                            return $this->data[$property];
                        }
                    }',
            ],
            'keyOfArrayRandomKey' => [
                'code' => '<?php
                    /**
                     * @template DATA as array<string, int|bool>
                     */
                    abstract class Foo {
                        /**
                         * @var DATA
                         */
                        protected $data;

                        /**
                         * @param DATA $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @return key-of<DATA>
                         */
                        abstract public function getRandomKey() : string;
                    }',
            ],
            'allowBoolTemplateCoercion' => [
                'code' => '<?php
                    /** @template T */
                    class TestPromise {
                        /** @psalm-param T $value */
                        public function __construct($value) {}
                    }

                    /** @return TestPromise<bool> */
                    function test(): TestPromise {
                        return new TestPromise(true);
                    }',
            ],
            'classTemplatedPropertyEmptyAssignment' => [
                'code' => '<?php
                    /** @template T */
                    class Foo {
                        /** @param \Closure():T $closure */
                        public function __construct($closure) {}
                    }

                    class Bar {
                        /** @var Foo<array> */
                        private $FooArray;

                        public function __construct() {
                            $this->FooArray = new Foo(function(): array { return []; });
                        }
                    }',
            ],
            'classTemplatedPropertyAssignmentWithMoreSpecificArray' => [
                'code' => '<?php
                    /** @template T */
                    class Foo {
                        /** @param \Closure():T $closure */
                        public function __construct($closure) {}
                    }
                    class Bar {
                        /** @var Foo<array> */
                        private $FooArray;
                        public function __construct() {
                            $this->FooArray = new Foo(function(): array { return []; });
                        }
                    }',
            ],
            'insideClosureVarTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    class Foo {
                        /**
                         * @psalm-return callable(T): ?T
                         */
                        public function bar() {
                            return
                                /**
                                 * @param T $data
                                 * @return ?T
                                 */
                                function($data) {
                                    $data = rand(0, 1) ? $data : null;
                                    return $data;
                                };
                        }
                    }',
            ],
            'reflectTemplatedClass' => [
                'code' => '<?php
                    /** @template T1 of object */
                    class Foo {
                        /**
                         * @param class-string<T1> $a
                         * @psalm-return ReflectionClass<T1>
                         */
                        public function reflection(string $a) {
                            return new ReflectionClass($a);
                        }
                    }',
            ],
            'anonymousClassMustNotBreakParentTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class Foo {
                        /** @psalm-var ?T */
                        private $value;

                        /** @psalm-param T $val */
                        public function set($val) : void {
                            $this->value = $val;
                            /** @psalm-suppress MissingTemplateParam */
                            new class extends Foo {};
                        }

                        /** @psalm-return ?T */
                        public function get() {
                            return $this->value;
                        }
                    }',
            ],
            'templatedInvoke' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Foo {
                        /** @var T */
                        private $value;

                        /** @param T $val */
                        public function __construct($val) {
                            $this->value = $val;
                        }

                        /** @return T */
                        public function get() {
                            return $this->value;
                        }

                        /**
                         * @param T $val
                         * @return Foo<T>
                         */
                        public function __invoke($val) {
                            return new static($val);
                        }

                        /**
                         * @param T $val
                         * @return Foo<T>
                         */
                        public function create($val) {
                            return new static($val);
                        }
                    }

                    function bar(string $s) : string {
                        $foo = new Foo($s);
                        $bar = $foo($s);
                        return $bar->get();
                    }',
            ],
            'templatedLiteralStringReplacement' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Value {
                        /**
                         * @psalm-var T
                         */
                        private $value;

                        /**
                         * @psalm-param T $value
                         */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function value() {
                            return $this->value;
                        }
                    }

                    /**
                     * @template T
                     * @psalm-param T $value
                     * @psalm-return Value<T>
                     */
                    function value($value): Value {
                        return new Value($value);
                    }

                    /**
                     * @psalm-param Value<string> $value
                     */
                    function client($value): void {}
                    client(value("awdawd"));',
            ],
            'yieldFromGenericObjectNotExtendingIterator' => [
                'code' => '<?php
                    /**
                     * @extends \ArrayObject<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Foo extends \ArrayObject {}

                    class A {
                        /**
                         * @var Foo<string>
                         */
                        public Foo $vector;

                        /**
                         * @param Foo<string> $v
                         */
                        public function __construct(Foo $v) {
                            $this->vector = $v;
                        }

                        public function getIterator(): Iterator
                        {
                            yield from $this->vector;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TooManyTemplateParams'],
            ],
            'coerceEmptyArrayToGeneral' => [
                'code' => '<?php
                    /** @template-covariant T */
                    class Foo
                    {
                        /** @param \Closure(string):T $closure */
                        public function __construct($closure) {}
                    }

                    class Bar
                    {
                        /** @var Foo<array> */
                        private $FooArray;

                        public function __construct() {
                            $this->FooArray = new Foo(function(string $s): array {
                                /** @psalm-suppress MixedAssignment */
                                $json = \json_decode($s, true);

                                if (! \is_array($json)) {
                                    return [];
                                }

                                return $json;
                            });

                            takesFooArray($this->FooArray);
                        }
                    }

                    /** @param Foo<array> $_ */
                    function takesFooArray($_): void {}',
            ],
            'allowListAcceptance' => [
                'code' => '<?php
                    /** @template T */
                    class Collection
                    {
                        /** @var list<T> */
                        public $values;

                        /** @param list<T> $values */
                        function __construct(array $values)
                        {
                            $this->values = $values;
                        }
                    }

                    /** @return Collection<string> */
                    function makeStringCollection()
                    {
                        return new Collection(getStringList()); // gets typed as Collection<mixed> for some reason
                    }

                    /** @return list<string> */
                    function getStringList(): array
                    {
                        return ["foo", "baz"];
                    }',
            ],
            'allowListAcceptanceIntoArray' => [
                'code' => '<?php
                    /** @template T */
                    class Collection
                    {
                        /** @var array<T> */
                        public $values;

                        /** @param array<T> $values */
                        function __construct(array $values)
                        {
                            $this->values = $values;
                        }
                    }

                    /** @return Collection<string> */
                    function makeStringCollection()
                    {
                        return new Collection(getStringList()); // gets typed as Collection<mixed> for some reason
                    }

                    /** @return list<string> */
                    function getStringList(): array
                    {
                        return ["foo", "baz"];
                    }',
            ],
            'allowInternalNullCheck' => [
                'code' => '<?php
                    /**
                     * @template TP as ?scalar
                     */
                    class Entity
                    {
                        /**
                         * @var TP
                         */
                        private $parent;

                        /** @param TP $parent */
                        public function __construct($parent) {
                            $this->parent = $parent;
                        }

                        public function hasNoParent() : bool
                        {
                            return $this->parent === null; // So TP does contain null
                        }
                    }',
            ],
            'useMethodWithExistingGenericParam' => [
                'code' => '<?php
                    class Bar {
                        public function getFoo(): string {
                            return "foo";
                        }
                    }

                    /**
                     * @template TKey
                     * @template T
                     */
                    interface Collection {
                        /**
                         * @param Closure(T=):bool $p
                         * @return Collection<TKey, T>
                         */
                        public function filter(Closure $p);
                    }

                    /**
                     * @param Collection<int, Bar> $c
                     * @psalm-return Collection<int, Bar>
                     */
                    function filter(Collection $c, string $name) {
                        return $c->filter(
                            function (Bar $f) use ($name) {
                                return $f->getFoo() === "foo";
                            }
                        );
                    }',
            ],
            'unboundVariableIsEmptyInInstanceMethod' => [
                'code' => '<?php
                    class A {
                        /**
                         * @template TE
                         * @template TR
                         *
                         * @param TE $elt
                         * @param TR ...$elts
                         *
                         * @return TE|TR
                         */
                        public function collectInstance($elt, ...$elts) {
                            $ret = $elt;
                            foreach ($elts as $item) {
                                if (rand(0, 1)) {
                                    $ret = $item;
                                }
                            }
                            return $ret;
                        }
                    }

                    echo (new A)->collectInstance("a");',
            ],
            'unboundVariableIsEmptyInStaticMethod' => [
                'code' => '<?php
                    class A {
                        /**
                         * @template TE
                         * @template TR
                         *
                         * @param TE $elt
                         * @param TR ...$elts
                         *
                         * @return TE|TR
                         */
                        public static function collectStatic($elt, ...$elts) {
                            $ret = $elt;
                            foreach ($elts as $item) {
                                if (rand(0, 1)) {
                                    $ret = $item;
                                }
                            }
                            return $ret;
                        }
                    }

                    echo A::collectStatic("a");',
            ],
            'ignoredNullOfATemplateOfAnObjectBuiltInTheFunction' => [
                'code' => '<?php
                    class Foo {
                        public int $id = 0;
                        public function go(): void {}
                    }

                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /**
                         * @return T|null
                         * @psalm-ignore-nullable-return
                         */
                        public function get() {
                            return $this->value;
                        }

                        /**
                         * @template U
                         * @param Box<U> $box
                         * @return U|null
                         * @psalm-ignore-nullable-return
                         */
                        public static function open(Box $box) {
                            return $box->value;
                        }
                    }

                    /**
                     * @template U
                     * @param Box<U> $box
                     * @return U|null
                     * @psalm-ignore-nullable-return
                     */
                    function unbox(Box $box) {
                        return $box->get();
                    }

                    function f(): void {
                        $box = new Box(new Foo());
                        $box->get()->go();
                        echo $box->get()->id;
                        Box::open($box)->go();
                        unbox($box)->go();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ignoredFalseOfATemplateOfAnObjectBuiltInTheFunction' => [
                'code' => '<?php
                    class Foo {
                        public function go(): void {}
                    }

                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /**
                         * @return T|false
                         * @psalm-ignore-falsable-return
                         */
                        public function get() {
                            return $this->value;
                        }

                        /**
                         * @template U
                         * @param Box<U> $box
                         * @return U|false
                         * @psalm-ignore-falsable-return
                         */
                        public static function open(Box $box) {
                            return $box->value;
                        }
                    }

                    /**
                     * @template U
                     * @param Box<U> $box
                     * @return U|false
                     * @psalm-ignore-falsable-return
                     */
                    function unbox(Box $box) {
                        return $box->get();
                    }

                    function f(): void {
                        $box = new Box(new Foo());
                        $box->get()->go();
                        Box::open($box)->go();
                        unbox($box)->go();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'traversableToIterable' => [
                'code' => '<?php
                    /**
                     * @template T1 as array-key
                     * @template T2
                     *
                     * @param iterable<T1,T2> $x
                     *
                     * @return array<T1,T2>
                     */
                    function iterableToArray (iterable $x): array {
                        if (is_array($x)) {
                            return $x;
                        }
                        else {
                            return iterator_to_array($x);
                        }
                    }

                    /**
                     * @param Traversable<int, int> $t
                     * @return array<int, int>
                     */
                    function withParams(Traversable $t) : array {
                        return iterableToArray($t);
                    }',
            ],
            'classTemplateInParamOfStaticMethodIsBoundByTheImplementingClass' => [
                'code' => '<?php
                    /** @template T */
                    interface Collection
                    {
                        /**
                         * @param list<T> $items
                         * @return static
                         */
                        public static function from(array $items): static;
                    }

                    /** @implements Collection<int> */
                    final class Ints implements Collection
                    {
                        public static function from(array $items): static { return new self(); }
                    }

                    Ints::from([1]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classTemplateInParamOfStaticMethodIsWhatTheChildExtendsItWith' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base
                    {
                        /** @param T $value */
                        abstract public static function plain($value): void;
                    }

                    /** @extends Base<int> */
                    final class Ints extends Base
                    {
                        /** @param int $value */
                        public static function plain($value): void {}
                    }

                    /** @template T */
                    trait Holder
                    {
                        /** @param T $value */
                        abstract public static function hold($value): void;
                    }

                    final class IntHolder
                    {
                        /** @use Holder<int> */
                        use Holder;

                        /** @param int $value */
                        public static function hold($value): void {}
                    }

                    Ints::plain(1);
                    IntHolder::hold(1);',
            ],
            'classTemplateOfStaticMethodStaysTheTemplateInsideTheClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box
                    {
                        /** @var T */
                        public $value;

                        /**
                         * @param T $value
                         * @return T
                         */
                        public static function id($value) { return $value; }

                        /** @return T */
                        abstract public static function make();

                        /** @return T */
                        public function fromInstance() { return self::id($this->value); }

                        /** @return T */
                        public static function fromSelf() { return self::id(static::make()); }

                        /** @return T */
                        public static function fromStatic() { return static::id(static::make()); }
                    }',
            ],
            'staticCallNamingTheClassInsideItInfersItsTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public $v) {}

                        /**
                         * @param T $v
                         * @return self<T>
                         */
                        public static function of($v): self { return new self($v); }

                        /**
                         * @template U
                         * @param callable(T): U $f
                         * @return self<U>
                         */
                        public function map(callable $f): self {
                            return Box::of($f($this->v));
                        }

                        /** @return self<string> */
                        public function label(): self {
                            return Box::of("label");
                        }

                        /** @return self<int> */
                        public function five(): self {
                            return box::of(5);
                        }
                    }

                    $labelled = (new Box(1))->label();
                    $mapped = (new Box(rand(1, 9)))->map(fn(int $i): string => str_repeat("a", $i));',
                'assertions' => [
                    '$labelled===' => 'Box<string>',
                    '$mapped===' => 'Box<`_2:non-empty-string>',
                ],
                'ignored_issues' => ['InvalidClass'],
                'php_version' => '8.0',
            ],
            'staticCallNamingTheClassInfersItsTemplateFromUnpackedAndByReferenceArguments' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /**
                         * @param T $first
                         * @param T ...$rest
                         * @return self<T>
                         */
                        public static function of(mixed $first, mixed ...$rest): self {
                            return new self([$first, ...array_values($rest)]);
                        }

                        /**
                         * @param T $first
                         * @param list<T> $rest
                         * @return self<T>
                         */
                        public static function wrap(mixed $first, array &$rest): self {
                            return new self([$first, ...$rest]);
                        }
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    $unpacked = Collection::of(0, ...$ints);
                    $by_ref = Collection::wrap("a", $ints);',
                'assertions' => [
                    '$unpacked===' => 'Collection<int>',
                    '$by_ref===' => "Collection<'a'|int>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorTemplateIsBoundByUnpackedAndByReferenceArguments' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @param list<T> $list
                         * @param T $first
                         * @param T ...$rest
                         */
                        public function __construct(array &$list, public mixed $first, mixed ...$rest) {
                            $list = [$first, ...array_values($rest)];
                        }
                    }

                    /** @var list<string> $strings */
                    $strings = [];
                    /** @var list<int> $ints */
                    $ints = [];
                    $c = new Collection($strings, 1.5, ...$ints);',
                'assertions' => [
                    '$c' => 'Collection<float|int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAConstructorTakesWhatAnUnpackedArgumentBindsTheTemplateTo' => [
                'code' => '<?php
                    /** @template T */
                    final class Each {
                        /**
                         * @param callable(T): void $callback
                         * @param T $first
                         * @param T ...$rest
                         */
                        public function __construct(callable $callback, mixed $first, mixed ...$rest) {
                            array_map($callback, [$first, ...array_values($rest)]);
                        }
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    new Each(function ($i): void { echo $i > 0 ? "positive" : ""; }, 0, ...$ints);',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType', 'UnusedNewInstance'],
                'php_version' => '8.0',
            ],
            'staticPropertyNamingAClassTemplateTakesTheBoundOfTheTemplate' => [
                'code' => '<?php
                    class Model {}

                    /** @template TModel of Model */
                    abstract class Factory
                    {
                        /** @var array<class-string, callable(self): class-string<TModel>> */
                        protected static $resolvers = [];

                        /** @var TModel|null */
                        public static $last = null;

                        /** @param callable(self): class-string<TModel> $callback */
                        public static function guessUsing(callable $callback): void
                        {
                            static::$resolvers[static::class] = $callback;
                        }
                    }

                    $last = Factory::$last;',
                'assertions' => [
                    '$last===' => 'Model|null',
                ],
                'ignored_issues' => ['InvalidDocblock'],
            ],
            'classTemplateOfStaticMethodIsInferredFromTheArgumentsOfACallNamingTheClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Box
                    {
                        /** @param T $value */
                        public function __construct(public $value) {}

                        /**
                         * @param T $value
                         * @return self<T>
                         */
                        public static function of($value): self { return new self($value); }

                        /** @return T */
                        public static function none() { throw new Exception(); }
                    }

                    $a = Box::of(5);
                    $b = Box::none();',
                'assertions' => [
                    '$a===' => 'Box<5>',
                    '$b===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'templateOfAStaticMethodNamedAsATemplateOfTheClassIsBoundByTheArgument' => [
                'code' => '<?php
                    trait Factory {
                        /**
                         * @template T of Type
                         * @param T $type
                         * @return T|Nullable<T>
                         */
                        public static function nullable(Type $type): Type {
                            return $type;
                        }
                    }

                    /** @template-covariant T */
                    abstract class Type {
                        use Factory;
                    }

                    /**
                     * @template T of Type
                     * @extends Type<T>
                     */
                    final class Nullable extends Type {
                        public function inside(Str $s): Type {
                            return Type::nullable($s);
                        }
                    }

                    /** @extends Type<int> */
                    final class Str extends Type {}

                    $outside = Type::nullable(new Str());
                    $inside = (new Nullable())->inside(new Str());',
                'assertions' => [
                    '$outside===' => 'Nullable<Str>|Str',
                ],
            ],
            'classTemplateInAssertionOfStaticMethod' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Checker
                    {
                        /** @psalm-assert T $value */
                        public static function check(mixed $value): void {}
                    }

                    /** @extends Checker<int> */
                    final class IntChecker extends Checker {}

                    /** @var mixed $m */
                    $m = $GLOBALS["m"];
                    IntChecker::check($m);',
                'assertions' => [
                    '$m===' => 'int',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'templateStaticWithParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class ArrayCollection {
                        /** @var list<T> */
                        private $elements;

                        /**
                         * @param list<T> $elements
                         */
                        public function __construct(array $elements) {
                            $this->elements = $elements;
                        }

                        /**
                         * @template U
                         * @param callable(T):U $callback
                         * @return static<U>
                         */
                        public function map(callable $callback) {
                            /** @psalm-suppress RedundantFunctionCall */
                            return new static(array_values(array_map($callback, $this->elements)));
                        }
                    }

                    /** @param ArrayCollection<int<0, max>> $ints */
                    function takesInts(ArrayCollection $ints) :void {}

                    /** @param ArrayCollection<int|string> $ints */
                    function takesIntsOrStrings(ArrayCollection $ints) :void {}

                    /** @return list<string> */
                    function getList() :array {return [];}

                    takesInts((new ArrayCollection(getList()))->map("strlen"));

                    /** @return ($s is "string" ? string : int) */
                    function foo(string $s) {
                        if ($s === "string") {
                            return "hello";
                        }
                        return 5;
                    }

                    takesIntsOrStrings((new ArrayCollection(getList()))->map("foo"));

                    /**
                     * @template T
                     * @extends ArrayCollection<T>
                     */
                    class LazyArrayCollection extends ArrayCollection {}',
            ],
            'weakReferenceIsTyped' => [
                'code' => '<?php
                    $e = new Exception;
                    $r = WeakReference::create($e);
                    $ex = $r->get();
                ',
                'assertions' => [ '$ex' => 'Exception|null' ],
            ],
            'weakReferenceIsCovariant' => [
                'code' => '<?php
                    /** @param WeakReference<Throwable> $_ref */
                    function acceptsThrowableRef(WeakReference $_ref): void {}

                    acceptsThrowableRef(WeakReference::create(new Exception));
                ',
            ],
            'mapTypeParams' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     */
                    class Map {
                        /** @var array<TKey, TValue> */
                        public $arr;

                        /** @param array<TKey, TValue> $arr */
                        function __construct(array $arr) {
                            $this->arr = $arr;
                        }
                    }

                    /**
                     * @template TInputKey as array-key
                     * @template TInputValue
                     * @param Map<TInputKey, TInputValue> $map
                     * @return Map<TInputKey, TInputValue>
                     */
                    function copyMapUsingProperty(Map $map): Map {
                        return new Map($map->arr);
                    }',
            ],
            'mapStaticClassTemplatedFromClassString' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class Base {
                        /** @return static */
                        public static function factory(): self {
                            return new static();
                        }
                    }

                    /**
                     * @template T of Base
                     * @param class-string<T> $t
                     * @return T
                     */
                    function f(string $t) {
                        return $t::factory();
                    }

                    /** @template T of Base */
                    class C {
                        /** @var class-string<T> */
                        private string $t;

                        /** @param class-string<T> $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }

                        /** @return T */
                        public function f(): Base {
                            $t = $this->t;
                            return $t::factory();
                        }
                    }',
            ],
            'uasortCallableInMethod' => [
                'code' => '<?php
                    class C {
                        /**
                         * @template T of object
                         * @psalm-param array<T> $collection
                         * @psalm-param callable(T, T): int $sorter
                         * @psalm-return array<T>
                         */
                        function order(array $collection, callable $sorter): array {
                            usort($collection, $sorter);

                            return $collection;
                        }
                    }',
            ],
            'intersectOnTOfObject' => [
                'code' => '<?php
                    /**
                     * @psalm-template TO of object
                     */
                    interface A {
                        /**
                         * @psalm-param Closure(TO&A):mixed $c
                         */
                        public function setClosure(Closure $c): void;
                    }

                    function foo(A $i) : void {
                        $i->setClosure(
                            function(A $i) : string {
                                return "hello";
                            }
                        );
                    }',
            ],
            'assertionOnTemplatedClassString' => [
                'code' => '<?php
                    class TEM {
                        /**
                         * @template Entity as object
                         * @psalm-param class-string<Entity> $type
                         * @psalm-return EQB<Entity>
                         */
                        public function createEQB(string $type) {
                            if (!class_exists($type)) {
                                throw new InvalidArgumentException();
                            }
                            return new EQB($type);
                        }
                    }

                    /**
                     * @template Entity as object
                     */
                    class EQB {
                        /**
                         * @psalm-var class-string<Entity>
                         */
                        protected $type;

                        /**
                         * @psalm-param class-string<Entity> $type
                         */
                        public function __construct(string $type) {
                            $this->type = $type;
                        }
                    }',
            ],
            'createEmptyArrayCollection' => [
                'code' => '<?php
                    $a = new ArrayCollection([]);

                    /**
                     * @psalm-template TKey of array-key
                     * @psalm-template T
                     */
                    class ArrayCollection
                    {
                        /**
                         * An array containing the entries of this collection.
                         *
                         * @psalm-var array<TKey,T>
                         * @var array
                         */
                        private $elements = [];

                        /**
                         * Initializes a new ArrayCollection.
                         *
                         * @param array $elements
                         *
                         * @psalm-param array<TKey,T> $elements
                         */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        /**
                         * @param TKey $key
                         * @param T $t
                         */
                        public function add($key, $t) : void {
                            $this->elements[$key] = $t;
                        }
                    }',
                'assertions' => [
                    '$a' => 'ArrayCollection<never, never>',
                ],
            ],
            'newGenericBecomesPropertyTypeValidArg' => [
                'code' => '<?php
                    class B {}

                    class A {
                        /** @var ArrayCollection<int, B> */
                        public ArrayCollection $b_collection;

                        public function __construct() {
                            $this->b_collection = new ArrayCollection([]);
                            $this->b_collection->add(5, new B());
                        }
                    }

                    /**
                     * @psalm-template TKey of array-key
                     * @psalm-template T
                     */
                    class ArrayCollection
                    {
                        /**
                         * An array containing the entries of this collection.
                         *
                         * @psalm-var array<TKey,T>
                         * @var array
                         */
                        private $elements = [];

                        /**
                         * Initializes a new ArrayCollection.
                         *
                         * @param array $elements
                         *
                         * @psalm-param array<TKey,T> $elements
                         */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        /**
                         * @param TKey $key
                         * @param T $t
                         */
                        public function add($key, $t) : void {
                            $this->elements[$key] = $t;
                        }
                    }',
            ],
            'allowPropertyCoercion' => [
                'code' => '<?php
                    class Test
                    {
                        /**
                         * @var ArrayCollection<int, DateTime>
                         */
                        private $c;

                        public function __construct()
                        {
                            $this->c = new ArrayCollection([new DateTime()]);
                            $this->c->filter(function (DateTime $dt): bool {
                                return $dt === $dt;
                            });
                        }
                    }

                    /**
                     * @psalm-template TKey of array-key
                     * @psalm-template T
                     */
                    class ArrayCollection
                    {
                        /**
                         * @psalm-var array<TKey,T>
                         * @var array
                         */
                        private $elements;

                        /**
                         * @param array $elements
                         *
                         * @psalm-param array<TKey,T> $elements
                         */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        /**
                         * @psalm-param Closure(T=):bool $p
                         * @psalm-return self<TKey, T>
                         */
                        public function filter(Closure $p)
                        {
                            return $this;
                        }
                    }',
            ],
            'unionClassStringInferenceAndDefaultEmptyArray' => [
                'code' => '<?php
                    class A{}

                    $packages = Collection::fromClassString(A::class);

                    /**
                     * @template T
                     */
                    class Collection{
                        /** @var array<T> $items */
                        protected $items = [];

                        /**
                         * @param array<string, T> $items
                         */
                        public function __construct(array $items = [])
                        {
                            $this->items = $items;
                        }

                        /**
                         * @template C as object
                         * @param class-string<C> $classString
                         * @param array<string, C> $elements
                         * @return Collection<C>
                         */
                        public static function fromClassString(string $classString, array $elements = []) : Collection
                        {
                            return new Collection($elements);
                        }
                    }',
                'assertions' => [
                    '$packages' => 'Collection<A>',
                ],
            ],
            'assertSameOnTemplatedProperty' => [
                'code' => '<?php
                    /** @template E as object */
                    final class Box
                    {
                        /** @var E */
                        private $contents;

                        /** @param E $contents */
                        public function __construct(object $contents)
                        {
                            $this->contents = $contents;
                        }

                        /** @param E $thing */
                        public function contains(object $thing) : bool
                        {
                            if ($this->contents !== $thing) {
                                return false;
                            }

                            return true;
                        }
                    }',
            ],
            'assertNotNullOnTemplatedProperty' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    final class A {
                        /**
                         * @psalm-var ?callable(T): bool
                         */
                        public $filter;
                    }

                    /** @psalm-var A<A> */
                    $a = new A();

                    if (null !== $a->filter) {}',
            ],
            'setTemplatedPropertyOutsideClass' => [
                'code' => '<?php
                    /**
                     * @template TValue as scalar
                     */
                    class Watcher {
                        /**
                         * @psalm-var TValue
                         */
                        public $value;

                        /**
                         * @psalm-param TValue $value
                         */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @psalm-var Watcher<int> $watcher */
                    $watcher = new Watcher(0);
                    $watcher->value = 0;',
            ],
            'callableAsClassStringArray' => [
                'code' => '<?php
                    abstract class Id
                    {
                        protected string $id;

                        final protected function __construct(string $id)
                        {
                            $this->id = $id;
                        }

                        /**
                         * @return static
                         */
                        final public static function fromString(string $id): self
                        {
                            return new static($id);
                        }
                    }

                    /**
                     * @template T of Id
                     */
                    final class Ids
                    {
                        /**
                         * @psalm-var list<T>
                         */
                        private array $ids;

                        /**
                         * @psalm-param list<T> $ids
                         */
                        private function __construct(array $ids)
                        {
                            $this->ids = $ids;
                        }

                        /**
                         * @template T1 of Id
                         * @psalm-param T1 $class
                         * @psalm-param list<string> $ids
                         * @psalm-return self<T1>
                         */
                        public static function fromObjects(Id $class, array $ids): self
                        {
                            return new self(array_map([$class, "fromString"], $ids));
                        }

                        /**
                         * @template T1 of Id
                         * @psalm-param class-string<T1> $class
                         * @psalm-param list<string> $ids
                         * @psalm-return self<T1>
                         */
                        public static function fromStrings(string $class, array $ids): self
                        {
                            return new self(array_map([$class, "fromString"], $ids));
                        }
                    }',
            ],
            'doNotForgetAssertion' => [
                'code' => '<?php

                class a {
                    public ?int $expr = null;
                }

                /**
                 * @template T as int
                 */
                class b
                {
                    public function test(
                        a $_
                    ): void {
                    }
                }

                class c
                {
                    public static function analyze(
                        a $container,
                        b $test,
                    ): int {
                        $test->test($container);

                        if ($container->expr) {
                            if (random_int(0, 1)) {
                                self::test(
                                    $container,
                                );
                            }
                            return $container->expr;
                        }
                        return 0;
                    }

                    private static function test(
                        a $_,
                    ): void {
                    }
                }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'noCrashTemplateInsideGenerator' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @template T
                     */
                    final class Set
                    {
                        /** @var \Iterator<T> */
                        private \Iterator $values;

                        /**
                         * @param \Iterator<T> $values
                         */
                        public function __construct(\Iterator $values)
                        {
                            $this->values = $values;
                        }

                        /**
                         * @param T $element
                         *
                         * @return self<T>
                         */
                        public function __invoke($element): self
                        {
                            return new self(
                                (
                                    function($values, $element): \Generator {
                                        /** @var T $value */
                                        foreach ($values as $value) {
                                            yield $value;
                                        }

                                        yield $element;
                                    }
                                )($this->values, $element),
                            );
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
            ],
            'templatedPropertyAllowsNull' => [
                'code' => '<?php
                    /**
                     * @template TKey as string|null
                     */
                    class A {
                        /** @var TKey  */
                        public $key;

                        /**
                         * @param TKey $key
                         */
                        public function __construct(?string $key)
                        {
                            $this->key = $key;
                        }
                    }',
            ],
            'templatePropertyWithoutParams' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    class Batch {
                        /**
                         * @var iterable<T>
                         */
                        public iterable $objects = [];

                        /**
                         * @var callable(T): void
                         */
                        public $onEach;

                        public function __construct() {
                            $this->onEach = function (): void {};
                        }
                    }

                    function handle(Batch $message, object $o): void {
                        $fn = $message->onEach;
                        $fn($o);
                    }',
            ],
            'changePropertyTypeOfTemplate' => [
                'code' => '<?php
                    class A {
                        public int $x = 0;
                    }

                    /**
                     * @template T as A
                     * @param T $obj
                     * @param-out T $obj
                     */
                    function foo(A &$obj): void {
                        $obj->x = 1;
                    }',
            ],
            'multipleMatchingObjectsInUnion' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Container {
                        /** @return T */
                        public function get();
                    }

                    /**
                     * @template T
                     * @param array<Container<T>> $containers
                     * @return T
                     */
                    function unwrap(array $containers) {
                        return array_map(
                            fn($container) => $container->get(),
                            $containers
                        )[0];
                    }

                    /**
                     * @param array<Container<int>|Container<string>> $typed_containers
                     */
                    function takesDifferentTypes(array $typed_containers) : void {
                        $ret = unwrap($typed_containers);

                        if (is_string($ret)) {}
                        if (is_int($ret)) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'templateWithLateResolvedType' => [
                'code' => '<?php
                    /**
                     * @template A of Enum::TYPE_*
                     */
                    class Foo {}

                    class Enum
                    {
                        const TYPE_ONE = 1;
                        const TYPE_TWO = 2;
                    }

                    /** @var Foo<Enum::TYPE_ONE> $foo */
                    $foo = new Foo();',
            ],
            'extendedPropertyTypeParameterised' => [
                'code' => '<?php
                    namespace App;

                    use DateTimeImmutable;
                    use Ds\Map;

                    abstract class Z
                    {
                        public function test(): void
                        {
                            $map = $this->createMap();

                            $date = $map->get("test");

                            echo $date->format("Y");
                        }

                        /**
                         * @return Map<string, DateTimeImmutable>
                         */
                        abstract protected function createMap(): Map;
                    }',
            ],
            'looseEquality' => [
                'code' => '<?php

                    /**
                     * @psalm-immutable
                     * @template T of self::READ_UNCOMMITTED|self::READ_COMMITTED|self::REPEATABLE_READ|self::SERIALIZABLE
                     */
                    final class TransactionIsolationLevel
                    {
                        private const READ_UNCOMMITTED = "read uncommitted";
                        private const READ_COMMITTED = "read committed";
                        private const REPEATABLE_READ = "repeatable read";
                        private const SERIALIZABLE = "serializable";

                        /**
                         * @psalm-var T $level
                         */
                        private string $level;

                        /**
                         * @psalm-param T $level
                         */
                        private function __construct(string $level)
                        {
                            $this->level = $level;
                        }

                        /**
                         * @psalm-return self<self::READ_UNCOMMITTED>
                         */
                        public static function readUncommitted(): self
                        {
                            return new self(self::READ_UNCOMMITTED);
                        }

                        /**
                         * @psalm-return T
                         */
                        public function toString(): string
                        {
                            return $this->level;
                        }

                        /**
                         * @psalm-template TResult
                         * @psalm-param pure-callable(self::READ_UNCOMMITTED): TResult $readUncommitted
                         * @psalm-return TResult
                         */
                        public function resolve(callable $readUncommitted) {
                            if ($this->level == self::READ_UNCOMMITTED) {
                                return $readUncommitted($this->level);
                            }

                            throw new \LogicException("bad");
                        }
                    }',
            ],
            'narrowTemplateTypeWithInstanceof' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    /** @template FooOrBarOrNull of Foo|Bar|null */
                    class Resolved
                    {
                        /**
                         * @var FooOrBarOrNull
                         */
                        private $entity = null;

                        /**
                         * @psalm-param FooOrBarOrNull $qux
                         */
                        public function __construct(?object $qux)
                        {
                            if ($qux instanceof Foo) {
                                $this->entity = $qux;
                            }
                        }
                    }',
            ],
            'narrowTemplateOfAGenericClassOrAnotherWithInstanceof' => [
                'code' => '<?php
                    /** @template V */
                    final class Box {
                        /** @param V $v */
                        public function __construct(private mixed $v) {}

                        /** @return V */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }

                    final class Other {}

                    /** @template T of Box<int>|Other */
                    final class Holder {
                        /** @param T $t */
                        public function __construct(Box|Other $t) {
                            if ($t instanceof Box) {
                                echo $t->get();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofChildAfterInstanceofItsGenericParent' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    function f(object $e): void {
                        if (!$e instanceof S) {
                            return;
                        }

                        /** @psalm-check-type-exact $e = S<*> */;

                        if ($e instanceof Project) {
                            /** @psalm-check-type-exact $e = Project */;
                        }
                    }',
            ],
            'instanceofChildAfterConditionalGenericAssertion' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    /** @psalm-assert-if-true S $e */
                    function isS(object $e): bool {
                        return $e instanceof S;
                    }

                    function f(object $e): void {
                        if (isS($e) && $e instanceof Project) {
                            /** @psalm-check-type-exact $e = Project */;
                        }
                    }',
            ],
            'instanceofChildAfterInterveningInstanceof' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /**
                     * @template T of Att
                     * @extends S<T>
                     */
                    abstract class Containing extends S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    function f(object $element): void {
                        if (!$element instanceof S) {
                            throw new Exception();
                        }

                        if ($element instanceof Containing) {
                            echo "containing";
                        }

                        if ($element instanceof Project) {
                            /** @psalm-check-type-exact $element = Project */;
                        }
                    }',
            ],
            'instanceofChildAfterCombiningWithNull' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    function f(object $e, bool $pick): void {
                        if (!$e instanceof S) {
                            return;
                        }

                        $maybe = $pick ? $e : null;
                        if ($maybe instanceof Project) {
                            /** @psalm-check-type-exact $maybe = Project */;
                        }
                    }',
            ],
            'assertedBareGenericParentPreservesNullableChild' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    /** @psalm-assert S $e */
                    function assertS(?object $e): void {
                        if (!$e instanceof S) {
                            throw new Exception();
                        }
                    }

                    function f(?Project $e): void {
                        assertS($e);
                        /** @psalm-check-type-exact $e = Project */;
                    }',
            ],
            'instanceofChildrenInTurnAfterInstanceofTheirGenericParent' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /**
                     * @template A of Att
                     * @template B of Att
                     */
                    abstract class P {}

                    /**
                     * @template T of Att
                     * @extends P<Att, T>
                     */
                    abstract class Passing extends P {}

                    /** @extends Passing<PAtt> */
                    final class OfPassing extends Passing {}

                    /**
                     * @template T of Att
                     * @extends P<PAtt, T>
                     */
                    abstract class Fixing extends P {}

                    /** @extends Fixing<PAtt> */
                    abstract class OfFixing extends Fixing {}

                    function f(object $e): void {
                        if ($e instanceof P && $e instanceof Passing) {
                            /** @psalm-check-type-exact $e = Passing<*> */;

                            if ($e instanceof OfPassing) {
                                /** @psalm-check-type-exact $e = OfPassing */;
                            }
                        }
                    }

                    function g(object $e): void {
                        if ($e instanceof P && $e instanceof Fixing) {
                            if ($e instanceof OfFixing) {
                                /** @psalm-check-type-exact $e = OfFixing */;
                            }
                        }
                    }',
            ],
            'instanceofChildAfterInstanceofItsGenericParentAndAnInterface' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /** @extends S<PAtt> */
                    class Project extends S {}

                    interface I {
                        public function ping(): void;
                    }

                    function f(object $e): void {
                        if ($e instanceof S && $e instanceof I && $e instanceof Project) {
                            /** @psalm-check-type-exact $e = Project&I */;
                            $e->ping();
                        }
                    }',
            ],
            'isAChildAfterIsAOfItsGenericParent' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    function f(object $e): void {
                        if (is_a($e, S::class) && is_a($e, Project::class)) {
                            /** @psalm-check-type-exact $e = Project */;
                        }
                    }',
            ],
            'instanceofInterfaceNarrowsClassTemplateBoundedByUnion' => [
                'code' => '<?php
                    /** @template-covariant T */
                    abstract class Type {}

                    /** @template T of Type */
                    interface WrappingTypeInterface {
                        /** @return T */
                        public function getWrappedType(): Type;
                    }

                    /**
                     * @template-covariant T of object
                     * @extends Type<T>
                     */
                    class ObjectType extends Type {}

                    /**
                     * @template T of ObjectType
                     * @extends Type<mixed>
                     * @implements WrappingTypeInterface<T>
                     */
                    final class GenericType extends Type implements WrappingTypeInterface {
                        /** @param T $t */
                        public function __construct(private Type $t) {}
                        public function getWrappedType(): Type { return $this->t; }
                    }

                    /** @template T of ObjectType|GenericType<ObjectType> */
                    final class TemplateOnly {
                        public Type $wrapped;

                        /** @param T $type */
                        public function __construct(Type $type) {
                            $this->wrapped = $type instanceof WrappingTypeInterface ? $type->getWrappedType() : $type;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'flippedParamsMethodInside' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    abstract class Foo
                    {
                        /** @return Traversable<A, B> */
                        public abstract function getTraversable() : Traversable;

                        /**
                         * @param Foo<B, A> $flipped
                         * @return Traversable<B, A>
                         */
                        public function getFlippedTraversable(Foo $flipped): Traversable
                        {
                            return $flipped->getTraversable();
                        }
                    }',
            ],
            'flippedParamsMethodOutside' => [
                'code' => '<?php
                    /**
                     * @template B
                     * @template A
                     * @param Foo<B, A> $flipped
                     * @return Traversable<B, A>
                     */
                    function getFlippedTraversable(Foo $flipped): Traversable {
                        return $flipped->getTraversable();
                    }

                    /**
                     * @template A
                     * @template B
                     */
                    abstract class Foo
                    {
                        /** @return Traversable<A, B> */
                        public abstract function getTraversable() : Traversable;
                    }',
            ],
            'flippedParamsPropertyInside' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    abstract class Foo
                    {
                        /** @var Traversable<A, B> */
                        public $traversable;

                        /**
                         * @param Foo<B, A> $flipped
                         * @return Traversable<B, A>
                         */
                        public function getFlippedTraversable(Foo $flipped): Traversable
                        {
                            return $flipped->traversable;
                        }
                    }',
            ],
            'flippedParamsPropertyOutside' => [
                'code' => '<?php
                    /**
                     * @template B
                     * @template A
                     * @param Foo<B, A> $flipped
                     * @return Traversable<B, A>
                     */
                    function getFlippedTraversable(Foo $flipped): Traversable {
                        return $flipped->traversable;
                    }

                    /**
                     * @template A
                     * @template B
                     */
                    abstract class Foo
                    {
                        /** @var Traversable<A, B> */
                        public $traversable;
                    }',
            ],
            'simpleTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface F {}

                    /** @param F<mixed> $f */
                    function takesFMixed(F $f) : void {}

                    function sendsF(F $f) : void {
                        takesFMixed($f);
                    }',
            ],
            'arrayCollectionMapInternal' => [
                'code' => '<?php
                    /**
                     * @psalm-template TKey of array-key
                     * @psalm-template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class ArrayCollection
                    {
                        /** @psalm-var array<TKey,T> */
                        private $elements;

                        /** @psalm-param array<TKey,T> $elements */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        /**
                         * @template TNewKey of array-key
                         * @template TNew
                         * @psalm-param array<TNewKey, TNew> $elements
                         * @psalm-return static<TNewKey, TNew>
                         */
                        protected static function createFrom(array $elements)
                        {
                            return new static($elements);
                        }

                        /**
                         * @psalm-template U
                         * @psalm-param Closure(T=):U $func
                         * @psalm-return static<TKey, U>
                         */
                        public function map(Closure $func)
                        {
                            $new_elements = array_map($func, $this->elements);
                            return self::createFrom($new_elements);
                        }
                    }',
            ],
            'arrayCollectionMapExternal' => [
                'code' => '<?php
                    /**
                     * @psalm-template TKey of array-key
                     * @psalm-template T
                     * @psalm-consistent-constructor
                     */
                    class ArrayCollection
                    {
                        /** @psalm-var array<TKey,T> */
                        private $elements;

                        /** @psalm-param array<TKey,T> $elements */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        /**
                         * @psalm-template U
                         * @psalm-param Closure(T=):U $func
                         * @psalm-return ArrayCollection<TKey, U>
                         */
                        public function map(Closure $func)
                        {
                            $new_elements = array_map($func, $this->elements);
                            return Creator::createFrom($new_elements);
                        }
                    }

                    class Creator {
                        /**
                         * @template TNewKey of array-key
                         * @template TNew
                         * @psalm-param array<TNewKey, TNew> $elements
                         * @psalm-return ArrayCollection<TNewKey, TNew>
                         */
                        public static function createFrom(array $elements) {
                            return new ArrayCollection($elements);
                        }
                    }',
            ],
            'templateWithClassConstants' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T of self::A|self::B|self::C
                     */
                    final class Foo
                    {
                        public const A = "aa";
                        public const B = "bb";
                        public const C = "cc";

                        /**
                         * @psalm-var T $level
                         */
                        private string $level;

                        /**
                         * @psalm-param T $level
                         */
                        public function __construct(string $level)
                        {
                            $this->level = $level;
                        }
                    }

                    /**
                     * @psalm-return Foo<Foo::A>
                     */
                    function getFooA(): Foo {
                        return new Foo(Foo::A);
                    }',
            ],
            'callTemplatedMethodOnSameClass' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    class Mapper {
                        /**
                         * @param T $e
                         * @return T
                         */
                        public function foo($e) {
                            return $e;
                        }

                        /**
                         * @param T $e
                         * @return T
                         */
                        public function passthru($e) {
                            return $this->foo($e);
                        }
                    }',
            ],
            'templatedStaticUnion' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-templates
                     */
                    abstract class A {
                        /**
                          * @var T
                          */
                        private $v;

                        /**
                          * @param T $v
                          */
                        final public function __construct($v) {
                            $this->v = $v;
                        }

                        /**
                          * @return static<T>
                          */
                        public function foo(): A {
                            if (rand(0, 1)) {
                                return new static($this->v);
                            } else {
                                return new static($this->v);
                            }
                        }
                    }',
            ],
            'templatedTypeWithLimitGoesIntoTemplatedType' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    abstract class A {}

                    function takesA(A $a) : void {}

                    function foo(A $a) : void {
                        takesA($a);
                    }',
            ],
            'templateIsAComplexMultilineType' => [
                'code' => '<?php
                /**
                 * @template T of array{
                 *    a: string,
                 *    b: int
                 * }
                 */
                class MyContainer {
                    /** @var T */
                    private $value;
                    /** @param T $value */
                    public function __construct($value) {
                        $this->value = $value;
                    }
                    /** @return T */
                    public function getValue() {
                      return $this->value;
                    }
                }',
            ],
            'newWithoutInferredTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-template T2 of object
                     */
                    final class Foo {}

                    $f = new Foo();',
                'assertions' => [
                    '$f' => 'Foo<object>',
                ],
            ],
            'PHP80-weakmapIsGeneric' => [
                'code' => '<?php
                    /** @param WeakMap<Throwable,int> $wm */
                    function isCountable(WeakMap $wm): int {
                        return count($wm);
                    }

                    /**
                     * @param WeakMap<Throwable,int> $wm
                     * @return array{Throwable,int}
                     */
                    function isTraverable(WeakMap $wm): array {
                        foreach ($wm as $k => $v) {
                            return [$k, $v];
                        }
                        throw new RuntimeException;
                    }

                    /**
                     * @param WeakMap<Throwable,int> $wm
                     * @return Traversable<Throwable,int>
                     */
                    function hasAggregateIterator(WeakMap $wm): Traversable {
                        return $wm->getIterator();
                    }

                    /**
                     * @param WeakMap<Throwable,int> $wm
                     */
                    function readsLikeAnArray(WeakMap $wm): int {
                        $ex = new Exception;
                        if (isset($wm[$ex])) {
                            return $wm[$ex];
                        }
                        throw new RuntimeException;
                    }

                    /**
                     * @param WeakMap<Throwable,int> $wm
                     */
                    function writesLikeAnArray(WeakMap $wm): void {
                        $ex = new Exception;
                        $wm[$ex] = 42;
                    }
                ',
            ],
            'combineTwoTemplatedArrays' => [
                'code' => '<?php
                    /** @template T */
                    class Option
                    {
                        /** @param T $v */
                        public function __construct(private $v) {}

                        /**
                         * @template E
                         * @param E $else
                         * @return T|E
                         */
                        public function getOrElse($else)
                        {
                           return rand(0, 1) === 1 ? $this->v : $else;
                        }
                    }

                    $opt = new Option([1, 3]);

                    $b = $opt->getOrElse([2, 4])[0];',
                'assertions' => [
                    '$b===' => '1|2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'generaliseTemplatedString' => [
                'code' => '<?php
                    /** @template TData */
                    class Container {
                        /** @var TData */
                        public $data;

                        /** @param TData $data */
                        public function __construct($data) {
                            $this->data = $data;
                        }
                    }

                    /** @param Container<string> $r */
                    function takesContainer(Container $r): void {
                        $r->data = "David";
                    }

                    $me = new Container("Matthew");

                    takesContainer($me);

                    if ($me->data === "David") {}',
            ],
            'generaliseTemplatedArray' => [
                'code' => '<?php
                    /** @template TData */
                    class Container {
                        /** @var TData */
                        public $data;

                        /** @param TData $data */
                        public function __construct($data) {
                            $this->data = $data;
                        }
                    }

                    /** @param Container<array{name: string}> $r */
                    function takesContainer(Container $r): void {
                        $r->data = ["name" => "David"];
                    }

                    $me = new Container(["name" => "Matthew"]);

                    takesContainer($me);

                    if ($me->data["name"] === "David") {}',
            ],
            'allowCovariantBoundsMismatchSameContainers' => [
                'code' => '<?php
                    /**
                     * @param Collection<Dog> $c
                     * @param Collection<Cat> $d
                     */
                    function bar(Collection $c, Collection $d): Dog|Cat {
                        return foo($c, $d);
                    }

                    /** @template-covariant T of object */
                    interface Collection {
                        /** @return T */
                        public function get(): object;
                    }

                    class Cat {}
                    class Dog {}

                    /**
                     * @template T of object
                     * @param Collection<T> $c
                     * @param Collection<T> $d
                     * @return T
                     */
                    function foo(Collection $c, Collection $d): object {
                        return rand(0, 1) ? $c->get() : $d->get();
                    }',
                    'assertions' => [],
                    'ignored_issues' => [],
                    'php_version' => '8.0',
            ],
            'allowCovariantBoundsMismatchDifferentContainers' => [
                'code' => '<?php
                    /**
                     * @param Collection1<Dog> $c
                     * @param Collection2<Cat> $d
                     */
                    function bar(Collection1 $c, Collection2 $d): Dog|Cat {
                        return foo($c, $d);
                    }

                    /** @template-covariant T of object */
                    interface Collection1 {
                        /** @return T */
                        public function get(): object;
                    }

                    /** @template-covariant T of object */
                    interface Collection2 {
                        /** @return T */
                        public function get(): object;
                    }

                    class Cat {}
                    class Dog {}

                    /**
                     * @template T of object
                     * @param Collection1<T> $c
                     * @param Collection2<T> $d
                     * @return T
                     */
                    function foo(Collection1 $c, Collection2 $d): object {
                        return rand(0, 1) ? $c->get() : $d->get();
                    }',
                    'assertions' => [],
                    'ignored_issues' => [],
                    'php_version' => '8.0',
            ],
            'allowCovariantBoundsMismatchContainerAndObject' => [
                'code' => '<?php
                    /**
                     * @param Collection<Cat> $d
                     */
                    function bar(Dog $c, Collection $d): Dog|Cat {
                        $animal = foo($c, $d);
                        if ($animal instanceof Dog) {}
                        if ($animal instanceof Cat) {}
                        return $animal;
                    }

                    /** @template-covariant T of object */
                    interface Collection {
                        /** @return T */
                        public function get(): object;
                    }

                    class Cat {}
                    class Dog {}

                    /**
                     * @template T of object
                     * @param T $c
                     * @param Collection<T> $d
                     * @return T
                     */
                    function foo(object $c, Collection $d): object {
                        return rand(0, 1) ? $c : $d->get();
                    }',
                    'assertions' => [],
                    'ignored_issues' => [],
                    'php_version' => '8.0',
            ],
            'allowCompatibleGenerics' => [
                'code' => '<?php
                    /** @template T of object */
                    interface A {}

                    /** @template T of object */
                    interface B {}

                    /**
                     * @template T of object
                     * @param A<T> $a
                     * @param B<T> $b
                     */
                    function foo(A $a, B $b): void {}

                    /**
                     * @param A<stdClass> $a
                     * @param B<stdClass> $b
                     */
                    function bar(A $a, B $b): void {
                        foo($a, $b);
                    }',
            ],
            'templateOnDocblockMethod' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     * @method void set(T $value)
                     */
                    class Container
                    {
                        public function __call(string $name, array $args) {}
                    }

                    class A {}
                    function foo(A $a): void {}

                    /** @var Container<A> $container */
                    $container = new Container();
                    $container->set(new A());
                    foo($container->get());
                ',
            ],
            'templateOnDocblockMethodParamsGlobalNamespace' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @method $this plain(TValue $v)
                     * @method $this through(callable(TValue): mixed $callback)
                     * @method $this throughClosure(\Closure(TValue): mixed $callback)
                     */
                    interface I {}

                    /** @param I<string> $p */
                    function f(I $p): void {
                        $p->plain("x");
                        $p->through(fn (string $s): int => 1);
                        $p->throughClosure(fn (string $s): int => 1);
                    }
                ',
            ],
            'templateOnDocblockMethodParamsNamespaced' => [
                'code' => '<?php
                    namespace App\Ns;

                    /**
                     * @template TValue
                     * @method $this plain(TValue $v)
                     * @method $this through(callable(TValue): mixed $callback)
                     * @method $this throughClosure(\Closure(TValue): mixed $callback)
                     * @method $this acceptNullable(?TValue $v = null)
                     * @method $this afterComparison(bool $flag = 1 < 2, ?TValue $v = null)
                     */
                    interface I {}

                    /** @param I<string> $p */
                    function f(I $p): void {
                        $p->plain("x");
                        $p->through(fn (string $s): int => 1);
                        $p->throughClosure(fn (string $s): int => 1);
                        $p->acceptNullable(null);
                        $p->afterComparison(true, "x");
                    }
                ',
            ],
            'classStringMapParamInDocblockMethodOfNamespacedClass' => [
                'code' => '<?php
                    namespace App\Ns;

                    /**
                     * @template T of \stdClass
                     * @method void put(class-string-map<T, T> $map)
                     */
                    interface I {}

                    /** @param I<\stdClass> $p */
                    function f(I $p): void {
                        echo $p::class;
                    }
                ',
            ],
            'explicitClassNamedLikeTemplateInDocblockMethodParam' => [
                'code' => '<?php
                    namespace App\Ns;

                    class TValue {}

                    /**
                     * @template TValue
                     * @method $this keep(\App\Ns\TValue $v)
                     */
                    interface I {}

                    /** @param I<string> $p */
                    function f(I $p): void {
                        $p->keep(new TValue());
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['ReservedWord'],
            ],
            'importAliasNamedLikeClassTemplateInDocblockMethodReturn' => [
                'code' => '<?php
                    namespace Vendor {
                        class Thing {}
                    }

                    namespace App\Ns {
                        use Vendor\Thing as TValue;

                        /**
                         * @template TValue
                         * @method get(): TValue
                         */
                        interface Box {}

                        /** @param Box<int> $box */
                        function f(Box $box): \Vendor\Thing {
                            return $box->get();
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['ReservedWord'],
            ],
            'templateOfAnInterfaceAndATraitNamedLikeAClassCanBeSuppressed' => [
                'code' => '<?php
                    namespace Foo;

                    final class Row {}

                    /**
                     * @template Row
                     * @psalm-suppress ReservedWord
                     */
                    interface Rows {}

                    /**
                     * @template Row
                     * @psalm-suppress ReservedWord
                     */
                    trait HasRows {}

                    final class Table {
                        /** @use HasRows<int> */
                        use HasRows;
                    }',
            ],
            'explicitImportNamedLikeClassTemplateInTheSameNamespaceInDocblockMethodReturn' => [
                'code' => '<?php
                    namespace Project {
                        class Row {}
                    }

                    namespace Project {
                        use Project\Row;

                        /**
                         * @template Row
                         * @method item(): Row
                         */
                        interface Box {}

                        /** @param Box<int> $box */
                        function f(Box $box): Row {
                            return $box->item();
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['ReservedWord'],
            ],
            'importAliasInAPseudoMethodIsNotTheClassTemplateItResolvesTo' => [
                'code' => '<?php
                    namespace {
                        /**
                         * @psalm-purity-template P
                         * @psalm-purity-template D
                         */
                        final class Worker {}
                    }

                    namespace App {
                        use Worker as External;

                        /**
                         * @template Worker
                         * @method work(): External[pure, io]
                         */
                        class Jobs {
                            public function __call(string $name, array $args): mixed {
                                return null;
                            }
                        }

                        /** @param Jobs<int> $jobs */
                        function f(Jobs $jobs): void {
                            $x = $jobs->work();
                            /** @psalm-check-type-exact $x = \Worker[pure, io] */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classTemplateShadowsImportAliasInDocblockMethodParam' => [
                'code' => '<?php
                    namespace Vendor {
                        class Thing {}
                    }

                    namespace App\Ns {
                        use Vendor\Thing as TValue;

                        /**
                         * @template TValue
                         * @method void put(TValue $v)
                         */
                        interface Box {}

                        /** @param Box<int> $box */
                        function f(Box $box): void {
                            $box->put(1);
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['ReservedWord'],
            ],
            'templateOnDocblockMethodOnInterface' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     * @method void set(T $value)
                     */
                    interface Container
                    {
                    }

                    class A {}
                    function foo(A $a): void {}

                    /** @var Container<A> $container */
                    $container->set(new A());
                    foo($container->get());
                ',
            ],
            'refineTemplateTypeOfUnion' => [
                'code' => '<?php
                    /** @psalm-template T as One|Two|Three */
                    class A {
                        /** @param T $t */
                        public function __construct(
                            private object $t
                        ) {}

                        public function foo(): void {
                            if ($this->t instanceof One || $this->t instanceof Two) {}
                        }
                    }

                    final class One {}
                    final class Two {}
                    final class Three {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'refineTemplateTypeOfUnionMoreComplex' => [
                'code' => '<?php
                    /** @psalm-template T as One|Two|Three */
                    class A {
                        /** @param T $t */
                        public function __construct(
                            private object $t
                        ) {}

                        public function foo(): void {
                            if ($this->t instanceof One && rand(0, 1)) {}

                            if ($this->t instanceof Two) {}
                        }
                    }

                    final class One {}
                    final class Two {}
                    final class Three {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issue7825' => [
                'code' => '<?php
                    interface Stub {}
                    interface ProxyQueryInterface {}
                    class MockObject {}
                    /** @phpstan-template T of ProxyQueryInterface */
                    interface PagerInterface {}
                    /** @phpstan-template T of ProxyQueryInterface */
                    class Datagrid
                    {
                        /** @var T */
                        private $query;

                        /** @var PagerInterface<T> */
                        private $pager;

                        /**
                         * @phpstan-param T                 $query
                         * @phpstan-param PagerInterface<T> $pager
                         */
                        public function __construct(
                            ProxyQueryInterface $query,
                            PagerInterface $pager
                        ) {
                            $this->pager = $pager;
                            $this->query = $query;
                        }
                    }
                    interface FormBuilderInterface {}
                    /** @template T of FieldDescriptionInterface */
                    class FieldDescriptionCollection {}
                    interface FieldDescriptionInterface {}
                    abstract class Test
                    {
                        /** @var Datagrid<ProxyQueryInterface&Stub> */
                        private Datagrid $datagrid;

                        /** @var PagerInterface<ProxyQueryInterface&Stub>&MockObject */
                        private $pager;

                        /** @var ProxyQueryInterface&Stub */
                        private $query;

                        /** @var FieldDescriptionCollection<FieldDescriptionInterface> */
                        private FieldDescriptionCollection $columns;

                        private FormBuilderInterface $formBuilder;

                        /**
                         * @psalm-template RealInstanceType of object
                         * @psalm-param class-string<RealInstanceType> $originalClassName
                         * @psalm-return MockObject&RealInstanceType
                         */
                        abstract protected function createMock(string $originalClassName): MockObject;

                        /**
                         * @psalm-template RealInstanceType of object
                         * @psalm-param    class-string<RealInstanceType> $originalClassName
                         * @psalm-return   Stub&RealInstanceType
                         */
                        abstract protected function createStub(string $originalClassName): Stub;

                        protected function setUp(): void
                        {
                            $this->query = $this->createStub(ProxyQueryInterface::class);
                            $this->columns = new FieldDescriptionCollection();

                            /** @var PagerInterface<ProxyQueryInterface&Stub>&MockObject $pager */
                            $pager = $this->createMock(PagerInterface::class);
                            $this->pager = $pager;
                            $this->datagrid = new Datagrid($this->query, $pager);
                        }
                    }',
            ],
            'complexTypes' => [
                'code' => '<?php

                /**
                 * @template T
                 */
                class Future {
                    /**
                     * @param T $v
                     */
                    public function __construct(private $v) {}
                    /** @return T */
                    public function get() { return $this->v; }
                }


                /**
                 * @template TTObject
                 *
                 * @extends Future<ArrayObject<int, TTObject>>
                 */
                class FutureB extends Future {
                    /** @param TTObject $data */
                    public function __construct($data) { parent::__construct(new ArrayObject([$data])); }
                }

                $a = new FutureB(123);

                $r = $a->get();',
                'assertions' => [
                    '$a===' => 'FutureB<123>',
                    '$r===' => 'ArrayObject<int, 123>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'return TemplatedClass<static>' => [
                'code' => '<?php

                    /**
                     * @template-covariant A
                     * @psalm-immutable
                     */
                    final class Maybe
                    {
                        /**
                         * @param null|A $value
                         */
                        public function __construct(private $value = null) {}

                        /**
                         * @template B
                         * @param B $value
                         * @return Maybe<B>
                         *
                         * @psalm-pure
                         */
                        public static function just($value): self
                        {
                            return new self($value);
                        }
                    }

                    abstract class Test
                    {
                        final private function __construct() {}

                        /** @return Maybe<static> */
                        final public static function create(): Maybe
                        {
                            return Maybe::just(new static());
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'return list<static> created in a static method of another class' => [
                'code' => '<?php

                    final class Lister
                    {
                        /**
                         * @template B
                         * @param B $value
                         * @return list<B>
                         *
                         * @psalm-pure
                         */
                        public static function mklist($value): array
                        {
                            return [ $value ];
                        }
                    }

                    abstract class Test
                    {
                        final private function __construct() {}

                        /** @return list<static> */
                        final public static function create(): array
                        {
                            return Lister::mklist(new static());
                        }
                    }',
            ],
            'use TemplatedClass<static> as an intermediate variable inside a method' => [
                'code' => '<?php

                    /**
                     * @template-covariant A
                     * @psalm-immutable
                     */
                    final class Maybe
                    {
                        /**
                         * @param A $value
                         */
                        public function __construct(public $value) {}

                        /**
                         * @template B
                         * @param B $value
                         * @return Maybe<B>
                         *
                         * @psalm-pure
                         */
                        public static function just($value): self
                        {
                            return new self($value);
                        }
                    }

                    abstract class Test
                    {
                        final private function __construct() {}

                        final public static function create(): static
                        {
                            $maybe = Maybe::just(new static());
                            return $maybe->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'static is the return type of an analyzed static method' => [
                'code' => '<?php

                    abstract class A
                    {
                    }

                    final class B extends A
                    {
                        public static function create(): static
                        {
                            return new self();
                        }
                    }

                    final class Service
                    {
                        public function do(): void
                        {
                            $this->acceptA(B::create());
                        }

                        private function acceptA(A $_a): void
                        {
                        }
                    }',
            ],
            'undefined class in function dockblock' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedDocblockClass, UndefinedClass
                     *
                     * @param DoesNotExist<int> $baz
                     */
                    function foobar(DoesNotExist $baz): void {}

                    /**
                     * @psalm-suppress UndefinedDocblockClass, UndefinedClass
                     * @var DoesNotExist
                     */
                    $baz = new DoesNotExist();
                    foobar($baz);',
            ],
            'promoted property with template' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class A {
                        public function __construct(
                            /** @var T */
                            public mixed $t
                        ) {}
                    }

                    $a = new A(5);
                    $t = $a->t;
                ',
                'assertions' => [
                    '$a' => 'A<int>',
                    '$t' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'template of simple type with additional comment without dot' => [
                'code' => '<?php
                    /**
                     * @psalm-template T of string
                     *
                     * lorem ipsum
                     */
                    class Foo {
                        /** @psalm-var T */
                        public string $t;

                        /** @psalm-param T $t */
                        public function __construct(string $t) {
                            $this->t = $t;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function t(): string {
                            return $this->t;
                        }
                    }
                    $t = (new Foo(\'\'))->t();
                ',
                'assertions' => [
                    '$t===' => '\'\'',
                ],
            ],
            'template of simple type with additional comment with dot' => [
                'code' => '<?php
                    /**
                     * @psalm-template T of string
                     *
                     * lorem ipsum.
                     */
                    class Foo {
                        /** @psalm-var T */
                        public string $t;

                        /** @psalm-param T $t */
                        public function __construct(string $t) {
                            $this->t = $t;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function t(): string {
                            return $this->t;
                        }
                    }
                    $t = (new Foo(\'\'))->t();
                ',
                'assertions' => [
                    '$t===' => '\'\'',
                ],
            ],
            'mixedAssignment' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Foo {
                        /** @psalm-var T */
                        protected $value;

                        /** @psalm-param T $value */
                        public function __construct($value)
                        {
                            /** @var T */
                            $value = $this->normalize($value);
                            $this->value = $value;
                        }

                        /**
                         * @psalm-param T $value
                         * @psalm-return T
                         */
                        protected function normalize($value)
                        {
                            return $value;
                        }
                    }
                ',
            ],
            'typesOrderInsideImplementsNotMatter' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /**
                     * @template T
                     * @extends I<T>
                     */
                    interface ExtendedI extends I {}

                    /**
                     * @template T
                     * @implements ExtendedI<T|null>
                     */
                    final class TWithNull implements ExtendedI
                    {
                        /** @param T $_value */
                        public function __construct($_value) {}
                    }

                    /**
                     * @template T
                     * @implements ExtendedI<null|T>
                     */
                    final class NullWithT implements ExtendedI
                    {
                        /** @param T $_value */
                        public function __construct($_value) {}
                    }

                    /** @param I<null|int> $_type */
                    function nullWithInt(I $_type): void {}

                    /** @param I<int|null> $_type */
                    function intWithNull(I $_type): void {}

                    nullWithInt(new TWithNull(1));
                    nullWithInt(new NullWithT(1));
                    intWithNull(new TWithNull(1));
                    intWithNull(new NullWithT(1));',
            ],
            'intersectParentTemplateReturnWithConcreteChildReturn' => [
                'code' => '<?php
                    /**  @template T  */
                    interface Aggregator
                    {
                        /**
                         * @psalm-param T ...$values
                         * @psalm-return T
                         */
                        public function aggregate(...$values): mixed;
                    }

                    /** @implements Aggregator<int|float|null> */
                    final class AverageAggregator implements Aggregator
                    {
                        public function aggregate(...$values): null|int|float
                        {
                            if (!$values) {
                                return null;
                            }
                            return array_sum($values) / count($values);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'preventTemplatedCorrectionBeingWrittenTo' => [
                'code' => '<?php
                    namespace NS;

                    /**
                     * @template TKey
                     * @template TValue
                     */
                    class ArrayCollection {
                        /** @var array<TKey,TValue> */
                        private $data;

                        /** @param array<TKey,TValue> $data */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function addItem($key, $value) : void {
                            $this->data[$key] = $value;
                        }
                    }

                    class Item {}
                    class SubItem extends Item {}
                    class OtherSubItem extends Item {}

                    /**
                     * @param ArrayCollection<int,Item> $i
                     */
                    function takesCollectionOfItems(ArrayCollection $i): void {
                       $i->addItem(10, new OtherSubItem);
                    }

                    $subitem_collection = new ArrayCollection([ new SubItem ]);

                    takesCollectionOfItems($subitem_collection);',
            ],
            'noCrashTemplatedClosure' => [
                'code' => '<?php
                    /**
                     * @template TCallback as Closure():string
                     */
                    class A {
                        /** @var TCallback */
                        private $callback;

                        /** @param TCallback $callback */
                        public function __construct(Closure $callback) {
                            $this->callback = $callback;
                        }

                        /** @param TCallback $callback */
                        public function setCallback(Closure $callback): void {
                            $this->callback = $callback;
                        }
                    }
                    $a = new A(function() { return "a";});
                    $a->setCallback(function() { return "b";});',
            ],
            'classTemplateSelfs' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    class Foo {
                        /** @var class-string<T> */
                        public $T;

                        /**
                         * @param class-string<T> $T
                         */
                        public function __construct(string $T) {
                            $this->T = $T;
                        }

                        /**
                         * @return T
                         * @psalm-suppress MixedMethodCall
                         */
                        public function bar() {
                            $t = $this->T;
                            return new $t();
                        }
                    }

                    class E {
                        /**
                         * @return Foo<self>
                         */
                        public static function getFoo() {
                            return new Foo(__CLASS__);
                        }

                        /**
                         * @return Foo<self>
                         */
                        public static function getFoo2() {
                            return new Foo(self::class);
                        }

                        /**
                         * @return Foo<static>
                         */
                        public static function getFoo3() {
                            return new Foo(static::class);
                        }
                    }

                    class G extends E {}

                    $efoo = E::getFoo();
                    $efoo2 = E::getFoo2();
                    $efoo3 = E::getFoo3();

                    $gfoo = G::getFoo();
                    $gfoo2 = G::getFoo2();
                    $gfoo3 = G::getFoo3();',
            ],
            'constructorLiteralArgsGeneralize' => [
                'code' => '<?php
                    /** @template T */
                    class SomeCollection {
                        /** @param array<T> $c */
                        public function __construct(array $c) {}
                    }

                    /** @param SomeCollection<int> $c */
                    function takesInts(SomeCollection $c): void {}

                    takesInts(new SomeCollection([1, 2, 3]));',
            ],
            'nullReturnedForATemplateThatTakesNull' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template TNullable of ?stdClass
                     * @template TNested of T
                     * @template TNestedNullable of TNullable
                     */
                    final class Cache {
                        /** @return T */
                        public function unbounded() {
                            return null;
                        }

                        /** @return TNullable */
                        public function nullable() {
                            return null;
                        }

                        /** @return TNested */
                        public function nested() {
                            return null;
                        }

                        /** @return TNestedNullable */
                        public function nestedNullable() {
                            return null;
                        }

                        /** @return stdClass|T */
                        public function inAUnion() {
                            return null;
                        }

                        /** @return T&TNested */
                        public function intersected() {
                            return null;
                        }
                    }',
            ],
            'partialGenericTypeFillsTemplateDefaults' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TA
                     * @template TB of string = \'pivot\'
                     */
                    abstract class Rel {
                        /** @return TA */
                        public function a(): mixed {
                            throw new Exception();
                        }

                        /** @return TB */
                        public function acc(): string {
                            throw new Exception();
                        }
                    }

                    /**
                     * @psalm-mutable
                     * @template T
                     * @template U = list<T>
                     */
                    abstract class Pair {
                        /** @return U */
                        public function u(): mixed {
                            throw new Exception();
                        }
                    }

                    /** @psalm-immutable */
                    class Pivot {}

                    /** @psalm-immutable */
                    final class MorphPivot extends Pivot {}

                    /**
                     * @psalm-mutable
                     * @template TRelated of object
                     * @template TDeclaring of object
                     * @template-covariant TPivot of Pivot = Pivot
                     */
                    class BelongsToMany {
                        /** @return TPivot */
                        public function pivot(): object {
                            throw new Exception();
                        }
                    }

                    /**
                     * @psalm-mutable
                     * @template TRelated of object
                     * @template TDeclaring of object
                     * @template-covariant TPivot of Pivot = MorphPivot
                     * @extends BelongsToMany<TRelated, TDeclaring, TPivot>
                     */
                    class MorphToMany extends BelongsToMany {}

                    /** @psalm-mutable */
                    final class Team {
                        /** @return BelongsToMany<Team, $this> */
                        public function users(): BelongsToMany {
                            throw new Exception();
                        }

                        /** @return MorphToMany<Team, $this> */
                        public function tags(): MorphToMany {
                            throw new Exception();
                        }
                    }

                    /** @return Rel<int> */
                    function rel(): Rel {
                        throw new Exception();
                    }

                    /** @var Pair<string> $pair */
                    $pair = null;

                    $a = rel()->a();
                    $acc = rel()->acc();
                    $u = $pair->u();
                    $pivot = (new Team())->users()->pivot();
                    $morph_pivot = (new Team())->tags()->pivot();',
                'assertions' => [
                    '$a===' => 'int',
                    '$acc===' => '\'pivot\'',
                    '$u===' => 'list<string>',
                    '$pivot===' => 'Pivot',
                    '$morph_pivot===' => 'MorphPivot',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'partialGenericPropertiesAndIterationUseTemplateDefaults' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TK of array-key = int
                     * @template TV = string
                     * @implements IteratorAggregate<TK, TV>
                     * @property TV $magic
                     */
                    class Coll implements IteratorAggregate {
                        /** @var TV|null */
                        public mixed $last = null;

                        /** @return Iterator<TK, TV> */
                        public function getIterator(): Iterator {
                            throw new Exception();
                        }

                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    /**
                     * @psalm-mutable
                     * @template TK of array-key = int
                     * @template TV = string
                     * @extends Coll<TK, TV>
                     */
                    final class ChildColl extends Coll {}

                    /** @return Coll<int> */
                    function coll(): Coll {
                        throw new Exception();
                    }

                    /** @return ChildColl<int> */
                    function childColl(): ChildColl {
                        throw new Exception();
                    }

                    $last = coll()->last;
                    $magic = coll()->magic;
                    $child_last = childColl()->last;

                    $key = null;
                    $value = null;

                    foreach (coll() as $key => $value) {}',
                'assertions' => [
                    '$last===' => 'null|string',
                    '$magic===' => 'string',
                    '$child_last===' => 'null|string',
                    '$key===' => 'int|null',
                    '$value===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatesInferredFromPartialGenericArgument' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TA
                     * @template TB of string = \'pivot\'
                     */
                    final class Rel {}

                    /**
                     * @template X
                     * @template Y of string
                     * @param Rel<X, Y> $r
                     * @return array{X, Y}
                     */
                    function unpackRel(Rel $r): array {
                        throw new Exception();
                    }

                    /** @return Rel<int> */
                    function rel(): Rel {
                        throw new Exception();
                    }

                    $unpacked = unpackRel(rel());',
                'assertions' => [
                    '$unpacked===' => 'list{int, \'pivot\'}',
                ],
            ],
            'newOfClassWithTemplateDefaults' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template T = int
                     */
                    final class Box {}

                    /**
                     * @psalm-mutable
                     * @template T of object = stdClass
                     */
                    final class OBox {
                        /** @param T|null $t */
                        public function __construct(?object $t = null) {}
                    }

                    /**
                     * @psalm-mutable
                     * @template TA
                     * @template TB = string
                     */
                    final class Pair {
                        /** @param TA $a */
                        public function __construct(mixed $a) {}
                    }

                    /**
                     * @psalm-mutable
                     * @template T of int = int
                     * @psalm-purity-template C(pure) <= io
                     */
                    final class Gen {
                        /** @param T $t */
                        public function __construct(int $t) {}
                    }

                    $box = new Box();
                    $obox = new OBox();
                    $inferred_obox = new OBox(new Exception());
                    $pair = new Pair(1);
                    $gen = new Gen(5);',
                'assertions' => [
                    '$box===' => 'Box<int>',
                    '$obox===' => 'OBox<stdClass>',
                    '$inferred_obox===' => 'OBox<Exception>',
                    '$pair===' => 'Pair<1, string>',
                    '$gen===' => 'Gen[io]<5>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByItselfWithADefault' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    final class Version implements Comparable {}

                    /** @template T of Comparable<T> = Version */
                    abstract class Repository {}

                    function f(Repository $repository): void {}',
            ],
            'classTemplateDefaultUsingKeyOfAnEarlierTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T of array
                     * @template K of array-key = key-of<T>
                     */
                    final class Keyed {
                        /** @return K */
                        public function key(): int|string {
                            throw new Exception();
                        }
                    }

                    /** @param Keyed<array{a: int}> $keyed */
                    function keyOf(Keyed $keyed): string {
                        return $keyed->key();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfReferencingTemplateDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template T
                     * @template TNext of Node = Node<T>
                     * @template TKey of array-key = key-of<self::MAP>
                     */
                    final class Node {
                        public const MAP = ["a" => 1];

                        /** @return TNext */
                        public function next(): Node {
                            throw new Exception();
                        }

                        /** @return T */
                        public function value(): mixed {
                            throw new Exception();
                        }
                    }

                    /** @return Node<int> */
                    function node(): Node {
                        throw new Exception();
                    }

                    $node = node();
                    $value = node()->next()->next()->value();',
                'assertions' => [
                    '$node===' => 'Node<int, Node<int>, \'a\'>',
                    '$value===' => 'int',
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.0',
            ],
            'selfReferencingTemplateDefaultIsExpandedOneLevelDeep' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T
                     * @template TNext of Node = Node<T>
                     * @template TKey of string = key-of<self::MAP>
                     */
                    final class Node {
                        public const MAP = ["a" => 1];

                        /** @return TNext */
                        public function next(): Node {
                            throw new Exception();
                        }

                        /** @return TKey */
                        public function key(): string {
                            throw new Exception();
                        }
                    }

                    /** @return Node<int> */
                    function node(): Node {
                        throw new Exception();
                    }

                    $next = node()->next();
                    $key = node()->key();
                    $next_next = $next->next();
                    $next_key = $next->key();',
                'assertions' => [
                    '$next===' => 'Node<int, Node<int>, \'a\'>',
                    '$key===' => '\'a\'',
                    '$next_next===' => 'Node<int, Node<int>, \'a\'>',
                    '$next_key===' => '\'a\'',
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.0',
            ],
            'partialGenericRepeatingItsClassIsFilledAtEachLevel' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T
                     * @template U = string
                     */
                    final class Pair {}

                    class Base {
                        /** @var Pair<Pair<int>, bool>|null */
                        public ?Pair $value = null;
                    }

                    final class Child extends Base {
                        /** @var Pair<Pair<int, string>, bool>|null */
                        public ?Pair $value = null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newThroughAnInheritedConstructorUsesTheDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    class Base {
                        /** @param (callable(): T)|null $cb */
                        public function __construct(?callable $cb = null) {}
                    }

                    /**
                     * @psalm-immutable
                     * @template U = int
                     * @extends Base<U>
                     */
                    final class Child extends Base {}

                    $omitted = new Child();
                    $null = new Child(null);
                    $inferred = new Child(fn(): string => "x");',
                'assertions' => [
                    '$omitted===' => 'Child<int>',
                    '$null===' => 'Child<int>',
                    '$inferred===' => 'Child<\'x\'>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'partialGenericTypeGetsExpandedDefaults' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TModel
                     * @template TAcc of string = self::ACC
                     * @template TKey of array-key = key-of<self::MAP>
                     */
                    final class Rel {
                        public const ACC = "pivot";
                        public const MAP = ["x" => 1, "y" => 2];
                    }

                    /** @var Rel<int> $rel */
                    $rel = null;',
                'assertions' => [
                    '$rel===' => 'Rel<int, \'pivot\', \'x\'|\'y\'>',
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.0',
            ],
            'newIgnoresWhatAnArgumentSaysAboutOtherTemplates' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T = int
                     * @template U
                     */
                    final class Box {
                        /** @param (callable(): T)|list<U> $value */
                        public function __construct(callable|array $value) {}
                    }

                    $box = new Box([true]);',
                'assertions' => [
                    '$box===' => 'Box<int, true>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newInfersFromAnArgumentThatMayBeForTheTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T = int
                     * @template U
                     */
                    final class Either {
                        /** @param (callable(): T)|U $value */
                        public function __construct(mixed $value) {}
                    }

                    /** @var callable $callable */
                    $callable = null;
                    /** @var mixed $mixed */
                    $mixed = null;
                    /** @var Closure|int $closure_or_int */
                    $closure_or_int = null;

                    $from_callable = new Either($callable);
                    $from_mixed = new Either($mixed);
                    $from_int = new Either(5);
                    $from_closure_or_int = new Either($closure_or_int);',
                'assertions' => [
                    '$from_callable===' => 'Either<mixed, callable[impure]>',
                    '$from_mixed===' => 'Either<mixed, mixed>',
                    '$from_int===' => 'Either<int, 5>',
                    '$from_closure_or_int===' => 'Either<mixed, Closure[impure]|int>',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'newLeavesATemplateWithADefaultToLaterCodeThatCanBindIt' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TValue = mixed
                     */
                    final class Promise {
                        public function __construct(?callable $wait = null) {}

                        /** @param TValue $value */
                        public function resolve(mixed $value): void {}
                    }

                    /**
                     * @template T
                     * @param callable(): T $task
                     * @return Promise<T>
                     */
                    function task(callable $task): Promise {
                        $promise = new Promise(fn() => null);
                        $promise->resolve($task());

                        return $promise;
                    }

                    /** @return Promise<string> */
                    function resolved(): Promise {
                        $promise = new Promise();
                        $promise->resolve("x");

                        return $promise;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newLeavesATemplateWithADefaultToLaterCodeAfterATemplateFreeArgument' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template T = int
                     */
                    final class Lazy {
                        /** @param (callable(): T)|null $factory */
                        public function __construct(?callable $factory = null) {}

                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /** @return Lazy<string> */
                    function lazy(): Lazy {
                        $lazy = new Lazy(null);
                        $lazy->set("x");

                        return $lazy;
                    }

                    $unbound = new Lazy(null);',
                'assertions' => [
                    '$unbound===' => 'Lazy<`_0:mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newLeavesATemplateWithADefaultThatLaterCodeNeverFixesToItsBound' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TError of Throwable = RuntimeException
                     */
                    final class Result {
                        public function __construct() {}

                        /** @param TError $error */
                        public function fail(Throwable $error): void {}

                        /** @return TError|null */
                        public function error(): ?Throwable {
                            return null;
                        }
                    }

                    $error = (new Result())->error();',
                'assertions' => [
                    '$error===' => 'Throwable|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newLeavesATemplateWithADefaultNamedInAPublicPropertyToLaterCode' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template T = int
                     */
                    final class Holder {
                        /** @var T|null */
                        public mixed $value = null;

                        public function __construct() {}
                    }

                    /** @return Holder<string> */
                    function holder(): Holder {
                        $holder = new Holder();
                        $holder->value = "x";

                        return $holder;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newLeavesATemplateWithADefaultOnlyAnInheritedMethodTakesToLaterCode' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    abstract class Setter {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /**
                     * @psalm-mutable
                     * @template T = int
                     * @extends Setter<T>
                     */
                    final class Inherited extends Setter {
                        public function __construct() {}
                    }

                    /** @template T */
                    trait SetsIt {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /**
                     * @psalm-mutable
                     * @template T = int
                     */
                    final class FromTrait {
                        /** @use SetsIt<T> */
                        use SetsIt;

                        public function __construct() {}
                    }

                    /** @return Inherited<string> */
                    function inherited(): Inherited {
                        $inherited = new Inherited();
                        $inherited->set("x");

                        return $inherited;
                    }

                    /** @return FromTrait<string> */
                    function fromTrait(): FromTrait {
                        $from_trait = new FromTrait();
                        $from_trait->set("x");

                        return $from_trait;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newWithTemplateFreeConstructorArgumentUsesTheDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T = int
                     */
                    final class Lazy {
                        /** @param (callable(): T)|null $f */
                        public function __construct(?callable $f = null) {}
                    }

                    /**
                     * @psalm-immutable
                     * @template T of object = stdClass
                     */
                    final class OBox {
                        /** @param T|null $t */
                        public function __construct(?object $t = null) {}
                    }

                    /**
                     * @psalm-immutable
                     * @template T = int
                     */
                    final class ByName {
                        /** @param class-string<T>|string|null $c */
                        public function __construct(?string $c = null) {}
                    }

                    /**
                     * @psalm-immutable
                     * @template T = int
                     */
                    final class Two {
                        /**
                         * @param (callable(): T)|null $a
                         * @param (callable(): T)|null $b
                         */
                        public function __construct(?callable $a, ?callable $b) {}
                    }

                    /** @var callable $callable */
                    $callable = null;

                    $omitted = new Lazy();
                    $null = new Lazy(null);
                    $bare_callable = new Lazy($callable);
                    $null_object = new OBox(null);
                    $name = new ByName("foo");
                    $nulls = new Two(null, null);
                    $null_then_bare = new Two(null, $callable);
                    $bare_then_null = new Two($callable, null);',
                'assertions' => [
                    '$omitted===' => 'Lazy<int>',
                    '$null===' => 'Lazy<int>',
                    '$bare_callable===' => 'Lazy<mixed>',
                    '$null_object===' => 'OBox<stdClass>',
                    '$name===' => 'ByName<int>',
                    '$nulls===' => 'Two<int>',
                    '$null_then_bare===' => 'Two<mixed>',
                    '$bare_then_null===' => 'Two<mixed>',
                ],
                'ignored_issues' => ['MixedArgumentTypeCoercion'],
                'php_version' => '8.0',
            ],
            'propertyRedeclaredWithTheDefaultsWrittenOutIsInvariant' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TModel
                     * @template TAcc of string = \'pivot\'
                     */
                    final class Rel {}

                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    abstract class Base {
                        /** @var T|null */
                        public mixed $p = null;

                        /** @var Rel<int>|null */
                        public ?Rel $q = null;
                    }

                    /**
                     * @psalm-mutable
                     * @extends Base<Rel<int>>
                     */
                    final class Sub extends Base {
                        /** @var Rel<int, \'pivot\'>|null */
                        public mixed $p = null;

                        /** @var Rel<int, \'pivot\'>|null */
                        public ?Rel $q = null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'partialGenericWithARequiredArgumentLeftOutKeepsArgumentPositions' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template A
                     * @template B
                     * @template C = int
                     */
                    final class Foo {}

                    /**
                     * @template T1
                     * @template T2
                     * @template T3
                     * @param Foo<T1, T2, T3> $f
                     * @return array{T1, T2, T3}
                     */
                    function unpackFoo(Foo $f): array {
                        throw new Exception();
                    }

                    /** @var Foo<string> $foo */
                    $foo = null;

                    $unpacked = unpackFoo($foo);',
                'assertions' => [
                    '$unpacked===' => 'list{string, mixed, mixed}',
                ],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'emptyTemplateDefaultKeepsTheRestOfTheDocblock' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T of int =
                     * @template U = string
                     */
                    final class A {
                        /** @return T */
                        public function t(): int {
                            throw new Exception();
                        }

                        /** @return U */
                        public function u(): mixed {
                            throw new Exception();
                        }
                    }

                    $t = (new A())->t();
                    $u = (new A())->u();',
                'assertions' => [
                    '$t===' => 'int',
                    '$u===' => 'string',
                ],
                'ignored_issues' => ['InvalidDocblock'],
                'php_version' => '8.0',
            ],
            'bareGenericTypeIgnoresTemplateDefaults' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TM of object = stdClass
                     * @template TN = int
                     */
                    abstract class Res {
                        /** @return TM */
                        public function m(): object {
                            throw new Exception();
                        }

                        /** @return TN */
                        public function n(): mixed {
                            throw new Exception();
                        }
                    }

                    /**
                     * @psalm-mutable
                     * @template TAsync of bool = false
                     */
                    final class PendingRequest {
                        /** @return (TAsync is true ? int : string) */
                        public function get(): mixed {
                            throw new Exception();
                        }

                        /** @return PendingRequest<true> */
                        public function async(): PendingRequest {
                            throw new Exception();
                        }
                    }

                    /**
                     * @psalm-mutable
                     * @template T of string|null = null
                     */
                    abstract class A {
                        /** @var T */
                        public $foo;
                    }

                    function res(): Res {
                        throw new Exception();
                    }

                    function a(): A {
                        throw new Exception();
                    }

                    /** @psalm-mutable */
                    function withAuth(PendingRequest $r): int|string {
                        return $r->get();
                    }

                    $m = res()->m();
                    $n = res()->n();
                    $foo = a()->foo;
                    $plain = withAuth(new PendingRequest());
                    $async = withAuth((new PendingRequest())->async());',
                'assertions' => [
                    '$m===' => 'object',
                    '$n===' => 'mixed',
                    '$foo===' => 'null|string',
                    '$plain===' => 'int|string',
                    '$async===' => 'int|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'methodTemplateDefaultNamingClassTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    interface Promise {
                        /**
                         * @psalm-impure
                         * @template TResult1 = T
                         * @template TResult2 = never
                         * @param (callable(T): TResult1)|null $a
                         * @param (callable(mixed): TResult2)|null $b
                         * @return Promise<TResult1|TResult2>
                         */
                        public function then(?callable $a = null, ?callable $b = null): Promise;
                    }

                    /** @var Promise<int> $p */
                    $p = null;

                    $nulls = $p->then(null, null);
                    $omitted = $p->then();
                    $first = $p->then(fn(int $i): string => (string) $i);
                    $second = $p->then(null, fn(mixed $e): float => 1.0);',
                'assertions' => [
                    '$nulls===' => 'Promise<int>',
                    '$omitted===' => 'Promise<int>',
                    '$first===' => 'Promise<decimal-int-string>',
                    '$second===' => 'Promise<float(1)|int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateDefaultNamingClassTemplateGivenANonCallableArgument' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TValue
                     */
                    final class Coll {
                        /**
                         * @template TResult = TValue
                         * @param (callable(TValue): TResult)|string|null $callback
                         * @return TResult|null
                         */
                        public function max(callable|string|null $callback = null): mixed {
                            return null;
                        }
                    }

                    /** @var Coll<int> $c */
                    $c = null;

                    $omitted = $c->max();
                    $key = $c->max("price");
                    $callback = $c->max(fn(int $i): string => "x");',
                'assertions' => [
                    '$omitted===' => 'int|null',
                    '$key===' => 'int|null',
                    '$callback===' => '\'x\'|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedMethodTemplateDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    abstract class Base {
                        /**
                         * @template R = T
                         * @param (callable(T): R)|null $cb
                         * @return list<R>
                         */
                        public function map(?callable $cb = null): array {
                            return [];
                        }
                    }

                    /** @extends Base<int> */
                    final class Child extends Base {
                        public function map(?callable $cb = null): array {
                            return [];
                        }
                    }

                    /**
                     * @template T
                     */
                    trait MapsT {
                        /**
                         * @template R = T
                         * @param (callable(T): R)|null $cb
                         * @return list<R>
                         */
                        public function tmap(?callable $cb = null): array {
                            return [];
                        }
                    }

                    /** @psalm-mutable */
                    final class UsesT {
                        /** @use MapsT<string> */
                        use MapsT;
                    }

                    $overridden = (new Child())->map();
                    $from_trait = (new UsesT())->tmap();',
                'assertions' => [
                    '$overridden===' => 'list<int>',
                    '$from_trait===' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateDefaultLeavesTemplateInferredFromParamDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TModel of object
                     */
                    abstract class Factory {
                        /**
                         * @template TV = TModel
                         * @param TV|null $v
                         * @return TV
                         */
                        public static function pick(mixed $v = null): mixed {
                            throw new Exception();
                        }
                    }

                    /** @psalm-mutable */
                    final class Req {
                        /**
                         * @template TDefault = null
                         * @param TDefault $default
                         * @return string|TDefault
                         */
                        public function input(string $k, mixed $default = null): mixed {
                            throw new Exception();
                        }

                        /**
                         * @template TAsync of bool = false
                         * @param TAsync $async
                         * @return (TAsync is true ? int : string)
                         */
                        public function send(bool $async = false): mixed {
                            throw new Exception();
                        }
                    }

                    /** @psalm-immutable */
                    final class User {}

                    /** @extends Factory<User> */
                    final class UserFactory extends Factory {}

                    $picked = UserFactory::pick();
                    $input = (new Req())->input("x");
                    $input_with_default = (new Req())->input("x", 5);
                    $sent = (new Req())->send();
                    $sent_async = (new Req())->send(true);',
                'assertions' => [
                    '$picked===' => 'null',
                    '$input===' => 'null|string',
                    '$input_with_default===' => '5|string',
                    '$sent===' => 'string',
                    '$sent_async===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classTemplateBoundUsingTemplateRedeclaredWithAnotherTagPrefix' => [
                'code' => '<?php
                    final class Foo {}

                    /**
                     * @template T
                     * @template U of T
                     * @psalm-template T of object
                     */
                    final class DupBox {
                        /** @param U $u */
                        public function __construct(private object $u) {}

                        /** @return U */
                        public function get(): object {
                            return $this->u;
                        }
                    }

                    $u = (new DupBox(new Foo()))->get();',
                'assertions' => [
                    '$u===' => 'Foo',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'bindTemplateRegardlessOfArgumentOrderWithUnboundNullFirst' => [
                'code' => '<?php
                    final class Foo {}

                    /** @template T of object */
                    final class Pair {
                        /**
                         * @param T|null $a
                         * @param T|null $b
                         */
                        public function __construct(?object $a, ?object $b) {}
                    }

                    final class S {
                        /**
                         * @template T of object
                         * @param T|null $a
                         * @param T|null $b
                         * @return T
                         */
                        public static function s(?object $a, ?object $b): object {
                            throw new \Exception();
                        }
                    }

                    $foo = new Foo();
                    $a = new Pair(null, $foo);
                    $b = new Pair($foo, null);
                    $c = S::s(null, $foo);',
                'assertions' => [
                    '$a' => 'Pair<Foo>',
                    '$b' => 'Pair<Foo>',
                    '$c' => 'Foo',
                ],
            ],
            'bindClassStringTemplateAfterUnboundNull' => [
                'code' => '<?php
                    final class Foo {}

                    /** @template T of object */
                    final class X {
                        /**
                         * @param T|null $a
                         * @param class-string<T> $b
                         */
                        public function __construct(?object $a, string $b) {}
                    }

                    $x = new X(null, Foo::class);',
                'assertions' => [
                    '$x' => 'X<Foo>',
                ],
            ],
            'bindTemplateAfterUnboundArgInConditionalParam' => [
                'code' => '<?php
                    /** @template T of self::* */
                    final class SomeTemplatedClass {
                        public const TYPE1 = "type1";
                        public const TYPE2 = "type2";

                        /**
                         * @param (T is self::TYPE1 ? string : null) $someParam
                         * @param T $type
                         */
                        public function __construct(private ?string $someParam, private string $type) {}

                        /** @return SomeTemplatedClass<self::TYPE1> */
                        public static function create(): self {
                            return new self("some-string", self::TYPE1);
                        }
                    }

                    $r = new SomeTemplatedClass("some-string", SomeTemplatedClass::TYPE1);',
                'assertions' => [
                    '$r===' => 'SomeTemplatedClass<\'type1\'>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateInVarDocblockOfPromotedProperty' => [
                'code' => '<?php
                    /** @template T */
                    final class Foo {
                        public function __construct(
                            /** @var T */
                            public mixed $withVar,
                        ) {}
                    }

                    /** @var Foo<int> $foo */
                    $foo = new Foo(1);
                    $x = $foo->withVar;',
                'assertions' => [
                    '$x===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticReturnFromInterfaceOnGenericClassKeepsTemplateParams' => [
                'code' => '<?php
                    interface CopyInterface {
                        public function copy(): static;
                    }

                    /**
                     * @template T
                     */
                    class Collection implements CopyInterface {
                        /** @var T[] */
                        private $x;

                        /** @param T[] $x */
                        public function __construct($x) {
                            $this->x = $x;
                        }

                        public function copy(): static {
                            return $this;
                        }
                    }

                    /** @param Collection<int> $x */
                    function checkCollection($x): string {
                        return get_class($x);
                    }

                    /** @var Collection<int> $intCollection */
                    $intCollection = new Collection([1]);

                    checkCollection($intCollection->copy());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundReferencesEarlierTemplateInPropertyAndParamDocblock' => [
                'code' => '<?php
                    interface Entity {}
                    final class Customer implements Entity {}

                    /** @template T */
                    interface Dao {}

                    /** @implements Dao<Customer> */
                    final class CustomerDao implements Dao {}

                    /**
                     * @template TModel of Entity
                     * @template TDao of Dao<TModel>
                     */
                    class Cache {}

                    class Test {
                        /** @var Cache<Customer, CustomerDao> */
                        public $c;

                        /** @param Cache<Customer, CustomerDao> $c */
                        public function __construct($c) {
                            $this->c = $c;
                        }
                    }',
            ],
            'classNamedOnlyInATemplateBoundIsKnown' => [
                'code' => '<?php
                    /** @template TArr of array{a: DateTime, b: stdClass} */
                    abstract class Holder {
                        /** @return value-of<TArr> */
                        abstract public function read(): mixed;
                    }

                    /** @return Holder */
                    function holder(): Holder {
                        throw new Exception();
                    }

                    $value = holder()->read();',
                'assertions' => [
                    '$value===' => 'DateTime|stdClass',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodParamBoundByTheReceiverAcceptsTheSameTypeArgument' => [
                'code' => '<?php
                    /** @template T */
                    interface Validator {}

                    /** @implements Validator<int> */
                    final class IntValidator implements Validator {}

                    /** @template T */
                    final class Type {
                        /** @param Validator<T> $v */
                        public function one(Validator $v): void {}

                        /** @param list<Validator<T>> $v */
                        public function many(array $v): void {}
                    }

                    /** @param Type<int> $t */
                    function f(Type $t): void {
                        $t->one(new IntValidator());
                        $t->many([new IntValidator()]);
                    }',
            ],
            'methodParamBoundByTheReceiverAcceptsASubtypeOfACovariantTemplate' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Validator {}

                    /** @implements Validator<positive-int> */
                    final class MaxValue implements Validator {}

                    /** @template T */
                    final class Type {
                        /** @param Validator<T> $v */
                        public function one(Validator $v): void {}
                    }

                    /** @param Type<int> $t */
                    function f(Type $t): void {
                        $t->one(new MaxValue());
                    }',
            ],
            'methodTemplateStillInfersFromTheArgumentOfAnInvariantParam' => [
                'code' => '<?php
                    /** @template T */
                    interface Validator {}

                    /** @implements Validator<positive-int> */
                    final class MaxValue implements Validator {}

                    final class Type {
                        /**
                         * @template U
                         * @param Validator<U> $v
                         * @return U
                         */
                        public function one(Validator $v) {
                            throw new Exception();
                        }
                    }

                    $t = new Type();
                    $r = $t->one(new MaxValue());',
                'assertions' => [
                    '$r===' => 'int<1, max>',
                ],
            ],
            'methodParamOfAReceiverWithoutTypeArgumentsAcceptsAnInvariantArgument' => [
                'code' => '<?php
                    /** @template T */
                    interface Validator {}

                    /** @implements Validator<int> */
                    final class IntValidator implements Validator {}

                    /** @template T */
                    final class Type {
                        /** @param Validator<T> $v */
                        public function one(Validator $v): void {}
                    }

                    function f(Type $t): void {
                        $t->one(new IntValidator());
                    }',
            ],
            'templateFitsAnInvariantParamHoldingTheSameTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @extends Box<T>
                     */
                    final class ChildBox extends Box {}

                    /**
                     * @template T
                     * @param ChildBox<T|null> $box
                     * @return Box<null|T>
                     */
                    function same(ChildBox $box): Box { return $box; }

                    /**
                     * @template T of object
                     * @param Box<T> $box
                     * @return Box<covariant object>
                     */
                    function read(Box $box): Box { return $box; }

                    /**
                     * @template T of object
                     * @param T $value
                     * @return Box<object>
                     */
                    function wrap(object $value): Box { return new Box($value); }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownTemplateOfAnObjectWithoutTypeArgumentsIsUnknown' => [
                'code' => '<?php
                    /** @template T */
                    class Box {}

                    /**
                     * @template T of object
                     * @extends Box<T>
                     */
                    final class ObjectBox extends Box {}

                    /** @param Box<object> $box */
                    function take(Box $box): void {}

                    function f(mixed $box): void {
                        if ($box instanceof ObjectBox) {
                            take($box);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectFitsAKeyArgumentWiderThanArrayKey' => [
                'code' => '<?php
                    final class Raw extends ArrayObject {}

                    /** @extends ArrayObject<array-key, mixed> */
                    final class Typed extends ArrayObject {}

                    /** @return ArrayObject<mixed, mixed> */
                    function raw(): ArrayObject {
                        return new Raw();
                    }

                    /** @return ArrayObject<mixed, mixed> */
                    function typed(): ArrayObject {
                        return new Typed();
                    }

                    /**
                     * @param ArrayObject<array-key, mixed> $object
                     * @return ArrayObject<mixed, mixed>
                     */
                    function generic(ArrayObject $object): ArrayObject {
                        return $object;
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImmutableDependency', 'InvalidTemplateParam', 'MissingTemplateParam'],
            ],
            'objectFitsAnArgumentWiderThanTheBound' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T of Animal */
                    class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @extends Box<Animal> */
                    final class AnimalBox extends Box {}

                    /** @param Box<mixed> $_box */
                    function takesMixed(Box $_box): void {}

                    /** @param Box<object> $_box */
                    function takesObject(Box $_box): void {}

                    /** @param Box<Animal> $box */
                    function give(AnimalBox $animals, Box $box): void {
                        takesMixed($animals);
                        takesObject($animals);
                        takesMixed($box);
                        takesObject($box);
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidTemplateParam'],
            ],
            'objectFitsAnArgumentWiderThanABoundNamingAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V of K
                     */
                    abstract class Pair {}

                    /** @extends Pair<int, int> */
                    final class IntPair extends Pair {}

                    /** @extends Pair<array-key, array-key> */
                    final class KeyPair extends Pair {}

                    /** @param Pair<int, mixed> $_pair */
                    function takesInt(Pair $_pair): void {}

                    /** @param Pair<mixed, mixed> $_pair */
                    function takesAny(Pair $_pair): void {}

                    function give(IntPair $ints, KeyPair $keys): void {
                        takesInt($ints);
                        takesAny($keys);
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidTemplateParam'],
            ],
            'nestedObjectFitsAKeyArgumentWiderThanArrayKey' => [
                'code' => '<?php
                    /** @param ArrayObject<int, ArrayObject<mixed, mixed>> $_object */
                    function takesMixed(ArrayObject $_object): void {}

                    /** @param ArrayObject<int, ArrayObject<array-key, mixed>> $_object */
                    function takesKeys(ArrayObject $_object): void {}

                    /**
                     * @param ArrayObject<int, ArrayObject<array-key, mixed>> $keys
                     * @param ArrayObject<int, ArrayObject<mixed, mixed>> $mixed
                     */
                    function give(ArrayObject $keys, ArrayObject $mixed): void {
                        takesMixed($keys);
                        takesKeys($mixed);
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidTemplateParam'],
            ],
            'objectFitsAnArgumentWithTheTypesOfItsLiteralsAndItsOtherParts' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    /** @param Box<Dog|bool> $_box */
                    function takesDogOrBool(Box $_box): void {}

                    /** @param Box<int|string> $_box */
                    function takesIntOrString(Box $_box): void {}

                    /** @param Box<Suit|null> $_box */
                    function takesSuitOrNull(Box $_box): void {}

                    /**
                     * @param Box<Dog|false> $dog
                     * @param Box<int|"a"> $int
                     * @param Box<Suit::Hearts|null> $suit
                     */
                    function give(Box $dog, Box $int, Box $suit): void {
                        takesDogOrBool($dog);
                        takesIntOrString($int);
                        takesSuitOrNull($suit);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectOfStaticFitsAnArgumentOfStatic' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    class A {
                        /** @param Box<static> $_box */
                        protected function take(Box $_box): void {}

                        /** @param Box<static> $box */
                        public function give(Box $box): void {
                            $this->take($box);
                        }
                    }',
                'assertions' => [],
            ],
            'classStringOfAGenericChildIsThatOfItsParentHoldingItsTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class Envelope {}

                    /** @template T of object */
                    class Handler {}

                    class Foo {}

                    /**
                     * @template T
                     * @extends Handler<Envelope<T>>
                     */
                    class EnvelopeHandler extends Handler {}

                    /**
                     * @template T of Foo
                     * @extends Handler<Envelope<T>>
                     */
                    class FooHandler extends Handler {}

                    /**
                     * @template T
                     * @extends Handler<Envelope<Envelope<T|null>>>
                     */
                    class NestedHandler extends Handler {}

                    /**
                     * @template T of object
                     * @param class-string<Handler<T>> $handler
                     * @return T
                     */
                    function handled(string $handler): object { throw new Exception($handler); }

                    /** @param class-string<Handler<Envelope<mixed>>> $handler */
                    function take(string $handler): void {}

                    $envelope = handled(EnvelopeHandler::class);
                    $foo = handled(FooHandler::class);
                    $nested = handled(NestedHandler::class);
                    take(EnvelopeHandler::class);',
                'assertions' => [
                    '$envelope===' => 'Envelope<mixed>',
                    '$foo===' => 'Envelope<Foo>',
                    '$nested===' => 'Envelope<Envelope<mixed>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownTemplateNestedInTheParentOfAnObjectWithoutTypeArgumentsIsItsBound' => [
                'code' => '<?php
                    /** @template T */
                    class Envelope {}

                    /** @template T of object */
                    class Handler {}

                    class Foo {}

                    /**
                     * @template T of Foo
                     * @extends Handler<Envelope<T>>
                     */
                    class FooHandler extends Handler {}

                    /**
                     * @template T of Foo
                     * @extends Handler<Envelope<list<T>>>
                     */
                    class ListHandler extends Handler {}

                    /**
                     * @template K of array-key
                     * @template V of Foo
                     * @extends Handler<Envelope<array<K, V>>>
                     */
                    class MapHandler extends Handler {}

                    /** @template-contravariant T */
                    interface Sink {}

                    /**
                     * @template T of Foo
                     * @implements Sink<Envelope<T>>
                     */
                    class FooSink implements Sink {}

                    /** @template-covariant T */
                    class ReadEnvelope {}

                    /**
                     * @template T of Foo
                     * @extends Handler<ReadEnvelope<T>>
                     */
                    class ReadHandler extends Handler {}

                    /** @param Handler<ReadEnvelope<Foo>> $handler */
                    function takeRead(Handler $handler): void {}

                    /** @param Handler<Envelope<Foo>> $handler */
                    function takeFoo(Handler $handler): void {}

                    /** @param Handler<Envelope<list<Foo>>> $handler */
                    function takeList(Handler $handler): void {}

                    /** @param Handler<Envelope<array<array-key, Foo>>> $handler */
                    function takeMap(Handler $handler): void {}

                    /** @param Sink<Envelope<Foo>> $sink */
                    function takeSink(Sink $sink): void {}

                    /**
                     * @template U of Foo
                     * @param U $value
                     * @param Handler<Envelope<U>> $handler
                     */
                    function takeWith(Foo $value, Handler $handler): void {}

                    /**
                     * @template U of Foo
                     * @param U $value
                     */
                    function f(mixed $object, Foo $value): void {
                        if ($object instanceof FooHandler) {
                            takeFoo($object);
                            takeWith($value, $object);
                        } elseif ($object instanceof ListHandler) {
                            takeList($object);
                        } elseif ($object instanceof MapHandler) {
                            takeMap($object);
                        } elseif ($object instanceof ReadHandler) {
                            takeRead($object);
                        } elseif ($object instanceof FooSink) {
                            takeSink($object);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newThroughAnInheritedConstructorBindsTheTemplateNestedInItsParam' => [
                'code' => '<?php
                    class Model {}
                    final class User extends Model {}

                    /** @template T of Model */
                    final class Builder {}

                    /** @template TRelated of Model */
                    class Relation {
                        /** @param Builder<TRelated> $query */
                        public function __construct(Builder $query) {}
                    }

                    /**
                     * @template TChild of Model
                     * @extends Relation<TChild>
                     */
                    final class HasMany extends Relation {}

                    /**
                     * @template T of Model
                     * @param Builder<T> $query
                     * @return HasMany<T>
                     */
                    function ofTemplate(Builder $query): HasMany {
                        return new HasMany($query);
                    }

                    /**
                     * @param Builder<User> $query
                     * @return HasMany<User>
                     */
                    function ofUser(Builder $query): HasMany {
                        return new HasMany($query);
                    }',
            ],
            'parentConstructorOfAnAncestorTakesTheTemplateOfTheSubclass' => [
                'code' => '<?php
                    class Model {}

                    /** @template T of Model */
                    final class Builder {}

                    /** @template TRelated of Model */
                    abstract class Relation {
                        /** @param Builder<TRelated> $query */
                        public function __construct(Builder $query) {}
                    }

                    /**
                     * @template TMany of Model
                     * @extends Relation<TMany>
                     */
                    abstract class HasOneOrMany extends Relation {
                        protected string $key;

                        /** @param Builder<TMany> $query */
                        public function __construct(Builder $query) {
                            $this->key = "id";
                            parent::__construct($query);
                        }
                    }

                    /**
                     * @template TChild of Model
                     * @extends HasOneOrMany<TChild>
                     */
                    final class HasMany extends HasOneOrMany {
                        /** @param Builder<TChild> $query */
                        public function __construct(Builder $query) {
                            parent::__construct($query);
                        }
                    }',
            ],
            'templateLeftUnboundByAChildClassFitsAnInvariantParam' => [
                'code' => '<?php
                    /** @template T */
                    interface Enumerable {
                        /** @return static<mixed> */
                        public function pluck();
                    }

                    /**
                     * @template T
                     * @implements Enumerable<T>
                     */
                    abstract class Collection implements Enumerable {
                        /** @return static<mixed> */
                        abstract public function pluck();
                    }

                    abstract class Middlewares extends Collection {}',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'returnedThisHasTheTypeArgumentsOfTheSelfOutType' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @template U
                         * @param U $item
                         * @psalm-self-out self<T|U>
                         * @return self<T|U>
                         */
                        public function add($item): self {
                            return $this;
                        }
                    }',
            ],
            'returnedThisOrNullHasTheTypeArgumentsOfTheSelfOutType' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @template U
                         * @param U $item
                         * @psalm-self-out self<T|U>
                         * @return self<T|U>|null
                         */
                        public function add($item, bool $added): ?self {
                            return $added ? $this : null;
                        }
                    }',
            ],
            'returnedCallGivingThisHasTheTypeArgumentsOfTheSelfOutType' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @return $this */
                        public function touch(): static {
                            return $this;
                        }

                        /**
                         * @template U
                         * @param U $item
                         * @psalm-self-out self<T|U>
                         * @return self<T|U>
                         */
                        public function add($item): self {
                            return $this->touch();
                        }
                    }',
            ],
            'callablePropertyTakingStaticAcceptsThisOfAGenericClass' => [
                'code' => '<?php
                    /** @template T of bool */
                    class Request {
                        /** @var list<callable(static): void> */
                        protected array $callbacks = [];

                        public function send(): void {
                            foreach ($this->callbacks as $callback) {
                                $callback($this);
                            }
                        }
                    }

                    /**
                     * @template TChild of bool
                     * @extends Request<TChild>
                     */
                    final class ChildRequest extends Request {
                        public function sendAgain(): void {
                            foreach ($this->callbacks as $callback) {
                                $callback($this);
                            }
                        }
                    }',
            ],
            'typeArgumentNamingTheTemplateItIsGivenForFitsTheParent' => [
                'code' => '<?php
                    /** @template-covariant TParent */
                    class Node {}

                    /**
                     * @template TParent
                     * @extends Node<TParent>
                     */
                    final class ArrayNode extends Node {
                        /**
                         * @param ArrayNode<ArrayNode<TParent>> $node
                         * @return Node<ArrayNode<TParent>>
                         */
                        public function up(ArrayNode $node): Node {
                            return $node;
                        }
                    }',
            ],
            'propertyHoldingThisAsATypeArgumentMayBeOfTheClassItself' => [
                'code' => '<?php
                    interface ParentNode {}

                    /** @template-covariant TParent of ParentNode|null */
                    class Node {}

                    /**
                     * @template TParent of ParentNode|null
                     * @extends Node<TParent>
                     */
                    class ArrayNode extends Node implements ParentNode {
                        /** @var Node<$this> */
                        protected Node $prototype;

                        /** @param Node<$this> $prototype */
                        public function __construct(Node $prototype) {
                            $this->prototype = $prototype;
                        }

                        public function finish(): void {
                            if ($this->prototype instanceof self) {
                                $this->prototype->finish();
                            }
                        }
                    }',
            ],
            'newObjectOfThisIsBothAssignedAndReturnedInAGenericClass' => [
                'code' => '<?php
                    interface P {}

                    /** @template T of object */
                    class V {
                        /** @param T $p */
                        public function __construct(public object $p) {}
                    }

                    /** @template TParent of P|null */
                    class Def implements P {
                        /** @var V<$this>|null */
                        protected ?V $v = null;

                        /** @return V<$this> */
                        public function assign(): V {
                            return $this->v = new V($this);
                        }

                        /** @return V<static> */
                        public function coalesce(): V {
                            return $this->v ??= new V($this);
                        }

                        /** @return V<$this> */
                        public function returnedFirst(bool $b): V {
                            $v = new V($this);
                            if ($b) {
                                return $v;
                            }
                            $this->v = $v;
                            return new V($this);
                        }
                    }

                    /**
                     * @template TChild of P|null
                     * @extends Def<TChild>
                     */
                    final class FinalDef extends Def {
                        /** @return V<$this> */
                        #[Override]
                        public function assign(): V {
                            return $this->v = new V($this);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'newObjectOfThisIsBothAssignedAndReturnedByAClosureOfAGenericClass' => [
                'code' => '<?php
                    interface P {}

                    /** @template T of object */
                    class V {
                        /** @param T $p */
                        public function __construct(public object $p) {}
                    }

                    /** @template TParent of P|null */
                    class Def implements P {
                        /** @var V<$this>|null */
                        protected ?V $v = null;

                        /** @return Closure(): V<$this> */
                        public function assign(): Closure {
                            return
                                /** @return V<$this> */
                                fn(): V => $this->v = new V($this);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'newObjectOfThisIsBothAssignedAndReturnedWithAnInheritedReturnType' => [
                'code' => '<?php
                    /** @template T of object */
                    class V {
                        /** @param T $p */
                        public function __construct(public object $p) {}
                    }

                    /** @template TItem of object */
                    interface Collection {
                        /** @return V<$this> */
                        public function view(): V;
                    }

                    /**
                     * @template TItem of object
                     * @implements Collection<TItem>
                     */
                    class ListCollection implements Collection {
                        /** @var V<static>|null */
                        public ?V $v = null;

                        #[Override]
                        public function view(): V {
                            return $this->v ??= new V($this);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'newObjectOfThisIsBothAssignedAndReturnedByAMethodOfAGenericTrait' => [
                'code' => '<?php
                    /** @template T of object */
                    class V {
                        /** @param T $p */
                        public function __construct(public object $p) {}
                    }

                    /** @template TItem of object */
                    trait HasView {
                        /** @var V<$this>|null */
                        public ?V $v = null;

                        /** @return V<$this> */
                        public function view(): V {
                            return $this->v ??= new V($this);
                        }
                    }

                    /** @template TOther of object */
                    class Generic {
                        /** @use HasView<TOther> */
                        use HasView;
                    }

                    class NotGeneric {
                        /** @use HasView<stdClass> */
                        use HasView;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'newObjectHoldingThisInAnotherTypeIsBothAssignedAndReturned' => [
                'code' => '<?php
                    /** @template T */
                    class V {
                        /** @param T $p */
                        public function __construct(public mixed $p) {}
                    }

                    /** @template TItem of object */
                    class Def {
                        /** @var V<list<$this>>|null */
                        protected ?V $list = null;

                        /** @var V<V<$this>>|null */
                        protected ?V $nested = null;

                        /** @var V<$this|null>|null */
                        protected ?V $nullable = null;

                        /** @var V<array{$this|null, Def<stdClass>|null}>|null */
                        protected ?V $pair = null;

                        /** @return V<array{$this|null, Def<stdClass>|null}> */
                        public function pair(): V {
                            return $this->pair = new V([$this, null]);
                        }

                        /** @return V<list<$this>> */
                        public function list(): V {
                            return $this->list = new V([$this]);
                        }

                        /** @return V<V<$this>> */
                        public function nested(): V {
                            return $this->nested = new V(new V($this));
                        }

                        /** @return V<$this|null> */
                        public function nullable(): V {
                            return $this->nullable = new V($this);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'newStaticOfAClassWhoseConstructorDoesNotTakeItsTemplateIsStatic' => [
                'code' => '<?php
                    /** @template T */
                    class V {
                        /** @param T $p */
                        public function __construct(public mixed $p) {}
                    }

                    /**
                     * @template TItem of object
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Box {
                        public function __construct() {}

                        public function fresh(): static {
                            return new static();
                        }

                        /** @return V<static> */
                        public function view(): V {
                            return new V(new static());
                        }

                        /** @return list<static> */
                        public function many(): array {
                            return [new static()];
                        }

                        /** @return Closure(): static */
                        public function factory(): Closure {
                            return fn(): static => new static();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'templateNestedInAnInvariantGenericParamOfAConstructorIsInferred' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Map {}

                    /** @template T */
                    class A {
                        /** @param T $t */
                        public function __construct(private mixed $t) {}
                    }

                    /** @template T */
                    class ContainerClass {
                        /** @param Map<int, A<T>> $m */
                        public function __construct(private Map $m) {}
                    }

                    /** @var Map<int, A<string>> $map */
                    $map = new Map();
                    $test = new ContainerClass($map);',
                'assertions' => [
                    '$test===' => 'ContainerClass<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateNestedInAnInvariantGenericParamOfAFunctionIsInferred' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Map {}

                    /** @template T */
                    class A {}

                    /**
                     * @template T
                     * @param Map<int, A<T>> $m
                     * @return T
                     */
                    function f(Map $m) { throw new Exception(); }

                    /** @var Map<int, A<string>> $map */
                    $map = new Map();
                    $r = f($map);',
                'assertions' => [
                    '$r===' => 'string',
                ],
            ],
            'constructorListKeysGeneralize' => [
                'code' => '<?php
                    /** @template TKey */
                    final class KeyedCollection {
                        /** @param array<TKey, mixed> $items */
                        public function __construct(array $items) {}
                    }

                    /** @param KeyedCollection<int> $c */
                    function takesIntKeys(KeyedCollection $c): void {}

                    $fromList = new KeyedCollection(["a", "b"]);
                    takesIntKeys($fromList);',
            ],
            'constructorOfAListVariableGeneralizes' => [
                'code' => '<?php
                    /** @template TKey */
                    final class KeyedCollection {
                        /** @param array<TKey, mixed> $items */
                        public function __construct(array $items) {}
                    }

                    /** @param KeyedCollection<int> $c */
                    function takesIntKeys(KeyedCollection $c): void {}

                    /** @param list<string> $items */
                    function fromListVariable(array $items): void {
                        takesIntKeys(new KeyedCollection($items));
                    }',
            ],
            'newOfTheClassItselfBindsItsTemplatesToTheArguments' => [
                'code' => '<?php
                    interface Item {}

                    /** @template E of Item */
                    class Wrapper
                    {
                        /** @param callable(E) $c */
                        public function __construct(private callable $c) {}

                        /**
                         * @template E_ of Item
                         * @param callable(E_) $c
                         * @return Wrapper<E_>
                         */
                        public static function viaName(callable $c): Wrapper {
                            return new Wrapper($c);
                        }

                        /**
                         * @template E_ of Item
                         * @param callable(E_) $c
                         * @return Wrapper<E_>
                         */
                        public static function viaSelf(callable $c): Wrapper {
                            return new self($c);
                        }

                        /**
                         * @template E_ of Item
                         * @param callable(E_) $c
                         * @return Wrapper<E_>
                         */
                        public function viaInstance(callable $c): Wrapper {
                            return new Wrapper($c);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newOfTheClassItselfWithTheInstancesOwnTemplateKeepsIt' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {
                        /** @param T $item */
                        public function __construct(public object $item) {}

                        /** @return Box<T> */
                        public function copy(): Box {
                            return new Box($this->item);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateNestedInACovariantGenericParamAcceptsASubtype' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template-covariant V
                     */
                    class Map {}

                    /** @template T */
                    class A {}

                    /**
                     * @template T
                     * @extends A<T>
                     */
                    class ChildA extends A {}

                    /**
                     * @template T
                     * @param Map<int, A<T>> $m
                     * @return T
                     */
                    function f(Map $m) { throw new Exception(); }

                    /** @var Map<int, ChildA<string>> $map */
                    $map = new Map();
                    $r = f($map);',
                'assertions' => [
                    '$r===' => 'string',
                ],
            ],
            'templateInferredFromACallbackParamAcceptsATypedCallable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $c
                     */
                    function f(callable $c): void {}

                    /** @var callable(int): void $cb */
                    $cb = function (int $i): void {};
                    f($cb);',
            ],
            'keyOfTemplateNestedInACovariantGenericParamAcceptsASubtype' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template-covariant V
                     */
                    class Map {}

                    /** @template T */
                    class A {}

                    /**
                     * @template T
                     * @extends A<T>
                     */
                    class ChildA extends A {}

                    /**
                     * @template T of array<int, string>
                     * @param Map<int, A<key-of<T>>> $m
                     */
                    function f(Map $m): void {}

                    /** @var Map<int, ChildA<int>> $map */
                    $map = new Map();
                    f($map);',
            ],
            'templateBoundByStaticReadOnThis' => [
                'code' => '<?php
                    /**
                     * @template T of static
                     */
                    class SelfBound {
                        /** @return T */
                        public function get() {
                            throw new Exception();
                        }

                        /** @return T */
                        public static function getStatic() {
                            throw new Exception();
                        }

                        /** @return T */
                        public function viaThis() {
                            return $this->get();
                        }

                        /** @return T */
                        public function chained() {
                            return $this->get()->get()->get();
                        }

                        /** @return T */
                        public function viaStatic() {
                            return static::getStatic();
                        }

                        /** @return T */
                        public function inClosure() {
                            return (fn() => $this->get())();
                        }

                        /** @return T|static */
                        public function inLoop(bool $b) {
                            $x = $this;
                            while ($b) {
                                $x = $x->get();
                            }
                            return $x;
                        }
                    }

                    /**
                     * @template T of static|null
                     */
                    class NullableSelfBound {
                        /** @return T */
                        public function get() {
                            throw new Exception();
                        }

                        /** @return list<T> */
                        public function all() {
                            return [$this->get()];
                        }
                    }',
            ],
            'indexedAccessOfClassTemplatesIsWithinTheValuesOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template Values of non-empty-array<lowercase-string, string>
                     * @template DefaultKey of key-of<Values>
                     */
                    final class SortableList {
                        /**
                         * @param Values $values
                         * @param DefaultKey $defaultKey
                         */
                        public function __construct(
                            private array $values,
                            private string $defaultKey,
                        ) {}

                        /** @return Values[DefaultKey] */
                        public function getDefaultValue(): string {
                            return $this->values[$this->defaultKey];
                        }

                        public function getLength(): int {
                            return strlen($this->values[$this->defaultKey]);
                        }
                    }

                    $value = (new SortableList(["a" => "1", "b" => "2"], "b"))->getDefaultValue();',
                'assertions' => [
                    '$value===' => "'2'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfClassTemplatesIsWithinAUnionOfTheValuesOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template Values of array<string, int|string>
                     * @template Key of key-of<Values>
                     */
                    final class A {
                        /**
                         * @param Values $values
                         * @param Key $key
                         */
                        public function __construct(private array $values, private string $key) {}

                        /** @return Values[Key] */
                        public function get(): int|string {
                            return $this->values[$this->key];
                        }

                        public function scalar(): int|string|float {
                            return $this->values[$this->key];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfClassTemplatesKeepsItsTypeAfterAConditionOnIt' => [
                'code' => '<?php
                    /**
                     * @template Values of array<string, string>
                     * @template Key of key-of<Values>
                     */
                    final class A {
                        /**
                         * @param Values $values
                         * @param Key $key
                         */
                        public function __construct(private array $values, private string $key) {}

                        /** @return Values[Key] */
                        public function get() {
                            $v = $this->values[$this->key];
                            if ($v === "") {
                                echo "empty";
                            }

                            return $v;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOfANullableOrFalsableBoundIsWithinTheNullableOrFalsableType' => [
                'code' => '<?php
                    /**
                     * @template T of ?string
                     * @param T $x
                     */
                    function ret($x): ?string {
                        return $x;
                    }

                    /**
                     * @template T of string|false
                     * @param T $x
                     */
                    function retFalse($x): string|false {
                        return $x;
                    }

                    function takes(?string $s): void {}

                    /**
                     * @template T of ?string
                     * @param T $x
                     */
                    function arg($x): void {
                        takes($x);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOfClassTemplatePassedToItsOwnMethodInAConstructorInheritedByAChild' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Repository {
                        /** @var class-string<T> */
                        protected string $model;

                        public function __construct() {
                            $this->setModel($this->getModel());
                        }

                        /** @return class-string<T> */
                        abstract protected function getModel(): string;

                        /** @param class-string<T> $model */
                        private function setModel(string $model): void {
                            $this->model = $model;
                        }
                    }

                    final class Foo {}

                    /** @extends Repository<Foo> */
                    final class FooRepository extends Repository {
                        protected function getModel(): string {
                            return Foo::class;
                        }
                    }',
            ],
            'classStringPropertyOfAParentReadInAChildIsTheClassStringOfTheBoundClass' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Repository {
                        /** @var class-string<T> */
                        protected string $model;

                        /** @param class-string<T> $model */
                        public function __construct(string $model) {
                            $this->model = $model;
                        }
                    }

                    final class Foo {}

                    /** @extends Repository<Foo> */
                    final class FooRepository extends Repository {
                        /** @return class-string<Foo> */
                        public function getModel(): string {
                            return $this->model;
                        }

                        public function setModel(): void {
                            $this->model = Foo::class;
                        }
                    }

                    $model = (new FooRepository(Foo::class))->getModel();',
                'assertions' => [
                    '$model===' => 'class-string<Foo>',
                ],
            ],
            'classStringOfAnUnboundedTemplatePassedToTheSameTemplateClassString' => [
                'code' => '<?php
                    /** @template T */
                    final class Factory {
                        /** @param class-string<T> $class */
                        public function setClass(string $class): void {}

                        /**
                         * @param Factory<T> $other
                         * @param class-string<T> $class
                         */
                        public function copy(Factory $other, string $class): void {
                            $this->setClass($class);
                            $other->setClass($class);
                        }
                    }

                    /**
                     * @template X
                     * @param Factory<X> $factory
                     * @param class-string<X> $class
                     */
                    function configure(Factory $factory, string $class): void {
                        $factory->setClass($class);
                    }',
            ],
            'classStringOfAnUnboundedTemplateAssignedToItsPromotedProperty' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param class-string<T> $class */
                        public function __construct(private string $class) {}

                        /** @return class-string<T> */
                        public function get(): string {
                            return $this->class;
                        }

                        /** @param class-string<T> $class */
                        public function set(string $class): void {
                            $this->class = $class;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByItselfInTheTypesOfTheMembersOfItsClass' => [
                'code' => '<?php
                    /** @template T of Model<T> */
                    abstract class Model {}

                    /** @template M of Model<M> */
                    interface Finder {
                        /**
                         * @param class-string<M> $class
                         * @return list<M>
                         */
                        public function find(string $class): array;
                    }

                    /** @template M of Model<M> */
                    final class Repository {
                        /** @var array<int, M> */
                        private array $models = [];

                        /** @param M $model */
                        public function add(int $id, Model $model): void {
                            $this->models[$id] = $model;
                        }

                        /** @return ?M */
                        public function get(int $id): ?Model {
                            return $this->models[$id] ?? null;
                        }
                    }',
            ],
            'templateIntersectedInItsOwnBound' => [
                'code' => '<?php
                    /** @template T of Countable */
                    interface Box {}

                    /** @template M of Box<M&Countable> */
                    interface Repository {
                        /** @param M $box */
                        public function add(Box $box): void;

                        /** @param class-string<M> $class */
                        public function find(string $class): void;
                    }

                    /**
                     * @template Q of Box<Q&Countable>
                     * @param Q $box
                     */
                    function add(Box $box): void {}',
            ],
            'templateBoundedByItselfIsInferredFromALaterCallOfANewObject' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Num> */
                    final class Num implements Comparable {}

                    /** @template T of Comparable<T> */
                    final class Sorter {
                        public function __construct() {}

                        /** @param T $item */
                        public function add(Comparable $item): void {}

                        /** @return T */
                        public function first(): Comparable {
                            throw new Exception();
                        }
                    }

                    function f(): Num {
                        $sorter = new Sorter();
                        $sorter->add(new Num());

                        return $sorter->first();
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
            'classStringOfTheTemplateGivenToAnotherInstanceOfTheClassIsNotItsTypeArgument' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Factory {
                        /** @param class-string<T> $class */
                        public function __construct(private string $class) {}

                        /** @param class-string<T> $class */
                        public function setClass(string $class): void { $this->class = $class; }

                        /** @param Factory<DateTimeImmutable> $other */
                        public function copyInto(Factory $other): void {
                            $other->setClass($this->class);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:46 - Argument 1 of Factory::setClass expects class-string<DateTimeImmutable>, but parent type class-string<T:Factory as object> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classStringOfAnotherClassPassedToTheTemplateClassStringOfThis' => [
                'code' => '<?php
                    final class Foo {}

                    /** @template T of object */
                    final class Factory {
                        /** @param class-string<T> $class */
                        public function setClass(string $class): void {}

                        /** @param class-string<Foo> $foo */
                        public function a(string $foo): void {
                            $this->setClass($foo);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:45'
                    . ' - Argument 1 of Factory::setClass expects class-string<T:Factory as object>, but parent type class-string<Foo> provided',
            ],
            'classStringOfAnotherClassAssignedInAChildToTheClassStringPropertyOfTheParent' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Repository {
                        /** @var class-string<T> */
                        protected string $model;

                        /** @param class-string<T> $model */
                        public function __construct(string $model) {
                            $this->model = $model;
                        }
                    }

                    final class Foo {}
                    final class Bar {}

                    /** @extends Repository<Foo> */
                    final class FooRepository extends Repository {
                        public function setModel(): void {
                            $this->model = Bar::class;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'anyClassStringPassedToTheTemplateClassStringOfThis' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Factory {
                        /** @param class-string<T> $class */
                        public function setClass(string $class): void {}

                        /** @param class-string $any */
                        public function b(string $any): void {
                            $this->setClass($any);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:45'
                    . ' - Argument 1 of Factory::setClass expects class-string<T:Factory as object>, but parent type class-string provided',
            ],
            'classStringOfAnotherClassPassedToAReceiverBoundToTheCallersTemplate' => [
                'code' => '<?php
                    final class Foo {}

                    /** @template T of object */
                    final class Factory {
                        /** @param class-string<T> $class */
                        public function setClass(string $class): void {}

                        /**
                         * @param Factory<T> $other
                         * @param class-string<Foo> $foo
                         */
                        public function c(Factory $other, string $foo): void {
                            $other->setClass($foo);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:46'
                    . ' - Argument 1 of Factory::setClass expects class-string<T:Factory as object>, but parent type class-string<Foo> provided',
            ],
            'templateBoundByAClassTemplateOfInt' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $t */
                        public function __construct(public readonly mixed $t) {}

                        /**
                         * @param T $value
                         * @return ($value is scalar ? int : string)
                         */
                        public function measure($value): int|string {
                            return is_scalar($value) ? 1 : "x";
                        }

                        /**
                         * @template U of T
                         * @param U $value
                         * @return U
                         */
                        public function same($value) {
                            return $value;
                        }
                    }

                    /** @param Box<int> $box */
                    function foo(Box $box): void {
                        $box->same("a");
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOutsideTheBoundAsTheDefaultOfATemplateClassString' => [
                'code' => '<?php
                    class Animal {}
                    class Stone {}

                    /** @template T of Animal */
                    class Shelter {
                        /** @var class-string<T> */
                        protected string $species = Stone::class;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'classStringOfTheBoundAsTheClassStringOfATemplate' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Animal {}

                    /** @template T of Animal */
                    class Shelter {
                        /** @var class-string<T> */
                        protected string $species = Animal::class;

                        /** @return T */
                        public function adopt(): Animal {
                            return new ($this->species)();
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:53 - $this->species'
                    . ' expects \'class-string<T:Shelter as Animal>\', parent type \'Animal::class\' provided',
            ],
            'classStringOfTheBoundAsTheDefaultOfANullableTemplateClassString' => [
                'code' => '<?php
                    class Animal {}

                    /** @template T of Animal */
                    class Shelter {
                        /** @var class-string<T>|null */
                        protected ?string $species = Animal::class;
                    }',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'templateBoundByStaticReadOnThisIsTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of static
                     */
                    class SelfBound {
                        /** @return T */
                        public function get() {
                            throw new Exception();
                        }

                        public function test(): int {
                            return $this->get()->get();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36 - The inferred type \'T:SelfBound as SelfBound<T:SelfBound as SelfBound&static>&static',
            ],
            'staticWithOtherTypeArgumentsOfATemplateReceiverIsNotTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Base {
                        /**
                         * @template NewK
                         * @template NewV
                         * @param NewK $k
                         * @param NewV $v
                         * @return static<NewK, NewV>
                         */
                        public function rebuild($k, $v) {
                            throw new Exception();
                        }

                        /** @return static<K, V> */
                        public function same() {
                            return $this;
                        }
                    }

                    /**
                     * @template C of Base<int, string>
                     * @param C $c
                     * @return C
                     */
                    function returnsTheTemplate(Base $c) {
                        return $c->rebuild("x", 1.5);
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'listParamInheritedFromATemplatedParentRejectsAWrongList' => [
                'code' => '<?php
                    /** @template T */
                    abstract class P {
                        /** @param list<string> $x */
                        abstract public function f(array $x): void;
                    }

                    /** @extends P<string> */
                    final class C extends P {
                        /** @inheritDoc */
                        public function f(array $x): void {}
                    }

                    (new C())->f(["a", 1]);',
                'error_message' => 'InvalidArgument',
            ],
            'differentTypesFromTwoConstructionsOfAGenericClassAreNotOneType' => [
                'code' => '<?php
                    class one {}
                    class two {}

                    /** @template TValue */
                    class PagerOnQuery {
                        /** @param ArrayObject<array-key, TValue> $source */
                        public function __construct(protected ArrayObject $source) {
                        }
                    }

                    if (random_int(0, 1)) {
                        $items = new ArrayObject([0 => new one]);
                    } else {
                        $items = new ArrayObject(["test" => new two]);
                    }

                    $pager = new PagerOnQuery($items);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullOfATemplateOfAnObjectBuiltInTheFunction' => [
                'code' => '<?php
                    class Foo {
                        public function go(): void {}
                    }

                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /**
                         * @return T|null
                         */
                        public function get() {
                            return $this->value;
                        }
                    }

                    function f(): void {
                        (new Box(new Foo()))->get()->go();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseOfATemplateOfAnObjectBuiltInTheFunction' => [
                'code' => '<?php
                    class Foo {
                        public function go(): void {}
                    }

                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /**
                         * @return T|false
                         */
                        public function get() {
                            return $this->value;
                        }
                    }

                    function f(): void {
                        (new Box(new Foo()))->get()->go();
                    }',
                'error_message' => 'PossiblyFalseReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseBesideAnIgnoredNullOfATemplate' => [
                'code' => '<?php
                    class Foo {
                        public function go(): void {}
                    }

                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /**
                         * @return T|false|null
                         * @psalm-ignore-nullable-return
                         */
                        public function get() {
                            return $this->value;
                        }
                    }

                    function f(): void {
                        (new Box(new Foo()))->get()->go();
                    }',
                'error_message' => 'PossiblyFalseReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullBesideAnIgnoredFalseOfATemplate' => [
                'code' => '<?php
                    class Foo {
                        public function go(): void {}
                    }

                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /**
                         * @return T|null|false
                         * @psalm-ignore-falsable-return
                         */
                        public function get() {
                            return $this->value;
                        }
                    }

                    function f(): void {
                        (new Box(new Foo()))->get()->go();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureOfAMethodOfAnObjectWithTheTemplatesOfTheCaller' => [
                'code' => '<?php
                    /**
                     * @template S
                     * @template A
                     */
                    final class Iso
                    {
                        /** @var callable(S): A */
                        private $to;

                        /** @param callable(S): A $to */
                        public function __construct(callable $to)
                        {
                            $this->to = $to;
                        }

                        /**
                         * @param S $s
                         * @return A
                         */
                        public function to($s)
                        {
                            return ($this->to)($s);
                        }

                        /**
                         * @template C
                         * @param Iso<A, C> $that
                         */
                        public function compose(Iso $that): void
                        {
                            /** @psalm-trace $f */
                            $f = \Closure::fromCallable([$that, "to"]);
                        }
                    }',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR . 'somefile.php:33:29 - $f: Closure[impure](A:Iso as mixed):C:fn-iso::compose as mixed',
            ],
            'closureOfAMethodOfAGenericObjectTakesItsArgument' => [
                'code' => '<?php
                    /**
                     * @template S
                     * @template A
                     */
                    final class Iso
                    {
                        /** @var callable(S): A */
                        private $to;

                        /** @param callable(S): A $to */
                        public function __construct(callable $to)
                        {
                            $this->to = $to;
                        }

                        /**
                         * @param S $s
                         * @return A
                         */
                        public function to($s)
                        {
                            return ($this->to)($s);
                        }
                    }

                    /** @var Iso<int, string> $iso */
                    $iso = new Iso(fn(int $i): string => (string) $i);
                    $first_class = $iso->to(...);
                    $first_class("not an int");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:30:34 - Argument 1 expects int, but \'not an int\' provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'anotherInstanceOfTheClassWithAKnownTypeInsideItsMethodStillChecksTheArgument' => [
                'code' => '<?php
                    /** @template T */
                    class ArrayList {
                        /** @param T $value */
                        public function add(mixed $value): void {}

                        /** @param ArrayList<int> $ints */
                        public function ints(ArrayList $ints): void
                        {
                            $ints->add("x");
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:40 - Argument 1 of ArrayList::add expects int, but \'x\' provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableOfAReceiverWithTheClassOwnTemplateAsATypeArgumentKeepsItForAMethodWithItsOwnTemplates' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    abstract class Coll {
                        /** @return static<int, TKey> */
                        abstract public function keys(): static;

                        /**
                         * @template TMapValue
                         * @param callable(TValue, TKey): TMapValue $callback
                         * @return static<TKey, TMapValue>
                         */
                        abstract public function map(callable $callback): static;

                        public function m(): void {
                            $this->keys()->map(function (int $key) { return $key; });
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:48 - Argument 1 of Coll::map expects callable[impure](TKey:Coll as array-key, int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'thisOfTheClassKeepsItsOwnTemplateInsideItsMethod' => [
                'code' => '<?php
                    /** @template T */
                    class ArrayList {
                        /** @param T $value */
                        public function add(mixed $value): void {}

                        public function addFive(): void
                        {
                            $this->add(5);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:40 - '
                    . 'Argument 1 of ArrayList::add expects T:ArrayList as mixed, but 5 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'anotherInstanceOfTheClassWithItsOwnTemplateInsideItsMethod' => [
                'code' => '<?php
                    /** @template T */
                    class ArrayList {
                        /** @param T $value */
                        public function add(mixed $value): void {}

                        /** @param ArrayList<T> $other */
                        public function addFive(ArrayList $other): void
                        {
                            $other->add(5);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:41 - '
                    . 'Argument 1 of ArrayList::add expects T:ArrayList as mixed, but 5 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentOfTheClassOwnTemplateGivenToAnotherInstanceWithAKnownTypeStaysRigid' => [
                'code' => '<?php
                    /** @template T */
                    final class Lst {
                        public function takeInt(int $i): void {}

                        /**
                         * @param T $mine
                         * @param Lst<int> $ints
                         */
                        public function f(mixed $mine, Lst $ints): void {
                            $ints->takeInt($mine);
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:44 - '
                    . 'Argument 1 of Lst::takeInt expects int, but parent type T:Lst as mixed provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'listOfTheClassOwnTemplateGivenToAnotherInstanceWithAKnownTypeKeepsItsProvidedType' => [
                'code' => '<?php
                    /** @template T */
                    final class ArrayList {
                        /** @param T $value */
                        public function add(mixed $value): void {}

                        /**
                         * @param list<T> $mine
                         * @param ArrayList<list<int>> $ints
                         */
                        public function f(array $mine, ArrayList $ints): void {
                            $ints->add($mine);
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:40 - '
                    . 'Argument 1 of ArrayList::add expects list<int>, but parent type list<T:ArrayList as mixed> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classTemplateDefaultNamingAnUndefinedClass' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T = Missing
                     */
                    final class C {}',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:24 - Class, interface or enum named Missing does not exist',
            ],
            'partialGenericNextToASelfNamingDefaultChecksItsDefaults' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template A
                     * @template B of string = "pivot"
                     */
                    final class Rel {}

                    /**
                     * @psalm-immutable
                     * @template X
                     * @template Y = Rel<int>
                     * @template Next = Outer<X>
                     */
                    final class Outer {}

                    /** @param Outer<int> $o */
                    function takes(Outer $o): void {}

                    /** @param Outer<int, Rel<int, "other">, Outer<int>> $o */
                    function badDefault(Outer $o): void {
                        takes($o);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'templateInCallableParamOfDocblockMethodOfNamespacedClassRejectsOtherType' => [
                'code' => '<?php
                    namespace App\Ns;

                    /**
                     * @template TValue
                     * @method $this through(callable(TValue): mixed $callback)
                     */
                    interface I {}

                    /** @param I<string> $p */
                    function f(I $p): void {
                        $p->through(fn (int $i): int => $i);
                    }
                ',
                'error_message' => 'Argument 1 of through expects callable[impure](string):mixed, but Closure[pure](int):int provided',
            ],
            'templateParamWithNullDefaultInDocblockMethodOfNamespacedClass' => [
                'code' => '<?php
                    namespace App\Ns;

                    /**
                     * @template TValue
                     * @method $this accept(TValue $v = null)
                     */
                    interface I {}

                    /** @param I<string> $p */
                    function f(I $p): void {
                        $p->accept(null);
                    }
                ',
                'error_message' => 'NullArgument',
            ],
            'restrictTemplateInputWithClassString' => [
                'code' => '<?php
                    /** @template T as object */
                    class Foo
                    {
                        /**
                         * @psalm-var class-string
                         */
                        private $type;

                        /** @var array<T> */
                        private $items;

                        /**
                         * @param T::class $type
                         */
                        public function __construct(string $type)
                        {
                            if (!in_array($type, [A::class, B::class], true)) {
                                throw new \InvalidArgumentException;
                            }
                            $this->type = $type;
                            $this->items = [];
                        }

                        /** @param T $item */
                        public function add($item): void
                        {
                            $this->items[] = $item;
                        }
                    }

                    class A {}
                    class B {}

                    $foo = new Foo(A::class);
                    $foo->add(new B);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:36:31 - Type B should be a subtype of A',
            ],
            'methodParamOfAReceiverInferredByNewKeepsAnInvariantArgumentCheck' => [
                'code' => '<?php
                    /** @template T */
                    interface Validator {}

                    /** @implements Validator<positive-int> */
                    final class PositiveIntValidator implements Validator {}

                    /** @template T */
                    final class Type {
                        /** @param T $t */
                        public function __construct($t) {}

                        /** @param Validator<T> $v */
                        public function one(Validator $v): void {}
                    }

                    (new Type(0))->one(new PositiveIntValidator());',
                'error_message' => 'IncompatibleTypeParameters',
            ],
            'methodParamOfAReceiverWithMixedTypeArgumentKeepsAnInvariantArgumentCheck' => [
                'code' => '<?php
                    /** @template T */
                    interface Validator {}

                    /** @implements Validator<int> */
                    final class IntValidator implements Validator {}

                    /** @template T */
                    final class Type {
                        /** @param Validator<T> $v */
                        public function one(Validator $v): void {}
                    }

                    /** @param Type<mixed> $t */
                    function f(Type $t): void {
                        $t->one(new IntValidator());
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'methodParamOfAReceiverWithoutTypeArgumentsKeepsTheOtherMembersInvariant' => [
                'code' => '<?php
                    /** @template T */
                    interface Validator {}

                    /** @implements Validator<string> */
                    final class StringValidator implements Validator {}

                    /** @template T */
                    final class Type {
                        /** @param Validator<T|int> $v */
                        public function one(Validator $v): void {}
                    }

                    function f(Type $t): void {
                        $t->one(new StringValidator());
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'templateDoesNotFitAnInvariantParamHoldingItsBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $values */
                        public function __construct(public array $values) {}
                    }

                    class Foo {}

                    /**
                     * @template T of Foo
                     * @param Collection<T> $c
                     * @return Collection<Foo>
                     */
                    function widen(Collection $c): Collection {
                        return $c;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:32',
                'error_levels' => ['InvalidReturnType'],
                'php_version' => '8.0',
            ],
            'templateWithoutABoundDoesNotFitAnInvariantMixedParam' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {}

                    /**
                     * @template T
                     * @param Collection<T> $c
                     * @return Collection<mixed>
                     */
                    function widen(Collection $c): Collection {
                        return $c;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
                'error_levels' => ['InvalidReturnType'],
            ],
            'templateDoesNotFitAnInvariantParamHoldingAUnionWithIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {}

                    /**
                     * @template T
                     * @param Collection<T> $c
                     * @return Collection<T|null>
                     */
                    function widen(Collection $c): Collection {
                        return $c;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
                'error_levels' => ['InvalidReturnType'],
            ],
            'thisInAGenericFinalClassIsNotAnInstanceWithOtherTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    class V {
                        /** @param T $p */
                        public function __construct(public mixed $p) {}
                    }

                    /** @template TItem of object */
                    final class Def {
                        /** @var V<Def<Exception>|null>|null */
                        public ?V $v = null;

                        /** @return V<$this|null> */
                        public function assign(): V {
                            return $this->v = new V(null);
                        }
                    }',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeDoesNotFitAnInvariantParamHoldingAUnionWithATemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {}

                    /**
                     * @template T
                     * @param Collection<int> $c
                     * @param T $value
                     * @return Collection<T|int>
                     */
                    function widen(Collection $c, $value): Collection {
                        return $c;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
                'error_levels' => ['InvalidReturnType'],
            ],
            'templateDoesNotFitAnInvariantParamHoldingTheTemplateItIsBoundedBy' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {}

                    /**
                     * @template T of object
                     * @template U of T
                     * @param Collection<U> $c
                     * @param T $value
                     * @return Collection<T>
                     */
                    function widen(Collection $c, object $value): Collection {
                        return $c;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
                'error_levels' => ['InvalidReturnType'],
            ],
            'templateDoesNotFitAnInvariantArgumentHoldingItsBound' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Repository {
                        /** @param T $entity */
                        public function add($entity): void;
                    }

                    /** @param Repository<Foo> $r */
                    function addFoo(Repository $r): void {
                        $r->add(new Foo());
                    }

                    /**
                     * @template T of Foo
                     * @param Repository<T> $r
                     */
                    function pass(Repository $r): void {
                        addFoo($r);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:32',
            ],
            'ownTemplateNestedInTheParentOfAClassStringHasToFitItsBound' => [
                'code' => '<?php
                    /** @template T */
                    class Envelope {}

                    /** @template T of object */
                    class Handler {}

                    class Foo {}

                    /**
                     * @template T of Foo
                     * @extends Handler<Envelope<T>>
                     */
                    class ChildHandler extends Handler {}

                    /** @param class-string<Handler<Envelope<int>>> $handler */
                    function take(string $handler): void {}

                    take(ChildHandler::class);',
                'error_message' => 'Argument 1 of take expects class-string<Handler<Envelope<int>>>, but ChildHandler::class provided',
            ],
            'classStringOfAGenericChildIsNotThatOfAnotherParentType' => [
                'code' => '<?php
                    /** @template T */
                    class Envelope {}

                    /** @template T of object */
                    class Handler {}

                    class Foo {}

                    /**
                     * @template T
                     * @extends Handler<Envelope<T>>
                     */
                    class ChildHandler extends Handler {}

                    /** @param class-string<Handler<Foo>> $handler */
                    function take(string $handler): void {}

                    take(ChildHandler::class);',
                'error_message' => 'Argument 1 of take expects class-string<Handler<Foo>>, but ChildHandler::class provided',
            ],
            'ownTemplateRepeatedInTheParentIsOneType' => [
                'code' => '<?php
                    /** @template T */
                    class Envelope {}

                    /** @template T of object */
                    class Handler {}

                    class Foo {}

                    /**
                     * @template T of Foo|int
                     * @extends Handler<Envelope<array{Envelope<T>, Envelope<T>}>>
                     */
                    class ChildHandler extends Handler {}

                    /** @param Handler<Envelope<array{Envelope<Foo>, Envelope<int>}>> $handler */
                    function take(Handler $handler): void {}

                    /** @param mixed $object */
                    function f($object): void {
                        if ($object instanceof ChildHandler) {
                            take($object);
                        }
                    }',
                'error_message' => 'Argument 1 of take expects Handler<Envelope<list{Envelope<Foo>, Envelope<int>}>>, but ChildHandler provided',
            ],
            'ownTemplateNestedInAnInvariantParentDoesNotFitAWiderUnion' => [
                'code' => '<?php
                    /** @template T */
                    class Envelope {}

                    class Foo {}

                    /** @template T */
                    class Holder {}

                    /**
                     * @template T of Foo
                     * @extends Holder<Envelope<T>>
                     */
                    class FooHolder extends Holder {}

                    /** @param Holder<Envelope<Foo>|null> $holder */
                    function take($holder): void {}

                    /** @param mixed $object */
                    function f($object): void {
                        if ($object instanceof FooHolder) {
                            take($object);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:34 - Argument 1 of take expects Holder<Envelope<Foo>|null>, but FooHolder provided',
            ],
            'ownTemplateNestedInAContravariantParentDoesNotFitAWiderUnion' => [
                'code' => '<?php
                    /** @template T */
                    class Envelope {}

                    class Foo {}

                    /** @template-contravariant T */
                    interface Holder {}

                    /**
                     * @template T of Foo
                     * @implements Holder<Envelope<T>>
                     */
                    class FooHolder implements Holder {}

                    /** @param Holder<Envelope<Foo>|null> $holder */
                    function take($holder): void {}

                    /** @param mixed $object */
                    function f($object): void {
                        if ($object instanceof FooHolder) {
                            take($object);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:34 - Argument 1 of take expects Holder<Envelope<Foo>|null>, but FooHolder provided',
            ],
            'ownTemplateNestedInAContravariantParentIsNotKnownToFitANarrowerType' => [
                'code' => '<?php
                    class Foo {}

                    class ChildFoo extends Foo {}

                    /** @template-contravariant T */
                    interface Holder {}

                    /**
                     * @template T of Foo
                     * @implements Holder<list<T>>
                     */
                    class FooHolder implements Holder {}

                    /** @param Holder<list<ChildFoo>> $holder */
                    function take($holder): void {}

                    /** @param mixed $object */
                    function f($object): void {
                        if ($object instanceof FooHolder) {
                            take($object);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:34 - Argument 1 of take expects Holder<list<ChildFoo>>, but parent type FooHolder provided',
            ],
            'ownTemplateNestedInTheParentIsNotKnownToBeNarrowerThanItsBound' => [
                'code' => '<?php
                    /** @template T */
                    class Envelope {}

                    class Foo {}

                    class ChildFoo extends Foo {}

                    /** @template T */
                    class Holder {}

                    /**
                     * @template T of Foo
                     * @extends Holder<Envelope<T>>
                     */
                    class FooHolder extends Holder {}

                    /** @param Holder<Envelope<ChildFoo>> $holder */
                    function take($holder): void {}

                    /** @param mixed $object */
                    function f($object): void {
                        if ($object instanceof FooHolder) {
                            take($object);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:34 - Argument 1 of take expects Holder<Envelope<ChildFoo>>, but parent type FooHolder provided',
            ],
            'iteratorWithoutTypeArgumentsIsNotAPureTraversable' => [
                'code' => '<?php
                    /** @param Traversable[pure]<mixed, mixed> $values */
                    function take($values): void {}

                    /** @param mixed $object */
                    function f($object): void {
                        if ($object instanceof Iterator) {
                            take($object);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34',
            ],
            'writeOfTemplateBoundAfterInstanceofGenericClass' => [
                'code' => '<?php
                    class Att {}

                    /** @template T of Att */
                    abstract class S {
                        /** @param T $att */
                        abstract public function add(Att $att): void;
                    }

                    function f(object $x): void {
                        if ($x instanceof S) {
                            $x->add(new Att());
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:37',
            ],
            'instanceofChildOfAWrittenGenericParentWithOtherArguments' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    function f(S $e): void {
                        if ($e instanceof Project) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'instanceofChildOfTheExactGenericClassOfAnObject' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    function f(object $e): void {
                        if (get_class($e) === S::class) {
                            if ($e instanceof Project) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'instanceofChildOfTheExactGenericClassAfterInstanceofIt' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    function f(object $e): void {
                        if ($e instanceof S && get_class($e) === S::class) {
                            if ($e instanceof Project) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'instanceofChildAfterAnAssertedGenericParentWithOtherArguments' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /** @template T of Att */
                    abstract class S {}

                    /** @extends S<PAtt> */
                    final class Project extends S {}

                    /** @psalm-assert S $e */
                    function assertS(object $e): void {
                        if (!$e instanceof S) {
                            throw new Exception();
                        }
                    }

                    function f(object $e): void {
                        assertS($e);
                        if ($e instanceof Project) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'instanceofParentThenAssertChildWithStar' => [
                'code' => '<?php
                    class Att {}
                    final class PAtt extends Att {}

                    /**
                     * @template A of Att
                     * @template B of Att
                     */
                    abstract class ParentBox {}

                    /**
                     * @template T of Att
                     * @extends ParentBox<PAtt, T>
                     */
                    abstract class ChildBox extends ParentBox {
                        /** @param T $att */
                        abstract public function put(Att $att): void;
                    }

                    /** @psalm-assert ChildBox<*> $e */
                    function assertChildBox(object $e): void {
                        if (!$e instanceof ChildBox) {
                            throw new Exception();
                        }
                    }

                    function f(object $e): void {
                        if ($e instanceof ParentBox) {
                            assertChildBox($e);
                            $e->put(new Att());
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:30:37',
            ],
            'classTemplateDoesNotFitAnInvariantPropertyHoldingItsBound' => [
                'code' => '<?php
                    /** @template T */
                    class Box {}

                    /**
                     * @template T
                     * @extends Box<T>
                     */
                    final class ChildBox extends Box {}

                    /** @template T of object */
                    final class Holder {
                        /** @var Box<object> */
                        public Box $box;

                        /** @param ChildBox<T> $box */
                        public function __construct(ChildBox $box) {
                            $this->box = $box;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:42',
            ],
            'narrowerObjectDoesNotFitAnArgumentWiderThanTheBound' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T of Animal */
                    class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @extends Box<Dog> */
                    final class DogBox extends Box {}

                    /** @param Box<mixed> $_box */
                    function takesMixed(Box $_box): void {}

                    function give(DogBox $box): void {
                        takesMixed($box);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['InvalidTemplateParam'],
            ],
            'objectWithAnArgumentWiderThanTheBoundDoesNotFitTheBound' => [
                'code' => '<?php
                    class Animal {}
                    class Plant {}

                    /** @template T of Animal */
                    interface Cage {}

                    /** @param Cage<Animal> $_cage */
                    function takesAnimal(Cage $_cage): void {}

                    /** @param Cage<Animal|Plant> $cage */
                    function give(Cage $cage): void {
                        takesAnimal($cage);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['InvalidTemplateParam'],
            ],
            'narrowerKeyDoesNotFitAKeyArgumentWiderThanArrayKey' => [
                'code' => '<?php
                    /** @param ArrayObject<mixed, mixed> $_object */
                    function takesMixed(ArrayObject $_object): void {}

                    /** @param ArrayObject<int, mixed> $object */
                    function give(ArrayObject $object): void {
                        takesMixed($object);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['InvalidTemplateParam'],
            ],
            'valueDoesNotFitAMixedArgumentOfATemplateWithoutABound' => [
                'code' => '<?php
                    /** @param ArrayObject<mixed, mixed> $_object */
                    function takesMixed(ArrayObject $_object): void {}

                    /** @param ArrayObject<array-key, string> $object */
                    function give(ArrayObject $object): void {
                        takesMixed($object);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['InvalidTemplateParam'],
            ],
            'literalDoesNotLetAnotherPartOfAnArgumentBeNarrower' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<Animal|false> $_box */
                    function takesAnimal(Box $_box): void {}

                    /** @param Box<Dog|false> $box */
                    function give(Box $box): void {
                        takesAnimal($box);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'literalDoesNotLetAnArgumentHoldAnotherType' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<Dog|false|null> $_box */
                    function takesNull(Box $_box): void {}

                    /** @param Box<Dog|false> $box */
                    function give(Box $box): void {
                        takesNull($box);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'literalDoesNotLetAnArgumentBeMixed' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<mixed> $_box */
                    function takesMixed(Box $_box): void {}

                    /** @param Box<Dog|false> $box */
                    function give(Box $box): void {
                        takesMixed($box);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'objectOfStaticDoesNotFitAnArgumentOfStaticOrNull' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    class A {
                        /** @param Box<static|null> $_box */
                        protected function take(Box $_box): void {}

                        /** @param Box<static> $box */
                        public function give(Box $box): void {
                            $this->take($box);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'mixedArgumentDoesNotHideAnotherThatIsNotTheSame' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /**
                     * @template K
                     * @template V
                     */
                    interface Pair {}

                    /** @param Pair<int, Animal> $_pair */
                    function takesPair(Pair $_pair): void {}

                    /** @param Pair<mixed, Dog> $pair */
                    function give(Pair $pair): void {
                        takesPair($pair);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'templateDoesNotFitAnArgumentWiderThanItsBound' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T of Animal */
                    class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<object> $_box */
                    function takesObject(Box $_box): void {}

                    /**
                     * @template T of Animal
                     * @param Box<T> $box
                     */
                    function give(Box $box): void {
                        takesObject($box);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['InvalidTemplateParam'],
            ],
            'narrowerObjectDoesNotFitAnArgumentWiderThanABoundNamingAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V of K
                     */
                    abstract class Pair {}

                    /** @extends Pair<array-key, int> */
                    final class IntPair extends Pair {}

                    /** @param Pair<mixed, mixed> $_pair */
                    function takesAny(Pair $_pair): void {}

                    function give(IntPair $ints): void {
                        takesAny($ints);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['InvalidTemplateParam'],
            ],
            'returnedThisDoesNotHaveOtherTypeArgumentsThanTheSelfOutType' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @template U
                         * @param U $item
                         * @psalm-self-out self<U>
                         * @return self<T|U>
                         */
                        public function replace($item): self {
                            return $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36',
                'error_levels' => ['InvalidReturnType'],
            ],
            'returnedCallGivingThisKeepsItsTypeArgumentsDespiteTheSelfOutType' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @template U
                         * @param U $item
                         * @psalm-self-out self<U>
                         * @return $this
                         */
                        public function reset($item): static {
                            return $this;
                        }

                        /**
                         * @psalm-self-out self<int>
                         * @return self<int>
                         */
                        public function ints(): self {
                            return $this->reset("x");
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:36',
                'error_levels' => ['InvalidReturnType'],
            ],
            'returnedThisKeepsTheTypeArgumentsACallGaveItDespiteTheSelfOutType' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @template U
                         * @param U $item
                         * @psalm-self-out self<U>
                         * @return $this
                         */
                        public function reset($item): static {
                            return $this;
                        }

                        /**
                         * @psalm-self-out self<int>
                         * @return self<int>
                         */
                        public function ints(): self {
                            $this->reset("x");
                            return $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:36',
                'error_levels' => ['InvalidReturnType'],
            ],
            'returnedThisKeepsTheTemplatesACallSwappedDespiteTheSelfOutType' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond
                     */
                    final class Pair {
                        /**
                         * @psalm-self-out self<TSecond, TFirst>
                         * @return $this
                         */
                        public function swap(): static {
                            return $this;
                        }

                        /**
                         * @psalm-self-out self<TFirst, TSecond>
                         * @return self<TFirst, TSecond>
                         */
                        public function swapped(): self {
                            $this->swap();
                            return $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:36',
                'error_levels' => ['InvalidReturnType'],
            ],
            'restrictTemplateInputWithTClassBadInput' => [
                'code' => '<?php
                    /** @template T */
                    class Foo
                    {
                        /**
                         * @psalm-var class-string
                         */
                        private $type;

                        /** @var array<T> */
                        private $items;

                        /**
                         * @param T::class $type
                         */
                        public function __construct(string $type)
                        {
                            if (!in_array($type, [A::class, B::class], true)) {
                                throw new \InvalidArgumentException;
                            }
                            $this->type = $type;
                            $this->items = [];
                        }

                        /** @param T $item */
                        public function add($item): void
                        {
                            $this->items[] = $item;
                        }
                    }

                    class A {}
                    class B {}

                    $foo = new Foo(A::class);
                    $foo->add(new B);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:36:31 - Type B should be a subtype of A',
            ],
            'templatedClosureProperty' => [
                'code' => '<?php
                    final class State
                    {}

                    interface Foo
                    {}

                    function type(string ...$_p): void {}

                    /**
                     * @template T
                     */
                    final class AlmostFooMap
                    {
                        /**
                         * @param callable(State):(T&Foo) $closure
                         */
                        public function __construct(callable $closure)
                        {
                            type($closure);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:34 - Argument 1 of type expects string, but callable[impure](State):(T:AlmostFooMap as mixed)&Foo provided',
            ],
            'nullReturnedForATemplateWithANullableNativeReturnType' => [
                'code' => '<?php
                    /** @template T as array|object|string */
                    class Cache9 {
                        /** @var T|null */
                        private $item = null;

                        /** @return T */
                        public function getItem(bool $flag): array|object|string|null
                        {
                            if ($flag) {
                                return null;
                            }
                            return $this->item;
                        }
                    }',
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:40',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByObjectNotReturnedOnEveryPath' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Registry {
                        /** @var T|null */
                        private $service = null;

                        /** @return T */
                        public function get() {
                            if ($this->service !== null) {
                                return $this->service;
                            }
                        }
                    }',
                'error_message' => 'InvalidNullableReturnType',
            ],
            'templateWithNoReturn' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class A {
                        /** @return T */
                        public function foo() {}
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'templateInvalidDocblockArgument' => [
                'code' => '<?php
                    /** @template T as object */
                    class Generic {}

                    /**
                     * @template T
                     * @param T $p
                     * @return Generic<T>
                     */
                    function violate($p) {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'doublyLinkedListBadParam' => [
                'code' => '<?php
                    /** @var SplDoublyLinkedList<string> */
                    $templated_list = new SplDoublyLinkedList();
                    $templated_list->add(5, []);',
                'error_message' => 'InvalidArgument',
            ],
            'copyScopedClassInNamespacedClass' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @template Bar as DOMNode
                     */
                    class Bar {}',
                'error_message' => 'ReservedWord',
            ],
            'templateOfAnInterfaceNamedLikeAClass' => [
                'code' => '<?php
                    namespace Foo;

                    final class Row {}

                    /**
                     * @template Row
                     */
                    interface Rows {}',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21 - Cannot use Row as template name',
            ],
            'templateOfATraitNamedLikeAClass' => [
                'code' => '<?php
                    namespace Foo;

                    final class Row {}

                    /**
                     * @template Row
                     */
                    trait Rows {}',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21 - Cannot use Row as template name',
            ],
            'duplicateTemplateFunction' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Foo
                    {
                        /** @var T */
                        private $value;

                        /**
                         * @template T
                         * @param T $value
                         * @return self<T>
                         */
                        static function of($value): self
                        {
                            return new self($value);
                        }

                        /**
                         * @param T $value
                         */
                        private function __construct($value)
                        {
                            $this->value = $value;
                        }
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'preventDogCatSnafu' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}
                    class Cat extends Animal {}

                    /**
                     * @template T
                     */
                    class Collection {
                        /**
                         * @param T $t
                         */
                        public function add($t) : void {}
                    }

                    /**
                     * @param Collection<Animal> $list
                     */
                    function addAnimal(Collection $list) : void {
                        $list->add(new Cat());
                    }

                    /**
                     * @param Collection<Dog> $list
                     */
                    function takesDogList(Collection $list) : void {
                        addAnimal($list); // this should be an error
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'templateEmptyParamCoercionChangeVariable' => [
                'code' => '<?php
                    namespace NS;
                    use Countable;

                    /** @template T */
                    class Collection
                    {
                        /** @psalm-var iterable<T> */
                        private $data;

                        /** @psalm-param iterable<T> $data */
                        public function __construct(iterable $data = []) {
                            $this->data = $data;
                        }
                    }

                    /** @psalm-param Collection<string> $c */
                    function takesStringCollection(Collection $c): void {}

                    /** @psalm-param Collection<int> $c */
                    function takesIntCollection(Collection $c): void {}

                    $collection = new Collection();

                    takesStringCollection($collection);
                    takesIntCollection($collection);',
                'error_message' => 'InvalidArgument',
            ],
            'argumentExpectsFleshOutTIndexedAccess' => [
                'code' => '<?php
                    /**
                     * @template TData as array
                     */
                    abstract class Row {
                        /**
                         * @var TData
                         */
                        protected $data;

                        /**
                         * @param TData $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @template K as key-of<TData>
                         *
                         * @param K $property
                         *
                         * @return TData[K]
                         */
                        public function __get(string $property) {
                            // validation logic would go here
                            return $this->data[$property];
                        }

                        /**
                         * @template K as key-of<TData>
                         *
                         * @param K $property
                         * @param TData[K] $value
                         */
                        public function __set(string $property, $value) {
                            // data updating would go here
                            $this->data[$property] = $value;
                        }
                    }

                    /** @extends Row<array{id: int, name: string, height: float}> */
                    class CharacterRow extends Row {}

                    $mario = new CharacterRow(["id" => 5, "name" => "Mario", "height" => 3.5]);

                    $mario->ame = "Luigi";',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . "somefile.php:47:29 - Argument 1 of CharacterRow::__set expects 'height'|'id'|'name', but 'ame' provided",
            ],
            'specialiseTypeBeforeReturning' => [
                'code' => '<?php
                    class Base {}
                    class Derived extends Base {}

                    /**
                     * @template T of Base
                     */
                    class Foo {
                        /**
                         * @param T $t
                         */
                        public function __construct ($t) {}
                    }

                    /**
                     * @return Foo<Base>
                     */
                    function returnFooBase() {
                        $f = new Foo(new Derived());
                        takesFooDerived($f);
                        return $f;
                    }

                    /**
                     * @param Foo<Derived> $foo
                     */
                    function takesFooDerived($foo): void {}',
                'error_message' => 'InvalidReturnStatement',
            ],
            'possiblySpecialiseTypeBeforeReturning' => [
                'code' => '<?php
                    class Base {}
                    class Derived extends Base {}

                    /**
                     * @template T of Base
                     */
                    class Foo {
                        /**
                         * @param T $t
                         */
                        public function __construct ($t) {}
                    }

                    /**
                     * @return Foo<Base>
                     */
                    function returnFooBase() {
                        $f = new Foo(new Derived());

                        if (rand(0, 1)) {
                            takesFooDerived($f);
                        }

                        return $f;
                    }

                    /**
                     * @param Foo<Derived> $foo
                     */
                    function takesFooDerived($foo): void {}',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventUseWithMoreSpecificParamInt' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Collection {
                        /** @param T $elem */
                        public function add($elem): void {}
                    }

                    /**
                     * @template T
                     * @param Collection<T> $col
                     */
                    function usesCollection(Collection $col): void {
                        $col->add(456);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'preventUseWithMoreSpecificParamEmptyArray' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Collection {
                        /** @param T $elem */
                        public function add($elem): void {}
                    }

                    /**
                     * @template T
                     * @param Collection<T> $col
                     */
                    function usesCollection(Collection $col): void {
                        $col->add([]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'classTemplateInParamOfStaticMethodRejectsWhatTheImplementingClassDoesNotBindItTo' => [
                'code' => '<?php
                    /** @template T */
                    interface Collection
                    {
                        /**
                         * @param list<T> $items
                         * @return static
                         */
                        public static function from(array $items): static;
                    }

                    /** @implements Collection<int> */
                    final class Ints implements Collection
                    {
                        public static function from(array $items): static { return new self(); }
                    }

                    Ints::from(["a"]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:32 - Argument 1 of Ints::from expects list<int>, but list',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classTemplateInParamOfStaticMethodIsCheckedAgainstTheOverride' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base
                    {
                        /** @param T $value */
                        abstract public static function plain($value): void;
                    }

                    /** @extends Base<int> */
                    final class Strings extends Base
                    {
                        /** @param string $value */
                        public static function plain($value): void {}
                    }',
                'error_message' => "ImplementedParamTypeMismatch - src" . DIRECTORY_SEPARATOR . "somefile.php:13:54 - Argument 1 of Strings::plain has wrong type 'string', expecting 'int' as defined",
            ],
            'classTemplateOfStaticMethodIsNotAnyValueInsideTheClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box
                    {
                        /** @param T $value */
                        public static function take($value): void {}

                        public static function fill(): void
                        {
                            self::take(5);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:40 - Argument 1 of Box::take expects T:Box as mixed, but 5 provided',
            ],
            'classTemplateInTheTypeOfAStaticPropertyIsNotAllowed' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Registry
                    {
                        /** @var T|null */
                        public static $last = null;
                    }',
                'error_message' => 'A class template cannot be used in the type of a static property',
            ],
            'newGenericBecomesPropertyTypeInvalidArg' => [
                'code' => '<?php
                    class B {}
                    class C {}

                    class A {
                        /** @var ArrayCollection<int, B> */
                        public ArrayCollection $b_collection;

                        public function __construct() {
                            $this->b_collection = new ArrayCollection([]);
                            $this->b_collection->add(5, new C());
                        }
                    }

                    /**
                     * @psalm-template TKey
                     * @psalm-template T
                     */
                    class ArrayCollection
                    {
                        /** @var array<TKey,T> */
                        private $elements = [];

                        /** @param array<TKey,T> $elements */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        /**
                         * @param TKey $key
                         * @param T $t
                         */
                        public function add($key, $t) : void {
                            $this->elements[$key] = $t;
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:11:57 - Argument 2 of ArrayCollection::add expects B, but C provided',
            ],
            'preventIteratorAggregateToIterableWithDifferentTypes' => [
                'code' => '<?php
                    class Foo {}

                    class Bar {}

                    /** @param iterable<int, Foo> $foos */
                    function consume(iterable $foos): void {}

                    /** @param IteratorAggregate<int, Bar> $t */
                    function foo(IteratorAggregate $t) : void {
                        consume($t);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'preventPassingToBoundParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Container
                    {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        public function __construct($t)
                        {
                            $this->t = $t;
                        }

                        /**
                         * @param T $t
                         * @return T
                         */
                        protected function makeNew($t)
                        {
                            return $t;
                        }

                        /**
                         * @template U
                         * @param U $u
                         */
                        public function map($u) : void
                        {
                            $this->makeNew($u);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'preventPassingTheClassTemplateOfTheCallerFromAStaticClosureToAnotherInstance' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Box
                    {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $x */
                        public function set(mixed $x): void {}

                        /** @param Box<int> $other */
                        public function pass(Box $other): void
                        {
                            $v = $this->v;
                            $f = static function () use ($other, $v): void {
                                $other->set($v);
                            };
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:45 - Argument 1 of Box::set expects int, but parent type T:Box as mixed provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'bindRedirectedTemplate' => [
                'code' => '<?php
                    /**
                     * @template TIn
                     * @template TOut
                     */
                    final class Map
                    {
                        /** @param Closure(TIn): TOut $c */
                        public function __construct(private Closure $c) {}

                        /**
                         * @template TIn2 as list<TIn>
                         * @param TIn2 $in
                         * @return list<TOut>
                         */
                        public function __invoke(array $in) : array {
                            return array_map(
                                $this->c,
                                $in
                            );
                        }
                    }

                    $m = new Map(fn(int $num) => (string) $num);
                    $m(["a"]);',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'bindClosureParamAccurately' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Collection {
                        /**
                         * @template T
                         * @param Closure(TValue):T $func
                         * @return Collection<TKey,T>
                         */
                        public function map(Closure $func);

                    }

                    /**
                     * @param Collection<int, string> $c
                     */
                    function f(Collection $c): void {
                        $fn = function(int $_p): bool { return true; };
                        $c->map($fn);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'limitTemplateTypeWithSameName' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    abstract class A {}

                    function takesA(A $a) : void {}

                    /** @param A<stdClass> $a */
                    function foo(A $a) : void {
                        takesA($a);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'limitTemplateTypeExtended' => [
                'code' => '<?php

                    /**
                     * @template T as object
                     */
                    abstract class A {}

                    /**
                     * @extends A<stdClass>
                     */
                    class AChild extends A {}

                    function takesA(A $a) : void {}

                    $child = new AChild();
                    takesA($child);',
                'error_message' => 'InvalidArgument',
            ],
            'preventBoundsMismatchDifferentContainers' => [
                'code' => '<?php
                    /**
                     * @param Collection1<Dog> $c
                     * @param Collection2<Cat> $d
                     */
                    function bar(Collection1 $c, Collection2 $d): void {
                        foo($c, $d);
                    }

                    /** @template T of object */
                    interface Collection1 {
                        /** @param T $item */
                        public function add(object $item): void;
                    }

                    /** @template T of object */
                    interface Collection2 {
                        /** @param T $item */
                        public function add(object $item): void;

                        /** @return T */
                        public function get(): object;
                    }

                    class Cat {}
                    class Dog {}

                    /**
                     * @template T of object
                     * @param Collection1<T> $c
                     * @param Collection2<T> $d
                     */
                    function foo(Collection1 $c, Collection2 $d): void {
                        $c->add($d->get());
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'preventBoundsMismatchSameContainers' => [
                'code' => '<?php
                    /**
                     * @param Collection<Dog> $c
                     * @param Collection<Cat> $d
                     */
                    function bar(Collection $c, Collection $d): void {
                        foo($c, $d);
                    }

                    /** @template T of object */
                    interface Collection {
                        /** @param T $item */
                        public function add(object $item): void;

                        /** @return T */
                        public function get(): object;
                    }

                    class Cat {}
                    class Dog {}

                    /**
                     * @template T of object
                     * @param Collection<T> $c
                     * @param Collection<T> $d
                     */
                    function foo(Collection $c, Collection $d): void {
                        $c->add($d->get());
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'preventBoundsMismatchDifferentBoundLevels' => [
                'code' => '<?php
                    /**
                     * @param Collection<Dog> $c
                     */
                    function bar(Collection $c): void {
                        foo($c, new Cat());
                    }

                    /** @template T of object */
                    interface Collection {
                        /** @param T $item */
                        public function add(object $item): void;
                    }

                    class Cat {}
                    class Dog {}

                    /**
                     * @template T of object
                     * @param Collection<T> $c
                     * @param T $d
                     */
                    function foo(Collection $c, object $d): void {
                        $c->add($d);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'invalidTemplateArgumentOnDocblockMethod' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method void set(T $value)
                     */
                    class Container
                    {
                        public function __call(string $name, array $args) {}
                    }

                    class A {}
                    class B {}

                    /** @var Container<A> $container */
                    $container = new Container();
                    $container->set(new B());',
                'error_message' => 'InvalidArgument',
            ],
            'refineTemplateTypeOfUnionAccurately' => [
                'code' => '<?php
                    /** @psalm-template T as One|Two|Three */
                    class A {
                        /** @param T $t */
                        public function __construct(
                            private object $t
                        ) {}

                        /** @return int */
                        public function foo() {
                            if ($this->t instanceof One || $this->t instanceof Two) {
                                return $this->t;
                            }

                            throw new \Exception();
                        }
                    }

                    final class One {}
                    final class Two {}
                    final class Three {}',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:40 - The inferred type \'T:A as One|Two\' ',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'preventMixedNestedCoercion' => [
                'code' => '<?php
                    /** @template T */
                    class MyCollection {
                        /** @param array<T> $members */
                        public function __construct(public array $members) {}
                    }

                    /**
                     * @param MyCollection<string> $c
                     * @return MyCollection<mixed>
                     */
                    function getMixedCollection(MyCollection $c): MyCollection {
                        return $c;
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noCrashOnBrokenTemplate' => [
                'code' => <<<'PHP'
                <?php
                /**
                 * @template TValidationRule of callable>|string
                 */
                class C {}
                PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'partialGenericArgumentIsCheckedAgainstTemplateDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TA
                     * @template TB of string = \'pivot\'
                     */
                    final class Rel {}

                    /** @param Rel<int> $r */
                    function takes(Rel $r): void {}

                    /** @param Rel<int, \'other\'> $r */
                    function f(Rel $r): void {
                        takes($r);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:31 - Argument 1 of takes expects Rel<int, \'pivot\'>, but Rel<int, \'other\'> provided',
            ],
            'partialGenericPropertyIsCheckedAgainstTemplateDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TA
                     * @template TB of string = \'pivot\'
                     */
                    final class Rel {}

                    /** @psalm-mutable */
                    final class Holder {
                        /** @var Rel<int> */
                        public Rel $r;

                        /** @param Rel<int, \'pivot\'> $ok */
                        public function __construct(Rel $ok) {
                            $this->r = $ok;
                        }

                        /** @param Rel<int, \'other\'> $other */
                        public function set(Rel $other): void {
                            $this->r = $other;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:40 - $this->r with declared type \'Rel<int, \'pivot\'>\' cannot be assigned type',
            ],
            'classTemplateDefaultOutsideItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of int = string
                     */
                    abstract class Bad {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:24 - The default string of template T is not within its bound int',
            ],
            'classTemplateDefaultOutsideItsOwnBound' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    final class Version implements Comparable {}

                    /** @implements Comparable<Version> */
                    final class Other implements Comparable {}

                    /** @template T of Comparable<T> = Other */
                    abstract class Repository {}',
                'error_message' => 'The default Other of template T is not within its bound Comparable<Other',
            ],
            'classTemplateDefaultUsingLaterTemplate' => [
                'code' => '<?php
                    /**
                     * @template T = U
                     * @template U = int
                     */
                    abstract class Fwd {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:24 - The default of template T uses template U, which is not declared before it',
            ],
            'interfaceTemplateDefaultOutsideBoundNamingEarlierTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @template U of T = stdClass
                     */
                    interface Corr {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:24 - The default stdClass of template U is not within its bound T:Corr as object',
            ],
            'traitTemplateDefaultUsingItself' => [
                'code' => '<?php
                    /**
                     * @template T = list<T>
                     */
                    trait SelfRef {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:24 - The default of template T uses template T, which is not declared before it',
            ],
            'partialGenericArgumentIsCheckedAgainstNestedDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template A
                     * @template B of string = \'pivot\'
                     */
                    final class Rel {}

                    /**
                     * @psalm-immutable
                     * @template X
                     * @template Y = Rel<int>
                     */
                    final class Outer {}

                    /** @param Outer<int> $o */
                    function takes(Outer $o): void {}

                    /** @param Outer<int, Rel<int, \'other\'>> $o */
                    function f(Outer $o): void {
                        takes($o);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:31 - Argument 1 of takes expects Outer<int, Rel<int, \'pivot\'>>, but Outer<int, Rel<int, \'other\'>> provided',
            ],
            'partialGenericArgumentIsCheckedAgainstComputedDefault' => [
                'code' => '<?php
                    final class Options {
                        /** @var array<string, int> */
                        public const MAP = ["x" => 1, "y" => 2];
                    }

                    /**
                     * @psalm-immutable
                     * @template T
                     * @template U of string = key-of<Options::MAP>
                     */
                    final class Opts {}

                    /** @param Opts<int> $o */
                    function takes(Opts $o): void {}

                    /** @param Opts<int, \'z\'> $o */
                    function f(Opts $o): void {
                        takes($o);
                    }',
                'error_message' => 'Argument 1 of takes expects Opts<int, \'x\'|\'y\'>, but Opts<int, \'z\'> provided',
            ],
            'ancestorBindingWithAPartialGenericIsCheckedOnPropertyAssignment' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TModel
                     * @template TAcc of string = \'pivot\'
                     */
                    final class Rel {}

                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    abstract class Base {
                        /** @var T|null */
                        public mixed $p = null;
                    }

                    /**
                     * @psalm-mutable
                     * @extends Base<Rel<int>>
                     */
                    final class Part extends Base {}

                    /** @param Rel<int, \'other\'> $other */
                    function f(Part $part, Rel $other): void {
                        $part->p = $other;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:36 - $part->p with declared type \'Rel<int, \'pivot\'>|null\' cannot be assigned type',
            ],
            'ancestorBindingWithAPartialGenericIsCheckedOnOverride' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TModel
                     * @template TAcc of string = \'pivot\'
                     */
                    final class Rel {}

                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    abstract class Base {
                        /** @return T */
                        abstract public function get(): mixed;
                    }

                    /**
                     * @psalm-mutable
                     * @extends Base<Rel<int>>
                     */
                    final class Part extends Base {
                        /** @return Rel<int, \'other\'> */
                        public function get(): mixed {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:37 - The inherited return type \'Rel<int, \'pivot\'>\' for Base::get is different to the implemented return type for Part::get',
                'php_version' => '8.0',
            ],
            'filledTemplateDefaultIsADocblockType' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TModel
                     * @template TAcc of string = \'pivot\'
                     */
                    final class Rel {
                        /** @return TAcc */
                        public function acc(): string {
                            throw new Exception();
                        }
                    }

                    /** @param Rel<int> $r */
                    function f(Rel $r): void {
                        if ($r->acc() === "pivot") {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'emptyTemplateDefaultIsReportedForItsTemplateOnly' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T of int =
                     */
                    final class A {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:24 - Missing default after = for template T in docblock for A',
            ],
            'methodParamBoundByTheReceiverIsInvariantOnAnArgument' => [
                'code' => '<?php
                    /** @template T */
                    interface Validator {}

                    /** @implements Validator<positive-int> */
                    final class MaxValue implements Validator {}

                    /** @template T */
                    final class Type {
                        /** @param Validator<T> $v */
                        public function one(Validator $v): void {}
                    }

                    /** @param Type<int> $t */
                    function f(Type $t): void {
                        $t->one(new MaxValue());
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'methodListParamBoundByTheReceiverIsInvariantOnAnArgument' => [
                'code' => '<?php
                    /** @template T */
                    interface Validator {}

                    /** @implements Validator<positive-int> */
                    final class MaxValue implements Validator {}

                    /** @template T */
                    interface Type {
                        /**
                         * @param T $value
                         * @param non-empty-list<Validator<T>> $validators
                         */
                        public function validate(mixed $value, array $validators): void;
                    }

                    /** @param Type<int> $t */
                    function f(Type $t): void {
                        $t->validate(0, [new MaxValue()]);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nestedTemplateInAUnionWithAnotherAlternativeStaysInvariant' => [
                'code' => '<?php
                    /** @template T */
                    final class A {
                        /** @param T $v */
                        public function __construct(public $v) {}
                    }

                    final class B {}

                    /**
                     * @template K of array-key
                     * @template V
                     */
                    final class Map {
                        /** @param array<K, V> $items */
                        public function __construct(public array $items = []) {}
                    }

                    /**
                     * @template T
                     * @param Map<int, A<T>|B> $m
                     * @return T|null
                     */
                    function take(Map $m) { return null; }

                    /** @param Map<int, A<string>> $onlyA */
                    function f(Map $onlyA): void {
                        take($onlyA);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateNestedInAnInvariantGenericParamStillConflictsWithAnotherArgument' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Map {}

                    /** @template T */
                    class A {}

                    /**
                     * @template T
                     * @param Map<int, A<T>> $m
                     * @param T $x
                     */
                    function f(Map $m, $x): void {}

                    /** @var Map<int, A<string>> $map */
                    $map = new Map();
                    f($map, 5);',
                'error_message' => 'InvalidArgument',
            ],
            'declaredClosedIntRangeIsStillInvariant' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @param Box<int> $box */
                    function takesBox(Box $box): void {}

                    /** @param Box<int<1, 12>> $box */
                    function month(Box $box): void {
                        takesBox($box);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateNestedInAnInvariantGenericParamConflictsWithAnEarlierArgument' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Map {}

                    /** @template T */
                    class A {}

                    /**
                     * @template T
                     * @param T $x
                     * @param Map<int, A<T>> $m
                     */
                    function f($x, Map $m): void {}

                    /** @var Map<int, A<string>> $map */
                    $map = new Map();
                    f(5, $map);',
                'error_message' => 'InvalidArgument',
            ],
            'subtypeOfATemplatedClassInAnInvariantGenericParamIsInvalid' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    class Map {}

                    /** @template T */
                    class A {}

                    /**
                     * @template T
                     * @extends A<T>
                     */
                    class ChildA extends A {}

                    /**
                     * @template T
                     * @param Map<int, A<T>> $m
                     * @return T
                     */
                    function f(Map $m) { throw new Exception(); }

                    /** @var Map<int, ChildA<string>> $map */
                    $map = new Map();
                    f($map);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:23 - Argument 1 of f expects Map<int, A<string>>, but Map<int, ChildA<string>> provided',
            ],
            'extendedDependentTemplateBoundUsesTheEarlierTemplateArgument' => [
                'code' => '<?php
                    /** @template T */
                    class A {}

                    /**
                     * @template T
                     * @template U of A<T>
                     */
                    class Base {}

                    /** @extends Base<string, A<int>> */
                    class Child extends Base {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'indexedAccessOfClassTemplatesIsNotWithinAnotherType' => [
                'code' => '<?php
                    /**
                     * @template Values of non-empty-array<lowercase-string, string>
                     * @template DefaultKey of key-of<Values>
                     */
                    final class SortableList {
                        /**
                         * @param Values $values
                         * @param DefaultKey $defaultKey
                         */
                        public function __construct(
                            private array $values,
                            private string $defaultKey,
                        ) {}

                        public function getDefaultValue(): int {
                            return $this->values[$this->defaultKey];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfClassTemplatesIsNotWithinATypeOnlyOneOfTheValuesOfTheBoundFits' => [
                'code' => '<?php
                    /**
                     * @template Values of array<string, int|string>
                     * @template Key of key-of<Values>
                     */
                    final class A {
                        /**
                         * @param Values $values
                         * @param Key $key
                         */
                        public function __construct(private array $values, private string $key) {}

                        public function get(): int {
                            return $this->values[$this->key];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfClassTemplatesWithANullableBoundIsNotWithinTheNonNullValues' => [
                'code' => '<?php
                    /**
                     * @template Values of array<string, ?string>
                     * @template Key of key-of<Values>
                     */
                    final class A {
                        /**
                         * @param Values $values
                         * @param Key $key
                         */
                        public function __construct(private array $values, private string $key) {}

                        public function get(): string {
                            return $this->values[$this->key];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfClassTemplatesWithANullableBoundIsNotANonNullArgument' => [
                'code' => '<?php
                    /**
                     * @template Values of array<string, ?string>
                     * @template Key of key-of<Values>
                     */
                    final class A {
                        /**
                         * @param Values $values
                         * @param Key $key
                         */
                        public function __construct(private array $values, private string $key) {}

                        public function len(): int {
                            return strlen($this->values[$this->key]);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:43',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfClassTemplatesWithAFalsableBoundIsNotWithinTheNonFalseValues' => [
                'code' => '<?php
                    /**
                     * @template Values of array<string, string|false>
                     * @template Key of key-of<Values>
                     */
                    final class A {
                        /**
                         * @param Values $values
                         * @param Key $key
                         */
                        public function __construct(private array $values, private string $key) {}

                        public function get(): string {
                            return $this->values[$this->key];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'valueOfATemplateWithNullableValuesIsNotWithinTheNonNullValues' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, ?string>
                     * @param T $a
                     * @param value-of<T> $v
                     */
                    function f(array $a, $v): string {
                        return $v;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByAClassWhoseTemplateHasAnotherSelfBound' => [
                'code' => '<?php
                    /** @template T of Model<T> */
                    abstract class Model {}

                    /** @template T of Model<T> */
                    abstract class Other {}

                    /** @template M of Other<M> */
                    final class Repository {
                        /** @param M $model */
                        public function add(Other $model): void {}
                    }',
                'error_message' => 'type M:Repository as Other<M:Repository as mixed> given',
            ],
            'classTemplateIntersectedOutsideItsOwnBoundIsNotInside' => [
                'code' => '<?php
                    /** @template T of Countable */
                    interface Box {}

                    /** @template M of Box<M> */
                    interface Repository {
                        /** @param M&Countable $box */
                        public function add(Box $box): void;
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'functionTemplateIntersectedOutsideItsOwnBoundIsNotInside' => [
                'code' => '<?php
                    /** @template T of Countable */
                    interface Box {}

                    /**
                     * @template Q of Box<Q>
                     * @param Q&Countable $box
                     */
                    function add(Box $box): void {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'templateBoundedByItselfRejectsAnArgumentOutsideItsOwnBound' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Num> */
                    final class Num implements Comparable {}

                    /** @implements Comparable<Num> */
                    final class Other implements Comparable {}

                    /** @template T of Comparable<T> */
                    final class Sorter {
                        public function __construct() {}

                        /** @param T $item */
                        public function add(Comparable $item): void {}
                    }

                    function f(): void {
                        $sorter = new Sorter();
                        $sorter->add(new Other());
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:38'
                    . ' - Type Other should be a subtype of Comparable<Other',
            ],
        ];
    }
}
