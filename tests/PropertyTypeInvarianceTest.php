<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function sort;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class PropertyTypeInvarianceTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'typedPropertyOfABuiltinClassOverriddenWithItsType' => [
                'code' => '<?php
                    final class SkipFilter extends php_user_filter {
                        public string $filtername = "";

                        #[Override]
                        public function onCreate(): bool {
                            return true;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'streamFilterChangesTheDataOfABucket' => [
                'code' => '<?php
                    function shout(StreamBucket $bucket): void {
                        $bucket->data = strtoupper($bucket->data);
                        $bucket->datalen = strlen($bucket->data);
                        $bucket->dataLength = strlen($bucket->data);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'getOnlyAbstractPropertyOfAParentClassMayBeNarrowed' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    abstract class A {
                        abstract public Animal $pet { get; }
                    }

                    abstract class B extends A {
                        abstract public Dog $pet { get; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'docblockTypeOfAGetOnlyAbstractPropertyOfAParentClassMayBeNarrowed' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    abstract class DocblockA {
                        /** @var Animal */
                        abstract public object $pet { get; }
                    }

                    abstract class DocblockB extends DocblockA {
                        /** @var Dog */
                        abstract public object $pet { get; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'virtualGetOnlyPropertyOfAParentClassMayBeNarrowed' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    class V {
                        public Animal $pet { get => new Animal(); }
                    }

                    final class W extends V {
                        public Dog $pet { get => new Dog(); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'setOnlyAbstractPropertyOfAParentClassMayBeWidened' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    abstract class SetOnly {
                        abstract public Dog $pet { set; }
                    }

                    abstract class SetOnlyWide extends SetOnly {
                        abstract public Animal $pet { set; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'docblockTypeOfASetOnlyAbstractPropertyOfAParentClassMayBeWidened' => [
                'code' => '<?php
                    abstract class DocblockA {
                        /** @var list<int> */
                        abstract public array $items { set; }
                    }

                    abstract class DocblockB extends DocblockA {
                        /** @var array<int> */
                        abstract public array $items { set; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'virtualSetOnlyPropertyOfAParentClassMayBeWidened' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    class V {
                        public Dog $pet { set { echo "parent"; } }
                    }

                    final class W extends V {
                        public Animal $pet { set { echo "child"; } }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'backedPropertyMayWidenASetOnlyAbstractPropertyOfAParentClass' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    abstract class SetOnly {
                        abstract public ?Dog $pet { set; }
                    }

                    final class Backed extends SetOnly {
                        public ?Animal $pet = null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'getOnlyPropertyOfAnInterfaceMayBeNarrowed' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IAnimal {
                        public Animal $v { get; }
                    }

                    abstract class AbstractDog implements IAnimal {
                        abstract public Dog $v { get; }
                    }

                    final class ConcreteDog implements IAnimal {
                        public Dog $v;

                        public function __construct() {
                            $this->v = new Dog();
                        }
                    }

                    /** @template T */
                    interface IBox {
                        /** @var T */
                        public mixed $v { get; }
                    }

                    /** @implements IBox<Animal> */
                    abstract class DogBox implements IBox {
                        abstract public Dog $v { get; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'setOnlyPropertyOfAnInterfaceMayBeWidened' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IDog {
                        public ?Dog $v { set; }
                    }

                    abstract class AbstractAnimal implements IDog {
                        abstract public ?Animal $v { set; }
                    }

                    final class ConcreteAnimal implements IDog {
                        public ?Animal $v = null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyAClassTakesFromItsFirstInterfaceMayMeetTheContractsOfTheOthers' => [
                'code' => '<?php
                    interface WritesIntOrString {
                        public int|string $x { set; }
                    }

                    interface WritesInt {
                        public int $x { set; }
                    }

                    interface ReadsInt {
                        public int $y { get; }
                    }

                    interface ReadsIntOrString {
                        public int|string $y { get; }
                    }

                    abstract class Writes implements WritesIntOrString, WritesInt {}

                    abstract class Reads implements ReadsInt, ReadsIntOrString {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'importedTypeAliasIsTheTypeItStandsFor' => [
                'code' => '<?php
                    /**
                     * @psalm-type FatherType = array<string, string>
                     */
                    abstract class Father {
                        /** @var FatherType */
                        public array $a = [];
                    }

                    /**
                     * @psalm-import-type FatherType from Father
                     */
                    class Child extends Father {
                        /** @var FatherType */
                        public array $a = ["key" => "value"];
                    }',
            ],
            'validcode' => [
                'code' => '<?php
                    class ParentClass
                    {
                        /** @var null|string */
                        protected $mightExist;

                        protected ?string $mightExistNative = null;

                        /** @var string */
                        protected $doesExist = "";

                        protected string $doesExistNative = "";
                    }

                    class ChildClass extends ParentClass
                    {
                        /** @var null|string */
                        protected $mightExist = "";

                        protected ?string $mightExistNative = null;

                        /** @var string */
                        protected $doesExist = "";

                        protected string $doesExistNative = "";
                    }',
            ],
            'allowTemplatedInvariance' => [
                'code' => '<?php
                    /**
                     * @template T as string|null
                     */
                    abstract class A {
                        /** @var T */
                        public $foo;
                    }

                    /**
                     * @extends A<string>
                     */
                    class AChild extends A {
                        /** @var string */
                        public $foo = "foo";
                    }',
            ],
            'allowTemplatedInvarianceWithListTemplate' => [
                'code' => '<?php
                    abstract class Item {}
                    class Foo extends Item {}

                    /** @template TItem of Item */
                    abstract class ItemCollection
                    {
                        /** @var list<TItem> */
                        protected $items = [];
                    }

                    /** @extends ItemCollection<Foo> */
                    class FooCollection extends ItemCollection
                    {
                        /** @var list<Foo> */
                        protected $items = [];
                    }',
            ],
            'allowTemplatedInvarianceWithClassTemplate' => [
                'code' => '<?php
                    abstract class Item {}
                    class Foo extends Item {}

                    /** @template T */
                    class Collection {}

                    /** @template TItem of Item */
                    abstract class ItemCollection
                    {
                        /** @var Collection<TItem>|null */
                        protected $items;
                    }

                    /** @extends ItemCollection<Foo> */
                    class FooCollection extends ItemCollection
                    {
                        /** @var Collection<Foo>|null */
                        protected $items;
                    }',
            ],
            'allowTemplatedInvarianceWithClassStringTemplate' => [
                'code' => '<?php
                    abstract class Item {}
                    class Foo extends Item {}

                    /** @template T of Item */
                    abstract class ItemType
                    {
                        /** @var class-string<T>|null */
                        protected $type;
                    }

                    /** @extends ItemType<Foo> */
                    class FooTypes extends ItemType
                    {
                        /** @var class-string<Foo>|null */
                        protected $type;
                    }',
            ],
            'templatedInvarianceGrandchild' => [
                'code' => '<?php
                    abstract class Item {}
                    class Foo extends Item {}
                    class Bar extends Foo {}

                    /** @template T of Item */
                    abstract class ItemCollection
                    {
                        /** @var list<T> */
                        protected $items = [];
                    }

                    /**
                     * @template T of Foo
                     * @extends ItemCollection<T>
                     */
                    class FooCollection extends ItemCollection
                    {
                        /** @var list<T> */
                        protected $items = [];
                    }

                    /** @extends FooCollection<Bar> */
                    class BarCollection extends FooCollection
                    {
                        /** @var list<Bar> */
                        protected $items = [];
                    }',
            ],
            'allowTemplateCovariant' => [
                'code' => '<?php
                    class Foo {}
                    class Bar extends Foo {}
                    class Baz extends Bar {}

                    /** @template-covariant T */
                    class Pair
                    {
                        /** @var T|null */
                        public $a;

                        /** @var T|null */
                        public $b;
                    }

                    /** @extends Pair<Foo> */
                    class FooPair extends Pair
                    {
                        /** @var Bar|null */
                        public $a;

                        /** @var Baz|null */
                        public $b;
                    }',
            ],
            'allowTemplateCovariantManyTemplates' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends B {}

                    /**
                     * @template Ta
                     * @template Tb
                     * @template-covariant Tc
                     * @template Td
                     */
                    class Foo {
                        /** @var Ta|null */
                        public $a;

                        /** @var Tb|null */
                        public $b;

                        /** @var Tc|null */
                        public $c;

                        /** @var Td|null */
                        public $d;
                    }

                    /**
                     * @template Ta
                     * @template Tb
                     * @template-covariant Tc
                     * @template Td
                     * @extends Foo<Ta, Tb, Tc, Td>
                     */
                    class Bar extends Foo {}

                    /**
                     * @template Ta
                     * @template Tb
                     * @template-covariant Tc
                     * @template Td
                     * @extends Bar<A, B, A, C>
                     */
                    class Baz extends Bar {
                        /** @var A|null */
                        public $a;

                        /** @var B|null */
                        public $b;

                        /** @var C|null */
                        public $c;

                        /** @var C|null */
                        public $d;
                    }',
            ],
            'allowReadonly' => [
                'code' => '<?php
                    class ParentClass
                    {
                        /**
                         * @readonly
                         * @var null|string
                         */
                        protected $mightExist;
                    }

                    class ChildClass extends ParentClass
                    {
                        /** @var string */
                        protected $mightExist = "";
                    }',
            ],
            'redeclaredPropertyWithoutDocblockTypeKeepsTheParentType' => [
                'code' => '<?php
                    class Mailer {
                        /** @var non-empty-string */
                        public string $from = "noreply@example.com";
                    }

                    final class AdminMailer extends Mailer {
                        public string $from = "admin@example.com";
                    }

                    $from = (new AdminMailer())->from;',
                'assertions' => [
                    '$from===' => 'non-empty-string',
                ],
            ],
            'redeclaredPropertyWithoutDocblockTypeHasTheInheritedType' => [
                'code' => '<?php
                    abstract class Model {}
                    final class Post extends Model {}

                    abstract class BaseResource {
                        /** @var class-string<Model> */
                        public static string $model = Model::class;

                        /** @var class-string<Model> */
                        public static $untyped_model = Model::class;

                        /** @var list<non-empty-string> */
                        public array $columns = [];

                        /** @var non-empty-string */
                        public $name = "a";

                        /** @var class-string<Model>|null */
                        public ?string $nullable = null;
                    }

                    final class PostResource extends BaseResource {
                        public static string $model = Post::class;

                        public static $untyped_model = Post::class;

                        /** @inheritDoc */
                        public array $columns = ["id"];

                        public $name = "b";

                        public ?string $nullable = Post::class;

                        public function f(): void {
                            $columns = $this->columns;
                            /** @psalm-check-type-exact $columns = list<non-empty-string> */
                            $name = $this->name;
                            /** @psalm-check-type-exact $name = non-empty-string */
                            $self = self::$model;
                            /** @psalm-check-type-exact $self = class-string<Model> */
                            $static = static::$model;
                            /** @psalm-check-type-exact $static = class-string<Model> */
                            $untyped_self = self::$untyped_model;
                            /** @psalm-check-type-exact $untyped_self = class-string<Model> */
                            $untyped_static = static::$untyped_model;
                            /** @psalm-check-type-exact $untyped_static = class-string<Model> */
                        }
                    }

                    class GrandParentClass {
                        /** @var non-empty-string */
                        public string $typed = "a";

                        /**
                         * @readonly
                         * @var string
                         */
                        public $untyped = "a";
                    }

                    class ParentClass extends GrandParentClass {
                        public string $typed = "b";

                        /** @var non-empty-string */
                        public $untyped = "b";
                    }

                    final class ChildClass extends ParentClass {
                        public string $typed = "c";

                        public $untyped = "c";
                    }

                    class OtherParentClass extends GrandParentClass {}

                    final class OtherChildClass extends OtherParentClass {
                        public string $typed = "c";
                    }

                    $model = PostResource::$model;
                    $untyped_model = PostResource::$untyped_model;
                    $columns = (new PostResource())->columns;
                    $name = (new PostResource())->name;
                    $nullable = (new PostResource())->nullable;
                    $typed = (new ChildClass())->typed;
                    $untyped = (new ChildClass())->untyped;
                    $other_typed = (new OtherChildClass())->typed;',
                'assertions' => [
                    '$model===' => 'class-string<Model>',
                    '$untyped_model===' => 'class-string<Model>',
                    '$columns===' => 'list<non-empty-string>',
                    '$name===' => 'non-empty-string',
                    '$nullable===' => 'class-string<Model>|null',
                    '$typed===' => 'non-empty-string',
                    '$untyped===' => 'non-empty-string',
                    '$other_typed===' => 'non-empty-string',
                ],
            ],
            'inheritedPropertyTypeIsLocalizedToTheChild' => [
                'code' => '<?php
                    abstract class Model {}
                    final class Post extends Model {}

                    /** @template T of Model */
                    abstract class Repository {
                        /** @var class-string<T>|null */
                        public ?string $class = null;

                        /** @var list<T> */
                        public array $items = [];
                    }

                    /** @extends Repository<Post> */
                    final class PostRepository extends Repository {
                        public ?string $class = Post::class;

                        public array $items = [];
                    }

                    /**
                     * @template U of Model
                     * @extends Repository<U>
                     */
                    abstract class CachedRepository extends Repository {
                        public array $items = [];

                        /** @return list<U> */
                        public function all(): array {
                            return $this->items;
                        }
                    }

                    /** @extends CachedRepository<Post> */
                    final class CachedPostRepository extends CachedRepository {
                        public array $items = [];
                    }

                    /** @param CachedRepository<Post> $repository */
                    function f(CachedRepository $repository): void {
                        $items = $repository->items;
                        /** @psalm-check-type-exact $items = list<Post> */
                    }

                    $class = (new PostRepository())->class;
                    $items = (new PostRepository())->items;
                    $cached_items = (new CachedPostRepository())->items;',
                'assertions' => [
                    '$class===' => 'class-string<Post>|null',
                    '$items===' => 'list<Post>',
                    '$cached_items===' => 'list<Post>',
                ],
            ],
            'inheritedPropertyTypeHasTheScopeOfTheParent' => [
                'code' => '<?php
                    /** @psalm-type Names = list<non-empty-string> */
                    class ParentClass {
                        const A = 1;
                        const B = 2;

                        /** @var self|null */
                        public $next;

                        /** @var self::A|self::B */
                        public $constant = self::A;

                        /** @var list<static> */
                        public array $all = [];

                        /** @var Names */
                        public array $names = [];
                    }

                    /** @psalm-type Names = array<int, int> */
                    final class ChildClass extends ParentClass {
                        public $next;

                        public $constant = 1;

                        public array $all = [];

                        public array $names = [];
                    }

                    $next = (new ChildClass())->next;
                    $constant = (new ChildClass())->constant;
                    $all = (new ChildClass())->all;
                    $names = (new ChildClass())->names;',
                'assertions' => [
                    '$next===' => 'ParentClass|null',
                    '$constant===' => '1|2',
                    '$all===' => 'list<ChildClass>',
                    '$names===' => 'list<non-empty-string>',
                ],
            ],
            'promotedPropertyWithoutDocblockTypeHasTheInheritedType' => [
                'code' => '<?php
                    class ParentClass {
                        /** @var non-empty-string */
                        public string $name = "a";
                    }

                    final class ChildClass extends ParentClass {
                        public function __construct(public string $name) {
                            /** @psalm-check-type-exact $name = non-empty-string */
                        }
                    }

                    $name = (new ChildClass("b"))->name;',
                'assertions' => [
                    '$name===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAParentTraitRedeclaredWithoutDocblockType' => [
                'code' => '<?php
                    trait T {
                        /** @var non-empty-string */
                        public string $name = "a";
                    }

                    class ParentClass {
                        use T;
                    }

                    final class ChildClass extends ParentClass {
                        public string $name = "b";
                    }

                    $name = (new ChildClass())->name;',
                'assertions' => [
                    '$name===' => 'non-empty-string',
                ],
            ],
            'privatePropertyIsNotInherited' => [
                'code' => '<?php
                    class ParentClass {
                        /** @var non-empty-string */
                        private string $name = "a";
                    }

                    final class ChildClass extends ParentClass {
                        public string $name = "";
                    }

                    $name = (new ChildClass())->name;',
                'assertions' => [
                    '$name===' => 'string',
                ],
            ],
            'inheritedPropertyTypeHasTheParentOfTheParent' => [
                'code' => '<?php
                    class GrandParentClass {}

                    class ParentClass extends GrandParentClass {
                        /** @var parent|null */
                        public $up;
                    }

                    final class ChildClass extends ParentClass {
                        public $up;
                    }

                    $up = (new ChildClass())->up;',
                'assertions' => [
                    '$up===' => 'GrandParentClass|null',
                ],
            ],
            'inheritedPropertyTypeOfATraitHasTheSelfOfTheTraitUser' => [
                'code' => '<?php
                    trait T {
                        /** @var self|null */
                        public $next;
                    }

                    class ParentClass {
                        use T;
                    }

                    final class ChildClass extends ParentClass {
                        public $next;
                    }

                    $next = (new ChildClass())->next;',
                'assertions' => [
                    '$next===' => 'ParentClass|null',
                ],
            ],
            'inheritedTemplateWithoutParamIsStillADocblockType' => [
                'code' => '<?php
                    /** @template T */
                    class ParentClass {
                        /** @var T|null */
                        public $x;
                    }

                    /** @psalm-suppress MissingTemplateParam */
                    final class ChildClass extends ParentClass {
                        public $x;
                    }',
            ],
            'inheritedClassStringOfATemplateUnion' => [
                'code' => '<?php
                    class AA {}
                    class BB {}

                    /** @template T of object */
                    class ParentClass {
                        /** @var class-string<T>|null */
                        public ?string $item = null;
                    }

                    /** @extends ParentClass<AA|BB> */
                    final class ChildClass extends ParentClass {
                        public ?string $item = AA::class;
                    }

                    $item = (new ChildClass())->item;',
                'assertions' => [
                    '$item===' => 'class-string<AA>|class-string<BB>|null',
                ],
            ],
            'promotedPropertyWithInheritedTypeIsCheckedWhereItIsWritten' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedDocblockClass */
                    class ParentClass {
                        /** @var list<Undefined> */
                        public array $items = [];
                    }

                    final class ChildClass extends ParentClass {
                        /**
                         * @template T
                         * @param T $t
                         */
                        public function __construct(public array $items, $t) {}
                    }',
                'assertions' => [],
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
            'typedPropertyOfABuiltinClassOverriddenWithoutAType' => [
                'code' => '<?php
                    final class SkipFilter extends php_user_filter {
                        /** @var string */
                        public $filtername = "";

                        #[Override]
                        public function onCreate(): bool {
                            return true;
                        }
                    }',
                'error_message' => 'NonInvariantPropertyType',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'streamFilterChangesTheResourceOfABucket' => [
                'code' => '<?php
                    /** @param resource $resource */
                    function replace(StreamBucket $bucket, $resource): void {
                        $bucket->bucket = $resource;
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'typedRedeclarationOfAnUntypedPropertyOfAReflectedBuiltinClass' => [
                'code' => '<?php
                    final class TypedStream extends php_user_filter {
                        public mixed $stream = null;
                    }',
                'error_message' => 'NonInvariantPropertyType',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'typedRedeclarationOfAnUntypedPropertyOfAStubbedBuiltinClass' => [
                'code' => '<?php
                    final class E extends Exception {
                        protected string $message = "";
                    }',
                'error_message' => 'NonInvariantPropertyType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'backedPropertyWithOnlyAGetHookOfAParentClassIsInvariant' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    class V {
                        public Animal $pet { get => $this->pet; }
                    }

                    final class W extends V {
                        public Dog $pet { get => $this->pet; }
                    }',
                'error_message' => 'NonInvariantPropertyType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'getOnlyAbstractPropertyOfAParentClassCannotBeWidened' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    abstract class A {
                        abstract public Dog $pet { get; }
                    }

                    abstract class B extends A {
                        abstract public Animal $pet { get; }
                    }',
                'error_message' => 'NonInvariantPropertyType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'abstractPropertyWithASetHookOfAParentClassIsInvariant' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    abstract class A {
                        abstract public Animal $pet { get; set; }
                    }

                    abstract class B extends A {
                        abstract public Dog $pet { get; set; }
                    }',
                'error_message' => 'NonInvariantPropertyType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'setOnlyAbstractPropertyOfAParentClassCannotBeNarrowed' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    abstract class A {
                        abstract public Animal $pet { set; }
                    }

                    abstract class B extends A {
                        abstract public Dog $pet { set; }
                    }',
                'error_message' => 'NonInvariantPropertyType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'backedPropertyWithOnlyASetHookOfAParentClassIsInvariant' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    class V {
                        public ?Dog $pet = null { set { $this->pet = $value; } }
                    }

                    final class W extends V {
                        public ?Animal $pet = null;
                    }',
                'error_message' => 'NonInvariantPropertyType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'getOnlyPropertyOfAnInterfaceCannotBeWidened' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IDog {
                        public Dog $v { get; }
                    }

                    abstract class AbstractAnimal implements IDog {
                        abstract public Animal $v { get; }
                    }',
                'error_message' => 'NonInvariantPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:48 - Property AbstractAnimal::$v has type Animal, not invariant with IDog::$v of type Dog',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyOfAnInterfaceWithAGetAndASetHookIsInvariant' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IAnimal {
                        public Animal $v { get; set; }
                    }

                    abstract class AbstractDog implements IAnimal {
                        abstract public Dog $v { get; set; }
                    }',
                'error_message' => 'Property AbstractDog::$v has type Dog, not invariant with IAnimal::$v of type Animal',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'setOnlyPropertyOfAnInterfaceCannotBeNarrowed' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IAnimal {
                        public Animal $v { set; }
                    }

                    abstract class AbstractDog implements IAnimal {
                        abstract public Dog $v { set; }
                    }',
                'error_message' => 'Property AbstractDog::$v has type Dog, not invariant with IAnimal::$v of type Animal',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'getOnlyPropertyOfAnInterfaceCannotBeNarrowedFromFloatToInt' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IFloat {
                        public float $v { get; }
                    }

                    abstract class AbstractInt implements IFloat {
                        abstract public int $v { get; }
                    }',
                'error_message' => 'NonInvariantPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:45 - Property AbstractInt::$v has type int, not invariant with IFloat::$v of type float',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'getOnlyAbstractPropertyOfAParentClassCannotBeNarrowedFromFloatToInt' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    abstract class WithFloat {
                        abstract public float $v { get; }
                    }

                    abstract class WithInt extends WithFloat {
                        abstract public int $v { get; }
                    }',
                'error_message' => 'NonInvariantPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:45 - Property WithInt::$v has type int, not invariant with WithFloat::$v of type float',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'plainPropertyCannotWidenAGetOnlyPropertyOfAnInterface' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IDog {
                        public Dog $v { get; }
                    }

                    final class ConcreteAnimal implements IDog {
                        public Animal $v;

                        public function __construct() {
                            $this->v = new Animal();
                        }
                    }',
                'error_message' => 'Property ConcreteAnimal::$v has type Animal, not invariant with IDog::$v of type Dog',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'inheritedPropertyCannotWidenAGetOnlyPropertyOfAnInterface' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IDog {
                        public Dog $v { get; }
                    }

                    class ParentAnimal {
                        public Animal $v;

                        public function __construct() {
                            $this->v = new Animal();
                        }
                    }

                    final class InheritsAnimal extends ParentAnimal implements IDog {}',
                'error_message' => 'Property InheritsAnimal::$v has type Animal, not invariant with IDog::$v of type Dog',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'docblockTypeOfAGetOnlyPropertyOfAnInterfaceCannotBeWidened' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface IList {
                        /** @var list<int> */
                        public array $v { get; }
                    }

                    abstract class AbstractArray implements IList {
                        /** @var array<int> */
                        abstract public array $v { get; }
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyAClassTakesFromItsFirstInterfaceMustMeetTheSetHookOfTheOthers' => [
                'code' => '<?php
                    interface WritesInt {
                        public int $x { set; }
                    }

                    interface WritesIntOrString {
                        public int|string $x { set; }
                    }

                    abstract class Writes implements WritesInt, WritesIntOrString {}',
                'error_message' => 'Property Writes::$x has type int, not invariant with WritesIntOrString::$x of type int|string',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyAClassTakesFromItsFirstInterfaceMustMeetTheGetHookOfTheOthers' => [
                'code' => '<?php
                    interface ReadsIntOrString {
                        public int|string $y { get; }
                    }

                    interface ReadsInt {
                        public int $y { get; }
                    }

                    abstract class Reads implements ReadsIntOrString, ReadsInt {}',
                'error_message' => 'Property Reads::$y has type int|string, not invariant with ReadsInt::$y of type int',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'importedTypeAliasOfAnotherType' => [
                'code' => '<?php
                    /**
                     * @psalm-type FatherType = array<string, string>
                     * @psalm-type OtherType = array<string, int>
                     */
                    abstract class Father {
                        /** @var FatherType */
                        public array $a = [];
                    }

                    /**
                     * @psalm-import-type OtherType from Father
                     */
                    class Child extends Father {
                        /** @var OtherType */
                        public array $a = [];
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
            ],
            'variantDocblockProperties' => [
                'code' => '<?php
                    class ParentClass
                    {
                        /** @var null|string */
                        protected $mightExist;
                    }

                    class ChildClass extends ParentClass
                    {
                        /** @var string */
                        protected $mightExist = "";
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
            ],
            'variantClosurePropertiesDifferingAfterTheAbbreviationOfALongLiteral' => [
                'code' => '<?php
                    class ParentClass
                    {
                        /** @var Closure(): \'' . str_repeat('a', 80) . '1\' */
                        public Closure $f;

                        public function __construct()
                        {
                            $this->f = fn(): string => \'' . str_repeat('a', 80) . '1\';
                        }
                    }

                    final class ChildClass extends ParentClass
                    {
                        /** @var Closure(): \'' . str_repeat('a', 80) . '2\' */
                        public Closure $f;
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
            ],
            'variantProperties' => [
                'code' => '<?php
                    class ParentClass
                    {
                        protected ?string $mightExist = null;
                    }

                    class ChildClass extends ParentClass
                    {
                        protected string $mightExist = "";
                    }',
                'error_message' => 'NonInvariantPropertyType',
            ],
            'variantTemplatedProperties' => [
                'code' => '<?php
                    /**
                     * @template T as string|null
                     */
                    abstract class A {
                        /** @var T */
                        public $foo;
                    }

                    /**
                     * @extends A<string>
                     */
                    class AChild extends A {
                        /** @var int */
                        public $foo = 0;
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
            ],
            'variantTemplatedGrandchild' => [
                'code' => '<?php
                    abstract class Item {}
                    class Foo extends Item {}
                    class Bar extends Foo {}

                    /** @template T of Item */
                    abstract class ItemCollection
                    {
                        /** @var list<T> */
                        protected $items = [];
                    }

                    /**
                     * @template T of Foo
                     * @extends ItemCollection<T>
                     */
                    class FooCollection extends ItemCollection
                    {
                        /** @var list<T> */
                        protected $items = [];
                    }

                    /** @extends FooCollection<Bar> */
                    class BarCollection extends FooCollection
                    {
                        /** @var list<Item> */ // Should be list<Bar>
                        protected $items = [];
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
            ],
            'variantPropertiesWithTemplateNotSpecified' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    class Pair
                    {
                        /** @var T|null */
                        protected $a;

                        /** @var T|null */
                        protected $b;
                    }

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class FooPair extends Pair
                    {
                        /** @var Foo|null */ // Template defaults to mixed, this is invariant
                        protected $a;

                        /** @var Foo|null */
                        protected $b;
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
            ],
            'redeclaredStubPropertyWithoutDocblockTypeHasTheInheritedType' => [
                'code' => '<?php
                    final class MyException extends Exception {
                        protected $message = 42;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'untypedRedeclaredPropertyWithoutDefaultHasTheInheritedType' => [
                'code' => '<?php
                    class ParentClass {
                        /** @var non-empty-string */
                        public $name = "a";
                    }

                    final class ChildClass extends ParentClass {
                        public $name;
                    }',
                'error_message' => 'MissingConstructor',
            ],
            'promotedPropertyWithoutDocblockTypeChecksTheArgument' => [
                'code' => '<?php
                    class ParentClass {
                        /** @var non-empty-string */
                        public string $name = "a";
                    }

                    final class ChildClass extends ParentClass {
                        public function __construct(public string $name) {}
                    }

                    new ChildClass("");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyWithOwnParamTypeIsInvariant' => [
                'code' => '<?php
                    class ParentClass {
                        /** @var non-empty-string */
                        public string $name = "a";
                    }

                    final class ChildClass extends ParentClass {
                        /** @param non-empty-lowercase-string $name */
                        public function __construct(public string $name) {}
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'redeclaredPropertyWithoutDocblockTypeChecksItsNativeType' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Dep {}

                    /** @psalm-suppress DeprecatedClass */
                    class ParentClass {
                        /** @var Dep|null */
                        public ?Dep $dep = null;
                    }

                    final class ChildClass extends ParentClass {
                        public ?Dep $dep = null;
                    }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
            ],
            'propertyOfATraitUsedByTheChildIsNotInherited' => [
                'code' => '<?php
                    class ParentClass {
                        /** @var non-empty-string */
                        public string $name = "a";
                    }

                    trait T {
                        public string $name = "b";
                    }

                    final class ChildClass extends ParentClass {
                        use T;
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
                'error_levels' => [],
                // before 8.5, PHP refuses a trait redeclaring a property of the parent with another default value
                'php_version' => '8.5',
            ],
            'propertyTypeComputedFromTemplatesIsNotInherited' => [
                'code' => '<?php
                    /** @template T */
                    class ParentClass {
                        /** @var (T is string ? list<string> : list<int>) */
                        public array $items = [];
                    }

                    /** @extends ParentClass<string> */
                    final class ChildClass extends ParentClass {
                        public array $items = [];
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
            ],
            'staticRedeclarationDoesNotInheritTheType' => [
                'code' => '<?php
                    class ParentClass {
                        /** @var non-empty-string */
                        public static string $name = "a";
                    }

                    final class ChildClass extends ParentClass {
                        public string $name = "b";
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
            ],
            'nonReadonlyRedeclarationDoesNotInheritTheType' => [
                'code' => '<?php
                    class ParentClass {
                        /** @var non-empty-string */
                        public readonly string $name;

                        public function __construct() {
                            $this->name = "a";
                        }
                    }

                    final class ChildClass extends ParentClass {
                        public string $name = "b";
                    }',
                'error_message' => 'NonInvariantDocblockPropertyType',
                'error_levels' => ['OverriddenPropertyAccess'],
                'php_version' => '8.1',
            ],
            'nullableTypedPropertyWithoutDefaultIsNotInitialized' => [
                'code' => '<?php
                    /** @template T of string */
                    final class A {
                        /** @var T|null */
                        public ?string $name;
                    }',
                'error_message' => 'MissingConstructor',
            ],
            'nullableTypedPropertyWithInheritedTypeIsNotInitialized' => [
                'code' => '<?php
                    /** @template T of string */
                    class ParentClass {
                        /** @var T|null */
                        public ?string $name = null;
                    }

                    /** @extends ParentClass<non-empty-string> */
                    final class ChildClass extends ParentClass {
                        public ?string $name;
                    }',
                'error_message' => 'MissingConstructor',
            ],
            'promotedPropertyWithInheritedTypeChecksItsNativeType' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Dep {}

                    /** @psalm-suppress DeprecatedClass */
                    class ParentClass {
                        /** @var Dep|null */
                        public ?Dep $dep = null;
                    }

                    final class ChildClass extends ParentClass {
                        public function __construct(public ?Dep $dep) {}
                    }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:60',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    public function testInheritedPropertyTypeIsCheckedOnDefaultsAndWrites(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class ParentClass {
                    /** @var non-empty-string */
                    public string $typed = "a";

                    /** @var non-empty-string */
                    public static string $static = "a";

                    /** @var non-empty-string */
                    public $untyped = "a";

                    /** @var non-empty-string */
                    public $promoted = "a";
                }

                final class ChildClass extends ParentClass {
                    public string $typed = "";

                    public static string $static = "";

                    public $untyped = "";

                    public function __construct(public $promoted = "") {}

                    public function f(): void {
                        $this->typed = "";
                    }
                }

                (new ChildClass())->untyped = "";
                ChildClass::$static = "";',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->line_from . ':' . $issue->column_from . ' ' . $issue->type,
            IssueBuffer::getIssuesDataForFile($file_path),
        );
        sort($issues);

        self::assertSame(
            [
                '17:44 InvalidPropertyAssignmentValue',
                '19:52 InvalidPropertyAssignmentValue',
                '21:39 InvalidPropertyAssignmentValue',
                '23:56 InvalidParamDefault',
                '26:40 InvalidPropertyAssignmentValue',
                '30:47 InvalidPropertyAssignmentValue',
                '31:39 InvalidPropertyAssignmentValue',
            ],
            $issues,
        );
    }

    public function testInheritedPropertyTypeIsPopulatedAgain(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class ParentClass {
                    /** @var non-empty-string */
                    public $inferred = "a";

                    /** @var non-empty-string */
                    public string $promoted = "a";
                }

                final class ChildClass extends ParentClass {
                    public $inferred;

                    public function __construct(string $inferred, public string $promoted) {
                        $this->inferred = $inferred;
                    }
                }',
        );

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $parent_storage = $codebase->classlike_storage_provider->get('parentclass');
        $child_storage = $codebase->classlike_storage_provider->get('childclass');

        $populate_child_again = static function () use ($codebase, $child_storage): array {
            $child_storage->populated = false;
            $codebase->classlike_storage_provider->makeNew('childclass');
            $codebase->populator->populateCodebase();

            return [
                $child_storage->properties['inferred']->type?->getId(),
                $child_storage->properties['promoted']->type?->getId(),
                $child_storage->methods['__construct']->params[1]->type?->getId(),
            ];
        };

        self::assertSame(['non-empty-string', 'non-empty-string', 'non-empty-string'], $populate_child_again());

        // the parent's docblock types are gone: the child has its own types back
        foreach ($parent_storage->properties as $property_storage) {
            $property_storage->type = $property_storage->signature_type;
            $property_storage->has_docblock_type = false;
        }

        self::assertSame(['string', 'string', 'string'], $populate_child_again());
    }
}
