<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\MethodParamsProviderEvent;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\InvalidCodeAnalysisWithIssuesTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Union;

use const DIRECTORY_SEPARATOR;

final class MixinAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisWithIssuesTestTrait;
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'staticCallOnAUnionOfClassStringsHasTheTypesOfEachMixin' => [
                'code' => '<?php
                    final class IntMixin {
                        public function read(): int {
                            return 1;
                        }
                    }

                    final class StringMixin {
                        public function read(): string {
                            return "a";
                        }
                    }

                    /** @mixin IntMixin */
                    final class A {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new IntMixin())->read();
                        }
                    }

                    /** @mixin StringMixin */
                    final class B {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new StringMixin())->read();
                        }
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function read(string $class): int|string {
                        return $class::read();
                    }

                    $r = read(A::class);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inaccessiblePropertyOfAClassWithGetterIsReadFromItsMixin' => [
                'code' => '<?php
                    /** @mixin Extras */
                    final class Host {
                        private int $secret = 1;
                        protected int $hidden = 2;

                        public function __get(string $name): mixed {
                            return null;
                        }

                        public function inside(): int {
                            return $this->secret + $this->hidden;
                        }
                    }

                    final class Extras {
                        public int $secret = 3;
                        public int $hidden = 4;
                    }

                    $host = new Host();
                    $secret = $host->secret;
                    $hidden = $host->hidden;',
                'assertions' => [
                    '$secret===' => 'int',
                    '$hidden===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'ownMixinExtendsInheritedMixins' => [
                'code' => '<?php
                    final class QueryBuilder
                    {
                        public function where(string $column): self
                        {
                            return $this;
                        }
                    }

                    /** @mixin QueryBuilder */
                    abstract class Record
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class Helper
                    {
                        public function marker(): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin Helper */
                    final class AnnotatedRecord extends Record {}

                    $record = new AnnotatedRecord();
                    $a = $record->where("id");
                    $b = $record->marker();
                    $c = AnnotatedRecord::where("id");',
                'assertions' => [
                    '$a===' => 'QueryBuilder',
                    '$b===' => 'int',
                    '$c===' => 'QueryBuilder',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nearestOfInheritedMixinsWins' => [
                'code' => '<?php
                    final class GrandparentMixin
                    {
                        public function a(): int { return 1; }
                        public function b(): int { return 1; }
                        public function c(): int { return 1; }
                    }

                    final class ParentMixin
                    {
                        public function b(): string { return ""; }
                        public function c(): string { return ""; }
                    }

                    final class ChildMixin
                    {
                        public function c(): bool { return true; }
                    }

                    /** @mixin GrandparentMixin */
                    abstract class GrandparentHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ParentMixin */
                    abstract class ParentHost extends GrandparentHost {}

                    /** @mixin ChildMixin */
                    final class ChildHost extends ParentHost {}

                    $host = new ChildHost();
                    $a = $host->a();
                    $b = $host->b();
                    $c = $host->c();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedGenericMixinBindsTheTemplatesOfItsDeclaringClass' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box
                    {
                        /** @return TValue */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    final class Helper
                    {
                        public function marker(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     * @mixin Box<T>
                     */
                    abstract class Base
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @extends Base<string>
                     * @mixin Helper
                     */
                    final class Child extends Base {}

                    $a = (new Child())->get();',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedStaticMixinBindsTheChildThatMixesInItsParent' => [
                'code' => '<?php
                    /** @template TModel of Model */
                    final class Builder
                    {
                        /** @return TModel */
                        public function first(): Model
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Builder<static> */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Model */
                    final class Post extends Model {}

                    $a = (new Post())->first();
                    $b = Post::first();',
                'assertions' => [
                    '$a===' => 'Post',
                    '$b===' => 'Post',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownGenericMixinNextToInheritedTemplatedMixin' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box
                    {
                        /** @return TValue */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Proxy
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template U
                     * @extends Proxy<stdClass>
                     * @mixin Box<U>
                     */
                    final class Child extends Proxy {}

                    /** @param Child<int> $child */
                    function get(Child $child): int
                    {
                        return $child->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownMixinPseudoMethodWinsOverInheritedOne' => [
                'code' => '<?php
                    /** @method int foo() */
                    final class ParentMixin
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @method string foo() */
                    final class ChildMixin
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ParentMixin */
                    abstract class ParentHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ChildMixin */
                    final class ChildHost extends ParentHost {}

                    $a = (new ChildHost())->foo();',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstDeclaredMixinWinsForAProperty' => [
                'code' => '<?php
                    final class First
                    {
                        public int $value = 1;
                    }

                    final class Second
                    {
                        public string $value = "";
                    }

                    /**
                     * @mixin First
                     * @mixin Second
                     */
                    final class Host
                    {
                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->value;',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMembersOfTheClassWinOverItsMixins' => [
                'code' => '<?php
                    final class Delegate
                    {
                        public string $value = "";

                        public function foo(): string
                        {
                            return "";
                        }

                        public static function bar(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @method int foo()
                     * @method static int bar()
                     * @property int $value
                     * @mixin Delegate
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();
                    $b = Host::bar();
                    $c = (new Host())->value;',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinOfTheOwnMixinWinsOverTheParentMixin' => [
                'code' => '<?php
                    final class Deep
                    {
                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    final class ParentMixin
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Deep */
                    final class ChildMixin {}

                    /** @mixin ParentMixin */
                    abstract class Base
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ChildMixin */
                    final class Child extends Base {}

                    $a = (new Child())->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinOfATraitIsInheritedBeforeTheParentMixin' => [
                'code' => '<?php
                    final class TraitMixin
                    {
                        public function foo(): int
                        {
                            return 1;
                        }

                        public static function bar(): int
                        {
                            return 1;
                        }
                    }

                    final class ParentMixin
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin TraitMixin */
                    trait ForwardsCalls {}

                    /** @mixin ParentMixin */
                    abstract class Base
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class Child extends Base
                    {
                        use ForwardsCalls;
                    }

                    $a = (new Child())->foo();
                    $b = Child::bar();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classReachedThroughTwoMixinsIsLookedUpAtItsFirstPlace' => [
                'code' => '<?php
                    final class Shared
                    {
                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    final class Other
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Shared */
                    final class Left {}

                    /**
                     * @mixin Other
                     * @mixin Shared
                     */
                    final class Right {}

                    /**
                     * @mixin Left
                     * @mixin Right
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAGenericMixinIsBound' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box
                    {
                        /** @var TValue */
                        public mixed $value;

                        /** @param TValue $value */
                        public function __construct(mixed $value)
                        {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @template T
                     * @mixin Box<T>
                     */
                    final class Host
                    {
                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    /** @param Host<int> $host */
                    function value(Host $host): int
                    {
                        return $host->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinOfAGenericMixinIsFollowed' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Inner
                    {
                        /** @return TValue */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T
                     * @mixin Inner<T>
                     */
                    final class Collection
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Collection<string> */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->get();',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedTemplatedMixinOfANonGenericChild' => [
                'code' => '<?php
                    final class Implementation
                    {
                        public function go(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Proxy
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @extends Proxy<Implementation> */
                    final class ImplementationProxy extends Proxy {}

                    $a = (new ImplementationProxy())->go();
                    $b = ImplementationProxy::go();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfAGenericMixinIsTheGenericReceiver' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Holder
                    {
                        /** @return TValue */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T
                     * @mixin Holder<static>
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var Host<string> $host */
                    $host = new Host();
                    $a = $host->get();',
                'assertions' => [
                    '$a===' => 'Host<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinOfASubclassOfTheParentKeepsStaticTheClass' => [
                'code' => '<?php
                    /** @template TModel */
                    final class Builder
                    {
                        /** @return TModel */
                        public function first(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Builder<static> */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    class Eloquent extends Model {}

                    /** @mixin Eloquent */
                    final class User extends Model {}

                    $a = (new User())->first();',
                'assertions' => [
                    '$a===' => 'User',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodOfAnInterfaceWinsOverTheMixins' => [
                'code' => '<?php
                    final class Delegate
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @method int foo() */
                    interface HasFoo {}

                    /** @mixin Delegate */
                    final class Host implements HasFoo
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstMixinWinsForPseudoAndRealMethods' => [
                'code' => '<?php
                    /** @method int foo() */
                    final class A
                    {
                        public function bar(): int
                        {
                            return 1;
                        }
                    }

                    /** @method string foo() */
                    final class B
                    {
                        public function bar(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin A
                     * @mixin B
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $foo = (new Host())->foo();
                    $bar = (new Host())->bar();',
                'assertions' => [
                    '$foo===' => 'int',
                    '$bar===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAMixinWithStaticIsBoundToTheClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository
                    {
                        /** @var T|null */
                        public mixed $current = null;
                    }

                    /** @mixin Repository<static> */
                    final class Host
                    {
                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->current;',
                'assertions' => [
                    '$a===' => 'Host|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoPropertyOfAMixinOfAnInterface' => [
                'code' => '<?php
                    final class Bar
                    {
                        public function x(): int
                        {
                            return 1;
                        }
                    }

                    /** @property Bar $not */
                    final class Foo
                    {
                        public function __get(string $name): mixed
                        {
                            return new Bar();
                        }
                    }

                    /** @mixin Foo */
                    interface HasNot {}

                    function not(HasNot $object): Bar
                    {
                        return $object->not;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classTemplateOfAPseudoMethodOfAGenericMixin' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     */
                    final class Box
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Box<int> */
                    final class Holder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Holder())->get();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallableOfAPseudoMethodOfATemplatedMixin' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     */
                    final class Box
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template TMixin of object
                     * @mixin TMixin
                     */
                    final class Proxy
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @param Proxy<Box<int>> $proxy */
                    function read(Proxy $proxy): int
                    {
                        $get = $proxy->get(...);

                        return $get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intersectionPropertyNextToAMixinWithoutIt' => [
                'code' => '<?php
                    final class EmptyTarget {}

                    /** @mixin EmptyTarget */
                    trait ForwardsCalls {}

                    class Host
                    {
                        use ForwardsCalls;
                    }

                    class HasValue
                    {
                        public int $value = 1;
                    }

                    /** @param Host&HasValue $host */
                    function read(Host $host): int
                    {
                        return $host->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPseudoMethodOfAnInterfaceWinsOverTheMixins' => [
                'code' => '<?php
                    final class Delegate
                    {
                        public static function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @method static int foo() */
                    interface HasFoo {}

                    /** @mixin Delegate */
                    final class Host implements HasFoo
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = Host::foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodOfAMixinWithoutReturnTypeGoesThroughTheCallOfTheClass' => [
                'code' => '<?php
                    /** @method foo() */
                    final class Delegate
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Delegate */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    $a = (new Host())->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughANonGenericMixinReturnsTheMixin' => [
                'code' => '<?php
                    class PendingRequest
                    {
                        public function withHeaders(): static
                        {
                            return $this;
                        }
                    }

                    /** @mixin PendingRequest */
                    final class Http
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    // guards that the call goes to the mixin
                    $a = Http::withHeaders();',
                'assertions' => [
                    '$a===' => 'PendingRequest',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceMethodTagOfTheClassDoesNotTypeAStaticCallThroughItsMixin' => [
                'code' => '<?php
                    class Mx
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @template T */
                    class GenericMx
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @method int foo()
                     * @mixin Mx
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return 1;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new Mx())->$name(...$args);
                        }
                    }

                    /**
                     * @method int foo()
                     * @mixin GenericMx<int>
                     */
                    final class GenericHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return 1;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new GenericMx())->$name(...$args);
                        }
                    }

                    $a = Host::foo();
                    $b = GenericHost::foo();',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughAMixinIsTheInstanceCall' => [
                'code' => '<?php
                    /** @template TModel of Model */
                    final class Builder
                    {
                        /** @return TModel|null */
                        public function first(): ?Model
                        {
                            return null;
                        }
                    }

                    /** @mixin Builder<static> */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    class Customer extends Model {}

                    // guards that the static call is typed as the instance call; the leaked `&static` is the same as
                    // on master
                    $a = Customer::first();
                    $b = (new Customer())->first();',
                'assertions' => [
                    '$a===' => 'Customer&static|null',
                    '$b===' => 'Customer&static|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfAMixinMethodIsTheMixinForAnInstanceAndAStaticCall' => [
                'code' => '<?php
                    class Mx
                    {
                        /** @return static */
                        public function self(): static
                        {
                            return $this;
                        }

                        /** @return $this */
                        public function fluent(): static
                        {
                            return $this;
                        }
                    }

                    /** @mixin Mx */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return (new Mx())->$name(...$args);
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new Mx())->$name(...$args);
                        }

                        public function run(): void
                        {
                            $this_call = $this->self();
                            /** @psalm-check-type-exact $this_call = Mx */
                        }
                    }

                    final class Child extends Host {}

                    /**
                     * @template T of Host
                     * @param T $host
                     */
                    function viaTemplate(Host $host): void
                    {
                        $template_call = $host->self();
                        /** @psalm-check-type-exact $template_call = Mx */
                    }

                    $a = (new Host())->self();
                    $b = Host::self();
                    $c = (new Child())->self();
                    $d = Child::self();
                    $e = (new Child())->fluent();
                    $f = Child::fluent();
                    $g = (new Host())->self(...);
                    $h = Host::self(...);',
                'assertions' => [
                    '$a===' => 'Mx',
                    '$b===' => 'Mx',
                    '$c===' => 'Mx',
                    '$d===' => 'Mx',
                    '$e===' => 'Mx',
                    '$f===' => 'Mx',
                    '$g===' => 'Closure[impure]():Mx',
                    '$h===' => 'Closure[impure]():Mx',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfAMixinMethodOfAnInterfaceIsTheInterface' => [
                'code' => '<?php
                    /** @mixin Impl */
                    interface Contract {}

                    class Impl implements Contract
                    {
                        /** @return $this */
                        public function where(): static
                        {
                            return $this;
                        }
                    }

                    // the object implementing the interface may be the mixin or hand back itself
                    function f(Contract $contract): void
                    {
                        $where = $contract->where();
                        /** @psalm-check-type-exact $where = Contract */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfAGenericMixinMethodKeepsTheTypeArgumentsOfTheMixin' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Collection
                    {
                        /** @return static<array-key, TValue> */
                        public function keyBy(string $key): static
                        {
                            return $this;
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @mixin Collection<TKey, TValue>
                     */
                    final class Paginator
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return (new Collection())->$name(...$args);
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new Collection())->$name(...$args);
                        }
                    }

                    /**
                     * @template TValue
                     * @template TKey of array-key
                     * @mixin Collection<TKey, TValue>
                     */
                    final class Reversed
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return (new Collection())->$name(...$args);
                        }
                    }

                    /**
                     * @template TValue
                     * @mixin Collection<int, TValue>
                     */
                    final class OneParam
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return (new Collection())->$name(...$args);
                        }
                    }

                    /** @var Paginator<int, string> $paginator */
                    $paginator = new Paginator();
                    $a = $paginator->keyBy("id");
                    $b = Paginator::keyBy("id");

                    /** @var Reversed<string, int> $reversed */
                    $reversed = new Reversed();
                    $c = $reversed->keyBy("id");

                    /** @var OneParam<string> $one */
                    $one = new OneParam();
                    $d = $one->keyBy("id");',
                'assertions' => [
                    '$a===' => 'Collection<array-key, string>',
                    '$b===' => 'Collection<array-key, mixed>',
                    '$c===' => 'Collection<array-key, string>',
                    '$d===' => 'Collection<array-key, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classWhoseCallReturnsThisHandsBackItselfForAMixinMethod' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    class Collection
                    {
                        /** @return $this */
                        public function each(): static
                        {
                            return $this;
                        }

                        /** @return static<array-key, TValue> */
                        public function keyBy(string $key): static
                        {
                            return $this;
                        }

                        /** @return TValue */
                        public function first(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template TValue
                     * @mixin Collection<int, TValue>
                     */
                    final class Decorator
                    {
                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }
                    }

                    /**
                     * @mixin Collection<int, string>
                     * @psalm-consistent-constructor
                     */
                    class StaticDecorator
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): static
                        {
                            return new static();
                        }
                    }

                    final class StaticDecoratorChild extends StaticDecorator {}

                    /** @var Decorator<string> $decorator */
                    $decorator = new Decorator();
                    $a = $decorator->each();
                    $b = $decorator->keyBy("id");
                    $c = $decorator->first();
                    $d = StaticDecorator::each();
                    $e = StaticDecoratorChild::each();',
                'assertions' => [
                    '$a===' => 'Decorator<string>',
                    '$b===' => 'Decorator<string>',
                    '$c===' => 'string',
                    '$d===' => 'StaticDecorator',
                    '$e===' => 'StaticDecoratorChild',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nativeStaticOfAMixinMethodIsTheClassThatHandsBackItself' => [
                'code' => '<?php
                    class Mx
                    {
                        public function fluent(): static
                        {
                            return $this;
                        }
                    }

                    /** @mixin Mx */
                    final class Deco
                    {
                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            $mx = new Mx();
                            /** @var mixed $result */
                            $result = $mx->$name(...$args);

                            return $result === $mx ? $this : $result;
                        }

                        public function inside(): void
                        {
                            $inside = $this->fluent();
                            /** @psalm-check-type-exact $inside = Deco */
                        }
                    }

                    /**
                     * @template T of Deco
                     * @param T $deco
                     * @return T
                     */
                    function viaTemplate(Deco $deco): Deco
                    {
                        return $deco->fluent();
                    }

                    /** @mixin DateTime */
                    final class Clock
                    {
                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            $date = new DateTime();
                            /** @var mixed $result */
                            $result = $date->$name(...$args);

                            return $result === $date ? $this : $result;
                        }
                    }

                    /** @mixin Impl */
                    interface Contract {}

                    class Impl implements Contract
                    {
                        public function fluent(): static
                        {
                            return $this;
                        }
                    }

                    function viaInterface(Contract $contract): void
                    {
                        $interface_call = $contract->fluent();
                        /** @psalm-check-type-exact $interface_call = Contract */
                    }

                    $a = (new Deco())->fluent();
                    $b = (new Deco())->fluent(...);
                    $c = (new Clock())->setTime(1, 2);',
                'assertions' => [
                    '$a===' => 'Deco',
                    '$b===' => 'Closure[impure]():Deco',
                    '$c===' => 'Clock',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramsOfAMixinMethodOfAClassThatHandsBackItselfAreTheMixins' => [
                'code' => '<?php
                    final class Mx
                    {
                        /**
                         * @param static $other
                         * @return $this
                         */
                        public function take(Mx $other): static
                        {
                            return $this;
                        }
                    }

                    /** @mixin Mx */
                    final class Decorator
                    {
                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            $mx = new Mx();
                            /** @var mixed $result */
                            $result = $mx->$name(...$args);

                            return $result === $mx ? $this : $result;
                        }
                    }

                    /** @mixin Decorator */
                    final class Outer
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new Decorator())->$name(...$args);
                        }
                    }

                    $a = (new Decorator())->take(...);
                    $b = $a(new Mx());
                    $c = Outer::take(...);
                    $d = $c(new Mx());',
                'assertions' => [
                    '$a===' => 'Closure[impure](Mx):Decorator',
                    '$b===' => 'Decorator',
                    '$c===' => 'Closure[impure](Mx):Decorator',
                    '$d===' => 'Decorator',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinOfAMixinThatHandsBackItselfIsWhatTheCallReturns' => [
                'code' => '<?php
                    class Query
                    {
                        /** @return $this */
                        public function where(): static
                        {
                            return $this;
                        }
                    }

                    /**
                     * @template TModel
                     * @mixin Query
                     */
                    class Builder
                    {
                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            (new Query())->$name(...$args);

                            return $this;
                        }
                    }

                    /** @mixin Builder<static> */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return (new Builder())->$name(...$args);
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new Builder())->$name(...$args);
                        }
                    }

                    final class User extends Model {}

                    $a = (new User())->where();
                    $b = User::where();',
                'assertions' => [
                    '$a===' => 'Builder<User>',
                    '$b===' => 'Builder<User>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionAboutThisOfAMixinMethodLeavesTheClassUsingTheMixin' => [
                'code' => '<?php
                    class Mx
                    {
                        /** @psalm-assert-if-true SubMx $this */
                        public function isSub(): bool
                        {
                            return $this instanceof SubMx;
                        }

                        /** @psalm-self-out SubMx */
                        public function narrow(): void {}
                    }

                    final class SubMx extends Mx {}

                    /** @mixin Mx */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return (new Mx())->$name(...$args);
                        }
                    }

                    $host = new Host();
                    $host->narrow();
                    $a = $host;
                    $b = $host->isSub() ? $host : null;',
                'assertions' => [
                    '$a===' => 'Host',
                    '$b===' => 'Host|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionAboutThisOfAMixinMethodLeavesAnInterfaceUsingTheMixin' => [
                'code' => '<?php
                    /** @mixin Impl */
                    interface Contract {}

                    class Impl implements Contract
                    {
                        /** @psalm-assert-if-true SubImpl $this */
                        public function isSub(): bool
                        {
                            return $this instanceof SubImpl;
                        }
                    }

                    final class SubImpl extends Impl {}

                    // the object implementing the interface may hand back itself rather than be the mixin
                    function f(Contract $contract): void
                    {
                        if ($contract->isSub()) {
                            /** @psalm-check-type-exact $contract = Contract */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionAndSelfOutOfAMixinMethodLeaveAClassThatHandsBackItself' => [
                'code' => '<?php
                    class Mx
                    {
                        /** @psalm-assert-if-true SubMx $this */
                        public function isSub(): bool
                        {
                            return $this instanceof SubMx;
                        }

                        /** @psalm-self-out SubMx */
                        public function narrow(): void {}

                        /**
                         * @psalm-self-out SubMx
                         * @return $this
                         */
                        public function narrowed(): static
                        {
                            return $this;
                        }
                    }

                    final class SubMx extends Mx {}

                    /** @mixin Mx */
                    final class Decorator
                    {
                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            $mx = new Mx();
                            /** @var mixed $result */
                            $result = $mx->$name(...$args);

                            return $result === $mx ? $this : $result;
                        }
                    }

                    $decorator = new Decorator();
                    $decorator->narrow();
                    $a = $decorator;
                    $b = $decorator->isSub() ? $decorator : null;
                    $c = $decorator->narrowed();
                    $d = $decorator;',
                'assertions' => [
                    '$a===' => 'Decorator',
                    '$b===' => 'Decorator|null',
                    '$c===' => 'Decorator',
                    '$d===' => 'Decorator',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOfAClassThatHandsBackItselfIsTheObjectItIsMadeFor' => [
                'code' => '<?php
                    final class Mx
                    {
                        /** @return $this */
                        public function foo(): static
                        {
                            return $this;
                        }
                    }

                    /**
                     * @mixin Mx
                     * @psalm-consistent-constructor
                     */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): static
                        {
                            (new Mx())->$name(...$args);

                            return new static();
                        }
                    }

                    /**
                     * @template T of Host
                     * @param class-string<T> $class
                     * @return T
                     */
                    function viaClassString(string $class): Host
                    {
                        return $class::foo();
                    }

                    /**
                     * @template T
                     * @mixin Mx
                     */
                    final class Box
                    {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function value(): mixed
                        {
                            return $this->value;
                        }

                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            (new Mx())->$name(...$args);

                            return $this;
                        }

                        /** @return T */
                        public function bySelf(): mixed
                        {
                            return self::foo()->value();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOfAClassThatHandsBackItselfKeepsTheLateStaticClassAndTheIntersection' => [
                'code' => '<?php
                    interface Marker
                    {
                        public function mark(): int;
                    }

                    final class Mx
                    {
                        /** @return $this */
                        public function fluent(): static
                        {
                            return $this;
                        }
                    }

                    /**
                     * @mixin Mx
                     * @psalm-consistent-constructor
                     */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): static
                        {
                            (new Mx())->$name(...$args);

                            return new static();
                        }
                    }

                    class Child extends Host
                    {
                        public static function viaParent(): void
                        {
                            $by_parent = parent::fluent();
                            /** @psalm-check-type-exact $by_parent = Child&static */
                        }
                    }

                    /** @param class-string<Host&Marker> $class */
                    function viaClassString(string $class): int
                    {
                        return $class::fluent()->mark();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOfAClassThatHandsBackItselfIsTheNarrowedThis' => [
                'code' => '<?php
                    final class Mx
                    {
                        /** @return $this */
                        public function fluent(): static
                        {
                            return $this;
                        }
                    }

                    /**
                     * @mixin Mx
                     * @psalm-consistent-constructor
                     */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): static
                        {
                            (new Mx())->$name(...$args);

                            return new static();
                        }

                        public function child(): ?Child
                        {
                            if ($this instanceof Child) {
                                return static::fluent();
                            }

                            return null;
                        }
                    }

                    class Child extends Host {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallInAnObjectContextGoesThroughTheCallOfThis' => [
                'code' => '<?php
                    class Mx
                    {
                        /** @return $this */
                        public function fluent(): static
                        {
                            return $this;
                        }
                    }

                    /** @mixin Mx */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return (new Mx())->$name(...$args);
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new Mx())->$name(...$args);
                        }

                        public function inObject(): void
                        {
                            $in_object = self::fluent();
                            /** @psalm-check-type-exact $in_object = Mx */
                        }
                    }

                    class Child extends Host
                    {
                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            $mx = new Mx();
                            /** @var mixed $result */
                            $result = $mx->$name(...$args);

                            return $result === $mx ? $this : $result;
                        }

                        public function inChild(): void
                        {
                            $by_parent = parent::fluent();
                            /** @psalm-check-type-exact $by_parent = Child&static */

                            $by_name = Host::fluent();
                            /** @psalm-check-type-exact $by_name = Child&static */

                            $by_self = self::fluent();
                            /** @psalm-check-type-exact $by_self = Child&static */
                        }

                        public static function inStatic(): void
                        {
                            $in_static = self::fluent();
                            /** @psalm-check-type-exact $in_static = Mx */
                        }
                    }

                    $a = Child::fluent();',
                'assertions' => [
                    '$a===' => 'Mx',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringInAnObjectContextGoesThroughEitherMagicMethod' => [
                'code' => '<?php
                    class Mx
                    {
                        /** @return $this */
                        public function fluent(): static
                        {
                            return $this;
                        }
                    }

                    /** @mixin Mx */
                    class Host
                    {
                        /**
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            (new Mx())->$name(...$args);

                            return $this;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new Mx())->$name(...$args);
                        }

                        // PHP calls the __call() of `$this` for `Host::class`, the __callStatic() of a subclass `$this` is
                        // no object of
                        /** @param class-string<Host> $class */
                        public function viaClassString(string $class): void
                        {
                            $by_class_string = $class::fluent();
                            /** @psalm-check-type-exact $by_class_string = Host&static|Mx */

                            $literal = Host::class;
                            $by_literal = $literal::fluent();
                            /** @psalm-check-type-exact $by_literal = Host&static */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nearestMixinWinsForAStaticMethodOfNestedMixins' => [
                'code' => '<?php
                    final class Deep
                    {
                        public static function foo(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Deep
                     */
                    final class Near
                    {
                        public static function foo(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin Near
                     */
                    final class Host {}

                    $a = Host::foo();',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'staticMethodOnlyOfTheDeeperOfNestedMixins' => [
                'code' => '<?php
                    final class Deep
                    {
                        public static function deepOnly(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Deep
                     */
                    final class Near {}

                    /**
                     * @mixin Near
                     */
                    final class Host {}

                    $a = Host::deepOnly();',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'nearestMixinWinsForAMethodOfNestedMixins' => [
                'code' => '<?php
                    final class Deep
                    {
                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Deep
                     */
                    final class Near
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin Near
                     */
                    final class Host {}

                    $a = (new Host())->foo();',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'staticMethodsOfSeveralMixins' => [
                'code' => '<?php
                    interface Mixin
                    {
                        public static function mix(): string;
                    }

                    interface OtherMixin
                    {
                        public static function otherMix(): int;
                    }

                    /**
                     * @mixin Mixin
                     * @mixin OtherMixin
                     */
                    class Bar {}

                    $a = Bar::mix();
                    $b = Bar::otherMix();',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'mixinMethodChargesWhatCallDoes' => [
                'code' => '<?php
                    final class Connection {
                        public function send(string $data): int {
                            echo $data;
                            return 1;
                        }
                    }

                    /** @mixin Connection */
                    final class Wrapper {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function send(Wrapper $wrapper): int {
                        return $wrapper->send("x");
                    }',
            ],
            'staticCallOfAMixinMethodChargesWhatCallStaticDoes' => [
                'code' => '<?php
                    class Mx
                    {
                        /** @psalm-mutation-free */
                        public function val(): int
                        {
                            return 1;
                        }
                    }

                    /** @template T */
                    class GenericMx
                    {
                        /** @psalm-mutation-free */
                        public function val(): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin Mx */
                    final class Host
                    {
                        public function __call(string $name, array $args): int
                        {
                            echo $name;

                            return 1;
                        }

                        /** @psalm-pure */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin GenericMx<int> */
                    final class GenericHost
                    {
                        public function __call(string $name, array $args): int
                        {
                            echo $name;

                            return 1;
                        }

                        /** @psalm-pure */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function val(): int
                    {
                        return Host::val() + GenericHost::val();
                    }',
            ],
            'staticCallInAnObjectContextChargesTheWritesOfTheCallOfThisToThis' => [
                'code' => '<?php
                    class Mx
                    {
                        /**
                         * @psalm-mutation-free
                         * @return $this
                         */
                        public function fluent(): static
                        {
                            return $this;
                        }
                    }

                    /** @mixin Mx */
                    class Host
                    {
                        public int $calls = 0;

                        /**
                         * @psalm-capabilities read-props|write-this-props
                         * @param list<mixed> $args
                         * @return $this|mixed
                         */
                        public function __call(string $name, array $args): mixed
                        {
                            $this->calls++;

                            return $this;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function run(): void
                        {
                            self::fluent();
                            (self::fluent(...))();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'freshResultOfAMixinMethodStaysFreshWhenTheClassHandsBackItselfOnlyForStatic' => [
                'code' => '<?php
                    final class Payload
                    {
                        public int $value = 0;
                    }

                    class Mx
                    {
                        /**
                         * @psalm-mutation-free
                         * @psalm-return-fresh
                         */
                        public function make(): Payload
                        {
                            return new Payload();
                        }
                    }

                    /** @mixin Mx */
                    final class Host
                    {
                        /**
                         * @psalm-pure
                         * @param list<mixed> $args
                         * @return static|mixed
                         */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Payload
                    {
                        $payload = Host::make();
                        $payload->value = 1;

                        return $payload;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'validSimpleAnnotations' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                        public static function __callStatic(string $name, array $args) {}
                    }

                    class Provider {
                        public function getString() : string {
                            return "hello";
                        }

                        public function setInteger(int $i) : void {}

                        public static function getInt() : int {
                            return 5;
                        }
                    }

                    /** @mixin Provider */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $a = $child->getString();
                    $b = $child::getInt();',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'anotherSimpleExample' => [
                'code' => '<?php
                    /**
                     * @mixin B
                     */
                    class A {
                        /** @var B */
                        private $b;

                        public function __construct() {
                            $this->b = new B();
                        }

                        public function c(string $s) : void {}

                        /**
                         * @param array<mixed> $arguments
                         * @return mixed
                         */
                        public function __call(string $method, array $arguments)
                        {
                            return $this->b->$method(...$arguments);
                        }
                    }

                    class B {
                        public function b(): void {
                            echo "b";
                        }

                        public function c(int $s) : void {}
                    }

                    $a = new A();
                    $a->b();',
            ],
            'allowConstructor' => [
                'code' => '<?php
                    abstract class AParent {
                        protected int $i;

                        public function __construct() {
                            $this->i = 1;
                        }
                    }

                    class M {
                        public function __construct() {}
                    }

                    /**
                     * @mixin M
                     */
                    class A extends AParent {}',
            ],
            'implicitMixin' => [
                'code' => '<?php
                    function foo(string $dir) : void {
                        $iterator = new \RecursiveIteratorIterator(
                            new \RecursiveDirectoryIterator($dir)
                        );

                        while ($iterator->valid()) {
                            if (!$iterator->isDot() && $iterator->isLink()) {}

                            $iterator->next();
                        }
                    }',
            ],
            'wrapCustomIterator' => [
                'code' => '<?php
                    /**
                     * @implements Iterator<1, 2>
                     */
                    class Subject implements Iterator {
                        /**
                         * the index method exists
                         *
                         * @param int $index
                         * @return bool
                         */
                        public function index($index) {
                            return true;
                        }

                        public function current() {
                            return 2;
                        }

                        public function next() {}

                        public function key() {
                            return 1;
                        }

                        public function valid() {
                            return false;
                        }

                        public function rewind() {}
                    }

                    $iter = new IteratorIterator(new Subject());
                    $b = $iter->index(0);',
                'assertions' => [
                    '$b' => 'bool',
                ],
            ],
            'templatedMixin' => [
                'code' => '<?php

                    /**
                     * @template T
                     */
                    abstract class Foo {
                        /** @return T */
                        abstract public function hi();
                    }

                    /**
                     * @mixin Foo<string>
                     */
                    class Bar {}

                    $bar = new Bar();
                    $b = $bar->hi();',
                'assertions' => [
                    '$b' => 'string',
                ],
            ],
            'templatedMixinSelf' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Animal {
                        /** @var T */
                        private $item;

                        /**
                         * @param T $item
                         */
                        public function __construct($item) {
                            $this->item = $item;
                        }

                        /**
                         * @return T
                         */
                        public function get() {
                            return $this->item;
                        }
                    }

                    /**
                     * @mixin Animal<self>
                     */
                    class Dog {
                        public function __construct() {}
                    }

                    function getDog(): Dog {
                        return (new Dog())->get();
                    }',
            ],
            'inheritPropertyAnnotations' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     */
                    class A {}

                    /**
                     * @mixin A
                     */
                    class B {
                        /** @return mixed */
                        public function __get(string $s) {
                            return 5;
                        }
                    }

                    function toArray(B $b) : string {
                        return $b->foo;
                    }',
            ],
            'inheritTemplatedMixinWithStatic' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Mixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function type() {
                            return $this->var;
                        }
                    }

                    /**
                     * @template T as object
                     * @mixin Mixin<T>
                     * @psalm-consistent-constructor
                     */
                    abstract class Foo {
                        /** @var Mixin<T> */
                        public object $obj;

                        public function __call(string $name, array $args) {
                            return $this->obj->$name(...$args);
                        }

                        public function __callStatic(string $name, array $args) {
                            return (new static)->obj->$name(...$args);
                        }
                    }

                    /**
                     * @extends Foo<static>
                     */
                    abstract class FooChild extends Foo{}

                    /**
                     * @psalm-suppress PropertyNotSetInConstructor
                     */
                    final class FooGrandChild extends FooChild {}

                    function test2() : FooGrandChild {
                        return FooGrandChild::type();
                    }

                    function test() : FooGrandChild {
                        return (new FooGrandChild)->type();
                    }',
            ],
            'inheritTemplatedMixinWithStaticAndFinalClass' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Mixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return self<T>
                         */
                        public function getMixin() {
                            return $this;
                        }
                    }

                    /**
                     * @template T as object
                     * @mixin Mixin<T>
                     */
                    abstract class Foo {
                        /** @var Mixin<T> */
                        public object $obj;

                        public function __call(string $name, array $args) {
                            return $this->obj->$name(...$args);
                        }
                    }

                    /**
                     * @extends Foo<static>
                     */
                    abstract class FooChild extends Foo{}

                    /**
                     * @psalm-suppress MissingConstructor
                     */
                    final class FooGrandChild extends FooChild {}

                    /**
                    * @psalm-return Mixin<FooGrandChild>
                    */
                    function test() : Mixin {
                        return (new FooGrandChild)->getMixin();
                    }',
            ],
            'mixinParseWithTextAfter' => [
                'code' => '<?php
                    class M {}

                    /**
                     * @mixin M
                     * Hello
                     */
                    class C {}',
            ],
            'templatedMixinWithTemplateWithStatic' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @mixin T
                     */
                    class Builder {
                        private $t;

                        /** @param T $t */
                        public function __construct(object $t) {
                            $this->t = $t;
                        }

                        public function __call(string $method, array $parameters) {
                            /** @psalm-suppress MixedMethodCall */
                            return $this->t->$method($parameters);
                        }
                    }

                    /**
                     * @method self active()
                     */
                    class Model {
                        /**
                         * @return Builder<static>
                         */
                        public function query(): Builder {
                            return new Builder($this);
                        }

                        public function __call(string $method, array $parameters) {
                            if ($method === "active") {
                                return new Model();
                            }
                        }
                    }

                    /** @param Builder<Model> $b */
                    function foo(Builder $b) : Model {
                        return $b->active();
                    }',
            ],
            'multipleMixins' => [
                'code' => '<?php
                    class MixinA {
                        function a(): string { return "foo"; }
                    }

                    class MixinB {
                        function b(): int { return 0; }
                    }

                    /**
                     * @mixin MixinA
                     * @mixin MixinB
                     */
                    class Test {}

                    $test = new Test();

                    $a = $test->a();
                    $b = $test->b();',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'inheritMultipleTemplatedMixinsWithStatic' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Mixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function type() {
                            return $this->var;
                        }
                    }

                    /**
                     * @template T
                     */
                    class OtherMixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function other() {
                            return $this->var;
                        }
                    }

                    /**
                     * @template T as object
                     * @template T2 as string
                     * @mixin Mixin<T>
                     * @mixin OtherMixin<T2>
                     * @psalm-consistent-constructor
                     */
                    abstract class Foo {
                        /** @var Mixin<T> */
                        public object $obj;

                        /** @var OtherMixin<T2> */
                        public object $otherObj;

                        public function __call(string $name, array $args) {
                            if ($name === "type") {
                                return $this->obj->$name(...$args);
                            }

                            return $this->otherObj->$name(...$args);
                        }

                        public function __callStatic(string $name, array $args) {
                            if ($name === "type") {
                                return (new static)->obj->$name(...$args);
                            }

                            return (new static)->otherObj->$name(...$args);
                        }
                    }

                    /**
                     * @extends Foo<static, string>
                     */
                    abstract class FooChild extends Foo{}

                    /**
                     * @psalm-suppress PropertyNotSetInConstructor
                     */
                    final class FooGrandChild extends FooChild {}

                    function test() : FooGrandChild {
                        return FooGrandChild::type();
                    }

                    function testStatic() : FooGrandChild {
                        return (new FooGrandChild)->type();
                    }

                    function other() : string {
                        return FooGrandChild::other();
                    }

                    function otherStatic() : string {
                        return (new FooGrandChild)->other();
                    }',
            ],
            'multipleMixinsWithSameMethod' => [
                'code' => '<?php

                    class Mix1
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    class Mix2
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin Mix1
                     * @mixin Mix2
                     */
                    class Bar
                    {

                    }

                    $bar = new Bar();

                    $bar->foo();',
            ],
            'severalMixinsDeclaringTheSameMethodBindStaticToTheHost' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Labels
                     * @mixin Repository<static>
                     */
                    final class Post {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    final class Tag {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @mixin Repository<static> */
                    final class Comment {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    $p = (new Post)->first();
                    $t = (new Tag)->first();
                    $c = (new Comment)->first();',
                'assertions' => [
                    '$p===' => 'string',
                    '$t===' => 'Tag|null',
                    '$c===' => 'Comment|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'severalMixinsDeclaringTheSameMethodBindStaticToTheHostForAStaticCall' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    final class Post {
                        public function __call(string $name, array $args): mixed { return null; }
                        public static function __callStatic(string $name, array $args): mixed { return null; }
                    }

                    $post = Post::first();',
                'assertions' => [
                    '$post===' => 'Post|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinCallDoesNotRebindTheTemplatedMixinOfTheMixinTarget' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /** @mixin Target */
                    final class Host {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /**
                     * @template T
                     * @mixin Repository<T>
                     */
                    final class Target {
                        public function foo(): void {}
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    (new Host)->foo();

                    /** @var Target<string> $target */
                    $target = new Target;
                    $r = $target->first();',
                'assertions' => [
                    '$r===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedShadowedMixinBindsStaticToTheChildHost' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    abstract class Model {
                        public function __call(string $name, array $args): mixed { return null; }
                        public static function __callStatic(string $name, array $args): mixed { return null; }
                    }

                    final class Child extends Model {}

                    $instance = (new Child)->first();
                    $static = Child::first();',
                'assertions' => [
                    '$instance===' => 'Child|null',
                    '$static===' => 'Child|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'shadowedMixinCalledThroughThisBindsStaticToTheHost' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    final class Post {
                        public function __call(string $name, array $args): mixed { return null; }

                        public function run(): void {
                            $r = $this->first();
                            /** @psalm-check-type-exact $r = Post|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'shadowedMixinOfATemplatedHostBindsTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @template T
                     * @mixin Repository<T>
                     * @mixin Labels
                     */
                    final class Box {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @var Box<int> $box */
                    $box = new Box;
                    $r = $box->first();',
                'assertions' => [
                    '$r===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstOfSeveralTemplatedMixinsDeclaringTheMethodWins' => [
                'code' => '<?php
                    final class A {
                        public function foo(): int { return 1; }
                    }

                    final class B {
                        public function foo(): string { return ""; }
                    }

                    /**
                     * @template TA of object
                     * @template TB of object
                     * @mixin TA
                     * @mixin TB
                     */
                    final class Host {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @var Host<A, B> $host */
                    $host = new Host;
                    $r = $host->foo();',
                'assertions' => [
                    '$r===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstOfSeveralTemplatedMixinsDeclaringTheMethodAsPseudoMethodWins' => [
                'code' => '<?php
                    /** @method int foo() */
                    final class PA {}

                    /** @method string foo() */
                    final class PB {}

                    final class RA {
                        public function foo(): int { return 1; }
                    }

                    /**
                     * @template TA of object
                     * @template TB of object
                     * @mixin TA
                     * @mixin TB
                     */
                    final class H {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @var H<PA, PB> $h */
                    $h = new H;
                    $r = $h->foo();

                    /** @var H<RA, PB> $h2 */
                    $h2 = new H;
                    $r2 = $h2->foo();',
                'assertions' => [
                    '$r===' => 'int',
                    '$r2===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedMixinBindStatic' => [
                'code' => '<?php
                    /**
                     * @template-covariant TModel of Model
                     */
                    class QueryBuilder {
                        /**
                         * @return list<TModel>
                         */
                        public function getInner() {
                            return [];
                        }
                    }

                    /**
                     * @mixin QueryBuilder<static>
                     */
                    abstract class Model {}

                    class FooModel extends Model {}

                    $f = new FooModel();
                    $g = $f->getInner();',
                'assertions' => [
                    '$g' => 'list<FooModel>',
                ],
            ],
            'mixinInheritMagicMethods' => [
                'code' => '<?php
                    /**
                     * @method $this active()
                     */
                    class A {
                        public function __call(string $name, array $arguments) {}
                    }

                    /**
                     * @mixin A
                     */
                    class B {
                        public function __call(string $name, array $arguments) {}
                    }

                    $b = new B;
                    $c = $b->active();',
                'assertions' => [
                    '$c' => 'B',
                ],
            ],
            'nestedMixinResolvesTransitiveMethod' => [
                'code' => '<?php
                    namespace T;

                    class QueryB {
                        public function whereNull(string $c): static { return $this; }
                    }

                    /** @mixin \T\QueryB */
                    class EloquentB {}

                    /** @mixin \T\EloquentB */
                    class ClassHost {}

                    /** @mixin \T\EloquentB */
                    interface IfaceContract {}

                    function direct(EloquentB $q): void   { $q->whereNull("x"); }
                    function viaClass(ClassHost $q): void { $q->whereNull("x"); }
                    function viaIface(IfaceContract $q): void { $q->whereNull("x"); }',
            ],
            'nestedMixinResolvesReturnType' => [
                'code' => '<?php
                    namespace T;

                    class Base {
                        public function value(): int { return 1; }
                    }

                    /** @mixin \T\Base */
                    class Middle {}

                    /** @mixin \T\Middle */
                    class Top {}

                    $top = new Top();
                    $result = $top->value();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinDirectShadowsTransitive' => [
                'code' => '<?php
                    namespace T;

                    class Deep {
                        public function foo(): int { return 1; }
                    }

                    /** @mixin \T\Deep */
                    class Near {
                        public function foo(): string { return ""; }
                    }

                    /** @mixin \T\Near */
                    class Host {}

                    $host = new Host();
                    $result = $host->foo();',
                'assertions' => [
                    '$result===' => 'string',
                ],
            ],
            'mutualMixinsDoNotRecurseInfinitely' => [
                'code' => '<?php
                    namespace T;

                    /** @mixin \T\Pong */
                    class Ping {
                        public function ping(): void {}
                    }

                    /** @mixin \T\Ping */
                    class Pong {
                        public function pong(): void {}
                    }

                    function test(Ping $p): void {
                        $p->ping();
                        $p->pong();
                    }',
            ],
            'nestedMixinStaticCall' => [
                'code' => '<?php
                    namespace T;

                    class StaticBase {
                        public static function make(): int { return 1; }
                    }

                    /** @mixin \T\StaticBase */
                    class StaticMiddle {}

                    /** @mixin \T\StaticMiddle */
                    class StaticTop {}

                    $result = StaticTop::make();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinPropertyFetch' => [
                'code' => '<?php
                    namespace T;

                    class PropBase {
                        public int $count = 0;
                    }

                    /** @mixin \T\PropBase */
                    class PropMiddle {}

                    /** @mixin \T\PropMiddle */
                    class PropTop {}

                    $top = new PropTop();
                    $result = $top->count;',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'templatedMixinPropertyFetchViaThisInSubclass' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class Post {
                        public function __get(string $name): string { return ""; }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {
                        public function title(): string {
                            $result = $this->headline;
                            /** @psalm-check-type-exact $result = string */
                            return $result;
                        }
                    }',
            ],
            'templatedMixinPropertyFetchViaGenericReceiver' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class Post {
                        public function __get(string $name): string { return ""; }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @param Wrapper<Post> $w */
                    function test(Wrapper $w): string {
                        $result = $w->headline;
                        /** @psalm-check-type-exact $result = string */
                        return $result;
                    }',
            ],
            'templatedMixinPropertyFetchViaSubclassReceiver' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class Post {
                        public function __get(string $name): string { return ""; }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {}

                    function test(PostWrapper $w): string {
                        $result = $w->headline;
                        /** @psalm-check-type-exact $result = string */
                        return $result;
                    }',
            ],
            'templatedMixinUnresolvedKeepsIntersectionFallback' => [
                'code' => '<?php
                    namespace T;

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    class Host {}

                    class HasProp {
                        public int $views = 0;
                    }

                    /** @param Host&HasProp $x */
                    function test(Host $x): int {
                        return $x->views;
                    }',
            ],
            'templatedMixinResolvedWithoutMatchKeepsIntersectionFallback' => [
                'code' => '<?php
                    namespace T;

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    class Host {}

                    class EmptyTarget {}

                    class HasProp {
                        public int $views = 0;
                    }

                    /** @param Host<EmptyTarget>&HasProp $x */
                    function test(Host $x): int {
                        return $x->views;
                    }',
            ],
            'ownMixinOfTheChildWinsOverTheTemplatedMixinOfTheParentForAProperty' => [
                'code' => '<?php
                    namespace T;

                    class ParentTarget {
                        public int $views = 0;
                    }

                    class LocalTarget {
                        public string $views = "";
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    class Host {}

                    /**
                     * @extends Host<ParentTarget>
                     * @mixin LocalTarget
                     */
                    class Child extends Host {}

                    $child = new Child();
                    $result = $child->views;',
                'assertions' => [
                    '$result===' => 'string',
                ],
            ],
            'templatedMixinPropertyFetchRealProperty' => [
                'code' => '<?php
                    namespace T;

                    class Post {
                        public int $views = 0;
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {}

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {}

                    $w = new PostWrapper();
                    $result = $w->views;',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinDiamondResolvesSharedTarget' => [
                'code' => '<?php
                    namespace T;

                    class Shared {
                        public function shared(): int { return 1; }
                    }

                    /** @mixin \T\Shared */
                    class LeftArm {}

                    /** @mixin \T\Shared */
                    class RightArm {}

                    /**
                     * @mixin \T\LeftArm
                     * @mixin \T\RightArm
                     */
                    class Diamond {}

                    $d = new Diamond();
                    $result = $d->shared();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinTargetInheritsMixinFromParent' => [
                'code' => '<?php
                    namespace T;

                    class GrandChildMethods {
                        public function deep(): int { return 1; }
                    }

                    /** @mixin \T\GrandChildMethods */
                    class MixinParent {}

                    class MixinChild extends MixinParent {}

                    /** @mixin \T\MixinChild */
                    class HostDeclaredFirst {}

                    $host = new HostDeclaredFirst();
                    $result = $host->deep();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinOfTheFirstSiblingWins' => [
                'code' => '<?php
                    namespace T;

                    class SibTargetA { public function val(): int { return 1; } }
                    class SibTargetB { public function val(): string { return ""; } }

                    /** @mixin \T\SibTargetA */
                    class SibLeft {}

                    /** @mixin \T\SibTargetB */
                    class SibRight {}

                    /**
                     * @mixin \T\SibLeft
                     * @mixin \T\SibRight
                     */
                    class SibHost {}

                    $host = new SibHost();
                    $result = $host->val();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinPseudoMethodViaMagicCall' => [
                'code' => '<?php
                    namespace T;

                    /** @method string pseudo() */
                    class PseudoBase {
                        public function __call(string $n, array $a) {}
                    }

                    /** @mixin \T\PseudoBase */
                    class PseudoMiddle {}

                    /** @mixin \T\PseudoMiddle */
                    class PseudoTop {
                        public function __call(string $n, array $a) {}
                    }

                    $result = (new PseudoTop())->pseudo();',
                'assertions' => [
                    '$result===' => 'string',
                ],
            ],
            'PHP81-firstClassCallableStaticCallForwardedThroughMixin' => [
                'code' => '<?php
                    class Builder {
                        public function has(string $relation): self { return $this; }
                    }

                    /** @mixin Builder */
                    class Model {
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new Builder())->$name(...$args);
                        }
                    }

                    $has = Model::has(...);',
                'assertions' => [
                    '$has' => 'Closure[impure](string):Builder',
                ],
            ],
            'mixinMissingMethodAnalyzesNarrowingArgumentOnce' => [
                'code' => '<?php
                    final class Inner {}

                    /** @mixin Inner */
                    final class Outer
                    {
                        public function __call(string $name, array $arguments): mixed
                        {
                            return [$name, $arguments];
                        }
                    }

                    function f(Outer $o, ?DateTimeImmutable $d): void
                    {
                        $o->missing($d ?? throw new LogicException());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'unsealedMixinMissingMethodAnalyzesNarrowingArgumentOnce' => [
                'code' => '<?php
                    final class Inner {}

                    /**
                     * @mixin Inner
                     * @psalm-no-seal-methods
                     */
                    final class Outer
                    {
                        public function __call(string $name, array $arguments): mixed
                        {
                            return [$name, $arguments];
                        }
                    }

                    function f(Outer $o, ?DateTimeImmutable $d): void
                    {
                        $o->missing($d ?? throw new LogicException());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'mixinMissingStaticMethodAnalyzesNarrowingArgumentOnce' => [
                'code' => '<?php
                    final class Inner {}

                    /** @mixin Inner */
                    final class Outer
                    {
                        public static function __callStatic(string $name, array $arguments): mixed
                        {
                            return [$name, $arguments];
                        }
                    }

                    function f(?DateTimeImmutable $d): void
                    {
                        Outer::missing($d ?? throw new LogicException());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'assertionAboutAnArgumentOfAMixinMethodNarrowsIt' => [
                'code' => '<?php
                    class Validator
                    {
                        /** @psalm-assert string $value */
                        public function assertString(mixed $value): void
                        {
                            if (!is_string($value)) {
                                throw new InvalidArgumentException();
                            }
                        }
                    }

                    /** @mixin Validator */
                    final class Assert
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return (new Validator())->$name(...$args);
                        }
                    }

                    function f(mixed $a): void
                    {
                        (new Assert())->assertString($a);
                        /** @psalm-check-type-exact $a = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfAndStaticInTheMixinOfATraitMeanTheClassUsingIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Builder
                    {
                        /** @return T */
                        public function first(): mixed
                        {
                            throw new Exception();
                        }
                    }

                    abstract class Model {}

                    /** @template T of Model */
                    final class ModelBuilder
                    {
                        /** @return T */
                        public function firstModel(): mixed
                        {
                            throw new Exception();
                        }
                    }

                    /** @mixin Builder<self> */
                    trait HasSelfBuilder {}

                    /** @mixin ModelBuilder<static> */
                    trait HasModelBuilder {}

                    final class Document
                    {
                        use HasSelfBuilder;
                    }

                    final class Customer extends Model
                    {
                        use HasModelBuilder;
                    }

                    $a = (new Document())->first();
                    $b = (new Customer())->firstModel();',
                'assertions' => [
                    '$a===' => 'Document',
                    '$b===' => 'Customer',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicMemberOfAMixinUnreachableWithoutMagicMethodsDoesNotHideALaterMixin' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     * @property string $bar
                     */
                    final class Magic
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    final class Real
                    {
                        public int $bar = 1;

                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    /** @template T */
                    final class Builder
                    {
                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Magic
                     * @mixin Real
                     */
                    final class Host {}

                    /**
                     * @mixin Magic
                     * @mixin Builder<static>
                     */
                    class StaticHost
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();
                    $b = (new Host())->bar;
                    $c = StaticHost::foo();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicMemberOfTheFirstMixinWinsWhenTheClassHasMagicMethods' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     * @property string $bar
                     */
                    final class Magic
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    final class Real
                    {
                        public int $bar = 1;

                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Magic
                     * @mixin Real
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();
                    $b = (new Host())->bar;',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinNamingAClassAlias' => [
                'code' => '<?php
                    final class Real
                    {
                        public function real(): int
                        {
                            return 1;
                        }
                    }

                    final class Other
                    {
                        public function other(): string
                        {
                            return "";
                        }
                    }

                    class_alias(Real::class, "Aliased");

                    /** @mixin Other */
                    abstract class ParentHost {}

                    /** @mixin Aliased */
                    final class Host extends ParentHost {}

                    $a = (new Host())->real();
                    $b = (new Host())->other();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                ],
            ],
            'staticCallOnAnAliasOfAClassWithAGenericMixin' => [
                'code' => '<?php
                    /** @template T */
                    final class Builder
                    {
                        /** @return $this */
                        public function where(): static
                        {
                            return $this;
                        }

                        /** @return T|null */
                        public function first(): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Builder<int> */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new Builder())->$name(...$args);
                        }
                    }

                    class_alias(Host::class, "HostAlias");

                    function f(): void
                    {
                        $a = HostAlias::where();
                        /** @psalm-check-type-exact $a = Builder<int> */

                        $b = HostAlias::first();
                        /** @psalm-check-type-exact $b = int|null */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinDeclaredFirstWinsBetweenANamedAndATemplatedMixin' => [
                'code' => '<?php
                    final class Target
                    {
                        public int $p = 1;

                        public function m(): int
                        {
                            return 1;
                        }
                    }

                    final class Named
                    {
                        public string $p = "";

                        public function m(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @mixin Named
                     * @mixin T
                     */
                    final class NamedFirst {}

                    /**
                     * @template T
                     * @mixin T
                     * @mixin Named
                     */
                    final class TemplatedFirst {}

                    /** @return NamedFirst<Target> */
                    function namedFirst(): NamedFirst
                    {
                        throw new Exception();
                    }

                    /** @return TemplatedFirst<Target> */
                    function templatedFirst(): TemplatedFirst
                    {
                        throw new Exception();
                    }

                    $a = namedFirst()->m();
                    $b = namedFirst()->p;
                    $c = templatedFirst()->m();
                    $d = templatedFirst()->p;',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                    '$c===' => 'int',
                    '$d===' => 'int',
                ],
            ],
            'inheritedPseudoMethodWinsOverTheOwnMixinOfTheClass' => [
                'code' => '<?php
                    final class QueryBuilder
                    {
                        public function find(): self
                        {
                            return $this;
                        }
                    }

                    /** @method string find() */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin QueryBuilder */
                    final class Post extends Model {}

                    /** @method int find() */
                    interface HasFind {}

                    /** @mixin QueryBuilder */
                    final class Comment implements HasFind
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Post())->find();
                    $b = (new Comment())->find();',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesOfTheGenericMixinOfAnInterface' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @property-read Expectation<TValue> $not
                     */
                    final class Expectation
                    {
                        /** @var TValue */
                        public mixed $value;

                        /** @param TValue $value */
                        public function __construct(mixed $value)
                        {
                            $this->value = $value;
                        }

                        public function __get(string $name): mixed
                        {
                            return $this;
                        }
                    }

                    /** @mixin Expectation<string> */
                    interface StringExpectation {}

                    function f(StringExpectation $e): void
                    {
                        $not = $e->not;
                        $value = $e->value;
                        /** @psalm-check-type-exact $not = Expectation<string> */
                        /** @psalm-check-type-exact $value = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodOfTheMixinOfAnInterface' => [
                'code' => '<?php
                    /** @method int bar() */
                    class WithBar
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin WithBar */
                    interface HasBar {}

                    function f(HasBar $object): int
                    {
                        $result = $object->bar();
                        /** @psalm-check-type-exact $result = int */
                        return $result;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicMemberOfAnInterfacesMixinWithoutMagicMethodsDoesNotHideALaterMixin' => [
                'code' => '<?php
                    /**
                     * @method int bar()
                     * @property int $p
                     */
                    final class NoMagic {}

                    final class Real
                    {
                        public string $p = "";

                        public function bar(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin NoMagic
                     * @mixin Real
                     */
                    interface HasBar {}

                    function f(HasBar $object): void
                    {
                        $a = $object->bar();
                        $b = $object->p;
                        /** @psalm-check-type-exact $a = string */
                        /** @psalm-check-type-exact $b = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedMethodOfTheClassIsHiddenByItsMixinPseudoMethodThroughMagicCall' => [
                'code' => '<?php
                    /** @method Registrar prefix(string $prefix) */
                    class Registrar
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return $this;
                        }
                    }

                    /** @mixin Registrar */
                    class Router
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return (new Registrar())->$method(...$parameters);
                        }

                        protected function prefix(string $uri): string
                        {
                            return $uri;
                        }
                    }

                    function register(Router $router): void
                    {
                        $registrar = $router->prefix("{locale}");
                        /** @psalm-check-type-exact $registrar = Registrar */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateMethodOfTheClassIsHiddenByTheRealMethodOfItsMixinThroughMagicCall' => [
                'code' => '<?php
                    final class RouteRegistrar
                    {
                        public function prefix(string $prefix): int
                        {
                            return strlen($prefix);
                        }
                    }

                    /** @mixin RouteRegistrar */
                    final class Router
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return (new RouteRegistrar())->$method(...$parameters);
                        }

                        private function prefix(string $uri): string
                        {
                            return $uri;
                        }
                    }

                    function register(Router $router): void
                    {
                        $length = $router->prefix("{locale}");
                        /** @psalm-check-type-exact $length = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedMethodOfTheClassStaysCalledFromInsideTheClassWithItsMixin' => [
                'code' => '<?php
                    /** @method Registrar prefix(string $prefix) */
                    class Registrar
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return $this;
                        }
                    }

                    /** @mixin Registrar */
                    class Router
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return (new Registrar())->$method(...$parameters);
                        }

                        protected function prefix(string $uri): string
                        {
                            return $uri;
                        }

                        public function group(): string
                        {
                            $prefix = $this->prefix("api");
                            /** @psalm-check-type-exact $prefix = string */

                            return $prefix;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedStaticMethodOfTheClassIsHiddenByTheStaticMethodOfItsMixinThroughMagicCallStatic' => [
                'code' => '<?php
                    final class RouteRegistrar
                    {
                        public static function prefix(string $prefix): int
                        {
                            return strlen($prefix);
                        }
                    }

                    /** @mixin RouteRegistrar */
                    final class Router
                    {
                        public static function __callStatic(string $method, array $parameters): mixed
                        {
                            return RouteRegistrar::$method(...$parameters);
                        }

                        protected static function prefix(string $uri): string
                        {
                            return $uri;
                        }
                    }

                    function register(): void
                    {
                        $length = Router::prefix("{locale}");
                        /** @psalm-check-type-exact $length = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cycleOfGenericMixinsEnds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @mixin Right<T>
                     */
                    final class Left {}

                    /**
                     * @template T
                     * @mixin Left<T>
                     */
                    final class Right
                    {
                        /** @return T */
                        public function get(): mixed
                        {
                            throw new Exception();
                        }
                    }

                    /** @param Left<int> $left */
                    function f(Left $left): int
                    {
                        return $left->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringKeepsTheTemplateParamsOfTheClassForItsGenericMixin' => [
                'code' => '<?php
                    /** @template M */
                    final class Builder
                    {
                        /** @return M */
                        public function read(): mixed
                        {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template X
                     * @template Y
                     * @mixin Builder<X>
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host<int, string>> $class */
                    $class = Host::class;
                    $result = $class::read();',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringBindsTheTemplatedMixinOfTheClass' => [
                'code' => '<?php
                    final class Builder
                    {
                        public function read(): int
                        {
                            return 1;
                        }

                        public static function make(): float
                        {
                            return 1.0;
                        }
                    }

                    /**
                     * @template T
                     * @mixin T
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host<Builder>> $class */
                    $class = Host::class;
                    $read = $class::read();
                    $make = $class::make();',
                'assertions' => [
                    '$read===' => 'int',
                    '$make===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringWithoutTemplateParamsReachesTheMixinOfTheClass' => [
                'code' => '<?php
                    final class Builder
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T of Builder
                     * @mixin T
                     */
                    final class TemplatedHost
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Builder */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<TemplatedHost> $templated_class */
                    $templated_class = TemplatedHost::class;
                    $templated_read = $templated_class::read();
                    /** @var class-string<Host> $class */
                    $class = Host::class;
                    $read = $class::read();',
                'assertions' => [
                    '$templated_read===' => 'int',
                    '$read===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAnIntersectionClassStringIsTheCallOfTheClass' => [
                'code' => '<?php
                    /** @mixin Other */
                    interface Tag {}

                    final class Other
                    {
                        public function read(string $value): int
                        {
                            return 1;
                        }
                    }

                    /** @template T */
                    final class Builder
                    {
                        /**
                         * @param T $value
                         * @return T
                         */
                        public function read(mixed $value): mixed
                        {
                            return $value;
                        }
                    }

                    /** @mixin Builder<string> */
                    final class Host implements Tag
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host&Tag> $class */
                    $class = Host::class;
                    $result = $class::read("ok");',
                'assertions' => [
                    '$result===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAnIntersectionClassStringReachesTheMixinOfTheClassDeclaringTheMethod' => [
                'code' => '<?php
                    interface Tag {}

                    /** @template T */
                    abstract class Box
                    {
                        /** @return T */
                        abstract public function read(): mixed;
                    }

                    /** @mixin Box<int> */
                    final class Host implements Tag
                    {
                        protected static function read(): string
                        {
                            return "hidden";
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return 1;
                        }

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    /** @var class-string<Tag&Host> $class */
                    $class = Host::class;
                    $result = $class::read();',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringWithTemplateParamsOutsideTheMixinBoundReachesTheBound' => [
                'code' => '<?php
                    interface Tagged {}

                    class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    final class A extends Reader implements Tagged {}

                    final class B extends Reader implements Tagged {}

                    /**
                     * @template T of Reader
                     * @mixin T
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host<A|B>> $union */
                    $union = Host::class;
                    $from_union = $union::read();

                    /** @var class-string<Host<Tagged&Reader>> $intersection */
                    $intersection = Host::class;
                    $from_intersection = $intersection::read();

                    /**
                     * @template U of Reader
                     * @param class-string<Host<U>> $class
                     */
                    function read(string $class): int
                    {
                        return $class::read();
                    }',
                'assertions' => [
                    '$from_union===' => 'int',
                    '$from_intersection===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringWithAUnionTemplateParamKeepsTheOrderOfTheMixins' => [
                'code' => '<?php
                    class Reader
                    {
                        public function read(int $id): int
                        {
                            return $id;
                        }
                    }

                    final class A extends Reader {}

                    final class B extends Reader {}

                    final class Other
                    {
                        public function read(string $id): string
                        {
                            return $id;
                        }
                    }

                    /**
                     * @template T of Reader
                     * @mixin T
                     * @mixin Other
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new A())->read(42);
                        }
                    }

                    /** @var class-string<Host<A|B>> $class */
                    $class = Host::class;
                    $result = $class::read(42);',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughAGenericMixinReachesTheMethodTheStaticLookupFound' => [
                'code' => '<?php
                    class Base {}

                    /** @method string read() */
                    final class Extra extends Base {}

                    /** @template T */
                    final class Box
                    {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function read(): mixed
                        {
                            return $this->value;
                        }
                    }

                    /**
                     * @template T of Base
                     * @mixin T
                     * @mixin Box<int>
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return (new Box(42))->read();
                        }

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "instance";
                        }
                    }

                    /** @var class-string<Host<Extra>> $class */
                    $class = Host::class;
                    $result = $class::read();',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringWithAUnionTemplateParamReachesANestedTemplatedMixinThroughItsBound' => [
                'code' => '<?php
                    class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    final class A extends Reader {}

                    final class B extends Reader {}

                    /**
                     * @template-covariant U of Reader
                     * @mixin U
                     */
                    final class Wrapper {}

                    trait ForwardRead
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return (new Reader())->read();
                        }
                    }

                    /**
                     * @template T of Reader
                     * @mixin Wrapper<T>
                     */
                    final class GenericHost
                    {
                        use ForwardRead;
                    }

                    /**
                     * @template T of Wrapper<Reader>
                     * @mixin T
                     */
                    final class TemplateHost
                    {
                        use ForwardRead;
                    }

                    /** @var class-string<GenericHost<A|B>> $generic */
                    $generic = GenericHost::class;
                    $through_wrapper = $generic::read();

                    /** @var class-string<TemplateHost<Wrapper<A|B>>> $template */
                    $template = TemplateHost::class;
                    $through_template = $template::read();',
                'assertions' => [
                    '$through_wrapper===' => 'int',
                    '$through_template===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughAGenericMixinOnAnIntersectionKeepsTheMixinOfTheOtherMember' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box
                    {
                        /** @return T */
                        abstract public function read(): mixed;
                    }

                    final class Narrow
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin Narrow */
                    interface NarrowReader {}

                    /** @mixin Box<int|string> */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int|string
                        {
                            return 1;
                        }
                    }

                    /** @param Host&NarrowReader $host */
                    function read(Host $host): int
                    {
                        return $host::read();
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
            'staticCallOnAUnionOfClassStringsIsNotOnlyTheLastMixin' => [
                'code' => '<?php
                    final class IntMixin {
                        public function read(): int {
                            return 1;
                        }
                    }

                    final class StringMixin {
                        public function read(): string {
                            return "a";
                        }
                    }

                    /** @mixin IntMixin */
                    final class A {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new IntMixin())->read();
                        }
                    }

                    /** @mixin StringMixin */
                    final class B {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new StringMixin())->read();
                        }
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function read(string $class): string {
                        return $class::read();
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inaccessiblePropertyOfAClassWithGetterAndNoMixinIsStillReported' => [
                'code' => '<?php
                    final class Host {
                        private int $secret = 1;

                        public function __get(string $name): string {
                            return "";
                        }
                    }

                    $host = new Host();
                    $secret = $host->secret;',
                'error_message' => 'InaccessibleProperty',
            ],
            'undefinedMixinOfATrait' => [
                'code' => '<?php
                    /** @mixin Missing */
                    trait ForwardsCalls {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'undefinedMixinOfAnInterface' => [
                'code' => '<?php
                    /** @mixin Missing */
                    interface ForwardsCalls {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'mixinOfATraitNamingStaticIsCheckedForTheClassUsingIt' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T of Model */
                    final class ModelBuilder {}

                    /** @mixin ModelBuilder<static> */
                    trait HasModelBuilder {}

                    final class NotAModel
                    {
                        use HasModelBuilder;
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:33',
            ],
            'mixinCallDoesNotSuppressTheMixinCheckOfTheMixinTarget' => [
                'code' => '<?php
                    /** @mixin Target */
                    final class Host {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    function call(Host $host): void {
                        $host->foo();
                    }

                    /** @mixin Missing */
                    class Target {
                        public function foo(): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfNoneOfSeveralMixins' => [
                'code' => '<?php
                    interface Mixin
                    {
                        public static function mix(): void;
                    }

                    interface OtherMixin
                    {
                        public static function otherMix(): void;
                    }

                    /**
                     * @mixin Mixin
                     * @mixin OtherMixin
                     */
                    class Bar {}

                    Bar::missing();',
                'error_message' => 'UndefinedMethod',
            ],
            'protectedMethodOfAClassWithoutMagicCallIsNotForwardedToTheMixin' => [
                'code' => '<?php
                    final class Registrar
                    {
                        public function prefix(string $prefix): Registrar
                        {
                            return $this;
                        }
                    }

                    /** @mixin Registrar */
                    final class Router
                    {
                        protected function prefix(string $uri): string
                        {
                            return $uri;
                        }
                    }

                    function register(Router $router): void
                    {
                        $router->prefix("{locale}");
                    }',
                'error_message' => 'InaccessibleMethod',
            ],
            'mixinMethodChargesTheCallOfTheClassUsingTheMixin' => [
                'code' => '<?php
                    final class Connection {
                        /** @psalm-pure */
                        public function send(string $data): int {
                            return strlen($data);
                        }
                    }

                    /** @mixin Connection */
                    final class Wrapper {
                        public function __call(string $name, array $args): int {
                            echo $name;
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function send(Wrapper $wrapper): int {
                        return $wrapper->send("x");
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'closureOfAMixinMethodChargesWhatTheMagicMethodDoes' => [
                'code' => '<?php
                    final class Connection
                    {
                        /** @psalm-pure */
                        public function send(string $data): int
                        {
                            return strlen($data);
                        }
                    }

                    /** @mixin Connection */
                    final class Wrapper
                    {
                        public static function __callStatic(string $name, array $args): int
                        {
                            echo $name;

                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function send(): int
                    {
                        return (Wrapper::send(...))("x");
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'closureOfAMixinMethodChargesTheWritesOfCallToItsReceiver' => [
                'code' => '<?php
                    final class Counter
                    {
                        /** @psalm-mutation-free */
                        public function count(): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin Counter */
                    final class Host
                    {
                        public int $count = 0;

                        /**
                         * @psalm-capabilities read-props|write-this-props
                         * @param list<mixed> $args
                         */
                        public function __call(string $name, array $args): int
                        {
                            return ++$this->count;
                        }
                    }

                    final class Caller
                    {
                        /** @psalm-capabilities read-props|write-this-props */
                        public function count(Host $host): int
                        {
                            return ($host->count(...))();
                        }
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'templatedMixinMethodChargesTheCallOfTheClassUsingTheMixin' => [
                'code' => '<?php
                    final class Connection {
                        /** @psalm-pure */
                        public function send(string $data): int {
                            return strlen($data);
                        }
                    }

                    /**
                     * @template T
                     * @mixin T
                     */
                    final class Wrapper {
                        public function __call(string $name, array $args): int {
                            echo $name;
                            return 1;
                        }
                    }

                    /**
                     * @param Wrapper<Connection> $wrapper
                     * @psalm-pure
                     */
                    function send(Wrapper $wrapper): int {
                        return $wrapper->send("x");
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'freshResultOfAMixinMethodIsNotTheObjectTheClassHandsBack' => [
                'code' => '<?php
                    class Mx
                    {
                        /**
                         * @psalm-mutation-free
                         * @psalm-return-fresh
                         */
                        public function make(): static
                        {
                            return clone $this;
                        }
                    }

                    /**
                     * @mixin Mx
                     * @psalm-consistent-constructor
                     */
                    class Host
                    {
                        public static ?Host $cached = null;

                        public int $count = 0;

                        /**
                         * @psalm-capabilities read-globals
                         * @param list<mixed> $args
                         */
                        public static function __callStatic(string $name, array $args): static
                        {
                            $cached = static::$cached;

                            if (!$cached instanceof static) {
                                throw new LogicException();
                            }

                            return $cached;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function change(): void
                        {
                            $this->count++;
                        }
                    }

                    /** @psalm-capabilities read-globals */
                    function changeCached(): Host
                    {
                        $host = Host::make();
                        $host->change();

                        return $host;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'freshResultOfAMixinMethodIsNotTheObjectTheClassHandsBackForAResolvedConditionalStatic' => [
                'code' => '<?php
                    final class Payload
                    {
                        public int $value = 0;
                    }

                    class Mx
                    {
                        /**
                         * @psalm-mutation-free
                         * @psalm-return-fresh
                         * @return ($wrap is true ? static : Payload)
                         */
                        public function make(bool $wrap): static|Payload
                        {
                            return $wrap ? clone $this : new Payload();
                        }
                    }

                    /**
                     * @mixin Mx
                     * @psalm-consistent-constructor
                     */
                    class Host
                    {
                        public static ?Host $cached = null;

                        public int $count = 0;

                        /**
                         * @psalm-capabilities read-globals
                         * @param list<mixed> $args
                         */
                        public static function __callStatic(string $name, array $args): static
                        {
                            $cached = static::$cached;

                            if (!$cached instanceof static) {
                                throw new LogicException();
                            }

                            return $cached;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function change(): void
                        {
                            $this->count++;
                        }
                    }

                    /** @psalm-capabilities read-globals */
                    function makeFresh(): Payload
                    {
                        $payload = Host::make(false);
                        $payload->value = 1;

                        return $payload;
                    }

                    /** @psalm-capabilities read-globals */
                    function changeCached(): Host
                    {
                        $host = Host::make(true);
                        $host->change();

                        return $host;
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'undefinedMixinClass' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'undefinedMixinClassWithPropertyFetch' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}

                    (new A)->foo;',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'undefinedMixinClassWithPropertyFetch_WithMagicMethod' => [
                'code' => '<?php
                    /**
                     * @property string $baz
                     * @mixin B
                     */
                    class A {
                        public function __get(string $name): string {
                            return "";
                        }
                    }

                    (new A)->foo;',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'templatedMixinPropertyFetchMissingOnResolvedMixin' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class Post {
                        public function __get(string $name): string { return ""; }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {}

                    function test(PostWrapper $w): void {
                        echo $w->missing;
                    }',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'templatedMixinPropertyFetchMissingOnResolvedMixinViaThis' => [
                'code' => '<?php
                    namespace T;

                    class Post {
                        public int $views = 0;
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {}

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {
                        public function test(): void {
                            echo $this->missing;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'templatedMixinPropertyFetchUnionIsNotPicked' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class A {
                        public function __get(string $name): string { return ""; }
                    }

                    class B {}

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @extends Wrapper<A|B> */
                    final class AorBWrapper extends Wrapper {}

                    function test(AorBWrapper $w): void {
                        echo $w->headline;
                    }',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'undefinedMixinClassWithPropertyAssignment' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}

                    (new A)->foo = "bar";',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'undefinedMixinClassWithPropertyAssignment_WithMagicMethod' => [
                'code' => '<?php
                    /**
                     * @property string $baz
                     * @mixin B
                     */
                    class A {
                        public function __set(string $name, string $value) {}
                    }

                    (new A)->foo = "bar";',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'undefinedMixinClassWithMethodCall' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}

                    (new A)->foo();',
                'error_message' => 'UndefinedMethod',
            ],
            'undefinedMixinClassWithMethodCall_WithMagicMethod' => [
                'code' => '<?php
                    /**
                     * @method baz()
                     * @mixin B
                     */
                    class A {
                        public function __call(string $name, array $arguments) {}
                    }

                    (new A)->foo();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'undefinedMixinClassWithStaticMethodCall' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}

                    A::foo();',
                'error_message' => 'UndefinedMethod',
            ],
            'undefinedMixinClassWithStaticMethodCall_WithMagicMethod' => [
                'code' => '<?php
                    /**
                     * @method baz()
                     * @mixin B
                     */
                    class A {
                        public static function __callStatic(string $name, array $arguments) {}
                    }

                    A::foo();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'inheritTemplatedMixinWithSelf' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Mixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function type() {
                            return $this->var;
                        }
                    }

                    /**
                     * @template T as object
                     * @mixin Mixin<T>
                     */
                    abstract class Foo {
                        /** @var Mixin<T> */
                        public object $obj;

                        public function __call(string $name, array $args) {
                            return $this->obj->$name(...$args);
                        }
                    }

                    /**
                     * @extends Foo<self>
                     */
                    abstract class FooChild extends Foo{}

                    final class FooGrandChild extends FooChild {}

                    function test() : FooGrandChild {
                        return (new FooGrandChild)->type();
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'mixinStaticCallShouldNotPolluteContext' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Foo
                    {
                        public function foobar(): void {}
                    }

                    /**
                     * @template T
                     * @mixin Foo<T>
                     */
                    class Bar
                    {
                        public function baz(): self
                        {
                            self::foobar();
                            return $__tmp_mixin_var__;
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'unparseableMixinTypeIsAnIssue' => [
                'code' => '<?php
                    /** @mixin Foo< */
                    class A {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27 -'
                    . ' No generic params provided for type in docblock for A',
            ],
            'staticCallOnAClassStringOfATemplateWithSeveralClassesIsNotTypedByTheFirstOne' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box
                    {
                        /** @return T */
                        abstract public function read(): mixed;
                    }

                    /**
                     * @template X
                     * @mixin Box<X>
                     */
                    final class A
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    final class B
                    {
                        public static function read(): string
                        {
                            return "b";
                        }
                    }

                    /**
                     * @template T of A<int>|B
                     * @param class-string<T> $class
                     */
                    function read(string $class): int
                    {
                        return $class::read();
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    public function testTransitiveMixinIsNotCheckedAtHostDeclaration(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace T;

                /** @mixin \T\Mid */
                class Host {}

                /** @mixin \T\Deep */
                class Mid {}

                /** @deprecated */
                class Deep {
                    public function deep(): void {}
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $deprecated_class_lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'DeprecatedClass') {
                $deprecated_class_lines[] = $issue->line_from;
            }
        }

        // Only Mid names the deprecated class; Host merely reaches it through Mid.
        $this->assertSame([8], $deprecated_class_lines);
    }

    public function testInvalidMixinTypeDoesNotDiscardTheNextMixin(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Provider
                {
                    public function hello(): string
                    {
                        return "hello";
                    }
                }

                /**
                 * @mixin Foo<
                 * @mixin Provider
                 */
                final class Host {}

                function greet(Host $host): string
                {
                    return $host->hello();
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issue_types[] = $issue->type;
        }

        $this->assertSame(['InvalidDocblock'], $issue_types);
    }

    public function testUnparseableMixinAloneBehavesLikeNoMixin(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @mixin Foo< */
                final class A {}',
        );
        $this->analyzeFile($file_path, new Context());

        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issue_types[] = $issue->type;
        }

        $this->assertSame(['InvalidDocblock'], $issue_types);
    }

    public function testProvidersOfTheClassWinOverItsMixinForAMethodHiddenByMagicCall(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'scope'
                ? Type::getInt()
                : null,
        );
        $codebase->methods->params_provider->registerClosure(
            'Host',
            static fn(MethodParamsProviderEvent $event): ?array => $event->getMethodNameLowercase() === 'scope'
                ? [new FunctionLikeParameter('id', false, Type::getInt(), Type::getInt())]
                : null,
        );

        $this->assertSame(
            ['InvalidScalarArgument on line 29'],
            $this->getIssues(
                '<?php
                    final class Mixin
                    {
                        protected function scope(string $id): string
                        {
                            return $id;
                        }
                    }

                    /** @mixin Mixin */
                    final class Host
                    {
                        /** @return mixed */
                        public function __call(string $name, array $arguments)
                        {
                            return null;
                        }

                        protected function scope(string $id): string
                        {
                            return $id;
                        }
                    }

                    function f(Host $host): void
                    {
                        $int = $host->scope(1);
                        /** @psalm-check-type-exact $int = int */
                        $host->scope("a");
                    }',
            ),
        );
    }

    public function testReturnTypeProviderOfTheClassWinsOverItsMixinForAStaticMethodHiddenByMagicCallStatic(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'scope'
                ? Type::getInt()
                : null,
        );

        $this->analyzeCode(
            '<?php
                final class Mixin
                {
                    protected static function scope(): string
                    {
                        return "";
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected static function scope(): string
                    {
                        return "";
                    }
                }

                $int = Host::scope();
                /** @psalm-check-type-exact $int = int */',
        );
    }

    public function testReturnTypeProviderOfTheClassIsAskedOnceForAMethodHiddenByMagicCall(): void
    {
        $calls = [];
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static function (MethodReturnTypeProviderEvent $event) use (&$calls): Union {
                $calls[] = $event->getMethodNameLowercase() . ' on line ' . $event->getStmt()->getLine();

                return Type::getInt();
            },
        );

        $this->analyzeCode(
            '<?php
                final class Mixin
                {
                    public function scope(): string
                    {
                        return "";
                    }

                    public static function staticScope(): string
                    {
                        return "";
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public function __call(string $name, array $arguments)
                    {
                        return null;
                    }

                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected function scope(): string
                    {
                        return "";
                    }

                    protected static function staticScope(): string
                    {
                        return "";
                    }
                }

                function f(Host $host): void
                {
                    $host->scope();
                    Host::staticScope();
                }',
        );

        $this->assertSame(['scope on line 43', 'staticscope on line 44'], $calls);
    }

    public function testOnlyAParamsProviderGivesTheParamsOfAMethodHiddenByMagicCall(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): Union => Type::getInt(),
        );

        $this->analyzeCode(
            '<?php
                final class Mixin
                {
                    public function scope(string $id): string
                    {
                        return $id;
                    }

                    public static function staticScope(string $id): string
                    {
                        return $id;
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public function __call(string $name, array $arguments)
                    {
                        return null;
                    }

                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected function scope(int $id): string
                    {
                        return (string) $id;
                    }

                    protected static function staticScope(int $id): string
                    {
                        return (string) $id;
                    }

                    private function none(): void
                    {
                    }
                }

                function f(Host $host): void
                {
                    $int = $host->scope("key");
                    /** @psalm-check-type-exact $int = int */
                    $static_int = Host::staticScope("key");
                    /** @psalm-check-type-exact $static_int = int */
                    $none = $host->none(1);
                    /** @psalm-check-type-exact $none = int */
                }',
        );
    }

    public function testCallTypedByAReturnTypeProviderNeedsWhatMagicCallDoes(): void
    {
        $this->registerProvidersTypingEveryMethod();

        $this->assertSame(
            ['ImpureMethodCall on line 46', 'ImpureMethodCall on line 52', 'ImpureMethodCall on line 58'],
            $this->getIssues(
                '<?php
                    final class Mixin
                    {
                        public function scope(): int
                        {
                            return 1;
                        }

                        public static function staticScope(): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin Mixin */
                    final class Host
                    {
                        /** @return mixed */
                        public function __call(string $name, array $arguments)
                        {
                            echo $name;
                            return null;
                        }

                        /** @return mixed */
                        public static function __callStatic(string $name, array $arguments)
                        {
                            echo $name;
                            return null;
                        }

                        protected function scope(): int
                        {
                            return 1;
                        }

                        protected static function staticScope(): int
                        {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function hidden(Host $host): int
                    {
                        return $host->scope();
                    }

                    /** @psalm-pure */
                    function hiddenStatic(): int
                    {
                        return Host::staticScope();
                    }

                    /** @psalm-pure */
                    function missing(Host $host): int
                    {
                        return $host->other();
                    }',
            ),
        );
    }

    public function testCallTypedByAReturnTypeProviderThroughAMutationFreeMagicCallStaysPure(): void
    {
        $this->registerProvidersTypingEveryMethod();

        $this->analyzeCode(
            '<?php
                final class Host
                {
                    /**
                     * @return mixed
                     * @psalm-mutation-free
                     */
                    public function __call(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected function scope(): int
                    {
                        return 1;
                    }
                }

                /** @psalm-pure */
                function hidden(Host $host): int
                {
                    return $host->scope() + $host->other();
                }',
        );
    }

    public function testMixinStillTypesAHiddenMethodWhenTheReturnTypeProviderOfTheClassDoesNotAnswer(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'other'
                ? Type::getInt()
                : null,
        );

        $this->analyzeCode(
            '<?php
                final class Mixin
                {
                    public function scope(): float
                    {
                        return 1.0;
                    }

                    public static function staticScope(): float
                    {
                        return 1.0;
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public function __call(string $name, array $arguments)
                    {
                        return null;
                    }

                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected function scope(): string
                    {
                        return "";
                    }

                    protected static function staticScope(): string
                    {
                        return "";
                    }
                }

                function f(Host $host): void
                {
                    $float = $host->scope();
                    /** @psalm-check-type-exact $float = float */
                    $static_float = Host::staticScope();
                    /** @psalm-check-type-exact $static_float = float */
                }',
        );
    }

    public function testStaticCallOfAMixinMethodTypedByTheProviderOfTheClassTakesTheArgumentsOfTheMixinMethod(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'scope'
                ? Type::getInt()
                : null,
        );

        $this->assertSame(
            ['TooManyArguments on line 20'],
            $this->getIssues(
                '<?php
                    final class Mixin
                    {
                        public function scope(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Mixin */
                    final class Host
                    {
                        /** @return mixed */
                        public static function __callStatic(string $name, array $arguments)
                        {
                            return null;
                        }
                    }

                    $int = Host::scope(1);
                    /** @psalm-check-type-exact $int = int */',
            ),
        );
    }

    public function testProviderOfTheClassTypesAStaticCallOfAMixinMethodWithTheTypesOfItsArguments(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'read'
                ? $event->getSource()->getNodeTypeProvider()->getType($event->getCallArgs()[0]->value)
                    ?? Type::getObject()
                : null,
        );

        $this->analyzeCode(
            '<?php
                final class Payload {}

                final class Mixin
                {
                    public function read(object $value): object
                    {
                        return $value;
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }
                }

                $payload = Host::read(new Payload());
                /** @psalm-check-type-exact $payload = Payload */',
        );
    }

    public function testProviderOfTheClassIsNotAskedForTheMagicMethodOfItsMixin(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === '__call'
                ? Type::getString()
                : null,
        );

        $this->analyzeCode(
            '<?php
                /** @psalm-no-seal-methods */
                final class Mixin
                {
                    private function read(): int
                    {
                        return 1;
                    }

                    /** @param list<mixed> $arguments */
                    public function __call(string $name, array $arguments): int
                    {
                        return $this->read();
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /**
                     * @param list<mixed> $arguments
                     * @return mixed
                     */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    /** @param list<mixed> $arguments */
                    public function __call(string $name, array $arguments): string
                    {
                        return "host";
                    }
                }

                $value = Host::read();
                /** @psalm-check-type-exact $value = int */',
        );
    }

    public function testStaticCallOfGetCodeThroughAnExceptionMixinIsAnInt(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): ?Union => null,
        );

        $this->analyzeCode(
            '<?php
                final class Failure extends Exception {}

                /** @mixin Failure */
                final class Host
                {
                    /**
                     * @param list<mixed> $arguments
                     * @return mixed
                     */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }
                }

                $value = Host::getCode();
                /** @psalm-check-type-exact $value = int */',
        );
    }

    private function registerProvidersTypingEveryMethod(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): Union => Type::getInt(),
        );
        $codebase->methods->params_provider->registerClosure(
            'Host',
            static fn(): array => [],
        );
    }

    private function analyzeCode(string $code): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return list<string>
     */
    private function getIssues(string $code): array
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issue_types[] = $issue->type . ' on line ' . $issue->line_from;
        }

        return $issue_types;
    }
}
