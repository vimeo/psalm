<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;

use const DIRECTORY_SEPARATOR;

final class StarProjectionTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testStarProjectionReportsAClosureOfTheWrongTypeOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T of Countable */
                final class Box {
                    /** @param Closure(T): void $f */
                    public function each(Closure $f): void {}
                }

                /** @param Box<*> $box */
                function f(Box $box): void {
                    $box->each(function (int $x): void {
                        echo $x;
                    });
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['InvalidArgument'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testStarProjectionAddsNoLowerBoundToAnInvariantTemplate(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T of object */
                final class Box {}

                /**
                 * @template T of object
                 * @param Box<T> $first
                 * @param Box<T> $second
                 * @return T
                 */
                function both(Box $first, Box $second): object {
                    throw new Exception();
                }

                /**
                 * @param Box<*> $any
                 * @param Box<DateTime> $date
                 */
                function f(Box $any, Box $date): void {
                    $result = both($any, $date);
                    /** @psalm-check-type-exact $result = DateTime */
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['ArgumentTypeCoercion'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testStarProjectionArrayRequiringAnElementOfTheTemplateIsNever(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template-covariant T */
                interface Reader {
                    /** @return T */
                    public function read(): mixed;
                }

                /** @template T of object */
                final class Box {
                    /** @param array{value: T} $a */
                    public function setShape(array $a): void {}

                    /** @param list{T} $a */
                    public function setSealedList(array $a): void {}

                    /** @param list{T, int} $a */
                    public function setSealedPair(array $a): void {}

                    /** @param non-empty-list<T> $a */
                    public function setNonEmptyList(array $a): void {}

                    /** @param non-empty-array<int, T> $a */
                    public function setNonEmptyArray(array $a): void {}

                    /** @param non-empty-list<Box<T>> $a */
                    public function setNonEmptyListOfBoxes(array $a): void {}

                    /** @param array{value: array{inner: T}} $a */
                    public function setNestedShape(array $a): void {}

                    /** @param array{value: T, count: int} $a */
                    public function setShapeWithCount(array $a): void {}

                    /** @param iterable<array{value: T}> $a */
                    public function setIterable(iterable $a): void {}

                    /** @param Reader<array{value: T}> $a */
                    public function setReader(Reader $a): void {}

                    /** @param Closure(): array{value: T} $a */
                    public function setFactory(Closure $a): void {}
                }

                /**
                 * @param Box<*> $any
                 * @param Box<stdClass> $std
                 * @param Reader<array{}> $empty_reader
                 */
                function f(Box $any, Box $std, Reader $empty_reader): void {
                    $std->setShape([]);
                    $any->setShape([]);
                    $any->setSealedList([]);
                    $any->setSealedPair([]);
                    $any->setNonEmptyList([]);
                    $any->setNonEmptyArray([]);
                    $any->setNonEmptyListOfBoxes([]);
                    $any->setNestedShape([]);
                    $any->setShapeWithCount(["count" => 1]);
                    $any->setIterable([[]]);
                    $any->setReader($empty_reader);
                    $any->setFactory(fn(): array => []);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Argument 1 of Box::setShape expects array{value: stdClass}, but array<never, never> provided',
                'Argument 1 of Box::setShape expects never, but array<never, never> provided',
                'Argument 1 of Box::setSealedList expects never, but array<never, never> provided',
                'Argument 1 of Box::setSealedPair expects never, but array<never, never> provided',
                'Argument 1 of Box::setNonEmptyList expects never, but array<never, never> provided',
                'Argument 1 of Box::setNonEmptyArray expects never, but array<never, never> provided',
                'Argument 1 of Box::setNonEmptyListOfBoxes expects never, but array<never, never> provided',
                'Argument 1 of Box::setNestedShape expects never, but array<never, never> provided',
                'Argument 1 of Box::setShapeWithCount expects never, but array{count: 1} provided',
                'Argument 1 of Box::setIterable expects iterable<mixed, never>, but list{array<never, never>} provided',
                'Argument 1 of Box::setReader expects Reader<never>, but Reader<array<never, never>> provided',
                'Argument 1 of Box::setFactory expects Closure[impure]():never, but Closure[pure]():array<never, never> provided',
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'starProjectionInAUnionParamLetsTheOtherArmBindTheTemplate' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box {}

                    /**
                     * @template TFirst
                     * @template TSecond
                     */
                    final class Pair {}

                    final class Factory {
                        /**
                         * @template T
                         * @param Box<T>|Pair<T, *> $subject
                         * @return Box<T>
                         */
                        public static function make(Box|Pair $subject): Box {
                            throw new Exception();
                        }
                    }

                    /** @var Box<int> $box */
                    $box = new Box();
                    $result = Factory::make($box);',
                'assertions' => [
                    '$result===' => 'Box<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionAcceptsAnyArgumentInItsPosition' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond of object
                     */
                    class Pair {}

                    /**
                     * @template TChild of object
                     * @extends Pair<int, TChild>
                     */
                    final class Child extends Pair {}

                    /**
                     * @template TRelated
                     * @template TParent
                     * @template TResult
                     */
                    final class Relation {}

                    final class Model {}

                    /** @template-covariant T */
                    interface Reader {}

                    /**
                     * @template T of object
                     * @implements Reader<T>
                     */
                    final class ObjectReader implements Reader {}

                    /** @param Pair<int, *> $p */
                    function takesStar(Pair $p): void {}

                    /** @param Pair<*, *> $p */
                    function takesStars(Pair $p): void {}

                    function takesNative(Pair $p): void {}

                    /** @param Pair $p */
                    function takesWithoutArguments(Pair $p): void {}

                    /**
                     * @template TModel
                     * @param Relation<Model, TModel, *> $r
                     * @return TModel
                     */
                    function parentOf(Relation $r) {
                        throw new Exception();
                    }

                    /** @param Relation<*, *, *> $r */
                    function takesAnyRelation(Relation $r): void {}

                    /** @param Reader<object> $r */
                    function takesObjectReader(Reader $r): void {}

                    /**
                     * @param Pair<int, stdClass> $concrete
                     * @param Pair<int, object> $bound
                     * @param Child<stdClass> $child
                     * @param Child<*> $starred_child
                     * @param Pair<int, *> $starred
                     * @param Relation<Model, string, int> $relation
                     * @param ObjectReader<*> $reader
                     */
                    function f(
                        Pair $concrete,
                        Pair $bound,
                        Child $child,
                        Child $starred_child,
                        Pair $starred,
                        Relation $relation,
                        ObjectReader $reader
                    ): string {
                        takesStar($concrete);
                        takesStar($bound);
                        takesStar($child);
                        takesStar($starred_child);
                        takesStar($starred);
                        takesStars($concrete);
                        takesStars($starred);
                        takesNative($starred);
                        takesWithoutArguments($starred);
                        takesAnyRelation($relation);
                        takesObjectReader($reader);

                        return parentOf($relation);
                    }',
            ],
            'starProjectionFitsAClassWithoutArgumentsInAUnion' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B of object
                     */
                    final class Pair {}

                    function nullable(?Pair $p): void {}

                    function nativeUnion(Pair|int $p): void {}

                    /** @param list<Pair|null> $l */
                    function nestedNullable(array $l): void {}

                    function optional(Pair $p = null): void {}

                    function nullableGenerator(?Generator $g): void {}

                    /**
                     * @param Pair<int, *> $s
                     * @param Generator<*, *, *, *> $gen
                     */
                    function f(Pair $s, Generator $gen): void {
                        nullable($s);
                        nativeUnion($s);
                        nestedNullable([$s]);
                        optional($s);
                        nullableGenerator($gen);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
                'php_version' => '8.0',
            ],
            'starProjectionLetsTheOtherArgumentsBindTemplates' => [
                'code' => '<?php
                    abstract class Model {}
                    final class User extends Model {}
                    final class Post extends Model {}

                    /**
                     * @template TFirst
                     * @template TSecond of object
                     */
                    final class Pair {}

                    /** @template T */
                    final class Box {}

                    /** @template TModel of Model */
                    final class Builder {}

                    /**
                     * @template TRelated of Model
                     * @template TParent of Model
                     * @template TResult
                     */
                    class Relation {}

                    /**
                     * @template TRelated of Model
                     * @template TParent of Model
                     * @extends Relation<TRelated, TParent, list<TRelated>>
                     */
                    final class HasMany extends Relation {}

                    /** @template TModel of Model */
                    class QueryBuilder {
                        /**
                         * @template T of Model
                         * @param Builder<T>|Relation<T, *, *>|class-string<T> $subject
                         * @return static<T>
                         */
                        public static function for($subject): static {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T
                     * @param Pair<T, *> $p
                     * @return T
                     */
                    function first(Pair $p) {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param Box<T>|Pair<T, *> $x
                     * @return T
                     */
                    function either(object $x) {
                        throw new Exception();
                    }

                    /** @var Pair<int, stdClass> $pair */
                    $pair = new Pair();
                    /** @var Box<string> $box */
                    $box = new Box();
                    /** @var Builder<User> $builder */
                    $builder = new Builder();
                    /** @var HasMany<Post, User> $has_many */
                    $has_many = new HasMany();
                    /** @var Relation<User, *, *> $starred_relation */
                    $starred_relation = new HasMany();

                    $first = first($pair);
                    $from_pair = either($pair);
                    $from_box = either($box);
                    $for_builder = QueryBuilder::for($builder);
                    $for_relation = QueryBuilder::for($has_many);
                    $for_starred_relation = QueryBuilder::for($starred_relation);
                    $for_class = QueryBuilder::for(User::class);',
                'assertions' => [
                    '$first===' => 'int',
                    '$from_pair===' => 'int',
                    '$from_box===' => 'string',
                    '$for_builder===' => 'QueryBuilder<User>',
                    '$for_relation===' => 'QueryBuilder<Post>',
                    '$for_starred_relation===' => 'QueryBuilder<User>',
                    '$for_class===' => 'QueryBuilder<User>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadsTheBound' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T */
                    final class Box {}

                    /**
                     * @template TFirst
                     * @template TSecond of object
                     */
                    final class Pair {
                        /** @var list<TSecond> */
                        public array $seconds = [];

                        /** @return TFirst */
                        public function first() {
                            throw new Exception();
                        }

                        /** @return TSecond */
                        public function second(): object {
                            throw new Exception();
                        }

                        /** @return list<TSecond> */
                        public function seconds(): array {
                            return [];
                        }

                        /** @return Closure(): TSecond */
                        public function producer(): Closure {
                            throw new Exception();
                        }

                        /** @return Box<TSecond> */
                        public function box(): Box {
                            throw new Exception();
                        }

                        /** @return Countable&Box<TSecond> */
                        public function countedBox(): Box {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @implements IteratorAggregate<TKey, TValue>
                     */
                    final class Collection implements IteratorAggregate {
                        /** @return Iterator<TKey, TValue> */
                        public function getIterator(): Iterator {
                            throw new Exception();
                        }
                    }

                    /** @template TModel of Model */
                    final class Builder {
                        /** @return TModel */
                        public function getModel(): Model {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @mixin Builder<TModel>
                     */
                    final class Relation {}

                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        public function get(): mixed {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Base<list<TModel>>
                     */
                    final class Listed extends Base {}

                    /** @return Pair<int, *> */
                    function pair(): Pair {
                        throw new Exception();
                    }

                    /** @return Collection<*, *> */
                    function collection(): Collection {
                        throw new Exception();
                    }

                    /** @return Relation<*> */
                    function relation(): Relation {
                        throw new Exception();
                    }

                    /** @return Listed<*> */
                    function listed(): Listed {
                        throw new Exception();
                    }

                    $pair = pair();
                    $first = $pair->first();
                    $second = $pair->second();
                    $seconds = $pair->seconds();
                    $seconds_property = $pair->seconds;
                    $producer = $pair->producer();
                    $box = $pair->box();
                    $counted_box = $pair->countedBox();
                    $model = relation()->getModel();
                    $models = listed()->get();

                    $last_key = null;
                    $last_value = null;
                    foreach (collection() as $key => $value) {
                        $last_key = $key;
                        $last_value = $value;
                    }',
                'assertions' => [
                    '$pair===' => 'Pair<int, *>',
                    '$first===' => 'int',
                    '$second===' => 'object',
                    '$seconds===' => 'list<object>',
                    '$seconds_property===' => 'list<object>',
                    '$producer===' => 'Closure[impure]():object',
                    '$box===' => 'Box<covariant object>',
                    '$counted_box===' => 'Countable&Box<covariant object>',
                    '$model===' => 'Model',
                    '$models===' => 'list<Model>',
                    '$last_key===' => 'array-key|null',
                    '$last_value===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'starProjectionInDocblockPositions' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return T */
                        public function get(): object {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TRelated
                     * @template TParent
                     * @template TResult
                     */
                    final class Relation {}

                    /** @mixin Box<*> */
                    final class BoxProxy {}

                    final class Holder {
                        /** @var Box<*>|null */
                        public ?Box $box = null;
                    }

                    /** @return class-string<*> */
                    function anyClass(): string {
                        throw new Exception();
                    }

                    /** @return class-string<Box<*>> */
                    function boxClass(): string {
                        throw new Exception();
                    }

                    /** @return array{relation: Relation<*, *, *>} */
                    function shape(): array {
                        throw new Exception();
                    }

                    /** @return array<array-key, array|(callable(Relation<*, *, *>): mixed)|string> */
                    function relations(): array {
                        return [];
                    }

                    /** @return list<*> */
                    function anyList(): array {
                        return [];
                    }

                    $any_class = anyClass();
                    $box_class = boxClass();
                    $shape = shape();
                    $relations = relations();
                    $any_list = anyList();
                    $holder_box = (new Holder())->box;
                    /** @var Box<*> $var_box */
                    $var_box = new Box();
                    $proxied = (new BoxProxy())->get();',
                'assertions' => [
                    '$any_class===' => 'class-string',
                    '$box_class===' => 'class-string<Box<*>>',
                    '$shape===' => 'array{relation: Relation<*, *, *>}',
                    '$relations===' => 'array<array-key, array<array-key, mixed>|callable[impure](Relation<*, *, *>):mixed|string>',
                    '$any_list===' => 'list<mixed>',
                    '$holder_box===' => 'Box<*>|null',
                    '$var_box===' => 'Box<*>',
                    '$proxied===' => 'object',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadsTheBoundOfTheReceiversTemplate' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template TValue */
                    trait BuildsQueries {
                        /** @return TValue|null */
                        public function first(): mixed {
                            return null;
                        }
                    }

                    /** @template TModel of Model */
                    final class Builder {
                        /** @use BuildsQueries<TModel> */
                        use BuildsQueries;

                        /** @return class-string<TModel> */
                        public function modelClass(): string {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template A of object
                     * @template B of A
                     */
                    final class Dependent {
                        /** @return B */
                        public function get(): object {
                            throw new Exception();
                        }
                    }

                    /** @return Builder<*> */
                    function builder(): Builder {
                        throw new Exception();
                    }

                    /** @return Dependent<DateTimeImmutable, *> */
                    function dependent(): Dependent {
                        throw new Exception();
                    }

                    $first = builder()->first();
                    $model_class = builder()->modelClass();
                    $date = dependent()->get();',
                'assertions' => [
                    '$first===' => 'Model|null',
                    '$model_class===' => 'class-string<Model>',
                    '$date===' => 'DateTimeImmutable',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionTemplatedMixinIsItsBound' => [
                'code' => '<?php
                    abstract class Model {
                        public function save(): bool {
                            return true;
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @mixin TModel
                     */
                    final class Proxy {}

                    /** @return Proxy<*> */
                    function proxy(): Proxy {
                        throw new Exception();
                    }

                    $saved = proxy()->save();',
                'assertions' => [
                    '$saved===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIsNoValueOfAnIteration' => [
                'code' => '<?php
                    /** @return IteratorAggregate<int, *> */
                    function aggregate(): IteratorAggregate {
                        throw new Exception();
                    }

                    /** @return Traversable<*, *> */
                    function traversable(): Traversable {
                        throw new Exception();
                    }

                    /** @return Generator<*, *, *, *> */
                    function generator(): Generator {
                        throw new Exception();
                    }

                    /**
                     * @param Generator<int, int, mixed, *> $inner
                     * @return Generator<int, int, mixed, int>
                     */
                    function delegate(Generator $inner): Generator {
                        $result = yield from $inner;

                        return is_int($result) ? $result : 0;
                    }

                    /** @return Generator<int, int, *, int> */
                    function receive(): Generator {
                        $sent = yield 1;

                        return is_int($sent) ? $sent : 0;
                    }

                    $spread = [...aggregate()];
                    $iterable = rand(0, 1) ? traversable() : [];
                    $traversable_key = null;
                    $traversable_value = null;
                    foreach (traversable() as $key => $value) {
                        $traversable_key = $key;
                        $traversable_value = $value;
                    }
                    foreach (generator() as $_) {}',
                'assertions' => [
                    '$spread===' => 'list<mixed>',
                    '$iterable===' => 'iterable<mixed, mixed>',
                    '$traversable_key===' => 'mixed',
                    '$traversable_value===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'starProjectionReadsKeyOfValueOfAndPropertiesOfTheBound' => [
                'code' => '<?php
                    final class Model {
                        public int $id = 0;
                    }

                    /**
                     * @template TArray of array{foo: int, bar: string}
                     * @template TModel of Model
                     */
                    final class Holder {
                        /** @return key-of<TArray> */
                        public function key(): string {
                            throw new Exception();
                        }

                        /** @return value-of<TArray> */
                        public function value(): mixed {
                            throw new Exception();
                        }

                        /** @return properties-of<TModel> */
                        public function properties() {
                            throw new Exception();
                        }
                    }

                    /** @return Holder<*, *> */
                    function holder(): Holder {
                        throw new Exception();
                    }

                    $key = holder()->key();
                    $value = holder()->value();
                    $properties = holder()->properties();',
                'assertions' => [
                    '$key===' => '\'bar\'|\'foo\'',
                    '$value===' => 'int|string',
                    '$properties===' => 'array{id: int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadsAnIndexedAccessOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template TArray of array{a: object}
                     * @template TKey of key-of<TArray>
                     */
                    final class Lookup {
                        /** @return TArray[TKey] */
                        public function get() {
                            throw new Exception();
                        }
                    }

                    /** @return Lookup<*, "a"> */
                    function lookup(): Lookup {
                        throw new Exception();
                    }

                    $value = lookup()->get();',
                'assertions' => [
                    '$value===' => 'object',
                ],
            ],
            'starProjectionDependentBoundFollowsTheOtherArguments' => [
                'code' => '<?php
                    /**
                     * @template A of object
                     * @template B of A
                     */
                    final class Dep {
                        /** @return B */
                        public function b(): object {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of object
                     * @param Dep<T, *> $dep
                     * @return Dep<T, *>
                     */
                    function passThrough(Dep $dep): Dep {
                        return $dep;
                    }

                    /** @template X of object */
                    final class Holder {
                        /** @param Dep<X, *> $dep */
                        public function __construct(public Dep $dep) {}
                    }

                    /** @return Dep<DateTime, *> */
                    function dep(): Dep {
                        throw new Exception();
                    }

                    /** @return Holder<DateTime> */
                    function holder(): Holder {
                        throw new Exception();
                    }

                    $from_function = passThrough(dep())->b();
                    $from_property = holder()->dep->b();',
                'assertions' => [
                    '$from_function===' => 'DateTime',
                    '$from_property===' => 'DateTime',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionComposedBoundFollowsTheOtherArguments' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B of list<A>
                     */
                    final class P {
                        /** @return B */
                        public function b(): array {
                            throw new Exception();
                        }
                    }

                    /** @return P<int, *> */
                    function p(): P {
                        throw new Exception();
                    }

                    $b = p()->b();',
                'assertions' => [
                    '$b===' => 'list<int>',
                ],
            ],
            'starProjectionParamDoesNotRetypeAnEmptyValue' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @param Box<*> $box */
                    function takesAnyBox(Box $box): void {}

                    /** @param Box<int> $box */
                    function takesIntBox(Box $box): void {}

                    /** @var Box<never> $box */
                    $box = new Box();
                    takesAnyBox($box);
                    takesIntBox($box);',
            ],
            'starProjectionBindsAFunctionTemplateAsTheBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template-covariant T of Countable */
                    interface Reader {
                        /** @return T */
                        public function read(): Countable;
                    }

                    /**
                     * @template T of Countable
                     * @param list<Reader<T>> $readers
                     * @return T
                     */
                    function readAll(array $readers): Countable {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @param Closure(Box<T>): void $callback
                     * @return T
                     */
                    function tap(mixed $value, Closure $callback): mixed {
                        return $value;
                    }

                    /**
                     * @param Reader<*> $any
                     * @param Reader<ArrayObject<int, int>> $array_object
                     * @param Closure(Box<*>): void $any_box
                     */
                    function f(Reader $any, Reader $array_object, Closure $any_box): void {
                        $read = readAll([$array_object, $any]);
                        /** @psalm-check-type-exact $read = ArrayObject<int, int>|Countable */
                        $tapped = tap(1, $any_box);
                        /** @psalm-check-type-exact $tapped = 1 */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadsACovariantComposedParentArgument' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template-covariant T */
                    abstract class Base {}

                    /**
                     * @template TModel of Model
                     * @extends Base<list<TModel>>
                     */
                    final class Listed extends Base {}

                    /**
                     * @template T
                     * @param Base<T> $base
                     * @return T
                     */
                    function getOf(Base $base): mixed {
                        throw new Exception();
                    }

                    /** @param Base<list<Model>> $base */
                    function takesModels(Base $base): void {}

                    /** @param Listed<*> $listed */
                    function f(Listed $listed): void {
                        takesModels($listed);

                        foreach (getOf($listed) as $item) {
                            /** @psalm-check-type-exact $item = Model */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionStaysUnknownWhenNarrowedToItsClass' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /** @return Box<*>|string */
                    function boxOrString(): Box|string {
                        throw new Exception();
                    }

                    $item = boxOrString();
                    $box = $item instanceof Box ? $item : null;',
                'assertions' => [
                    '$box===' => 'Box<*>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionStaysUnknownWhenNarrowedToAChild' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond of object
                     */
                    class Pair {}

                    /**
                     * @template TChild of object
                     * @extends Pair<int, TChild>
                     */
                    final class Child extends Pair {}

                    /**
                     * @template TChild of object
                     * @template TOwn
                     * @extends Pair<int, TChild>
                     */
                    final class ChildWithItsOwnTemplate extends Pair {}

                    /** @return Pair<int, *> */
                    function pair(): Pair {
                        throw new Exception();
                    }

                    $pair = pair();
                    $child = $pair instanceof Child ? $pair : null;
                    $with_own = $pair instanceof ChildWithItsOwnTemplate ? $pair : null;',
                'assertions' => [
                    '$child===' => 'Child<*>|null',
                    '$with_own===' => 'ChildWithItsOwnTemplate<*, *>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionNarrowedToAChildKnowsTheChildsBound' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {
                        /** @return T */
                        public function get(): object {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of DateTime
                     * @extends Box<T>
                     */
                    final class DateBox extends Box {}

                    /** @return Box<*> */
                    function source(): Box {
                        throw new Exception();
                    }

                    $box = source();
                    $value = $box instanceof DateBox ? $box->get() : null;',
                'assertions' => [
                    '$value===' => 'DateTime|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionNarrowedToAChildLeavesItsPurityTemplateToItsBound' => [
                'code' => '<?php
                    /** @template T */
                    class ParentBox {}

                    /**
                     * @template T
                     * @psalm-purity-template P
                     * @extends ParentBox<T>
                     */
                    final class ChildBox extends ParentBox {}

                    /** @return ParentBox<*> */
                    function source(): ParentBox {
                        throw new Exception();
                    }

                    $box = source();
                    $child = $box instanceof ChildBox ? $box : null;',
                'assertions' => [
                    '$child===' => 'ChildBox[impure]<*>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionAssertedIfTrueHoldsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    interface Reader {}

                    /** @param Reader<Countable> $r */
                    function takes(Reader $r): void {}

                    /** @psalm-assert-if-true Reader<*> $x */
                    function isReader(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a): void {
                        if (isReader($a)) {
                            /** @psalm-check-type-exact $a = Reader<*> */
                            takes($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionAssertedIfFalseHoldsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    interface Reader {}

                    /** @param Reader<Countable> $r */
                    function takes(Reader $r): void {}

                    /** @psalm-assert-if-false Reader<*> $x */
                    function isNotReader(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a): void {
                        if (!isNotReader($a)) {
                            /** @psalm-check-type-exact $a = Reader<*> */
                            takes($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionAssertedHoldsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    interface Reader {}

                    /** @param Reader<Countable> $r */
                    function takes(Reader $r): void {}

                    /** @psalm-assert Reader<*> $x */
                    function assertReader(mixed $x): void {}

                    function f(mixed $a): void {
                        assertReader($a);
                        /** @psalm-check-type-exact $a = Reader<*> */
                        takes($a);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionAssertedOnAPropertyHoldsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    interface Reader {}

                    /** @param Reader<Countable> $r */
                    function takes(Reader $r): void {}

                    final class Holder {
                        public mixed $prop = null;

                        /** @psalm-assert-if-true Reader<*> $this->prop */
                        public function hasReader(): bool {
                            return true;
                        }

                        /** @psalm-assert Reader<*> $this->prop */
                        public function assertReader(): void {}

                        public function ifTrue(): void {
                            if ($this->hasReader()) {
                                takes($this->prop);
                            }
                        }

                        public function asserted(): void {
                            $this->assertReader();
                            takes($this->prop);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'falseOfAnAssertionOfAnUnknownTypeArgumentSaysNothing' => [
                'code' => '<?php
                    interface Node {}
                    final class Leaf implements Node {}
                    final class Branch implements Node {}

                    /** @template T of Node */
                    interface Handler {
                        /** @psalm-assert-if-true T $node */
                        public function supports(Node $node): bool;

                        /** @psalm-assert-if-true !T $node */
                        public function refuses(Node $node): bool;
                    }

                    /** @param Handler<*> $handler */
                    function star(Node $node, Handler $handler): string {
                        if (!$handler->supports($node)) {
                            return "unsupported";
                        }
                        return "supported";
                    }

                    /** @param Handler<covariant Node> $handler */
                    function covariant(Node $node, Handler $handler): string {
                        return $handler->supports($node) ? "supported" : "unsupported";
                    }

                    /** @param Handler<covariant Leaf> $handler */
                    function narrows(Leaf|Branch $node, Handler $handler): void {
                        if ($handler->supports($node)) {
                            /** @psalm-check-type-exact $node = Leaf */
                        } else {
                            /** @psalm-check-type-exact $node = Branch|Leaf */
                        }
                    }

                    /** @param Handler<covariant Leaf> $handler */
                    function doesNotRefuse(Leaf|Branch $node, Handler $handler): void {
                        if (!$handler->refuses($node)) {
                            /** @psalm-check-type-exact $node = Leaf */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionsOfAnUnknownTypeArgumentAreNotNegated' => [
                'code' => '<?php
                    interface Node {}
                    final class Leaf implements Node {}
                    final class Branch implements Node {}

                    /** @template T of Node */
                    interface Handler {
                        /** @psalm-assert-if-false T $node */
                        public function rejects(Node $node): bool;

                        /** @psalm-assert-if-true !T $node */
                        public function refuses(Node $node): bool;

                        /** @psalm-assert-if-true list<T> $nodes */
                        public function supportsAll(mixed $nodes): bool;
                    }

                    /**
                     * @param Handler<*> $handler
                     * @param list<Node>|null $nodes
                     */
                    function f(Node $a, Node $b, ?array $nodes, Handler $handler): void {
                        if ($handler->rejects($a)) {
                            /** @psalm-check-type-exact $a = Node */
                        }
                        if ($handler->refuses($b)) {
                            /** @psalm-check-type-exact $b = Node */
                        }
                        if (!$handler->supportsAll($nodes)) {
                            /** @psalm-check-type-exact $nodes = list<Node>|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unconditionalAssertionsOfAnUnknownTypeArgument' => [
                'code' => '<?php
                    interface Node {}
                    final class Leaf implements Node {}
                    final class Branch implements Node {}

                    /** @template T of Node|null */
                    interface Handler {
                        /** @psalm-assert T $node */
                        public function check(?Node $node): void;

                        /** @psalm-assert !T $node */
                        public function checkNot(?Node $node): void;
                    }

                    /** @param Handler<covariant Leaf> $handler */
                    function f(Leaf $a, Leaf $b, Leaf|Branch $c, Handler $handler): void {
                        $handler->check($a);
                        $handler->checkNot($b);
                        /** @psalm-check-type-exact $b = Leaf */
                        $handler->check($c);
                        /** @psalm-check-type-exact $c = Leaf */
                    }

                    /** @param Handler<covariant Leaf|Branch> $handler */
                    function union(?Node $node, Handler $handler): void {
                        $handler->check($node);
                        /** @psalm-check-type-exact $node = Branch|Leaf */
                    }

                    /** @template T of Node */
                    final class Holder {
                        public ?Node $node = null;

                        /** @psalm-assert T $this->node */
                        public function load(): void {}
                    }

                    /** @param Holder<covariant Leaf|Branch> $holder */
                    function property(Holder $holder): Leaf|Branch {
                        $holder->load();
                        return $holder->node;
                    }

                    /** @param Handler<covariant null> $handler */
                    function nullOnly(?Leaf $node, Handler $handler): void {
                        $handler->checkNot($node);
                        /** @psalm-check-type-exact $node = Leaf|null */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unknownTypeArgumentWithinSingleValues' => [
                'code' => '<?php
                    /** @template T */
                    interface Guard {
                        /** @psalm-assert-if-true T $value */
                        public function is(mixed $value): bool;

                        /** @psalm-assert-if-false T $value */
                        public function isNot(mixed $value): bool;

                        /** @psalm-assert-if-true =T $value */
                        public function equals(mixed $value): bool;
                    }

                    final class Leaf {}
                    enum Suit { case Hearts; case Spades; }

                    /**
                     * @param Guard<covariant Leaf|null> $nullable
                     * @param Guard<covariant "a"|"b"> $letter
                     * @param Guard<covariant Suit::Hearts> $hearts
                     * @param "a"|"b"|"c" $c
                     */
                    function f(
                        ?Leaf $a,
                        ?Leaf $b,
                        string $c,
                        Suit $d,
                        Guard $nullable,
                        Guard $letter,
                        Guard $hearts,
                    ): void {
                        if (!$nullable->is($a)) {
                            /** @psalm-check-type-exact $a = Leaf|null */
                        }
                        if ($nullable->isNot($b)) {
                            /** @psalm-check-type-exact $b = Leaf|null */
                        }
                        if ($letter->is($c)) {
                            /** @psalm-check-type-exact $c = "a"|"b" */
                        } else {
                            /** @psalm-check-type-exact $c = "a"|"b"|"c" */
                        }
                        if (!$letter->equals($c)) {
                            /** @psalm-check-type-exact $c = "a"|"b"|"c" */
                        }
                        if (!$hearts->is($d)) {
                            /** @psalm-check-type-exact $d = Suit */
                        }
                    }

                    /**
                     * @param Guard<covariant "a"> $first
                     * @param Guard<covariant "a"> $second
                     * @param "a"|"b" $value
                     */
                    function two(string $value, Guard $first, Guard $second): void {
                        if (!$first->is($value) && $second->is($value)) {
                            /** @psalm-check-type-exact $value = "a" */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnUnknownTypeArgumentIsNotNegated' => [
                'code' => '<?php
                    /** @template T of array */
                    interface Guard {
                        /** @psalm-assert-if-true value-of<T> $value */
                        public function has(mixed $value): bool;
                    }

                    /**
                     * @param Guard<covariant array{a: 1, b: 2}> $guard
                     * @param 1|2|3 $value
                     */
                    function f(int $value, Guard $guard): void {
                        if (!$guard->has($value)) {
                            /** @psalm-check-type-exact $value = 1|2|3 */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'commonAssertionOfAnUnknownTypeArgumentAndAKnownOne' => [
                'code' => '<?php
                    class Leaf {}

                    /** @template T */
                    interface Guard {
                        /** @psalm-assert-if-true T $value */
                        public function is(mixed $value): bool;

                        /** @psalm-assert-if-true =T $value */
                        public function equals(mixed $value): bool;
                    }

                    /** @template T */
                    interface Filter {
                        /** @psalm-assert-if-true T $value */
                        public function is(mixed $value): bool;

                        /** @psalm-assert-if-true =T $value */
                        public function equals(mixed $value): bool;
                    }

                    /**
                     * @param Guard<covariant Leaf>|Filter<Leaf> $first
                     * @param Filter<Leaf>|Guard<covariant Leaf> $second
                     */
                    function f(Leaf|int $a, Leaf|int $b, Leaf|int $c, Guard|Filter $first, Filter|Guard $second): void {
                        if ($first->is($a)) {
                            /** @psalm-check-type-exact $a = Leaf */
                        } else {
                            /** @psalm-check-type-exact $a = Leaf|int */
                        }
                        if ($second->is($b)) {
                            /** @psalm-check-type-exact $b = Leaf */
                        } else {
                            /** @psalm-check-type-exact $b = Leaf|int */
                        }
                        if ($first->equals($c)) {
                            /** @psalm-check-type-exact $c = Leaf */
                        } else {
                            /** @psalm-check-type-exact $c = Leaf|int */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unknownTypeArgumentAssertedOnTheReceiverIsItsOwn' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var T|null */
                        public ?object $value = null;

                        public ?object $other = null;

                        /** @psalm-assert-if-true T $this->value */
                        public function has(): bool {
                            return $this->value !== null;
                        }

                        /** @psalm-assert-if-true T $this->get() */
                        public function hasGet(): bool {
                            return $this->value !== null;
                        }

                        /**
                         * @return T|null
                         * @psalm-mutation-free
                         */
                        public function get(): ?object {
                            return $this->value;
                        }

                        /** @psalm-assert-if-true T $this->other */
                        public function hasOther(): bool {
                            return false;
                        }
                    }

                    /** @param Box<*> $box */
                    function f(Box $box): void {
                        if (!$box->has()) {
                            $value = $box->value;
                            /** @psalm-check-type-exact $value = null */
                        }
                        if (!$box->hasGet()) {
                            $got = $box->get();
                            /** @psalm-check-type-exact $got = null */
                        }
                        if (!$box->hasOther()) {
                            $other = $box->other;
                            /** @psalm-check-type-exact $other = null|object */
                        }
                    }

                    /**
                     * @template T
                     * @psalm-inheritors Some|None
                     */
                    abstract class Option {
                        /** @psalm-assert-if-true Some<T> $this */
                        abstract public function isSome(): bool;
                    }

                    /**
                     * @template T
                     * @extends Option<T>
                     */
                    final class Some extends Option {
                        public function isSome(): bool {
                            return true;
                        }
                    }

                    /** @extends Option<never> */
                    final class None extends Option {
                        public function isSome(): bool {
                            return false;
                        }
                    }

                    /** @param Option<*> $option */
                    function none(Option $option): ?None {
                        return $option->isSome() ? null : $option;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unknownTypeArgumentAssertedOnAnInheritedMemberIsItsOwn' => [
                'code' => '<?php
                    /** @template U of object */
                    abstract class Base {
                        /** @var U|null */
                        public ?object $value = null;

                        /** @psalm-assert-if-true U $this->get() */
                        abstract public function hasGet(): bool;

                        /**
                         * @return U|null
                         * @psalm-mutation-free
                         */
                        abstract public function get(): ?object;
                    }

                    /**
                     * @template K
                     * @template T of object
                     * @extends Base<T>
                     * @property-read T|null $magic
                     */
                    final class Child extends Base {
                        /** @var K|null */
                        public mixed $key = null;

                        /** @psalm-assert-if-true T $this->value */
                        public function has(): bool {
                            return $this->value !== null;
                        }

                        /** @psalm-assert-if-true T $this->magic */
                        public function hasMagic(): bool {
                            return $this->value !== null;
                        }

                        /** @psalm-assert-if-true T $this->key */
                        public function keyIsValue(): bool {
                            return $this->key === $this->value;
                        }

                        public function hasGet(): bool {
                            return $this->value !== null;
                        }

                        /**
                         * @return T|null
                         * @psalm-mutation-free
                         */
                        public function get(): ?object {
                            return $this->value;
                        }

                        public function __get(string $name): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Child<covariant object, *> $child */
                    function f(Child $child): void {
                        if (!$child->has()) {
                            $value = $child->value;
                            /** @psalm-check-type-exact $value = null */
                        }
                        if (!$child->hasGet()) {
                            $got = $child->get();
                            /** @psalm-check-type-exact $got = null */
                        }
                        if (!$child->hasMagic()) {
                            $magic = $child->magic;
                            /** @psalm-check-type-exact $magic = null */
                        }
                        if (!$child->keyIsValue()) {
                            $key = $child->key;
                            /** @psalm-check-type-exact $key = null|object */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unknownTypeArgumentAssertedOnAMemberDocumentedByTheParent' => [
                'code' => '<?php
                    /** @template T of object */
                    interface Reads {
                        /** @psalm-assert-if-true T $this->get() */
                        public function has(): bool;

                        /**
                         * @return T|null
                         * @psalm-mutation-free
                         */
                        public function get(): ?object;
                    }

                    /**
                     * @template T of object
                     * @implements Reads<T>
                     */
                    final class NoDoc implements Reads {
                        /** @param T|null $value */
                        public function __construct(private readonly ?object $value) {}

                        public function has(): bool {
                            return $this->value !== null;
                        }

                        public function get(): ?object {
                            return $this->value;
                        }
                    }

                    /**
                     * @template T of object
                     * @implements Reads<T>
                     */
                    final class InheritDoc implements Reads {
                        /** @param T|null $value */
                        public function __construct(private readonly ?object $value) {}

                        /** {@inheritDoc} */
                        public function has(): bool {
                            return $this->value !== null;
                        }

                        /** {@inheritDoc} */
                        public function get(): ?object {
                            return $this->value;
                        }
                    }

                    /** @param NoDoc<*> $reads */
                    function noDoc(NoDoc $reads): ?int {
                        return $reads->has() ? 1 : $reads->get();
                    }

                    /** @param InheritDoc<covariant ArrayObject> $reads */
                    function inheritDoc(InheritDoc $reads): ?int {
                        return $reads->has() ? 1 : $reads->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unknownTypeArgumentWithinTheTypeArgumentOfTheParent' => [
                'code' => '<?php
                    /** @template U */
                    abstract class Base {
                        /** @psalm-assert-if-true U $this->get() */
                        abstract public function has(): bool;

                        /**
                         * @return U|null
                         * @psalm-mutation-free
                         */
                        abstract public function get(): mixed;
                    }

                    /**
                     * @template T
                     * @extends Base<list<T>>
                     */
                    abstract class ListChild extends Base {
                        /**
                         * @return list<T>|null
                         * @psalm-mutation-free
                         */
                        abstract public function get(): ?array;
                    }

                    /** @param ListChild<*> $child */
                    function f(ListChild $child): ?int {
                        return $child->has() ? 1 : $child->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOfAnUnknownTypeArgumentKeepsTruthiness' => [
                'code' => '<?php
                    /** @template T */
                    interface Guard {
                        /** @psalm-assert T $value */
                        public function check(mixed $value): void;
                    }

                    /** @param Guard<covariant bool> $guard */
                    function f(mixed $value, Guard $guard): void {
                        if (!$value) {
                            return;
                        }
                        $guard->check($value);
                        /** @psalm-check-type-exact $value = true */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'contravariantTypeArgumentAssertions' => [
                'code' => '<?php
                    /** @template T of int */
                    interface Guard {
                        /** @psalm-assert-if-true T $value */
                        public function is(int|string $value): bool;

                        /** @psalm-assert-if-true !T $value */
                        public function isNot(int|string $value): bool;
                    }

                    /**
                     * @param Guard<contravariant 1> $guard
                     * @param 1|string $a
                     */
                    function f(int|string $a, int|string $b, Guard $guard): void {
                        if ($guard->isNot($a)) {
                            /** @psalm-check-type-exact $a = string */
                        }
                        if (!$guard->is($b)) {
                            /** @psalm-check-type-exact $b = int|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionBindsACovariantTemplateAsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    interface Reader {}

                    /**
                     * @template T of Countable
                     * @param Reader<T> $reader
                     * @return T
                     */
                    function readOf(Reader $reader): Countable {
                        throw new Exception();
                    }

                    /** @param Reader<*> $any */
                    function f(Reader $any): void {
                        $read = readOf($any);
                        /** @psalm-check-type-exact $read = Countable */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadKeepsTheStarOfAWholeGenericArgument' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {
                        /** @return Box<T> */
                        public function same(): Box {
                            return $this;
                        }

                        /** @return self<T> */
                        public function selfOf(): self {
                            return $this;
                        }

                        /** @return static<T> */
                        public function staticOf(): static {
                            return $this;
                        }

                        /** @return Other<T> */
                        public function other(): Other {
                            throw new Exception();
                        }

                        /** @return list<Box<T>> */
                        public function boxes(): array {
                            return [];
                        }

                        /** @return T */
                        public function get(): object {
                            throw new Exception();
                        }

                        /** @return list<T> */
                        public function all(): array {
                            return [];
                        }

                        /** @var Box<T>|null */
                        public ?Box $property = null;
                    }

                    /** @template U of object */
                    final class Other {}

                    /** @var Box<*> $b */
                    $b = new Box();
                    $same = $b->same();
                    $self = $b->selfOf();
                    $static = $b->staticOf();
                    $other = $b->other();
                    $boxes = $b->boxes();
                    $get = $b->get();
                    $all = $b->all();
                    $property = $b->property;',
                'assertions' => [
                    '$same===' => 'Box<*>',
                    '$self===' => 'Box<*>',
                    '$static===' => 'Box<*>',
                    '$other===' => 'Other<*>',
                    '$boxes===' => 'list<Box<*>>',
                    '$get===' => 'object',
                    '$all===' => 'list<object>',
                    '$property===' => 'Box<*>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionClosureReturnedFromAReceiverTakesNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Closure(T): void */
                        public function sink(): Closure {
                            throw new Exception();
                        }
                    }

                    /** @var Box<*> $b */
                    $b = new Box();
                    $sink = $b->sink();',
                'assertions' => [
                    '$sink===' => 'Closure[impure](never):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionFitsAParamWithoutArguments' => [
                // `Box<stdClass>` does not (see starProjectionBareParamRejectsAConcreteArgument): the bare class
                // taking any argument is a separate later change (see `Omitted`)
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    function takesBare(Box $b): void {}

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        takesBare($b);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionNestedInAnArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return T */
                        public function get() {
                            throw new Exception();
                        }
                    }

                    /** @param Box<Box<*>> $b */
                    function takesNested(Box $b): void {}

                    /** @param Box<Box<*>> $b */
                    function f(Box $b): void {
                        takesNested($b);
                        $inner = $b->get();
                        /** @psalm-check-type-exact $inner = Box<*> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInParamOutSelfOutAndThisOut' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Cell {
                        /** @psalm-this-out Cell<*> */
                        public function wipeThis(): void {}

                        /** @psalm-self-out Cell<*> */
                        public function wipeSelf(): void {}
                    }

                    /** @param-out Cell<*> $out */
                    function fill(mixed &$out): void {
                        $out = new Cell();
                    }

                    fill($filled);
                    /** @var Cell<DateTime> $this_out */
                    $this_out = new Cell();
                    $this_out->wipeThis();
                    /** @var Cell<DateTime> $self_out */
                    $self_out = new Cell();
                    $self_out->wipeSelf();',
                'assertions' => [
                    '$filled===' => 'Cell<*>',
                    '$this_out===' => 'Cell<*>',
                    '$self_out===' => 'Cell<*>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionCombinedWithAnArgumentKeepsBoth' => [
                // `Box<*>|Box<DateTime>` stays two members: the arguments print differently, so the types differ
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    function takesBare(Box $b): void {}

                    /** @var Box<*> $star */
                    $star = new Box();
                    /** @var Box $bare */
                    $bare = new Box();
                    /** @var Box<DateTime> $date */
                    $date = new Box();
                    $with_bare = rand(0, 1) ? $star : $bare;
                    $with_date = rand(0, 1) ? $star : $date;
                    $with_itself = rand(0, 1) ? $star : $star;
                    takesBare($with_bare);',
                'assertions' => [
                    '$with_bare===' => 'Box|Box<*>',
                    '$with_date===' => 'Box<*>|Box<DateTime>',
                    '$with_itself===' => 'Box<*>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadsOfAnObjectsMembersKeepTheStar' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @method Box<T> magic()
                     */
                    class Box {
                        /** @var Box<T> */
                        public $prop;

                        public function __construct() {
                            $this->prop = $this;
                        }

                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @return properties-of<Box<*>> */
                    function props() {
                        throw new Exception();
                    }

                    /** @var Box<*> $b */
                    $b = new Box();
                    $vars = get_object_vars($b);
                    $object_var = $vars["prop"];
                    $properties = props();
                    $properties_of = $properties["prop"];
                    $magic = $b->magic();
                    $nested = $b->prop->prop;',
                'assertions' => [
                    '$object_var===' => 'Box<*>',
                    '$properties_of===' => 'Box<*>',
                    '$magic===' => 'Box<*>',
                    '$nested===' => 'Box<*>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInAClosureParamOfAReadTypeIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Closure(Closure(): Box<T>): void */
                        public function deep(): Closure {
                            throw new Exception();
                        }
                    }

                    /** @var Box<*> $b */
                    $b = new Box();
                    $deep = $b->deep();',
                'assertions' => [
                    '$deep===' => 'Closure[impure](Closure[impure]():never):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionParamOutIsAStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param-out Box<T> $out */
                        public function fill(mixed &$out): void {
                            $out = $this;
                        }
                    }

                    /** @var Box<*> $b */
                    $b = new Box();
                    $b->fill($out);',
                'assertions' => [
                    '$out===' => 'Box<*>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadIntoAnotherClassHoldsTheBoundOfTheReceiver' => [
                'code' => '<?php
                    /** @template T */
                    final class Free {
                        /** @return T */
                        public function get() {
                            throw new Exception();
                        }
                    }

                    /** @template T of object */
                    final class Box {
                        /** @var Free<T> */
                        public $prop;

                        public function __construct() {
                            $this->prop = new Free();
                        }

                        /** @return Free<T> */
                        public function free(): Free {
                            return $this->prop;
                        }
                    }

                    /** @var Box<*> $b */
                    $b = new Box();
                    $from_method = $b->free()->get();
                    $from_property = $b->prop->get();
                    $either = rand(0, 1) ? $b->free() : $b->prop;
                    $from_either = $either->get();',
                'assertions' => [
                    '$from_method===' => 'object',
                    '$from_property===' => 'object',
                    '$from_either===' => 'object',
                ],
                'ignored_issues' => ['MixedPropertyTypeCoercion'],
                'php_version' => '8.0',
            ],
            'starProjectionOfAConditionalAssertionIsIteratedWithItsBound' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue of object
                     * @implements IteratorAggregate<TKey, TValue>
                     */
                    final class Collection implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            throw new Exception();
                        }
                    }

                    /** @psalm-assert-if-true Collection<*, *> $x */
                    function isCollection(mixed $x): bool {
                        return true;
                    }

                    /** @psalm-assert-if-false Collection<*, *> $x */
                    function isNotCollection(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a, mixed $b): void {
                        if (isCollection($a)) {
                            [$first] = [...$a];
                            /** @psalm-check-type-exact $first = object */
                        }

                        if (!isNotCollection($b)) {
                            [$second] = [...$b];
                            /** @psalm-check-type-exact $second = object */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'starProjectionReadThroughATemplatedMixinKeepsTheStar' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T of object */
                    final class Box {}

                    /** @template TModel of Model */
                    final class Builder {
                        /** @return TModel */
                        public function first(): Model {
                            throw new Exception();
                        }

                        /** @return Builder<TModel> */
                        public function self(): Builder {
                            return $this;
                        }

                        /** @return Box<TModel> */
                        public function boxed(): Box {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @mixin Builder<TModel>
                     */
                    final class Relation {}

                    /** @var Relation<*> $relation */
                    $relation = new Relation();
                    $first = $relation->first();
                    $self = $relation->self();
                    $boxed = $relation->boxed();',
                'assertions' => [
                    '$first===' => 'Model',
                    '$self===' => 'Builder<*>',
                    '$boxed===' => 'Box<covariant Model>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadThroughACovariantMixinReadsTheBoundOfTheReceiver' => [
                'code' => '<?php
                    class Model {}
                    final class Post extends Model {}

                    /** @template-covariant T of Model */
                    final class Box {
                        /** @return T */
                        public function first(): Model {
                            throw new Exception();
                        }

                        /** @return Box<T> */
                        public function self(): Box {
                            return $this;
                        }
                    }

                    /**
                     * @template T of Post
                     * @template D
                     * @mixin Box<T>
                     */
                    final class Many {}

                    /** @var Many<*, int> $many */
                    $many = new Many();
                    $first = $many->first();
                    $self = $many->self();',
                'assertions' => [
                    '$first===' => 'Post',
                    '$self===' => 'Box<Post>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionCovariantMixinOfAConcreteReceiverTakesItsArgument' => [
                'code' => '<?php
                    class Model {}
                    final class Post extends Model {}

                    /** @template-covariant T of Model */
                    final class Box {
                        /** @param Box<T> $other */
                        public function merge(Box $other): void {}
                    }

                    /**
                     * @template T of Model
                     * @template D
                     * @mixin Box<T>
                     */
                    final class Many {}

                    /**
                     * @param Many<Post, int> $many
                     * @param Box<Post> $other
                     */
                    function f(Many $many, Box $other): void {
                        $many->merge($other);
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidTemplateParam'],
                'php_version' => '8.0',
            ],
            'starProjectionReadThroughACovariantMixinKeepsANestedStar' => [
                'code' => '<?php
                    class Model {}
                    final class Post extends Model {}

                    /**
                     * @template A
                     * @template B
                     */
                    final class Pair {}

                    /** @template-covariant T */
                    final class Box {
                        /** @return T */
                        public function first(): mixed {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of Post
                     * @mixin Box<Pair<T, int>>
                     */
                    final class Pairs {}

                    /**
                     * @template T of Post
                     * @mixin Box<Closure(T): void>
                     */
                    final class Handlers {}

                    /** @var Pairs<*> $pairs */
                    $pairs = new Pairs();
                    $pair = $pairs->first();
                    /** @var Handlers<*> $handlers */
                    $handlers = new Handlers();
                    $handler = $handlers->first();',
                'assertions' => [
                    '$pair===' => 'Pair<covariant Post, int>',
                    '$handler===' => 'Closure[impure](never):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadThroughAnInvariantMixinReadsANestedCovariantArgument' => [
                'code' => '<?php
                    class Model {}
                    final class Post extends Model {}

                    /** @template-covariant T of Model */
                    final class Items {
                        /** @return T */
                        public function first(): Model {
                            throw new Exception();
                        }
                    }

                    /** @template T */
                    final class Payload {
                        /** @return T */
                        public function get(): mixed {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of Post
                     * @mixin Payload<Items<T>>
                     */
                    final class Proxy {}

                    /** @var Proxy<*> $proxy */
                    $proxy = new Proxy();
                    $items = $proxy->get();
                    $first = $items->first();',
                'assertions' => [
                    '$items===' => 'Items<Post>',
                    '$first===' => 'Post',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadThroughOffsetGetKeepsTheStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /**
                     * @template T of object
                     * @implements ArrayAccess<int, Box<T>>
                     */
                    final class Offsets implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        /** @return Box<T> */
                        public function offsetGet(mixed $offset): mixed {
                            throw new Exception();
                        }

                        public function offsetSet(mixed $offset, mixed $value): void {}

                        public function offsetUnset(mixed $offset): void {}
                    }

                    /** @var Offsets<*> $offsets */
                    $offsets = new Offsets();
                    $box = $offsets[0];',
                'assertions' => [
                    '$box===' => 'Box<*>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIterationOfAWrappedArgumentIsAStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /**
                     * @template T of object
                     * @implements IteratorAggregate<int, Box<T>>
                     */
                    final class Boxes implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            throw new Exception();
                        }
                    }

                    /** @var Boxes<*> $boxes */
                    $boxes = new Boxes();
                    $item = null;

                    foreach ($boxes as $item) {
                    }',
                'assertions' => [
                    '$item===' => 'Box<*>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInheritedThroughAWrappedImplementsKeepsTheStar' => [
                'code' => '<?php
                    /** @template T of object */
                    interface Getter {
                        /** @return T */
                        public function get(): object;
                    }

                    /**
                     * @template T of object
                     * @implements Getter<Box<T>>
                     */
                    final class Box implements Getter {
                        public function get(): object {
                            return $this;
                        }
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<stdClass> $concrete
                     */
                    function f(Box $any, Box $concrete): void {
                        $inherited = $any->get();
                        /** @psalm-check-type-exact $inherited = Box<*> */
                        $known = $concrete->get();
                        /** @psalm-check-type-exact $known = Box<stdClass> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInheritedThroughAClassInBetweenKeepsTheStarOfAUnion' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        abstract public function get();
                    }

                    /**
                     * @template T of object
                     * @extends Base<T|Box<T>>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template U of object
                     * @extends Middle<U>
                     */
                    abstract class Child extends Middle {}

                    /**
                     * @param Middle<*> $middle
                     * @param Child<*> $child
                     */
                    function test(Middle $middle, Child $child): void {
                        $from_middle = $middle->get();
                        /** @psalm-check-type-exact $from_middle = object */
                        $from_child = $child->get();
                        /** @psalm-check-type-exact $from_child = object */
                    }',
            ],
            'starProjectionSpreadOfAWrappedArgumentIsAStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /**
                     * @template T of object
                     * @implements IteratorAggregate<int, Box<T>>
                     */
                    final class Boxes implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            throw new Exception();
                        }
                    }

                    /** @param Boxes<*> $boxes */
                    function f(Boxes $boxes): void {
                        $all = [...$boxes];
                        /** @psalm-check-type-exact $all = list<Box<*>> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIterationReadsTheBoundOfTheReceiver' => [
                'code' => '<?php
                    abstract class Model {}
                    final class Role extends Model {}

                    /**
                     * @template TValue
                     * @implements IteratorAggregate<int, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        /** @return ArrayIterator<int, TValue> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Collection<TModel>
                     */
                    class ModelCollection extends Collection {}

                    /**
                     * @template TRole of Role
                     * @extends ModelCollection<TRole>
                     */
                    final class RoleCollection extends ModelCollection {}

                    /** @var ModelCollection<*> $star */
                    $star = new ModelCollection();
                    /** @var ModelCollection<Role> $roles */
                    $roles = new ModelCollection();
                    /** @var RoleCollection<*> $star_roles */
                    $star_roles = new RoleCollection();
                    /** @var ModelCollection<*>&Countable $counted */
                    $counted = new ModelCollection();
                    /** @var list<ModelCollection<*>> $nested */
                    $nested = [];
                    $key = null;
                    $model = null;
                    $role = null;
                    $star_role = null;
                    $counted_model = null;
                    $nested_model = null;

                    foreach ($star as $key => $model) {}

                    foreach ($roles as $role) {}

                    foreach ($star_roles as $star_role) {}

                    foreach ($counted as $counted_model) {}

                    foreach ($nested as $inner) {
                        foreach ($inner as $nested_model) {}
                    }

                    $array = iterator_to_array($star);
                    $iterator = $star->getIterator();',
                'assertions' => [
                    '$key===' => 'int|null',
                    '$model===' => 'Model|null',
                    '$role===' => 'Role|null',
                    '$star_role===' => 'Role|null',
                    '$counted_model===' => 'Model|null',
                    '$nested_model===' => 'Model|null',
                    '$array===' => 'array<int, Model>',
                    '$iterator===' => 'ArrayIterator<int, covariant Model>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIterationReadsTheBoundOfACovariantParent' => [
                'code' => '<?php
                    abstract class Model {}

                    /**
                     * @template TKey of array-key
                     * @template-covariant TValue
                     * @implements IteratorAggregate<TKey, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        /**
                         * @return ArrayIterator<TKey, TValue>
                         * @psalm-suppress InvalidTemplateParam
                         */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TModel of Model
                     * @extends Collection<TKey, TModel>
                     */
                    final class EloquentCollection extends Collection {}

                    /**
                     * @template TId of positive-int
                     * @template TModel of Model
                     * @extends Collection<TId, TModel>
                     */
                    final class ByIdCollection extends Collection {}

                    /** @var EloquentCollection<*, *> $any */
                    $any = new EloquentCollection();
                    /** @var EloquentCollection<int, *> $listed */
                    $listed = new EloquentCollection();
                    /** @var ByIdCollection<*, *> $by_id */
                    $by_id = new ByIdCollection();
                    $any_key = null;
                    $any_model = null;
                    $listed_key = null;
                    $listed_model = null;
                    $id = null;

                    foreach ($any as $any_key => $any_model) {}

                    foreach ($listed as $listed_key => $listed_model) {}

                    foreach ($by_id as $id => $_) {}',
                'assertions' => [
                    '$any_key===' => 'array-key|null',
                    '$any_model===' => 'Model|null',
                    '$listed_key===' => 'int|null',
                    '$listed_model===' => 'Model|null',
                    '$id===' => 'int<1, max>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIterationReadsTheBoundOfEachReceiver' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T of object */
                    final class Box {}

                    /**
                     * @template TValue
                     * @implements IteratorAggregate<int, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        /** @return ArrayIterator<int, TValue> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Collection<TModel>
                     */
                    final class ModelCollection extends Collection {}

                    /**
                     * @template TString of string
                     * @extends Collection<TString>
                     */
                    final class StringCollection extends Collection {}

                    /**
                     * @template T of Model
                     * @implements IteratorAggregate<array-key, T>
                     */
                    final class Listed implements IteratorAggregate {
                        /** @return ArrayIterator<int, T> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of Model
                     * @implements IteratorAggregate<int, Box<T>>
                     */
                    final class Boxes implements IteratorAggregate {
                        /** @return ArrayIterator<int, Box<T>> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /** @var ModelCollection<*>|StringCollection<*> $either */
                    $either = new ModelCollection();
                    /** @var Listed<*> $listed */
                    $listed = new Listed();
                    /** @var Boxes<*> $boxes */
                    $boxes = new Boxes();
                    $value = null;
                    $listed_key = null;
                    $listed_model = null;
                    $box = null;

                    foreach ($either as $value) {}

                    foreach ($listed as $listed_key => $listed_model) {}

                    foreach ($boxes as $box) {}',
                'assertions' => [
                    '$value===' => 'Model|null|string',
                    '$listed_key===' => 'int|null',
                    '$listed_model===' => 'Model|null',
                    '$box===' => 'Box<covariant Model>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIteratorOfAReceiverReadsTheBound' => [
                'code' => '<?php
                    abstract class Model {}

                    /**
                     * @template TValue
                     * @implements IteratorAggregate<int, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        /** @return ArrayIterator<int, TValue> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Collection<TModel>
                     */
                    final class ModelCollection extends Collection {}

                    /** @var ModelCollection<*> $models */
                    $models = new ModelCollection();
                    $iterator = $models->getIterator();
                    $model = null;

                    foreach ($iterator as $model) {}

                    $current = $iterator->current();',
                'assertions' => [
                    '$iterator===' => 'ArrayIterator<int, covariant Model>',
                    '$model===' => 'Model|null',
                    '$current===' => 'Model|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadOfAReceiverKeepsAStarThatHoldsTheBound' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T */
                    final class Box {
                        /** @return T */
                        public function get(): mixed {
                            throw new Exception();
                        }
                    }

                    /** @template K of array-key */
                    final class Keyed {}

                    /** @template TValue */
                    class Collection {
                        /** @return ArrayIterator<int, TValue> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }

                        /** @return Box<Box<TValue>> */
                        public function nested(): Box {
                            throw new Exception();
                        }

                        /** @return Collection<TValue> */
                        public function copy(): Collection {
                            return $this;
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Collection<TModel>
                     */
                    class ModelCollection extends Collection {
                        /** @return ModelCollection<TModel> */
                        public function same(): ModelCollection {
                            return $this;
                        }
                    }

                    /**
                     * @template TInt of int
                     * @extends Collection<TInt>
                     */
                    final class IntCollection extends Collection {
                        /** @return Keyed<TInt> */
                        public function keyed(): Keyed {
                            throw new Exception();
                        }
                    }

                    /** @var Collection<*> $any */
                    $any = new Collection();
                    /** @var ModelCollection<*> $models */
                    $models = new ModelCollection();
                    /** @var IntCollection<*> $ints */
                    $ints = new IntCollection();

                    $any_iterator = $any->getIterator();
                    $same = $models->same();
                    $copy = $models->copy();
                    $nested = $models->nested();
                    $nested_model = $nested->get()->get();
                    $keyed = $ints->keyed();',
                'assertions' => [
                    '$any_iterator===' => 'ArrayIterator<int, *>',
                    '$same===' => 'ModelCollection<*>',
                    '$copy===' => 'Collection<covariant Model>',
                    '$nested===' => 'Box<covariant Box<covariant Model>>',
                    '$nested_model===' => 'Model',
                    '$keyed===' => 'Keyed<covariant int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadOfAParentArgumentWrappingTheTemplateReadsTheBound' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T */
                    final class Box {}

                    /** @template TGet */
                    abstract class Getter {
                        /** @return ArrayIterator<int, TGet> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Getter<Box<TModel>>
                     */
                    final class BoxGetter extends Getter {}

                    /** @var BoxGetter<*> $getter */
                    $getter = new BoxGetter();
                    $iterator = $getter->getIterator();
                    $box = null;

                    foreach ($iterator as $box) {}',
                'assertions' => [
                    '$iterator===' => 'ArrayIterator<int, covariant Box<covariant Model>>',
                    '$box===' => 'Box<covariant Model>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIterationOfAUnionWithAConcreteReceiverReadsEachReceiver' => [
                'code' => '<?php
                    abstract class Model {}

                    /**
                     * @template TValue
                     * @implements IteratorAggregate<int, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        /** @return ArrayIterator<int, TValue> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Collection<TModel>
                     */
                    final class ModelCollection extends Collection {}

                    /** @var ModelCollection<*>|Collection<int> $either */
                    $either = new ModelCollection();
                    $value = null;

                    foreach ($either as $value) {}',
                'assertions' => [
                    '$value===' => 'Model|int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionOfAnInterfaceMethodTagKeepsTheStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /**
                     * @template T of object
                     * @method Box<T> boxed()
                     */
                    interface Shelf {}

                    /** @param Shelf<*> $shelf */
                    function f(Shelf $shelf): void {
                        $boxed = $shelf->boxed();
                        /** @psalm-check-type-exact $boxed = Box<*> */
                        $factory = $shelf->boxed(...);
                        /** @psalm-check-type-exact $factory = Closure():Box<*> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'starProjectionOfAStaticCallThroughTheInstanceKeepsTheStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Box<T> */
                        public static function make(): Box {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of object
                     * @method static Box<T> magic()
                     */
                    class Shelf {
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /**
                     * @param Box<*> $any
                     * @param Shelf<*> $shelf
                     */
                    function f(Box $any, Shelf $shelf): void {
                        $made = $any::make();
                        /** @psalm-check-type-exact $made = Box<*> */
                        $factory = $any::make(...);
                        /** @psalm-check-type-exact $factory = Closure():Box<*> */
                        $magic = $shelf::magic();
                        /** @psalm-check-type-exact $magic = Box<*> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'starProjectionOfABoundNamingItsOwnClassIsExpandedOnce' => [
                'code' => '<?php
                    /** @template T of Node<*> */
                    class Node {
                        /** @return T */
                        public function child() {
                            throw new Exception();
                        }
                    }

                    /** @param Node<*> $node */
                    function f(Node $node): void {
                        $child = $node->child();
                        /** @psalm-check-type-exact $child = Node<*> */
                        $grandchild = $child->child();
                        /** @psalm-check-type-exact $grandchild = Node<*> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionAssertedIntersectionKeepsTheStar' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {}

                    /** @psalm-assert Box&Countable $x */
                    function assertCountableBox(mixed $x): void {}

                    /** @param Box<*> $box */
                    function f(Box $box): void {
                        assertCountableBox($box);
                        /** @psalm-check-type-exact $box = Box<*>&Countable */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionNarrowedToAGrandchildKeepsTheStarAndAppliesTheChildsBound' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {}

                    /**
                     * @template U of object
                     * @extends Box<U>
                     */
                    class Middle extends Box {}

                    /**
                     * @template V of DateTimeInterface
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {
                        /** @return V */
                        public function get() {
                            throw new Exception();
                        }
                    }

                    /** @param Box<*> $box */
                    function f(Box $box): void {
                        if ($box instanceof Child) {
                            /** @psalm-check-type-exact $box = Child<*> */
                            $date = $box->get();
                            /** @psalm-check-type-exact $date = DateTimeInterface */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionNestedInAnAssertedListHoldsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    final class Reader {}

                    /** @param list<Reader<Countable>> $list */
                    function takes(array $list): void {}

                    /** @psalm-assert-if-true list<Reader<*>> $x */
                    function isReaderList(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a): void {
                        if (isReaderList($a)) {
                            takes($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInANamespaceResolvesTheClassName' => [
                'code' => '<?php
                    namespace App\Models {
                        /**
                         * @template TFirst
                         * @template TSecond of object
                         */
                        final class Pair {
                            /** @return TSecond */
                            public function second(): object {
                                throw new \Exception();
                            }
                        }
                    }

                    namespace App {
                        use App\Models\Pair;
                        use App\Models\Pair as Couple;

                        /**
                         * @param \App\Models\Pair<int, *> $qualified
                         * @param Pair<int, *> $imported
                         * @param Couple<int, *> $aliased
                         */
                        function f(Models\Pair $qualified, Pair $imported, Couple $aliased): void {
                            /** @psalm-check-type-exact $qualified = \App\Models\Pair<int, *> */
                            /** @psalm-check-type-exact $imported = \App\Models\Pair<int, *> */
                            /** @psalm-check-type-exact $aliased = \App\Models\Pair<int, *> */
                            $second = $imported->second();
                            /** @psalm-check-type-exact $second = object */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInAnAssertedClassStringHoldsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    interface Reader {}

                    /** @param Reader<Countable> $reader */
                    function takes(Reader $reader): void {}

                    /** @psalm-assert-if-true class-string<Reader<*>> $x */
                    function isReaderClass(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a): void {
                        if (isReaderClass($a)) {
                            takes(new $a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInAnAssertedClassStringWhenFalseHoldsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    interface Reader {}

                    /** @param Reader<Countable> $reader */
                    function takes(Reader $reader): void {}

                    /** @psalm-assert-if-false class-string<Reader<*>> $x */
                    function isNotReaderClass(mixed $x): bool {
                        return false;
                    }

                    function f(mixed $a): void {
                        if (isNotReaderClass($a)) {
                            return;
                        }

                        takes(new $a);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInAnAssertedClosureParameterHoldsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of Countable */
                    interface Reader {}

                    /**
                     * @template T
                     * @param Closure(Reader<T>): void $closure
                     * @return T
                     */
                    function readClosure(Closure $closure): mixed {
                        throw new Exception();
                    }

                    /** @psalm-assert-if-true Closure(Reader<*>): void $x */
                    function isReaderClosure(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a): void {
                        if (isReaderClosure($a)) {
                            $read = readClosure($a);
                            /** @psalm-check-type-exact $read = Countable */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidTemplateParam'],
                'php_version' => '8.0',
            ],
            'starProjectionSetterOfAKnownArgumentTakesThatArgument' => [
                'code' => '<?php
                    /**
                     * @template TFirst of object
                     * @template TSecond of object
                     */
                    final class Pair {
                        /** @param TFirst $value */
                        public function setFirst(object $value): void {}

                        /** @return TSecond */
                        public function second(): object {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<DateTime, *> $pair */
                    function f(Pair $pair): void {
                        $pair->setFirst(new DateTime());
                        $second = $pair->second();
                        /** @psalm-check-type-exact $second = object */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionEmptyListFitsAListOfNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param list<T> $values */
                        public function setAll(array $values): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->setAll([]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionSelfOutAndThisOutKeepTheStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Cell {
                        /** @psalm-this-out Cell<T> */
                        public function keepThis(): void {}

                        /** @psalm-self-out Cell<T> */
                        public function keepSelf(): void {}
                    }

                    /** @param Cell<*> $this_out */
                    function f(Cell $this_out, Cell $self_out): void {
                        $this_out->keepThis();
                        /** @psalm-check-type-exact $this_out = Cell<*> */
                        /** @var Cell<*> $self_out */
                        $self_out->keepSelf();
                        /** @psalm-check-type-exact $self_out = Cell<*> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionCallbackOfAReceiverMethodTakesTheBound' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param Closure(T): void $callback */
                        public function each(Closure $callback): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->each(static function (object $value): void {});
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionFirstClassCallableOfASetterIsAClosureOfNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param T $value */
                        public function set(object $value): void {}
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $set = $b->set(...);
                        /** @psalm-check-type-exact $set = Closure(never): void */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'starProjectionClosurePropertyIsWrittenAsTheBound' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var Closure(T): void */
                        public Closure $cb;

                        public function __construct() {
                            $this->cb = static function (object $value): void {};
                        }
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $b->cb = static function (object $value): void {};
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadsAPropertyOfAComposedParentArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template TModel of object
                     * @extends Base<Box<TModel>>
                     */
                    final class Composed extends Base {}

                    /** @param Composed<*> $composed */
                    function f(Composed $composed): void {
                        $value = $composed->value;
                        /** @psalm-check-type-exact $value = Box<covariant object> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionMethodTemplateNotBoundedByAStarTemplateTakesTheArgument' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /**
                         * @template U of object
                         * @param U $x
                         * @return U
                         */
                        public function id(object $x): object {
                            return $x;
                        }
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $b->id(new stdClass());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectionArrayNotRequiringAnElementOfTheTemplateAcceptsTheEmptyArray' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param array{value?: T} $a */
                        public function setOptional(array $a): void {}

                        /** @param list<T> $a */
                        public function setList(array $a): void {}

                        /** @param array{value: T|null} $a */
                        public function setNullable(array $a): void {}

                        /** @param iterable<array{value: T}> $a */
                        public function setIterable(iterable $a): void {}

                        /** @param Closure(array{value: T}): void $f */
                        public function each(Closure $f): void {}

                        /** @return array{value: T} */
                        public function get(): array {
                            throw new Exception();
                        }
                    }

                    /** @var Box<*> $any */
                    $any = new Box();
                    $any->setOptional([]);
                    $any->setList([]);
                    $any->setNullable(["value" => null]);
                    $any->setIterable([]);
                    $any->each(function (array $a): void {
                        /** @psalm-check-type-exact $a = array{value: object} */
                    });
                    $shape = $any->get();',
                'assertions' => [
                    '$shape===' => 'array{value: object}',
                ],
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
            'starProjectionStillChecksTheOtherArguments' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond of object
                     */
                    final class Pair {}

                    /** @param Pair<int, *> $p */
                    function takesStar(Pair $p): void {}

                    /** @param Pair<string, stdClass> $p */
                    function f(Pair $p): void {
                        takesStar($p);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:35 - Argument 1 of takesStar expects Pair<int, *>, but Pair<string, stdClass> provided',
            ],
            'starProjectionIsNotTheConcreteArgument' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond of object
                     */
                    final class Pair {}

                    /** @param Pair<int, stdClass> $p */
                    function takesConcrete(Pair $p): void {}

                    /** @param Pair<int, *> $p */
                    function f(Pair $p): void {
                        takesConcrete($p);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:39 - Argument 1 of takesConcrete expects Pair<int, stdClass>, but parent type Pair<int, *> provided',
            ],
            'starProjectionIsNotTheBoundArgument' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond of object
                     */
                    final class Pair {}

                    /** @param Pair<int, object> $p */
                    function takesBound(Pair $p): void {}

                    /** @param Pair<int, *> $p */
                    function f(Pair $p): void {
                        takesBound($p);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36 - Argument 1 of takesBound expects Pair<int, object>, but parent type Pair<int, *> provided',
            ],
            'starProjectionIsNotTheMixedArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @param Box<mixed> $b */
                    function takesMixed(Box $b): void {}

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        takesMixed($b);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - Argument 1 of takesMixed expects Box<mixed>, but parent type Box<*> provided',
            ],
            'starProjectionMethodTemplateBoundedByAStarTemplateOfACountableIsNever' => [
                'code' => '<?php
                    /** @template T of Countable */
                    final class Box {
                        /**
                         * @template U of T
                         * @param U $value
                         */
                        public function sub(object $value): void {}
                    }

                    /** @param Box<*> $box */
                    function f(Box $box): void {
                        $box->sub(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:35 - Argument 1 of Box::sub expects never, but stdClass provided',
            ],
            'starProjectionOfAnUnboundedTemplateIsNotAMixedValue' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @param Box<int> $b */
                    function takesInt(Box $b): void {}

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        takesInt($b);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34 - Argument 1 of takesInt expects Box<int>, but parent type Box<*> provided',
            ],
            'starProjectionFitsOnlyACovariantArgumentHoldingTheBound' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Reader {}

                    /**
                     * @template T of object
                     * @implements Reader<T>
                     */
                    final class ObjectReader implements Reader {}

                    /** @param Reader<stdClass> $r */
                    function takesStdClassReader(Reader $r): void {}

                    /** @param ObjectReader<*> $r */
                    function f(ObjectReader $r): void {
                        takesStdClassReader($r);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:45 - Argument 1 of takesStdClassReader expects Reader<stdClass>, but parent type ObjectReader<*> provided',
            ],
            'starProjectionOfAWrappedUnboundedTemplateIsNotAMixedValue' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Reader {}

                    /**
                     * @template T
                     * @implements Reader<list<T>>
                     */
                    final class ListReader implements Reader {}

                    /** @param Reader<list<string>> $r */
                    function takesStrings(Reader $r): void {}

                    /** @param ListReader<*> $r */
                    function f(ListReader $r): void {
                        takesStrings($r);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:38 - Argument 1 of takesStrings expects Reader<list<string>>, but parent type ListReader<*> provided',
            ],
            'starProjectionDoesNotBindATemplateArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /**
                     * @template T
                     * @param Box<T> $b
                     */
                    function takesTemplated(Box $b): void {}

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        takesTemplated($b);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40 - Argument 1 of takesTemplated expects Box<mixed>, but parent type Box<*> provided',
            ],
            'starProjectionDoesNotFitATemplateBoundByAnotherArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /**
                     * @template T
                     * @param T $value
                     * @param Box<T> $box
                     */
                    function pair(mixed $value, Box $box): void {}

                    /** @param Box<*> $box */
                    function f(Box $box): void {
                        pair(1, $box);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:33 - Argument 2 of pair expects Box<mixed>, but parent type Box<*> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionDoesNotBindATemplateArgumentNextToStars' => [
                'code' => '<?php
                    /**
                     * @template TRelated
                     * @template TParent
                     * @template TResult
                     */
                    final class Relation {}

                    /**
                     * @template T
                     * @param Relation<T, *, *> $r
                     */
                    function takesTemplated(Relation $r): void {}

                    /** @param Relation<*, *, *> $r */
                    function f(Relation $r): void {
                        takesTemplated($r);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:40 - Argument 1 of takesTemplated expects Relation<mixed, *, *>, but parent type Relation<*, *, *> provided',
            ],
            'omittedArgumentStaysMixedThroughAFunctionTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Page {}

                    /** @return Page */
                    function page(): Page {
                        return new Page();
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same($value) {
                        return $value;
                    }

                    /** @return Page<int, stdClass> */
                    function f(): Page {
                        return same(page());
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'starProjectionInExtends' => [
                'code' => '<?php
                    /** @template T */
                    class Box {}

                    /** @extends Box<*> */
                    final class StarBox extends Box {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - The * type argument of Box<*> is not allowed in @template-extends',
            ],
            'starProjectionInImplements' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @implements Box<*> */
                    final class StarBox implements Box {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - The * type argument of Box<*> is not allowed in @template-implements',
            ],
            'starProjectionInUse' => [
                'code' => '<?php
                    /** @template T */
                    trait Box {}

                    final class StarBox {
                        /** @use Box<*> */
                        use Box;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The * type argument of Box<*> is not allowed in @template-use',
            ],
            'starProjectionIsNoClassStringMapValue' => [
                'code' => '<?php
                    /** @param class-string-map<T, *> $map */
                    function f(array $map): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - class-string-map cannot take a * value',
            ],
            'starProjectionReadOfAWholeGenericArgumentIsStillAStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Box<T> */
                        public function same(): Box {
                            return $this;
                        }
                    }

                    /** @param Box<object> $b */
                    function takesBoxOfObject(Box $b): void {}

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        takesBoxOfObject($b->same());
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:42 - Argument 1 of takesBoxOfObject expects Box<object>, but parent type Box<*> provided',
            ],
            'starProjectionParamOfAReceiverExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param Box<T> $other */
                        public function merge(Box $other): void {}
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<DateTime> $date
                     */
                    function f(Box $any, Box $date): void {
                        $any->merge($date);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:37 - Argument 1 of Box::merge expects never, but Box<DateTime> provided',
            ],
            'starProjectionKeepsTheReceiverArgumentOfAnIndexedAccessParam' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template U
                     */
                    final class Holder {
                        /** @param T["fixed"] $v */
                        public function set($v): void {}
                    }

                    /** @param Holder<array{fixed: int, other: string}, *> $h */
                    function f(Holder $h): void {
                        $h->set("bad");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:33 - Argument 1 of Holder::set expects int, but \'bad\' provided',
            ],
            'starProjectionKeepsTheReceiverArgumentOfANullableIndexedAccessParam' => [
                'code' => '<?php
                    /**
                     * @template T of array{fixed: int|string}
                     * @template U
                     */
                    final class Holder {
                        /** @param (T|null)["fixed"] $v */
                        public function set($v): void {}
                    }

                    /** @param Holder<array{fixed: int}, *> $h */
                    function f(Holder $h): void {
                        $h->set("bad");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:33 - Argument 1 of Holder::set expects int|null, but \'bad\' provided',
            ],
            'starProjectionOfTheBaseOfAnOffsetAccessParamTakesNothing' => [
                'code' => '<?php
                    /** @template T of array{fixed: int} */
                    final class Holder {
                        /** @param (T|null)["fixed"] $v */
                        public function set($v): void {}
                    }

                    /** @param Holder<*> $h */
                    function f(Holder $h): void {
                        $h->set(1);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:33 - Argument 1 of Holder::set expects never, but 1 provided',
            ],
            'starProjectionBareParamRejectsAConcreteArgument' => [
                // a `*` and a bare `Box` both leave the argument unknown, a `Box<stdClass>` is not a bare `Box`: the
                // bare class taking any argument is a separate later change (see `Omitted`)
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    function takesBare(Box $b): void {}

                    /** @param Box<stdClass> $b */
                    function f(Box $b): void {
                        takesBare($b);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:35 - Argument 1 of takesBare expects Box<object>, but Box<stdClass> provided',
            ],
            'starProjectionNestedIsNotAnyNestedArgument' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /** @param Box<Box<*>> $b */
                    function takesNested(Box $b): void {}

                    /** @param Box<Box<DateTime>> $b */
                    function f(Box $b): void {
                        takesNested($b);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:37 - Argument 1 of takesNested expects Box<Box<*>>, but Box<Box<DateTime>> provided',
            ],
            'starProjectionOverridingReturnIsLessSpecific' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template TModel of Model */
                    final class Builder {}

                    /** @template TRelatedModel of Model */
                    abstract class Relation {
                        /** @return Builder<TRelatedModel> */
                        abstract public function builder(): Builder;
                    }

                    /**
                     * @template TRelatedModel of Model
                     * @extends Relation<TRelatedModel>
                     */
                    final class HasMany extends Relation {
                        /** @return Builder<*> */
                        public function builder(): Builder {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'LessSpecificImplementedReturnType',
            ],
            'starProjectionPropertyAssignmentExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var Box<T>|null */
                        public ?Box $prop = null;
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<DateTime> $date
                     */
                    function f(Box $any, Box $date): void {
                        $any->prop = $date;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38 - $any->prop with declared type \'null\' cannot be assigned type',
            ],
            'starProjectionListPropertyAppendExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var list<Box<T>> */
                        public array $boxes = [];
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<DateTime> $date
                     */
                    function f(Box $any, Box $date): void {
                        $any->boxes[] = $date;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25 - $any->boxes with declared type \'array<never, never>\' cannot be assigned type',
            ],
            'starProjectionFirstClassCallableExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param Box<T> $other */
                        public function merge(Box $other): void {}
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<DateTime> $date
                     */
                    function f(Box $any, Box $date): void {
                        $merge = $any->merge(...);
                        $merge($date);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:32 - Argument 1 expects never, but Box<DateTime> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'starProjectionClosureParamExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Closure(Box<T>): void */
                        public function sinkBox(): Closure {
                            throw new Exception();
                        }
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<DateTime> $date
                     */
                    function f(Box $any, Box $date): void {
                        $any->sinkBox()($date);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:41 - Argument 1 expects never, but Box<DateTime> provided',
            ],
            'starProjectionCombinedWithABareClassIsNotTheBound' => [
                // `Box<*>|Box<object>` stays two members: the arguments print differently, so the types differ
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /** @param Box<DateTime> $date */
                    function takesDate(Box $date): void {}

                    /**
                     * @param Box<*> $any
                     * @param Box $bare
                     */
                    function f(Box $any, Box $bare, bool $flag): void {
                        takesDate($flag ? $any : $bare);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:35 - Argument 1 of takesDate expects Box<DateTime>, but parent type Box<*>|Box<object> provided',
            ],
            'starProjectionFirstClassCallableReturnIsStillAStar' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Box<T> */
                        public function same(): Box {
                            return $this;
                        }
                    }

                    /** @param Box<object> $b */
                    function takesBoxOfObject(Box $b): void {}

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $same = $any->same(...);
                        takesBoxOfObject($same());
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:42 - Argument 1 of takesBoxOfObject expects Box<object>, but parent type Box<*> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'starProjectionReadThroughTwoLevelsOfInheritanceIsStillAStar' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {}

                    /** @template T of object */
                    class ParentBox {
                        /** @return Box<T> */
                        public function value(): Box {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template U of object
                     * @extends ParentBox<U>
                     */
                    class Middle extends ParentBox {}

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {}

                    /** @param Box<object> $b */
                    function takes(Box $b): void {}

                    /** @param Child<*> $c */
                    function f(Child $c): void {
                        takes($c->value());
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:30:31 - Argument 1 of takes expects Box<object>, but parent type Box<*> provided',
            ],
            'starInheritedByAUnionThroughAClassInBetweenIsNeverAsInput' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        abstract public function get();

                        /** @param T $value */
                        abstract public function set($value): void;
                    }

                    /**
                     * @template T
                     * @extends Base<T|null>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template U
                     * @extends Middle<U>
                     */
                    abstract class Child extends Middle {}

                    /** @param Child<*> $child */
                    function test(Child $child): void {
                        $child->set(null);
                        $child->set("a");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:37 - Argument 1 of Child::set expects null',
            ],
            'contravariantArgumentOfAnExtendedIntersectionKeepsItsMembersAsInput' => [
                'code' => '<?php
                    interface Marked {}

                    class A {}

                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        abstract public function get();

                        /** @param T $value */
                        abstract public function set($value): void;
                    }

                    /**
                     * @template T of object
                     * @extends Base<T&Marked>
                     */
                    abstract class Child extends Base {}

                    /** @param Child<contravariant A> $child */
                    function test(Child $child): void {
                        $child->set(new A());
                    }',
                'error_message' => 'Argument 1 of Child::set expects A&Marked, but A provided',
            ],
            'starProjectionPropertyThroughTwoLevelsOfInheritanceIsStillAStar' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {}

                    /** @template T of object */
                    class ParentBox {
                        /** @var Box<T>|null */
                        public ?Box $prop = null;
                    }

                    /**
                     * @template U of object
                     * @extends ParentBox<U>
                     */
                    class Middle extends ParentBox {}

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {}

                    /** @param Box<object> $b */
                    function takes(Box $b): void {}

                    /** @param Child<*> $c */
                    function f(Child $c): void {
                        if ($c->prop !== null) {
                            takes($c->prop);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:29:35 - Argument 1 of takes expects Box<object>, but parent type Box<*> provided',
            ],
            'starProjectionAssertedIfTrueOfAnInvariantClassIsStillAStar' => [
                'code' => '<?php
                    /** @template T of Countable */
                    final class Inv {}

                    /** @param Inv<Countable> $i */
                    function takes(Inv $i): void {}

                    /** @psalm-assert-if-true Inv<*> $x */
                    function isInv(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a): void {
                        if (isInv($a)) {
                            takes($a);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:35 - Argument 1 of takes expects Inv<Countable>, but parent type Inv<*> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionAssertedIfFalseOfAnInvariantClassIsStillAStar' => [
                'code' => '<?php
                    /** @template T of Countable */
                    final class Inv {}

                    /** @param Inv<Countable> $i */
                    function takes(Inv $i): void {}

                    /** @psalm-assert-if-false Inv<*> $x */
                    function isNotInv(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a): void {
                        if (!isNotInv($a)) {
                            takes($a);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:35 - Argument 1 of takes expects Inv<Countable>, but parent type Inv<*> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionOfAnExplicitAndABareClassIsNotTheBareClass' => [
                // `Box<object>|Box` leaves the argument out of only one of its members: it is not a bare `Box`
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /** @param Box<object>|Box $b */
                    function explicitThenBare(Box $b): void {}

                    /** @param Box<object> $b */
                    function explicitOnly(Box $b): void {}

                    /** @param Box<*> $star */
                    function f(Box $star): void {
                        explicitThenBare($star);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:42 - Argument 1 of explicitThenBare expects Box<object>, but parent type Box<*> provided',
            ],
            'starProjectionNestedReadIsCovariantAtTheOutermostArgument' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Box<Box<T>> */
                        public function nested(): Box {
                            throw new Exception();
                        }
                    }

                    /** @param Box<Box<DateTime>> $b */
                    function takesNestedDates(Box $b): void {}

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        takesNestedDates($any->nested());
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:42 - Argument 1 of takesNestedDates expects Box<Box<DateTime>>, but parent type Box<covariant Box<*>> provided',
            ],
            'starProjectionNestedInAnAssertedListIsStillAStar' => [
                'code' => '<?php
                    /** @template T of Countable */
                    final class Inv {}

                    /** @param list<Inv<Countable>> $list */
                    function takes(array $list): void {}

                    /** @psalm-assert-if-true list<Inv<*>> $x */
                    function isInvList(mixed $x): bool {
                        return true;
                    }

                    function f(mixed $a): void {
                        if (isInvList($a)) {
                            takes($a);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:35 - Argument 1 of takes expects list<Inv<Countable>>, but parent type list<Inv<*>> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseOfAnAssertionOfAKnownTypeArgument' => [
                'code' => '<?php
                    interface Node {}

                    /** @template T of Node */
                    interface Handler {
                        /** @psalm-assert-if-true T $node */
                        public function supports(Node $node): bool;
                    }

                    /** @param Handler<Node> $handler */
                    function f(Node $node, Handler $handler): void {
                        if (!$handler->supports($node)) {
                            echo "unsupported";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'falseOfAnAssertionOfAnOmittedTypeArgument' => [
                'code' => '<?php
                    interface Node {}

                    /** @template T of Node */
                    interface Handler {
                        /** @psalm-assert-if-true T $node */
                        public function supports(Node $node): bool;
                    }

                    /** @param Handler $handler */
                    function f(Node $node, Handler $handler): void {
                        if (!$handler->supports($node)) {
                            echo "unsupported";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'unknownTypeArgumentNeverOfTheTypeOfTheValue' => [
                'code' => '<?php
                    final class Leaf {}
                    final class Branch {}

                    /** @template T of object */
                    interface Handler {
                        /** @psalm-assert-if-true T $node */
                        public function supports(object $node): bool;
                    }

                    /** @param Handler<covariant Leaf> $handler */
                    function f(Branch $node, Handler $handler): void {
                        if ($handler->supports($node)) {
                            echo "supported";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'unknownScalarTypeArgumentNeverOfTheTypeOfTheValue' => [
                'code' => '<?php
                    /** @template T */
                    interface Guard {
                        /** @psalm-assert-if-true T $value */
                        public function is(mixed $value): bool;
                    }

                    /** @param Guard<covariant int> $guard */
                    function f(string $value, Guard $guard): void {
                        if ($guard->is($value)) {
                            echo "int";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'starProjectionCallableOfAMethodReturningTheTemplateIsNotTheBound' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Box<T> */
                        public function same(): Box {
                            return $this;
                        }
                    }

                    /** @param callable(): Box<*> $factory */
                    function takesStarFactory(callable $factory): void {}

                    /** @param callable(): Box<object> $factory */
                    function takesFactory(callable $factory): void {}

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        takesStarFactory([$any, "same"]);
                        takesStarFactory($any->same(...));
                        takesFactory([$any, "same"]);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:38 - Argument 1 of takesFactory expects callable[impure]():Box<object>, but parent type callable[impure]():Box<*> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'starProjectionOffsetSetOfAWrappedArgumentExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {}

                    /**
                     * @template T of object
                     * @extends ArrayAccess<int, Box<T>>
                     */
                    interface Shelf extends ArrayAccess {}

                    /**
                     * @param Shelf<*> $shelf
                     * @param Box<DateTime> $date
                     */
                    function f(Shelf $shelf, Box $date): void {
                        $shelf[0] = $date;
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:37 - Argument 2 of Shelf::offsetSet expects never, but Box<DateTime> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionFirstClassSetterOfAWrappedArgumentExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    interface Setter {
                        /** @param T $value */
                        public function set(object $value): void;
                    }

                    /**
                     * @template T of object
                     * @implements Setter<Box<T>>
                     */
                    final class Box implements Setter {
                        public function set(object $value): void {}
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<DateTime> $date
                     */
                    function f(Box $any, Box $date): void {
                        $any->set(...)($date);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:40 - Argument 1 expects never, but Box<DateTime> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'starProjectionCallableParameterOfAWrappedArgumentExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    interface Sink {
                        /** @return Closure(T): void */
                        public function sink(): Closure;
                    }

                    /**
                     * @template T of object
                     * @implements Sink<Box<T>>
                     */
                    final class Box implements Sink {
                        public function sink(): Closure {
                            return static function (object $value): void {};
                        }
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<DateTime> $date
                     */
                    function f(Box $any, Box $date): void {
                        $any->sink()($date);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:38 - Argument 1 expects never, but Box<DateTime> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionSetterOfAReceiverExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param T $value */
                        public function set(object $value): void {}
                    }

                    /** @var Box<*> $b */
                    $b = new Box();
                    $b->set(new stdClass());',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29 - Argument 1 of Box::set expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionClosureReturnedFromAReceiverExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Closure(T): void */
                        public function setter(): Closure {
                            throw new Exception();
                        }
                    }

                    /** @var Box<*> $b */
                    $b = new Box();
                    ($b->setter())(new DateTime());',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36 - Argument 1 expects never, but DateTime provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionNestedReadIsWrittenToAsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Box<Box<T>> */
                        public function nested(): Box {
                            throw new Exception();
                        }

                        /** @param T $value */
                        public function set(object $value): void {}
                    }

                    /** @var Box<*> $b */
                    $b = new Box();
                    /** @var Box<stdClass> $box_of_std_class */
                    $box_of_std_class = new Box();
                    $b->nested()->set($box_of_std_class);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:39 - Argument 1 of Box::set expects never, but Box<stdClass> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionCallableOfASetterExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    interface Setter {
                        /** @param T $value */
                        public function set(object $value): void;
                    }

                    /**
                     * @template T of object
                     * @implements Setter<Box<T>>
                     */
                    final class Box implements Setter {
                        public function set(object $value): void {}
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<DateTime> $date
                     */
                    function f(Box $any, Box $date): void {
                        Closure::fromCallable([$any, "set"])($date);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:62 - Argument 1 expects never, but Box<DateTime> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionPropertyWriteExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var T */
                        public object $value;

                        /** @param T $value */
                        public function __construct(object $value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->value = new stdClass();
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:39 - $any->value with declared type \'never\' cannot be assigned type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionSetterOfAKnownArgumentStillTakesThatArgument' => [
                'code' => '<?php
                    /**
                     * @template TFirst of object
                     * @template TSecond of object
                     */
                    final class Pair {
                        /** @param TFirst $value */
                        public function setFirst(object $value): void {}
                    }

                    /** @param Pair<DateTime, *> $pair */
                    function f(Pair $pair): void {
                        $pair->setFirst(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:41 - Argument 1 of Pair::setFirst expects DateTime, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionFirstClassCallableOfASetterExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param T $value */
                        public function set(object $value): void {}
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $set = $b->set(...);
                        $set(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:30 - Argument 1 expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'starProjectionCallableOfASetterIsNotACallableOfAKnownType' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param T $value */
                        public function set(object $value): void {}
                    }

                    /** @param callable(stdClass): void $callback */
                    function takesCallable(callable $callback): void {}

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        takesCallable([$any, "set"]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:39 - Argument 1 of takesCallable expects callable[impure](stdClass):void, but callable[impure](never):void provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionCallbackOfACovariantReceiverExpectsTheBound' => [
                'code' => '<?php
                    /** @template-covariant T of object */
                    final class Reader {
                        /** @param Closure(T): void $callback */
                        public function each(Closure $callback): void {}
                    }

                    /** @param Reader<*> $any */
                    function f(Reader $any): void {
                        $any->each(static function (int $value): void {});
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - Argument 1 of Reader::each expects Closure[impure](object):void, but Closure[pure](int):void provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionSetterOfAnIntersectionReceiverExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {
                        /** @param T $value */
                        public function set(object $value): void {}
                    }

                    /** @param Box<*>&Countable $any */
                    function f(Box $any): void {
                        $any->set(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35 - Argument 1 of Box::set expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionSetterForwardedByAMixinExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Setter {
                        /** @param T $value */
                        public function set(object $value): void {}
                    }

                    /**
                     * @template T of object
                     * @mixin Setter<T>
                     */
                    final class Box {
                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->set(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:35 - Argument 1 of Setter::set expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionWriteThroughACovariantMixinExpectsNever' => [
                'code' => '<?php
                    class Model {}
                    final class Post extends Model {}

                    /** @template-covariant T of Model */
                    final class Box {
                        /** @param Box<T> $other */
                        public function merge(Box $other): void {}
                    }

                    /**
                     * @template T of Model
                     * @template D
                     * @mixin Box<T>
                     */
                    final class Many {}

                    /**
                     * @param Many<*, int> $many
                     * @param Box<Post> $other
                     */
                    function f(Many $many, Box $other): void {
                        $many->merge($other);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:38 - Argument 1 of Box::merge expects Box<never>, but Box<Post> provided',
                'error_levels' => ['InvalidTemplateParam'],
                'php_version' => '8.0',
            ],
            'starProjectionWriteThroughACovariantMixinOfAParentExpectsNever' => [
                'code' => '<?php
                    class Model {}
                    final class Post extends Model {}

                    /** @template-covariant T of Model */
                    final class Box {
                        /** @param Box<T> $other */
                        public function merge(Box $other): void {}
                    }

                    /**
                     * @template TRelated of Model
                     * @template TOwner
                     * @mixin Box<TRelated>
                     */
                    abstract class Relation {}

                    /**
                     * @template TItem of Model
                     * @template TParent
                     * @extends Relation<TItem, TParent>
                     */
                    final class Many extends Relation {}

                    /**
                     * @param Many<*, int> $many
                     * @param Box<Post> $other
                     */
                    function f(Many $many, Box $other): void {
                        $many->merge($other);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:30:38 - Argument 1 of Box::merge expects Box<never>, but Box<Post> provided',
                'error_levels' => ['InvalidTemplateParam'],
                'php_version' => '8.0',
            ],
            'starProjectionWriteThroughACovariantMixinOfATraitExpectsNever' => [
                'code' => '<?php
                    class Model {}
                    final class Post extends Model {}

                    /** @template-covariant T of Model */
                    final class Box {
                        /** @param Box<T> $other */
                        public function merge(Box $other): void {}
                    }

                    /**
                     * @template TModel of Model
                     * @mixin Box<TModel>
                     */
                    trait HasBox {}

                    /** @template T of Post */
                    final class Many {
                        /** @use HasBox<T> */
                        use HasBox;
                    }

                    /**
                     * @param Many<*> $many
                     * @param Box<Post> $other
                     */
                    function f(Many $many, Box $other): void {
                        $many->merge($other);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:28:38 - Argument 1 of Box::merge expects Box<never>, but Box<Post> provided',
                'error_levels' => ['InvalidTemplateParam'],
                'php_version' => '8.0',
            ],
            'starProjectionWriteIntoANestedStarOfACovariantMixinExpectsNever' => [
                'code' => '<?php
                    class Post {}
                    final class SubPost extends Post {}

                    /**
                     * @template A
                     * @template B
                     */
                    final class Pair {
                        /** @param A $a */
                        public function set(mixed $a): void {}
                    }

                    /** @template-covariant T */
                    final class Box {
                        /** @return T */
                        public function first(): mixed {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of Post
                     * @mixin Box<Pair<T, int>>
                     */
                    final class Many {}

                    /** @param Many<*> $many */
                    function f(Many $many): void {
                        $many->first()->set(new Post());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:30:45 - Argument 1 of Pair::set expects never, but Post provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionOffsetSetOfATemplateExpectsNever' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @extends ArrayAccess<int, T>
                     */
                    interface Shelf extends ArrayAccess {}

                    /** @param Shelf<*> $shelf */
                    function f(Shelf $shelf): void {
                        $shelf[0] = new stdClass();
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:37 - Argument 2 of Shelf::offsetSet expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionSelfOutOfAReceiverWritesNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Cell {
                        /**
                         * @param T $value
                         * @psalm-self-out Cell<T>
                         */
                        public function fill(object $value): void {}
                    }

                    /** @param Cell<*> $any */
                    function f(Cell $any): void {
                        $any->fill(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36 - Argument 1 of Cell::fill expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionListOfTemplateParamIsAListOfNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param list<T> $values */
                        public function setAll(array $values): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->setAll([new stdClass()]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:38 - Argument 1 of Box::setAll expects array<never, never>, but list{stdClass} provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInvariantArgumentOfAParamIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param Box<T> $other */
                        public function merge(Box $other): void {}
                    }

                    /**
                     * @param Box<*> $any
                     * @param Box<*> $other
                     */
                    function f(Box $any, Box $other): void {
                        $any->merge($other);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:37 - Argument 1 of Box::merge expects never, but Box<*> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionComposedParentArgumentIsNotAnInvariantBase' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T */
                    abstract class Base {}

                    /**
                     * @template TModel of Model
                     * @extends Base<list<TModel>>
                     */
                    final class Listed extends Base {}

                    /** @param Base<list<Model>> $base */
                    function takesModels(Base $base): void {}

                    /** @param Listed<*> $listed */
                    function f(Listed $listed): void {
                        takesModels($listed);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:37 - Argument 1 of takesModels expects Base<list<Model>>, but parent type Listed<*> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionParamOfAComposedParentArgumentIsAListOfNever' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /**
                     * @template TModel of Model
                     * @extends Base<list<TModel>>
                     */
                    final class Listed extends Base {}

                    /** @param Listed<*> $listed */
                    function f(Listed $listed, Model $model): void {
                        $listed->set([$model]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:38 - Argument 1 of Listed::set expects array<never, never>, but list{Model} provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionKeyOfATemplateIsNever' => [
                'code' => '<?php
                    /** @template T of array<string, int> */
                    final class Arr {
                        /** @param key-of<T> $key */
                        public function get(string $key): void {}
                    }

                    /** @param Arr<*> $any */
                    function f(Arr $any): void {
                        $any->get("a");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35 - Argument 1 of Arr::get expects never, but \'a\' provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionValueOfATemplateIsNever' => [
                'code' => '<?php
                    /** @template T of array<string, int> */
                    final class Arr {
                        /** @param value-of<T> $value */
                        public function put(int $value): void {}
                    }

                    /** @param Arr<*> $any */
                    function f(Arr $any): void {
                        $any->put(1);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35 - Argument 1 of Arr::put expects never, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionClassStringOfATemplateIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param class-string<T> $class */
                        public function make(string $class): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->make(stdClass::class);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - Argument 1 of Box::make expects never, but stdClass::class provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionConditionalOnATemplateIsNever' => [
                'code' => '<?php
                    /** @template T of array<string, int> */
                    final class Arr {
                        /** @param (T is array{} ? int : string) $value */
                        public function put(mixed $value): void {}
                    }

                    /** @param Arr<*> $any */
                    function f(Arr $any): void {
                        $any->put(1);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35 - Argument 1 of Arr::put expects never, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIntersectionWithATemplateIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param T&Countable $value */
                        public function set(object $value): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->set(new ArrayObject());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35 - Argument 1 of Box::set expects never, but ArrayObject[pure]<`_0:never, `_1:never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIntersectionWithATemplateWrittenLastIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param Countable&T $value */
                        public function set(object $value): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->set(new SplObjectStorage());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35 - Argument 1 of Box::set expects never',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionClassStringOfAnIntersectionWithATemplateWrittenLastIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param class-string<Countable&T> $class */
                        public function set(string $class): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->set(ArrayObject::class);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35 - Argument 1 of Box::set expects never',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionUnionWithATemplateIsTheOtherMember' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param T|Countable $value */
                        public function set(object $value): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->set(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35 - Argument 1 of Box::set expects Countable, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionMagicMethodParamIsNever' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @method void put(T $value)
                     */
                    final class Box {
                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $b->put(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:33 - Argument 1 of put expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionClosurePropertyWriteOfANarrowerParameterIsACoercionToTheBound' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var Closure(T): void */
                        public Closure $cb;

                        public function __construct() {
                            $this->cb = static function (object $value): void {};
                        }
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $b->cb = static function (stdClass $value): void {};
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:34 - $b->cb expects \'Closure[impure](object):void\',  parent type \'Closure[pure](stdClass):void\' provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionClosurePropertyWriteOfAnotherParameterTypeExpectsTheBound' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var Closure(T): void */
                        public Closure $cb;

                        public function __construct() {
                            $this->cb = static function (object $value): void {};
                        }
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $b->cb = static function (int $value): void {};
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:34 - $b->cb with declared type \'Closure[impure](object):void\' cannot be assigned type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionSetterOfTheUnknownArgumentOfAPairExpectsNever' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond of object
                     */
                    final class Pair {
                        /** @param TSecond $second */
                        public function setSecond(object $second): void {}
                    }

                    /** @param Pair<int, *> $p */
                    function f(Pair $p): void {
                        $p->setSecond(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:39 - Argument 1 of Pair::setSecond expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInvokableOfAComposedParentArgumentExpectsNever' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @param T $value */
                        public function __invoke(mixed $value): void {}
                    }

                    /**
                     * @template TModel of object
                     * @extends Base<Box<TModel>>
                     */
                    final class Composed extends Base {}

                    /** @param callable(Box<stdClass>): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Composed<*> $composed */
                    function f(Composed $composed): void {
                        takesCallback($composed);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:25:39 - Argument 1 of takesCallback expects callable[impure](Box<stdClass>):void, but callable[impure](never):void provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionMethodTemplateBoundedByAStarTemplateIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /**
                         * @template U of T
                         * @param U $x
                         */
                        public function setGeneric(object $x): void {}
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $b->setGeneric(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40 - Argument 1 of Box::setGeneric expects never, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReferenceToAPropertyIsWrittenAsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var T */
                        public object $value;

                        /** @param T $value */
                        public function __construct(object $value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<*> $b */
                    function f(Box $b): void {
                        $ref =& $b->value;
                        $ref = new stdClass();
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:25 - Variable $ref is limited to values of type never because it is a reference to $b->value, stdClass type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionShapeParamRequiringTheTemplateIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param array{value: T} $shape */
                        public function setShape(array $shape): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->setShape([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:40 - Argument 1 of Box::setShape expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionMagicMethodShapeParamIsNever' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @method void setShape(array{value: T} $shape)
                     */
                    final class Box {
                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->setShape([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:40 - Argument 1 of setShape expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionShapeParamForwardedByAMixinIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Setter {
                        /** @param array{value: T} $shape */
                        public function setShape(array $shape): void {}
                    }

                    /**
                     * @template T of object
                     * @mixin Setter<T>
                     */
                    final class Box {
                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->setShape([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:40 - Argument 1 of Setter::setShape expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionInheritedShapeParamIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {
                        /** @param array{value: T} $shape */
                        public function setShape(array $shape): void {}
                    }

                    /**
                     * @template T of object
                     * @extends Box<T>
                     */
                    final class SubBox extends Box {}

                    /** @param SubBox<*> $any */
                    function f(SubBox $any): void {
                        $any->setShape([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:40 - Argument 1 of SubBox::setShape expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionParamOfAComposedShapeParentArgumentIsNever' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /**
                     * @template TModel of object
                     * @extends Base<array{value: TModel}>
                     */
                    final class Shaped extends Base {}

                    /** @param Shaped<*> $shaped */
                    function f(Shaped $shaped): void {
                        $shaped->set([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:38 - Argument 1 of Shaped::set expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionFirstClassCallableOfAShapeParamExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param array{value: T} $shape */
                        public function setShape(array $shape): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->setShape(...)([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:45 - Argument 1 expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'starProjectionCallableOfAShapeParamExpectsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param array{value: T} $shape */
                        public function setShape(array $shape): void {}
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        Closure::fromCallable([$any, "setShape"])([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:67 - Argument 1 expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionShapeSetterIsNotACallableOfTheEmptyArray' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @param array{value: T} $shape */
                        public function setShape(array $shape): void {}
                    }

                    /** @param callable(array{}): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        takesCallback([$any, "setShape"]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:39 - Argument 1 of takesCallback expects callable[impure](array<never, never>):void, but callable[impure](never):void provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionShapePropertyWriteIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var array{value: T} */
                        public array $shape;

                        /** @param T $value */
                        public function __construct(object $value) {
                            $this->shape = ["value" => $value];
                        }
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->shape = [];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:39 - $any->shape with declared type \'never\' cannot be assigned type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionNonEmptyListPropertyWriteIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var non-empty-list<T> */
                        public array $values;

                        /** @param T $value */
                        public function __construct(object $value) {
                            $this->values = [$value];
                        }
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        $any->values = [];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:40 - $any->values with declared type \'never\' cannot be assigned type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionOffsetSetOfAShapeIsNever' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @extends ArrayAccess<int, array{value: T}>
                     */
                    interface Shelf extends ArrayAccess {}

                    /** @param Shelf<*> $shelf */
                    function f(Shelf $shelf): void {
                        $shelf[0] = [];
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:37 - Argument 2 of Shelf::offsetSet expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIteratorOfAnIteratedReceiverTakesNoWrite' => [
                'code' => '<?php
                    abstract class Model {}
                    final class OtherModel extends Model {}

                    /**
                     * @template TValue
                     * @implements IteratorAggregate<int, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        /** @return ArrayIterator<int, TValue> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Collection<TModel>
                     */
                    final class ModelCollection extends Collection {}

                    /** @param ModelCollection<*> $star */
                    function f(ModelCollection $star): void {
                        foreach ($star as $_) {}
                        $star->getIterator()->offsetSet(0, new OtherModel());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:25:60 - Argument 2 of ArrayIterator::offsetSet expects never, but OtherModel provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionNestedReadOfAReceiverTakesNoWrite' => [
                'code' => '<?php
                    abstract class Model {}
                    final class OtherModel extends Model {}

                    /** @template T */
                    final class Box {
                        /** @return T */
                        public function get(): mixed {
                            throw new Exception();
                        }

                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /** @template TModel of Model */
                    final class ModelCollection {
                        /** @return Box<Box<TModel>> */
                        public function nested(): Box {
                            throw new Exception();
                        }
                    }

                    /** @param ModelCollection<*> $star */
                    function f(ModelCollection $star): void {
                        $star->nested()->get()->set(new OtherModel());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:53 - Argument 1 of Box::set expects never, but OtherModel provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionReadOfAReceiverKeepsAnArgumentWhoseBoundTakesAnotherArgument' => [
                'code' => '<?php
                    abstract class Model {}
                    final class OtherModel extends Model {}

                    /**
                     * @template A
                     * @template B of Closure(A): void
                     */
                    final class Pair {
                        /** @return B */
                        public function second(): Closure {
                            throw new Exception();
                        }
                    }

                    /** @template TModel of Model */
                    final class ModelCollection {
                        /** @return Pair<TModel, Closure(TModel): void> */
                        public function pair(): Pair {
                            throw new Exception();
                        }
                    }

                    /** @param ModelCollection<*> $star */
                    function f(ModelCollection $star): void {
                        $star->pair()->second()(new OtherModel());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:49 - Argument 1 expects never, but OtherModel provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIterationKeepsAnIteratorReadTheBoundDoesNotContain' => [
                'code' => '<?php
                    abstract class Model {}

                    /**
                     * @template X of array-key
                     * @template Y of object
                     */
                    final class Pair {}

                    /**
                     * @template K of int
                     * @implements IteratorAggregate<int, Pair<int, *>|string>
                     */
                    final class Bag implements IteratorAggregate {
                        /** @return Generator<int, Pair<K, Model>|string> */
                        public function getIterator(): Generator {
                            throw new Exception();
                        }
                    }

                    /** @param Bag<*> $bag */
                    function f(Bag $bag): void {
                        foreach ($bag as $item) {
                            strlen($item);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:36 - Argument 1 of strlen expects string, but possibly different type Pair<covariant int, Model>|string provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionIterationReadsADocblockDefinedBound' => [
                'code' => '<?php
                    abstract class Model {}

                    /**
                     * @template TValue
                     * @implements IteratorAggregate<int, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        /** @return ArrayIterator<int, TValue> */
                        public function getIterator(): ArrayIterator {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TModel of Model
                     * @extends Collection<TModel>
                     */
                    final class ModelCollection extends Collection {}

                    /** @param ModelCollection<*> $star */
                    function f(ModelCollection $star): void {
                        foreach ($star as $model) {
                            if ($model instanceof Model) {}
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectionShapeParamOfAClosureReturnedFromAReceiverIsNever' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @return Closure(array{value: T}): void */
                        public function shapeSetter(): Closure {
                            throw new Exception();
                        }
                    }

                    /** @param Box<*> $any */
                    function f(Box $any): void {
                        ($any->shapeSetter())([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:47 - Argument 1 expects never, but array<never, never> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }
}
